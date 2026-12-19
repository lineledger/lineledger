<?php

use App\Enums\AccountSubtype;
use App\Jobs\DeliverWebhook;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\WebhookDelivery;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Support\Facades\Queue;

/*
|--------------------------------------------------------------------------
| Webhook events for sales receipts, and for receipts a deposit takes
|--------------------------------------------------------------------------
| Sales receipts joined the API in the same release as webhooks. Nothing in the
| webhook code names them: the resource comes from ApiTombstones::MODELS and
| the model's two traits, so these tests are what says they send events.
|
| A deposit that takes a receipt, or lets it go, moves the receipt's
| row_version with a plain query (DepositedReceipts::markChanged()), which
| fires no model event. It reports the move to webhooks itself, for sales
| receipts and customer payments alike.
|
| The endpoint is set up by the owner, since an endpoint is sent only what
| whoever set it up may read. The delivery job is faked: these tests look at
| the deliveries queued and send nothing.
*/

beforeEach(function () {
    Queue::fake([DeliverWebhook::class]);
    fakeWebhookDns();

    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    $this->endpoint = makeWebhookEndpoint($this->company);

    $this->saleBody = fn (array $overrides = [], string $description = 'Online order'): array => $overrides + [
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->uf->id,
        'lines' => [['description' => $description, 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ];

    // The payload data of every event of one type queued so far, oldest first.
    $this->events = fn (string $type): array => WebhookDelivery::query()->withoutGlobalScopes()
        ->where('webhook_endpoint_id', $this->endpoint->id)
        ->where('event_type', $type)
        ->orderBy('id')
        ->get()
        ->map(fn (WebhookDelivery $delivery): array => $delivery->payloadData()['data'])
        ->all();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('offers sales receipt events to subscribe to', function () {
    expect(WebhookEvents::resources())->toContain('sales-receipts', 'receipts')
        ->and(WebhookEvents::isSubscribable('sales-receipts.created'))->toBeTrue()
        ->and(WebhookEvents::isSubscribable('sales-receipts.*'))->toBeTrue();
});

it('sends created, updated and deleted for a sales receipt', function () {
    $created = $this->postJson('/api/v1/sales-receipts', ($this->saleBody)(['post' => false]), $this->h)->assertCreated()->json('data');

    expect(($this->events)('sales-receipts.created'))->toBe([[
        'resource' => 'sales-receipts',
        'id' => $created['id'],
        'row_version' => $created['row_version'],
        'document_number' => $created['sales_receipt_no'],
        'url' => 'http://localhost/api/v1/sales-receipts/'.$created['id'],
    ]])->and(($this->events)('sales-receipts.updated'))->toBe([]);

    // Only a line changes: the action rewrites the lines and moves the version itself.
    $patched = $this->patchJson("/api/v1/sales-receipts/{$created['id']}", ($this->saleBody)(description: 'Online order 1042'), $this->h)->assertOk()->json('data');

    $updated = ($this->events)('sales-receipts.updated');
    expect($updated)->toHaveCount(1)
        ->and($updated[0]['id'])->toBe($created['id'])
        ->and($updated[0]['row_version'])->toBe($patched['row_version'])
        ->and($patched['row_version'])->toBeGreaterThan($created['row_version']);

    $this->deleteJson("/api/v1/sales-receipts/{$created['id']}", [], $this->h)->assertNoContent();

    $deleted = ($this->events)('sales-receipts.deleted');
    expect($deleted)->toHaveCount(1)
        ->and($deleted[0])->toMatchArray(['resource' => 'sales-receipts', 'id' => $created['id'], 'document_number' => $created['sales_receipt_no']])
        ->and($deleted[0])->not->toHaveKey('url')
        ->and(($this->events)('sales-receipts.created'))->toHaveCount(1);
});

it('sends updated for a sales receipt and a customer payment when a deposit takes them, and again when it lets them go', function (Closure $release) {
    $sale = $this->postJson('/api/v1/sales-receipts', ($this->saleBody)(), $this->h)->assertCreated()->json('data');

    $invoice = $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-03-31',
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 3000, 'account_id' => $this->income->id]],
    ], $this->h)->assertCreated()->json('data');

    $payment = $this->postJson('/api/v1/receipts', [
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->uf->id,
        'amount_cents' => 3000,
        'applications' => [['invoice_id' => $invoice['id'], 'amount_cents' => 3000]],
    ], $this->h)->assertCreated()->json('data');

    // Posting each receipt is part of its own creation: no update has been sent about either.
    expect(($this->events)('sales-receipts.updated'))->toBe([])
        ->and(($this->events)('receipts.updated'))->toBe([]);

    $deposit = $this->postJson('/api/v1/deposits', [
        'bank_account_id' => $this->bank->id,
        'deposit_date' => '2026-04-02',
        'lines' => [['sales_receipt_id' => $sale['id']], ['customer_receipt_id' => $payment['id']]],
    ], $this->h)->assertCreated()->json('data');

    $heldSale = $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->assertOk()->json('data');
    $heldPayment = $this->getJson("/api/v1/receipts/{$payment['id']}", $this->h)->assertOk()->json('data');

    // Taken: one event each, carrying the version a read now returns.
    expect($heldSale['deposit_id'])->toBe($deposit['id'])
        ->and($heldSale['row_version'])->toBeGreaterThan($sale['row_version'])
        ->and(($this->events)('sales-receipts.updated'))->toBe([[
            'resource' => 'sales-receipts',
            'id' => $sale['id'],
            'row_version' => $heldSale['row_version'],
            'document_number' => $sale['sales_receipt_no'],
            'url' => 'http://localhost/api/v1/sales-receipts/'.$sale['id'],
        ]])
        ->and($heldPayment['deposit_id'])->toBe($deposit['id'])
        ->and($heldPayment['row_version'])->toBeGreaterThan($payment['row_version'])
        ->and(($this->events)('receipts.updated'))->toBe([[
            'resource' => 'receipts',
            'id' => $payment['id'],
            'row_version' => $heldPayment['row_version'],
            'document_number' => $payment['receipt_no'],
            'url' => 'http://localhost/api/v1/receipts/'.$payment['id'],
        ]]);

    $release($this, $deposit['id']);

    $freedSale = $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->assertOk()->json('data');
    $freedPayment = $this->getJson("/api/v1/receipts/{$payment['id']}", $this->h)->assertOk()->json('data');

    // Let go: a second event each, at the newer version.
    expect($freedSale['deposit_id'])->toBeNull()
        ->and($freedPayment['deposit_id'])->toBeNull()
        ->and(array_column(($this->events)('sales-receipts.updated'), 'row_version'))->toBe([$heldSale['row_version'], $freedSale['row_version']])
        ->and($freedSale['row_version'])->toBeGreaterThan($heldSale['row_version'])
        ->and(array_column(($this->events)('receipts.updated'), 'row_version'))->toBe([$heldPayment['row_version'], $freedPayment['row_version']])
        ->and($freedPayment['row_version'])->toBeGreaterThan($heldPayment['row_version']);
})->with([
    'the deposit is saved without them' => [fn ($test, int $depositId) => $test->putJson("/api/v1/deposits/{$depositId}", [
        'bank_account_id' => $test->bank->id,
        'deposit_date' => '2026-04-02',
        'lines' => [['account_id' => $test->income->id, 'amount_cents' => 1500, 'description' => 'Cash sale']],
    ], $test->h)->assertOk()],
    'the deposit is voided' => [fn ($test, int $depositId) => $test->postJson("/api/v1/deposits/{$depositId}/void", [], $test->h)->assertOk()],
    'the deposit is deleted for good' => [fn ($test, int $depositId) => $test->deleteJson("/api/v1/deposits/{$depositId}?permanent=true", [], $test->h)->assertNoContent()],
]);

it('sends nothing about a receipt a deposit takes when the transaction rolls back', function () {
    $sale = $this->postJson('/api/v1/sales-receipts', ($this->saleBody)(), $this->h)->assertCreated()->json('data');

    // The second line names a sales receipt that doesn't exist, so the whole deposit is refused.
    $this->postJson('/api/v1/deposits', [
        'bank_account_id' => $this->bank->id,
        'deposit_date' => '2026-04-02',
        'lines' => [['sales_receipt_id' => $sale['id']], ['sales_receipt_id' => $sale['id'] + 999]],
    ], $this->h)->assertStatus(422);

    expect(($this->events)('sales-receipts.updated'))->toBe([])
        ->and($this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->json('data.row_version'))->toBe($sale['row_version']);
});
