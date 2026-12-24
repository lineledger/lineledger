<?php

use App\Actions\Contacts\MergeContacts;
use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Http\Middleware\HandleIdempotencyKey;
use App\Jobs\DeliverWebhook;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Bill;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\JournalLine;
use App\Models\WebhookDelivery;
use App\Services\EditLocks\EditLockManager;
use App\Support\Api\ProblemType;
use App\Support\Api\RecordMetadata;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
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
 * POST this JSON exactly as it is, which an array can't always say (`{}`
 * against `[]`, `{"0": …}` against a list, a null character in a name).
 *
 * @param  array<string, string>  $server
 */
function metadataRequestFromJson(string $uri, string $json, array $server = []): TestResponse
{
    return test()->call('POST', $uri, server: $server + [
        'HTTP_AUTHORIZATION' => 'Bearer '.test()->plain,
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
    ], content: $json);
}

/**
 * @param  array<string, string>  $server
 */
function metadataCustomerFromJson(string $metadata, array $server = []): TestResponse
{
    return metadataRequestFromJson('/api/v1/customers', '{"display_name": "From JSON", "metadata": '.$metadata.'}', $server);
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
        ->and(byKey($created['metadata']))->toBe(byKey($map))
        ->and(byKey($this->getJson("/api/v1/customers/{$created['id']}", $this->h)->assertOk()->json('data.metadata')))->toBe(byKey($map));
});

it('returns an object whatever the keys are, and reads {}, [] and null as none', function () {
    skipOpenApiValidation('The validator decodes JSON to PHP arrays, where {"0": "a"} is a list.');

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

it('can\'t change on a sale whose money has been reconciled', function () {
    app()->instance('current_company', $this->company);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    $body = [
        'receipt_date' => '2026-05-20',
        'deposit_to_account_id' => $bank->id,
        'lines' => [['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ];
    $sale = $this->postJson('/api/v1/sales-receipts', $body + ['metadata' => ['id' => '7']], $this->h)->assertCreated()->json('data');
    $line = JournalLine::query()->where('journal_entry_id', $sale['journal_entry_id'])->where('account_id', $bank->id)->sole()->id;

    $statement = $this->postJson('/api/v1/bank-reconciliations', ['account_id' => $bank->id, 'statement_date' => '2026-05-31', 'ending_balance_cents' => 5000], $this->h)->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/bank-reconciliations/{$statement}", ['marked_line_ids' => [$line]], $this->h)->assertOk();
    $this->postJson("/api/v1/bank-reconciliations/{$statement}/complete", [], $this->h)->assertOk();

    $refused = $this->patchJson("/api/v1/sales-receipts/{$sale['id']}", $body + ['metadata' => ['id' => '8']], $this->h)->assertUnprocessable();
    expect($refused->json('type'))->toEndWith(ProblemType::ReconciledLine->value);
    $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->assertJsonPath('data.metadata', ['id' => '7']);
});

it('adds no change of its own to an update with the same map, though a document or an item is written again', function () {
    $customer = ['display_name' => 'Acme', 'metadata' => ['id' => '7']];
    $item = ['name' => 'Widget', 'income_account_id' => $this->income->id, 'default_price_cents' => 1500];

    foreach ([['customers', $customer, 0], ['invoices', ($this->invoiceBody)(), 1], ['items', $item, 1]] as [$resource, $body, $moves]) {
        $record = $this->postJson("/api/v1/{$resource}", ['metadata' => ['id' => '7']] + $body, $this->h)->assertCreated()->json('data');
        $same = $this->patchJson("/api/v1/{$resource}/{$record['id']}", ['metadata' => ['id' => '7']] + $body, $this->h)->assertOk()->json('data');

        // What the same update moves without any metadata in it.
        $without = $this->patchJson("/api/v1/{$resource}/{$record['id']}", Arr::except($body, 'metadata'), $this->h)->assertOk()->json('data');

        expect($same['row_version'] - $record['row_version'])->toBe($moves, $resource)
            ->and($without['row_version'] - $same['row_version'])->toBe($moves, $resource);
    }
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

it('takes a key used again with :dataset as another request, though both look alike once trimmed', function (string $first, string $second) {
    skipOpenApiValidation('The validator decodes JSON to PHP arrays, where {"0": "a"} is a list.');

    $headers = ['HTTP_IDEMPOTENCY_KEY' => 'customer-7'];
    $answer = metadataCustomerFromJson($first, server: $headers);
    $again = metadataCustomerFromJson($second, server: $headers)->assertUnprocessable()->assertHeaderMissing('Idempotent-Replayed');

    expect($again->json('type'))->toEndWith(ProblemType::IdempotencyKeyReused->value);

    // Inside a batch, where each operation has a body of its own.
    $operation = fn (string $metadata): string => '{"method": "POST", "path": "/customers", "idempotency_key": "customer-8", "body": {"display_name": "From a batch", "metadata": '.$metadata.'}}';
    $batch = metadataRequestFromJson('/api/v1/batch', '{"operations": ['.$operation($first).', '.$operation($second).', '.$operation($first).']}')->assertOk();

    expect($batch->json('data.0.status'))->toBe($answer->getStatusCode())
        ->and($batch->json('data.1.body.type'))->toEndWith(ProblemType::IdempotencyKeyReused->value)
        ->and($batch->json('data.2.headers'))->toHaveKey('Idempotent-Replayed')
        ->and($batch->json('data.2.body'))->toBe($batch->json('data.0.body'));
})->with([
    'the spaces gone from a value' => ['{"id": " 7 "}', '{"id": "7"}'],
    'a null for an empty text' => ['{"id": ""}', '{"id": null}'],
    'an empty text for a null, which was refused' => ['{"id": null}', '{"id": ""}'],
    'a list for an object' => ['{"0": "a"}', '["a"]'],
    'an object for a list, which was refused' => ['["a"]', '{"0": "a"}'],
    'null for an empty object' => ['{}', 'null'],
]);

it('takes the same map in another order as the same request', function () {
    $headers = ['HTTP_IDEMPOTENCY_KEY' => 'customer-7'];
    $first = metadataCustomerFromJson('{"id": " 7 ", "synced": ""}', server: $headers)->assertCreated();
    $again = metadataCustomerFromJson('{"synced": "", "id": " 7 "}', server: $headers)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    expect($again->getContent())->toBe($first->getContent());
});

it('leaves the fingerprint of a body without metadata as it was, so a claim made before an upgrade still matches', function () {
    $request = Request::create('/api/v1/customers', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"phone": "604-555-0142", "display_name": "Acme"}');

    expect(HandleIdempotencyKey::fingerprint($request))
        ->toBe(hash('sha256', "POST\n/api/v1/customers\n[]\n".'{"display_name":"Acme","phone":"604-555-0142"}'));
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

it('is kept by the audit trail when a list record is deleted, even one whose edits it doesn\'t cover', function () {
    $kept = fn (): array => AccountingAuditLog::query()->withoutGlobalScopes()
        ->where('company_id', $this->company->id)
        ->where('payload', 'like', '%zz-7431%')
        ->orderBy('sequence')->pluck('action')->map(fn (AuditAction $action): string => $action->value)->all();

    $item = $this->postJson('/api/v1/items', ['name' => 'Widget', 'income_account_id' => $this->income->id, 'default_price_cents' => 1500, 'metadata' => ['id' => 'zz-7431']], $this->h)->assertCreated()->json('data');
    expect($kept())->toBe([]);

    $this->deleteJson("/api/v1/items/{$item['id']}", [], $this->h)->assertNoContent();
    expect($kept())->toBe([AuditAction::ItemDeleted->value]);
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

it('refuses a batch it can\'t read as it was sent, rather than run other requests than those', function () {
    $customer = $this->postJson('/api/v1/customers', ['display_name' => 'Acme', 'metadata' => ['id' => '7']], $this->h)->assertCreated()->json('data');

    // On its own the second operation is refused 412: an empty If-Match matches nothing.
    $operations = [
        '{"method": "POST", "path": "/customers", "body": {"display_name": "Spaces", "metadata": {"id": " 7 ", "empty": ""}}}',
        '{"method": "PATCH", "path": "/customers/'.$customer['id'].'", "if_match": "", "body": {"display_name": "Changed"}}',
    ];
    $send = fn (string ...$more): TestResponse => metadataRequestFromJson('/api/v1/batch', '{"operations": ['.implode(', ', [...$operations, ...$more]).']}');

    // A name PHP can't make a property of, in an operation after them.
    $refused = $send('{"method": "POST", "path": "/customers", "body": {"display_name": "Odd", "metadata": {"\\u0000id": "x"}}}');

    assertApiProblem($refused, ProblemType::ValidationFailed, 422, $message = 'A name in this batch starts with a null character (\\u0000), so the batch can\'t be read. Nothing was run. Take that name out and send the batch again.', [
        'errors' => ['operations' => [$message]],
    ]);
    expect(Contact::query()->withoutGlobalScopes()->whereIn('display_name', ['Spaces', 'Changed', 'Odd'])->exists())->toBeFalse();

    $response = $send()->assertOk();
    expect($response->json('data.*.status'))->toBe([201, 412])
        ->and($response->json('data.0.body.data.metadata'))->toBe(['id' => ' 7 ', 'empty' => '']);
});

// ---- actions that create a record --------------------------------------------------

it('goes on the refund receipt an action creates, which can\'t be changed afterwards', function () {
    Queue::fake([DeliverWebhook::class]);
    app()->instance('current_company', $this->company);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    // A credit memo's refund.
    $memo = $this->postJson('/api/v1/credit-memos', [
        'contact_id' => $this->customer->id,
        'credit_memo_date' => '2026-05-20',
        'lines' => [['description' => 'Returned', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
        'metadata' => ['id' => '7'],
    ], $this->h)->assertCreated()->json('data');

    // An overpaid invoice's refund.
    $invoice = $this->postJson('/api/v1/invoices', ($this->invoiceBody)(['metadata' => ['id' => '7']]), $this->h)->assertCreated()->json('data');
    $payment = $this->postJson('/api/v1/receipts', [
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-05-21',
        'deposit_to_account_id' => $bank->id,
        'amount_cents' => 8000,
        'applications' => [['invoice_id' => $invoice['id'], 'amount_cents' => 5000]],
    ], $this->h)->assertCreated()->json('data');

    makeWebhookEndpoint($this->company);
    $refund = ['refund_date' => '2026-05-22', 'amount_cents' => 1000, 'deposit_to_account_id' => $bank->id];
    $receipts = fn (): int => CustomerReceipt::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->count();

    foreach ([
        "/api/v1/credit-memos/{$memo['id']}" => $refund,
        "/api/v1/invoices/{$invoice['id']}" => $refund + ['refunded_receipt_id' => $payment['id']],
    ] as $source => $body) {
        $before = $receipts();
        $this->postJson("{$source}/refund", $body + ['metadata' => ['woo_refund_id' => 91]], $this->h)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['metadata.woo_refund_id']);
        expect($receipts())->toBe($before);

        $made = $this->postJson("{$source}/refund", $body + ['metadata' => ['woo_refund_id' => '91']], $this->h)->assertCreated()->json('data');
        expect($made['amount_cents'])->toBe(-1000)
            ->and($made['metadata'])->toBe(['woo_refund_id' => '91'])
            ->and($this->getJson("/api/v1/receipts/{$made['id']}", $this->h)->assertOk()->json('data'))->toBe($made);

        $event = WebhookDelivery::query()->withoutGlobalScopes()->get()
            ->map(fn (WebhookDelivery $delivery): array => $delivery->payloadData())
            ->firstWhere('type', 'receipts.created')['data'];
        expect([$event['id'], $event['row_version']])->toBe([$made['id'], $made['row_version']]);
        WebhookDelivery::query()->withoutGlobalScopes()->delete();

        // The record it was made from keeps its own.
        $this->getJson($source, $this->h)->assertJsonPath('data.metadata', ['id' => '7']);
    }

    $this->postJson("/api/v1/credit-memos/{$memo['id']}/refund", $refund, $this->h)->assertCreated()->assertJsonPath('data.metadata', []);
});

it('goes on both documents a sales receipt\'s refund writes, and the sale\'s own map on neither', function () {
    Queue::fake([DeliverWebhook::class]);
    app()->instance('current_company', $this->company);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    $line = fn (string $quantity): array => ['description' => 'Mug', 'quantity' => $quantity, 'unit_price_cents' => 1000, 'account_id' => $this->income->id];
    $sale = $this->postJson('/api/v1/sales-receipts', [
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-05-20',
        'deposit_to_account_id' => $bank->id,
        'lines' => [$line('3')],
        'metadata' => ['woo_order_id' => '10482'],
    ], $this->h)->assertCreated()->json('data');

    makeWebhookEndpoint($this->company);
    $refund = fn (array $extra, array $headers = []) => $this->postJson("/api/v1/sales-receipts/{$sale['id']}/refund", ['refund_date' => '2026-05-22', 'lines' => [$line('1')]] + $extra, $headers + $this->h);

    $refund(['metadata' => ['woo_refund_id' => 91]])->assertUnprocessable()->assertJsonValidationErrors(['metadata.woo_refund_id']);
    $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->assertJsonPath('data.refunds', []);

    $made = $refund(['metadata' => ['woo_refund_id' => '91']], ['Idempotency-Key' => 'refund-91'])->assertCreated()->json('data');

    // Either document's webhook leads to the map, at the version it was saved at.
    $events = WebhookDelivery::query()->withoutGlobalScopes()->get()->map(fn (WebhookDelivery $delivery): array => $delivery->payloadData());

    foreach (['credit_memo' => 'credit-memos', 'receipt' => 'receipts'] as $document => $resource) {
        $sent = $events->where('type', "{$resource}.created");
        expect($made[$document]['metadata'])->toBe(['woo_refund_id' => '91'])
            ->and($this->getJson("/api/v1/{$resource}/{$made[$document]['id']}", $this->h)->assertOk()->json('data'))->toBe($made[$document])
            ->and($sent)->toHaveCount(1)
            ->and([$sent->first()['data']['id'], $sent->first()['data']['row_version']])->toBe([$made[$document]['id'], $made[$document]['row_version']]);
    }

    // A retry gets both back with their map; another map is another request.
    expect($refund(['metadata' => ['woo_refund_id' => '91']], ['Idempotency-Key' => 'refund-91'])->assertCreated()->json('data'))->toBe($made);
    $refund(['metadata' => ['woo_refund_id' => '92']], ['Idempotency-Key' => 'refund-91'])->assertUnprocessable();

    // With none sent, both start empty.
    $refund([])->assertCreated()->assertJsonPath('data.credit_memo.metadata', [])->assertJsonPath('data.receipt.metadata', []);
    $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->assertJsonPath('data.metadata', ['woo_order_id' => '10482'])->assertJsonPath('data.refunded_cents', 2000);
});

it('goes on the invoice a sales order becomes, with no update that would reopen the order', function () {
    $order = $this->postJson('/api/v1/sales-orders', [
        'contact_id' => $this->customer->id,
        'order_date' => '2026-05-20',
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
        'metadata' => ['id' => '7'],
    ], $this->h)->assertCreated()->json('data');
    $body = ['lines' => [$order['lines'][0]['id'] => 1]];

    $this->postJson("/api/v1/sales-orders/{$order['id']}/fulfill", $body + ['metadata' => 'x'], $this->h)->assertUnprocessable()->assertJsonValidationErrors(['metadata']);

    $invoice = $this->postJson("/api/v1/sales-orders/{$order['id']}/fulfill", $body + ['metadata' => ['woo_order_id' => '10482']], $this->h)
        ->assertCreated()
        ->assertJsonPath('data.metadata', ['woo_order_id' => '10482'])
        ->json('data');

    $this->getJson("/api/v1/invoices/{$invoice['id']}", $this->h)->assertJsonPath('data.metadata', ['woo_order_id' => '10482'])->assertJsonPath('data.row_version', $invoice['row_version']);
    $this->getJson("/api/v1/sales-orders/{$order['id']}", $this->h)->assertJsonPath('data.status', 'closed')->assertJsonPath('data.metadata', ['id' => '7']);
});

it('goes on every record a write returns, and won\'t be dropped for want of one', function () {
    app()->instance('current_company', $this->company);
    $make = fn (): array => ['credit_memo' => Contact::create(['display_name' => 'A', 'is_customer' => true]), 'receipt' => Contact::create(['display_name' => 'B', 'is_customer' => true])];
    request()->attributes->set(RecordMetadata::ATTRIBUTE, ['id' => '7']);

    foreach ([$keyed = $make(), $collection = new Collection($make())] as $written) {
        RecordMetadata::store($written);

        foreach ($written as $record) {
            expect($record->fresh()->metadata)->toBe(['id' => '7']);
        }
    }

    foreach ([null, [], true, new Collection, [...$make(), 'not a record']] as $nothingToStoreItOn) {
        expect(fn () => RecordMetadata::store($nothingToStoreItOn))->toThrow(LogicException::class);
    }

    expect($keyed)->toHaveCount(2)->and($collection)->toHaveCount(2);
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

it('is ignored on an action that creates nothing', function () {
    $invoice = $this->postJson('/api/v1/invoices', ($this->invoiceBody)(['post' => false, 'metadata' => ['id' => '7']]), $this->h)->assertCreated()->json('data');

    $this->postJson("/api/v1/invoices/{$invoice['id']}/post", ['metadata' => ['id' => '8']], $this->h)
        ->assertOk()
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.metadata', ['id' => '7']);
});
