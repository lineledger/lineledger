<?php

use App\Actions\Contacts\MergeContacts;
use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Jobs\DeliverWebhook;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Bill;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\JournalLine;
use App\Models\WebhookDelivery;
use App\Services\EditLocks\EditLockManager;
use App\Support\Api\ProblemType;
use App\Support\Api\RecordMetadata;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| `metadata`: an integration's own facts on a record
|--------------------------------------------------------------------------
| What it accepts and refuses, what it moves, and everything that must leave
| it alone. MetadataCoverageTest runs the plain create, read, replace and
| clear on every resource.
*/

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Online store', $this->owner->id);
    $this->plain = $plain;
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    $this->invoiceBody = fn (array $extra = []): array => $extra + [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ];
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * Create a customer with `metadata` exactly as this JSON, which an array
 * can't say (`{}` against `[]`, `{"0": …}` against a list).
 */
function metadataCustomerFromJson(string $metadata, string $extra = ''): TestResponse
{
    return test()->call('POST', '/api/v1/customers', server: [
        'HTTP_AUTHORIZATION' => 'Bearer '.test()->plain,
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
    ], content: '{"display_name": "From JSON", '.$extra.'"metadata": '.$metadata.'}');
}

// ---- what it takes ----------------------------------------------------------

it('takes the most it allows, and returns every value exactly as sent', function () {
    $map = [
        'A-z_0.9:x' => "  spaces kept \n",
        'empty' => '',
        'accents' => 'Café ☕ 東京',
        'looks_like_a_number' => '0042.50',
        'markup' => '<b>"quoted"</b> \\ /',
        str_repeat('k', RecordMetadata::MAX_KEY_LENGTH) => str_repeat('é', RecordMetadata::MAX_VALUE_LENGTH),
    ];
    for ($i = count($map); $i < RecordMetadata::MAX_KEYS; $i++) {
        $map["key{$i}"] = (string) $i;
    }

    $created = $this->postJson('/api/v1/customers', ['display_name' => 'Acme', 'metadata' => $map], $this->h)->assertCreated()->json('data');

    expect($map)->toHaveCount(50)
        ->and($created['metadata'])->toBe($map)
        ->and($this->getJson("/api/v1/customers/{$created['id']}", $this->h)->assertOk()->json('data.metadata'))->toBe($map);
});

it('returns an object whatever the keys are, and reads {}, [] and null as none', function () {
    skipOpenApiValidation('The validator decodes JSON to PHP arrays, where {"0": "a", "1": "b"} is a list.');

    $digits = metadataCustomerFromJson('{"0": "a", "1": "b"}')->assertCreated();
    expect($digits->getContent())->toContain('"metadata":{"0":"a","1":"b"}')
        ->and($this->getJson("/api/v1/customers/{$digits->json('data.id')}", $this->h)->getContent())->toContain('"metadata":{"0":"a","1":"b"}');

    foreach (['{}', '[]', 'null'] as $none) {
        $created = metadataCustomerFromJson($none)->assertCreated();

        expect($created->getContent())->toContain('"metadata":{}')
            // Nothing was written for it: the record is as it was created.
            ->and($created->json('data.row_version'))->toBe(1);
    }
});

it('refuses metadata that is :dataset', function (string $json, array $fields) {
    $response = metadataCustomerFromJson($json)->assertUnprocessable()->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, '/validation-failed'));

    expect(array_keys($response->json('errors')))->toBe($fields)
        ->and(Contact::query()->withoutGlobalScopes()->where('display_name', 'From JSON')->exists())->toBeFalse();
})->with([
    'a string' => ['"10482"', ['metadata']],
    'a number' => ['10482', ['metadata']],
    'a boolean' => ['true', ['metadata']],
    'a list' => ['["10482"]', ['metadata']],
    'a list of pairs, as WooCommerce writes meta_data' => ['[{"key": "order_id", "value": "10482"}]', ['metadata']],
    'a number value' => ['{"order_id": 10482}', ['metadata.order_id']],
    'a boolean value' => ['{"synced": true}', ['metadata.synced']],
    'a null value' => ['{"order_id": null}', ['metadata.order_id']],
    'a nested object' => ['{"order": {"id": "10482"}}', ['metadata.order']],
    'a list value' => ['{"orders": ["10482"]}', ['metadata.orders']],
    'several bad values' => ['{"a": 1, "b": "fine", "c": []}', ['metadata.a', 'metadata.c']],
    'a value of 501 characters' => ['{"note": "'.str_repeat('é', 501).'"}', ['metadata.note']],
    'an empty key' => ['{"": "x"}', ['metadata']],
    'a key of 41 characters' => ['{"'.str_repeat('k', 41).'": "x"}', ['metadata']],
    'a key with a space' => ['{"order id": "x"}', ['metadata']],
    'a key with an accent' => ['{"clé": "x"}', ['metadata']],
    'a key ending in a line break' => ['{"order_id\n": "x"}', ['metadata']],
    'a key starting with a null byte' => ['{"\u0000order_id": "x"}', ['metadata']],
    '51 keys' => [json_encode(array_combine(array_map(fn (int $i): string => "k{$i}", range(1, 51)), array_fill(0, 51, 'x'))), ['metadata']],
]);

it('reports bad metadata along with the request\'s other errors, on an update too', function () {
    $this->postJson('/api/v1/invoices', ['metadata' => ['order_id' => 10482]], $this->h)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['contact_id', 'lines', 'metadata.order_id']);

    $invoice = $this->postJson('/api/v1/invoices', ($this->invoiceBody)(['metadata' => ['order_id' => '10482']]), $this->h)->assertCreated()->json('data');

    $this->patchJson("/api/v1/invoices/{$invoice['id']}", ($this->invoiceBody)(['memo' => 'Changed', 'metadata' => 'x']), $this->h)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['metadata']);

    $this->getJson("/api/v1/invoices/{$invoice['id']}", $this->h)
        ->assertJsonPath('data.memo', null)
        ->assertJsonPath('data.metadata', ['order_id' => '10482'])
        ->assertJsonPath('data.row_version', $invoice['row_version']);
});

// ---- a change to the record ----------------------------------------------------

it('replaces the whole map, and moves nothing when the same map is sent again', function () {
    $body = ['display_name' => 'Acme', 'metadata' => ['customer_id' => '7', 'synced' => '2026-12-18']];
    $created = $this->postJson('/api/v1/customers', $body, $this->h)->assertCreated()->json('data');

    $this->travel(1)->hours();
    $since = now()->utc()->format('Y-m-d\TH:i:s\Z');

    // The same map in another order is the same map: MySQL keeps its own order.
    $same = $this->patchJson("/api/v1/customers/{$created['id']}", ['display_name' => 'Acme', 'metadata' => ['synced' => '2026-12-18', 'customer_id' => '7']], $this->h)->assertOk()->json('data');
    expect($same['row_version'])->toBe($created['row_version'])
        ->and($same['updated_at'])->toBe($created['updated_at']);
    $this->getJson("/api/v1/customers?updated_since={$since}", $this->h)->assertOk()->assertJsonPath('data', []);

    // "7" and "07" are different text, though equal as numbers.
    $replaced = $this->patchJson("/api/v1/customers/{$created['id']}", ['display_name' => 'Acme', 'metadata' => ['customer_id' => '07']], $this->h)->assertOk()->json('data');
    expect($replaced['metadata'])->toBe(['customer_id' => '07'])
        ->and($replaced['row_version'])->toBe($created['row_version'] + 1);

    // A sync feed sees a change to nothing but metadata.
    expect($this->getJson("/api/v1/customers?updated_since={$since}", $this->h)->assertOk()->json('data.*.metadata'))->toBe([['customer_id' => '07']]);
});

it('reposts a posted document for a metadata-only change, and refuses it where the document can\'t change', function () {
    $invoice = $this->postJson('/api/v1/invoices', ($this->invoiceBody)(['metadata' => ['order_id' => '10482']]), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.metadata', ['order_id' => '10482'])
        ->json('data');
    $lines = fn (): array => JournalLine::query()->where('journal_entry_id', $invoice['journal_entry_id'])->pluck('id')->all();
    $before = $lines();

    $changed = $this->patchJson("/api/v1/invoices/{$invoice['id']}", ($this->invoiceBody)(['metadata' => ['order_id' => '10483']]), $this->h)->assertOk()->json('data');

    // The same entry, with its lines written again.
    expect($changed['metadata'])->toBe(['order_id' => '10483'])
        ->and($changed['journal_entry_id'])->toBe($invoice['journal_entry_id'])
        ->and($changed['total_cents'])->toBe($invoice['total_cents'])
        ->and($lines())->toHaveCount(count($before))->not->toBe($before);

    // A closed period: the repost is refused, and the metadata with it.
    $this->company->update(['lock_date' => '2026-05-31']);
    $this->patchJson("/api/v1/invoices/{$invoice['id']}", ($this->invoiceBody)(['metadata' => ['order_id' => '10484']]), $this->h)->assertUnprocessable();
    $this->getJson("/api/v1/invoices/{$invoice['id']}", $this->h)->assertJsonPath('data.metadata', ['order_id' => '10483']);
    $this->company->update(['lock_date' => null]);

    $this->postJson("/api/v1/invoices/{$invoice['id']}/void", [], $this->h)->assertOk()->assertJsonPath('data.metadata', ['order_id' => '10483']);
    $this->patchJson("/api/v1/invoices/{$invoice['id']}", ($this->invoiceBody)(['metadata' => []]), $this->h)->assertConflict();
});

it('creates nothing when the document can\'t be posted', function () {
    $this->company->update(['lock_date' => '2026-05-31']);

    $this->postJson('/api/v1/invoices', ($this->invoiceBody)(['metadata' => ['order_id' => '10482']]), $this->h)->assertUnprocessable();

    expect(Invoice::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->exists())->toBeFalse();
});

it('is refused by If-Match and by an edit lock like any other change', function () {
    $customer = $this->postJson('/api/v1/customers', ['display_name' => 'Acme', 'metadata' => ['id' => '7']], $this->h)->assertCreated()->json('data');
    $patch = fn (array $headers = []): TestResponse => $this->patchJson("/api/v1/customers/{$customer['id']}", ['display_name' => 'Acme', 'metadata' => ['id' => '8']], $headers + $this->h);

    $patch(['If-Match' => '"'.($customer['row_version'] - 1).'"'])->assertStatus(412);
    $this->getJson("/api/v1/customers/{$customer['id']}", $this->h)->assertJsonPath('data.metadata', ['id' => '7'])->assertJsonPath('data.row_version', $customer['row_version']);

    $locks = app(EditLockManager::class);
    $record = Contact::query()->withoutGlobalScopes()->findOrFail($customer['id']);
    $lease = $locks->acquire($record, $this->owner);
    $patch()->assertStatus(423);
    $locks->release((string) $lease->token, $this->owner);
    $this->getJson("/api/v1/customers/{$customer['id']}", $this->h)->assertJsonPath('data.metadata', ['id' => '7']);

    $patch(['If-Match' => '"'.$customer['row_version'].'"'])->assertOk()->assertJsonPath('data.metadata', ['id' => '8']);
});

it('checks If-Match again inside the write of a list record, so a change that lands in between is caught', function () {
    $customer = $this->postJson('/api/v1/customers', ['display_name' => 'Acme', 'metadata' => ['id' => '7']], $this->h)->assertCreated()->json('data');

    // Someone else's save, after the first check and before the write.
    $landed = false;
    Event::listen(TransactionBeginning::class, function () use ($customer, &$landed): void {
        if (! $landed) {
            $landed = true;
            DB::table('contacts')->where('id', $customer['id'])->update(['row_version' => $customer['row_version'] + 1]);
        }
    });

    $this->patchJson("/api/v1/customers/{$customer['id']}", ['display_name' => 'Acme', 'metadata' => ['id' => '8']], ['If-Match' => '"'.$customer['row_version'].'"'] + $this->h)
        ->assertStatus(412)
        ->assertHeader('ETag', '"'.($customer['row_version'] + 1).'"');

    expect($landed)->toBeTrue()
        ->and(Contact::query()->withoutGlobalScopes()->findOrFail($customer['id'])->metadata)->toBe(['id' => '7']);
});

it('replays a create with its metadata, and takes the key for another map as another request', function () {
    $body = ['display_name' => 'Acme', 'metadata' => ['customer_id' => '7']];
    $headers = ['Idempotency-Key' => 'customer-7'] + $this->h;

    $first = $this->postJson('/api/v1/customers', $body, $headers)->assertCreated();
    $again = $this->postJson('/api/v1/customers', $body, $headers)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
    expect($again->getContent())->toBe($first->getContent());

    $other = $this->postJson('/api/v1/customers', ['metadata' => ['customer_id' => '8']] + $body, $headers)->assertUnprocessable();
    expect($other->json('type'))->toEndWith(ProblemType::IdempotencyKeyReused->value);
});

it('tells webhooks the version the metadata was saved at', function () {
    Queue::fake([DeliverWebhook::class]);
    makeWebhookEndpoint($this->company);

    $body = ['display_name' => 'Northwind'];
    $created = $this->postJson('/api/v1/customers', $body + ['metadata' => ['id' => '7']], $this->h)->assertCreated()->json('data');
    $changed = $this->patchJson("/api/v1/customers/{$created['id']}", $body + ['metadata' => ['id' => '8']], $this->h)->assertOk()->json('data');
    $this->patchJson("/api/v1/customers/{$created['id']}", $body + ['metadata' => ['id' => '8']], $this->h)->assertOk();

    $events = WebhookDelivery::query()->withoutGlobalScopes()->orderBy('id')->get()
        ->map(fn (WebhookDelivery $delivery): array => [$delivery->event_type, $delivery->payloadData()['data']['id'], $delivery->payloadData()['data']['row_version']])->all();

    // One event each, at the version the receiver then reads, and none for the same map again.
    expect($events)->toBe([
        ['customers.created', $created['id'], $created['row_version']],
        ['customers.updated', $created['id'], $changed['row_version']],
    ]);
    $this->getJson("/api/v1/customers/{$created['id']}", $this->h)
        ->assertJsonPath('data.row_version', $changed['row_version'])
        ->assertJsonPath('data.metadata', ['id' => '8']);
});

it('records a change in the audit trail, and nothing when the map is the same', function () {
    $changes = fn (): array => AccountingAuditLog::query()->withoutGlobalScopes()
        ->where('company_id', $this->company->id)
        ->where('action', AuditAction::ContactUpdated->value)
        ->orderBy('sequence')->get()
        ->map(fn (AccountingAuditLog $row): array => $row->payload['changes'])->all();

    $customer = $this->postJson('/api/v1/customers', ['display_name' => 'Acme', 'metadata' => ['id' => '7']], $this->h)->assertCreated()->json('data');
    $this->patchJson("/api/v1/customers/{$customer['id']}", ['display_name' => 'Acme', 'metadata' => ['id' => '7']], $this->h)->assertOk();
    $this->patchJson("/api/v1/customers/{$customer['id']}", ['display_name' => 'Acme'], $this->h)->assertOk();

    expect($changes())->toHaveCount(1)
        ->and($changes()[0])->toHaveKeys(['metadata'])
        ->and($changes()[0]['metadata']['to'])->toBe('{"id":"7"}');
    $this->artisan('audit:verify', ['company' => $this->company->id])->assertSuccessful();
});

// ---- batch ---------------------------------------------------------------------

it('works in a batch, and one operation\'s map never reaches the next', function () {
    $other = $this->postJson('/api/v1/customers', ['display_name' => 'Other', 'metadata' => ['id' => '9']], $this->h)->assertCreated()->json('data');

    $response = $this->postJson('/api/v1/batch', ['operations' => [
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'With', 'metadata' => ['id' => ' 7 ']]],
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Without']],
        ['method' => 'PATCH', 'path' => "/customers/{$other['id']}", 'body' => ['display_name' => 'Other']],
        // Refused: its map must not be left for the operation after it.
        ['method' => 'POST', 'path' => '/customers', 'body' => ['metadata' => ['id' => '8']]],
        ['method' => 'POST', 'path' => '/payment-terms', 'body' => ['name' => 'Net 45', 'days' => 45]],
        ['method' => 'PATCH', 'path' => "/customers/{$other['id']}", 'body' => ['display_name' => 'Other', 'metadata' => new stdClass]],
    ]], $this->h)->assertOk();

    expect($response->json('data.*.status'))->toBe([201, 201, 200, 422, 201, 200])
        ->and($response->json('data.0.body.data.metadata'))->toBe(['id' => ' 7 '])
        ->and($response->json('data.1.body.data.metadata'))->toBe([])
        ->and($response->json('data.2.body.data.metadata'))->toBe(['id' => '9'])
        ->and($response->json('data.4.body.data.metadata'))->toBe([])
        ->and($response->json('data.5.body.data.metadata'))->toBe([])
        ->and($response->getContent())->toContain('"metadata":{}');
});

// ---- what must leave it alone ------------------------------------------------------

it('is kept when the record is edited in the web app, whose pages don\'t show it', function () {
    $customer = $this->postJson('/api/v1/customers', ['display_name' => 'Northwind', 'metadata' => ['secret_marker' => 'zz-7431']], $this->h)->assertCreated()->json('data');
    $invoice = $this->postJson('/api/v1/invoices', ($this->invoiceBody)(['metadata' => ['secret_marker' => 'zz-7431']]), $this->h)->assertCreated()->json('data');

    app()->forgetInstance('current_api_key');
    app()->instance('current_company', $this->company);
    $this->actingAs($this->owner);

    Livewire::test('pages::customers.index', ['company' => $this->company])
        ->call('openEdit', $customer['id'])
        ->set('f_phone', '604-555-0142')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDontSee('zz-7431');

    Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => Invoice::query()->findOrFail($invoice['id'])])
        ->assertDontSee('zz-7431')
        ->set('memo', 'Edited in the web app')
        ->call('postInvoice')
        ->assertHasNoErrors();

    app()->forgetInstance('current_company');

    $this->getJson("/api/v1/customers/{$customer['id']}", $this->h)
        ->assertJsonPath('data.phone', '604-555-0142')
        ->assertJsonPath('data.metadata', ['secret_marker' => 'zz-7431']);
    $this->getJson("/api/v1/invoices/{$invoice['id']}", $this->h)
        ->assertJsonPath('data.memo', 'Edited in the web app')
        ->assertJsonPath('data.metadata', ['secret_marker' => 'zz-7431']);
});

it('is not copied to a duplicated bill or to the invoice a sales order becomes', function () {
    app()->instance('current_company', $this->company);
    $vendor = Contact::create(['display_name' => 'Supplier', 'is_vendor' => true]);
    $expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    $bill = $this->postJson('/api/v1/bills', [
        'contact_id' => $vendor->id,
        'bill_date' => '2026-05-20',
        'lines' => [['description' => 'Rent', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $expense->id]],
        'metadata' => ['id' => '7'],
    ], $this->h)->assertCreated()->json('data');

    $order = $this->postJson('/api/v1/sales-orders', [
        'contact_id' => $this->customer->id,
        'order_date' => '2026-05-20',
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
        'metadata' => ['id' => '7'],
    ], $this->h)->assertCreated()->json('data');

    $this->postJson("/api/v1/sales-orders/{$order['id']}/fulfill", ['lines' => [$order['lines'][0]['id'] => 1]], $this->h)
        ->assertSuccessful()
        ->assertJsonPath('data.metadata', []);
    $this->getJson("/api/v1/sales-orders/{$order['id']}", $this->h)->assertJsonPath('data.metadata', ['id' => '7']);

    app()->forgetInstance('current_api_key');
    app()->instance('current_company', $this->company);
    $this->actingAs($this->owner);

    Livewire::withQueryParams(['from' => $bill['id']])
        ->test('pages::bills.form', ['company' => $this->company])
        ->call('saveDraft')
        ->assertHasNoErrors();

    $copy = Bill::query()->orderByDesc('id')->firstOrFail();
    expect($copy->id)->not->toBe($bill['id'])
        ->and($copy->metadata)->toBeNull();
});

it('keeps the kept contact\'s map when two are merged', function () {
    $kept = $this->postJson('/api/v1/customers', ['display_name' => 'Kept', 'metadata' => ['id' => '7']], $this->h)->assertCreated()->json('data');
    $bare = $this->postJson('/api/v1/customers', ['display_name' => 'Bare'], $this->h)->assertCreated()->json('data');
    $merged = fn (string $name): Contact => Contact::create(['display_name' => $name, 'is_customer' => true, 'is_vendor' => true])->forceFill(['metadata' => ['id' => '8', 'other' => 'x']]);

    app()->instance('current_company', $this->company);
    foreach ([$kept, $bare] as $i => $survivor) {
        $loser = $merged("Duplicate {$i}");
        $loser->save();
        app(MergeContacts::class)->handle($loser, Contact::query()->findOrFail($survivor['id']));
    }
    app()->forgetInstance('current_company');

    $this->getJson("/api/v1/customers/{$kept['id']}", $this->h)->assertOk()->assertJsonPath('data.is_vendor', true)->assertJsonPath('data.metadata', ['id' => '7']);
    $this->getJson("/api/v1/customers/{$bare['id']}", $this->h)->assertOk()->assertJsonPath('data.is_vendor', true)->assertJsonPath('data.metadata', []);
});

it('is ignored on an action, which takes none', function () {
    $invoice = $this->postJson('/api/v1/invoices', ($this->invoiceBody)(['post' => false, 'metadata' => ['id' => '7']]), $this->h)->assertCreated()->json('data');

    $this->postJson("/api/v1/invoices/{$invoice['id']}/post", ['metadata' => ['id' => '8']], $this->h)
        ->assertOk()
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.metadata', ['id' => '7']);
});
