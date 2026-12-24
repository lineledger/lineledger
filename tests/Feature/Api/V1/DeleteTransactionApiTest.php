<?php

use App\Enums\AccountSubtype;
use App\Enums\InvoiceStatus;
use App\Enums\ItemType;
use App\Models\Account;
use App\Models\Asset;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\DeletedTransaction;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\SalesReceipt;
use App\Models\StockAdjustment;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\Deletion\TransactionDeleter;
use App\Services\EditLocks\EditLockManager;

/*
 * DELETE ?permanent=true deletes a document as if never entered; plain DELETE
 * keeps voiding a posted one (deprecated, with a pointer to POST …/void) and
 * now hard-deletes a draft; POST …/void voids.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = User::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => 'owner']);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    $this->undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->first();
    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

function apiDeleteInvoice(bool $post = true, ?string $date = null): int
{
    return test()->postJson('/api/v1/invoices', [
        'contact_id' => test()->customer->id,
        'invoice_date' => $date ?? now()->toDateString(),
        'post' => $post,
        'lines' => [['description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => test()->income->id]],
    ], test()->h)->assertStatus(201)->json('data.id');
}

it('still voids a posted document on a plain DELETE, pointing at POST …/void', function () {
    $id = apiDeleteInvoice();

    $this->deleteJson("/api/v1/invoices/{$id}", [], $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'void')
        ->assertHeader('Deprecation', 'true')
        ->assertHeader('Link', '<'.url("/api/v1/invoices/{$id}").'/void>; rel="successor-version"');
});

it('deletes a posted document for good with ?permanent=true', function () {
    $id = apiDeleteInvoice();
    $entryId = Invoice::withoutGlobalScopes()->findOrFail($id)->journal_entry_id;

    $this->deleteJson("/api/v1/invoices/{$id}?permanent=true", ['reason' => 'Duplicate import'], $this->h)->assertStatus(204);

    $record = DeletedTransaction::withoutGlobalScopes()->sole();

    expect(Invoice::withoutGlobalScopes()->withTrashed()->whereKey($id)->exists())->toBeFalse()
        ->and(JournalEntry::withoutGlobalScopes()->whereKey($entryId)->exists())->toBeFalse()
        ->and($record->deleted_via)->toBe('api')
        ->and($record->reason)->toBe('Duplicate import')
        ->and($record->deleted_by_user_id)->toBe($this->owner->id);
});

it('answers 409 with the blockers when something still depends on it', function () {
    $id = apiDeleteInvoice();
    $this->postJson('/api/v1/receipts', [
        'contact_id' => $this->customer->id, 'receipt_date' => now()->toDateString(),
        'deposit_to_account_id' => $this->undeposited->id, 'amount_cents' => 5000,
        'applications' => [['invoice_id' => $id, 'amount_cents' => 5000]],
    ], $this->h)->assertStatus(201);

    $this->deleteJson("/api/v1/invoices/{$id}?permanent=true", [], $this->h)
        ->assertStatus(409)
        ->assertJsonCount(1, 'blockers');

    expect(Invoice::withoutGlobalScopes()->whereKey($id)->exists())->toBeTrue();
});

it('answers 422 for a closed period, with no override over the API', function () {
    $id = apiDeleteInvoice(date: now()->subMonths(2)->toDateString());
    $this->company->forceFill(['lock_date' => now()->subMonth()->toDateString()])->save();

    $this->deleteJson("/api/v1/invoices/{$id}?permanent=true", [], $this->h)->assertStatus(422);

    expect(Invoice::withoutGlobalScopes()->whereKey($id)->exists())->toBeTrue();
});

it('hard-deletes a draft on a plain DELETE, keeping the record', function () {
    $id = apiDeleteInvoice(post: false);

    $this->deleteJson("/api/v1/invoices/{$id}", [], $this->h)->assertStatus(204);

    expect(Invoice::withoutGlobalScopes()->withTrashed()->whereKey($id)->exists())->toBeFalse()
        ->and(DeletedTransaction::withoutGlobalScopes()->count())->toBe(1);
});

it('voids through POST …/void, and refuses a draft or a voided document', function () {
    $id = apiDeleteInvoice();

    $this->postJson("/api/v1/invoices/{$id}/void", [], $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'void');

    expect(Invoice::withoutGlobalScopes()->findOrFail($id)->status)->toBe(InvoiceStatus::Void);

    $this->postJson("/api/v1/invoices/{$id}/void", [], $this->h)->assertStatus(409);
    $this->postJson('/api/v1/invoices/'.apiDeleteInvoice(post: false).'/void', [], $this->h)->assertStatus(409);
});

it('deletes a posted manual journal entry, and refuses an entry a document owns', function () {
    app()->instance('current_company', $this->company);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->first();
    app()->forgetInstance('current_company');

    $entryId = $this->postJson('/api/v1/journal-entries', [
        'entry_date' => now()->toDateString(),
        'lines' => [
            ['account_id' => $this->income->id, 'debit_cents' => 100, 'credit_cents' => 0],
            ['account_id' => $bank->id, 'debit_cents' => 0, 'credit_cents' => 100],
        ],
    ], $this->h)->assertStatus(201)->json('data.id');

    $this->deleteJson("/api/v1/journal-entries/{$entryId}?permanent=true", [], $this->h)->assertStatus(204);

    $invoiceEntry = Invoice::withoutGlobalScopes()->findOrFail(apiDeleteInvoice())->journal_entry_id;

    $this->deleteJson("/api/v1/journal-entries/{$invoiceEntry}?permanent=true", [], $this->h)->assertStatus(409);
});

it('answers 423 while someone is editing the document in the web app', function () {
    $id = apiDeleteInvoice();
    $editor = User::factory()->create();
    $this->company->members()->attach($editor, ['role' => 'owner']);
    app()->instance('current_company', $this->company);
    app(EditLockManager::class)->acquire(Invoice::query()->findOrFail($id), $editor);
    app()->forgetInstance('current_company');

    $this->deleteJson("/api/v1/invoices/{$id}?permanent=true", [], $this->h)->assertStatus(423);
});

// ---- what a blocker tells an API caller ------------------------------------------

/**
 * What the web app's delete dialog says stops this document.
 */
function apiDeleteWebReasons(string $model, int $id): string
{
    app()->instance('current_company', test()->company);
    $reasons = implode(' ', array_map(fn ($b): string => $b->message, app(TransactionDeleter::class)->preview($model::query()->findOrFail($id))->blockers));
    app()->forgetInstance('current_company');

    return $reasons;
}

it('says a filed tax return stops the delete, naming it only in the web app', function () {
    app()->instance('current_company', $this->company);
    $gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $agency = (string) $gst->agency->name;
    app()->forgetInstance('current_company');

    $id = $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id, 'invoice_date' => '2026-02-10',
        'lines' => [['quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id, 'tax_code_id' => $gst->id]],
    ], $this->h)->assertCreated()->json('data.id');
    $return = $this->postJson('/api/v1/tax-returns', ['tax_agency_id' => $gst->agency_id, 'period_start' => '2026-01-01', 'period_end' => '2026-03-31'], $this->h)->assertCreated()->json('data');
    $this->postJson("/api/v1/tax-returns/{$return['id']}/file", [], $this->h)->assertOk();

    $body = $this->deleteJson("/api/v1/invoices/{$id}?permanent=true", [], $this->h)->assertStatus(409)
        ->assertJsonFragment(['message' => 'A filed tax return covers this date; void the return before posting.'])
        ->assertJsonFragment(['message' => 'A filed tax return includes this transaction. Void the return first if it really should not be there.'])
        ->getContent();

    expect($body)->not->toContain($agency)->not->toContain($return['tax_return_no'])->not->toContain('2026-03-31')
        ->and(apiDeleteWebReasons(Invoice::class, $id))->toContain($return['tax_return_no'])->toContain($agency);
});

it('says a reconciliation or a fixed asset stops the delete, naming it only in the web app', function () {
    app()->instance('current_company', $this->company);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->first();
    app()->forgetInstance('current_company');

    $sale = $this->postJson('/api/v1/sales-receipts', [
        'contact_id' => $this->customer->id, 'receipt_date' => '2026-02-10', 'deposit_to_account_id' => $bank->id,
        'lines' => [['quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ], $this->h)->assertCreated()->json('data');
    $line = JournalLine::query()->where('journal_entry_id', $sale['journal_entry_id'])->where('account_id', $bank->id)->value('id');
    $reconciliation = $this->postJson('/api/v1/bank-reconciliations', ['account_id' => $bank->id, 'statement_date' => '2026-02-28', 'ending_balance_cents' => 5000], $this->h)->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/bank-reconciliations/{$reconciliation}", ['marked_line_ids' => [$line]], $this->h)->assertOk();
    $this->postJson("/api/v1/bank-reconciliations/{$reconciliation}/complete", [], $this->h)->assertOk();

    app()->instance('current_company', $this->company);
    Asset::factory()->create(['name' => 'Delivery van', 'source_type' => SalesReceipt::class, 'source_id' => $sale['id']]);
    app()->forgetInstance('current_company');

    $body = $this->deleteJson("/api/v1/sales-receipts/{$sale['id']}?permanent=true", [], $this->h)->assertStatus(409)
        ->assertJsonCount(2, 'blockers')
        ->assertJsonFragment(['message' => 'A fixed asset was created from this transaction. Delete the asset record first.'])
        ->getContent();

    expect($body)->toContain('reconciled bank line')->not->toContain('2026-02-28')->not->toContain($bank->name)->not->toContain('Delivery van')
        ->and(apiDeleteWebReasons(SalesReceipt::class, $sale['id']))->toContain('2026-02-28')->toContain('Delivery van');
});

it('says stock stops the delete, naming the item only in the web app', function () {
    app()->instance('current_company', $this->company);
    $item = Item::create([
        'name' => 'Oak table', 'type' => ItemType::Inventory, 'is_active' => true, 'track_inventory' => true,
        'income_account_id' => $this->income->id,
        'asset_account_id' => Account::query()->where('subtype', AccountSubtype::Inventory->value)->value('id'),
        'cogs_account_id' => Account::query()->where('subtype', AccountSubtype::CostOfGoodsSold->value)->value('id'),
    ]);
    app()->forgetInstance('current_company');

    $adjust = fn (string $change): int => $this->postJson('/api/v1/stock-adjustments', [
        'adjustment_date' => '2026-02-10', 'reason' => 'recount',
        'lines' => [['item_id' => $item->id, 'qty_change' => $change, 'unit_cost_cents' => 1000]],
    ], $this->h)->assertCreated()->json('data.id');
    $received = $adjust('5');
    $adjust('-2');

    $this->deleteJson("/api/v1/stock-adjustments/{$received}?permanent=true", [], $this->h)->assertStatus(409)
        ->assertJsonPath('blockers.0.message', fn (string $m): bool => str_contains($m, 'has moved since') && ! str_contains($m, 'Oak table'))
        ->assertJsonPath('detail', fn (string $m): bool => ! str_contains($m, 'Oak table'));

    expect(apiDeleteWebReasons(StockAdjustment::class, $received))->toContain('Oak table');
});
