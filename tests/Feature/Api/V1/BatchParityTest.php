<?php

use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\User;
use App\Services\EditLocks\EditLockManager;
use App\Support\Access\Grant;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| An operation in a batch answers as it would alone
|--------------------------------------------------------------------------
| The measure of POST /api/v1/batch: each case here is sent twice, once as a
| request of its own and once as the only operation of a batch, against the
| same records, and the status, the headers a batch repeats and the body are
| compared. The request sent alone is rolled back before the batch runs, so
| both meet the database in the same state.
*/

beforeEach(function () {
    // One clock for both sends: timestamps and a lock's Retry-After must agree.
    $this->freezeSecond();

    $this->company = Company::factory()->create();
    $this->owner = User::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Storefront sync', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    Contact::create(['display_name' => 'Borealis', 'is_customer' => true, 'email' => 'ap@borealis.example']);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    app()->forgetInstance('current_company');

    $invoice = fn (array $extra = []) => $this->postJson('/api/v1/invoices', $extra + [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'lines' => [['description' => 'Consulting', 'quantity' => '2', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ], $this->h)->assertCreated();

    $this->posted = $invoice();
    $this->draft = $invoice(['post' => false]);
    $this->term = $this->postJson('/api/v1/payment-terms', ['name' => 'Net 30', 'days' => 30], $this->h)->assertCreated();

    $this->held = editLockDraftInvoice($this->company);
    app()->forgetInstance('current_company');
    app(EditLockManager::class)->acquire($this->held, editLockMember($this->company, CompanyRole::Accountant));
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/** The headers of an operation's response that its batch entry repeats. */
const BATCH_PARITY_HEADERS = ['ETag', 'Retry-After', 'Idempotent-Replayed', 'Deprecation', 'Link'];

/**
 * Send $operation alone, undo it, then send it as a batch of one. Returns
 * what each answered, in the same shape: status, headers, body.
 *
 * @param  array<string, mixed>  $operation
 * @param  array<string, string>  $headers  for both sends, in place of the test's key
 * @return array{alone: array<string, mixed>, batched: array<string, mixed>, text: array{alone: string, batched: string}}
 */
function batchBothWays(array $operation, array $headers = []): array
{
    $test = test();
    $headers += $test->h;

    $own = array_filter([
        'Idempotency-Key' => $operation['idempotency_key'] ?? null,
        'If-Match' => $operation['if_match'] ?? null,
    ], fn (?string $value): bool => $value !== null);

    DB::beginTransaction();
    $alone = $test->json($operation['method'], '/api/v1'.$operation['path'], $operation['body'] ?? [], $own + $headers);
    DB::rollBack();

    $sent = [];
    foreach (BATCH_PARITY_HEADERS as $name) {
        if ($alone->headers->has($name)) {
            $sent[$name] = $alone->headers->get($name);
        }
    }

    $batch = $test->postJson('/api/v1/batch', ['operations' => [$operation]], $headers)->assertOk();

    return [
        'alone' => [
            'status' => $alone->getStatusCode(),
            'headers' => $sent,
            'body' => $alone->getContent() === '' ? null : json_decode($alone->getContent(), true),
        ],
        'batched' => $batch->json('data.0'),
        // The two answers as text: the batch splices the operation's body in as it was sent.
        'text' => ['alone' => $alone->getContent(), 'batched' => $batch->getContent()],
    ];
}

/**
 * The same value with the ids a write generated masked. SQLite hands a
 * rolled-back id out again, so there the two sends agree to the letter; MySQL
 * never reuses an auto-increment value, so the record the batch creates has
 * the next id along and nothing else differs.
 */
function batchWithoutGeneratedIds(mixed $value, string|int|null $key = null): mixed
{
    if (is_array($value)) {
        $masked = [];
        foreach ($value as $name => $item) {
            $masked[$name] = batchWithoutGeneratedIds($item, $name);
        }

        return $masked;
    }

    if (is_int($value) && is_string($key) && ($key === 'id' || str_ends_with($key, '_id'))) {
        return '#';
    }

    // The Link of a deprecated DELETE names the record in its address.
    return $key === 'Link' && is_string($value) ? preg_replace('#/\d+/#', '/#/', $value) : $value;
}

/**
 * @param  array{alone: array<string, mixed>, batched: array<string, mixed>, text: array{alone: string, batched: string}}  $both
 */
function expectBatchedToMatchAlone(array $both, int $status): void
{
    expect($both['alone']['status'])->toBe($status, 'The request sent alone did not answer as this case expects.')
        ->and(batchWithoutGeneratedIds($both['batched']))->toBe(batchWithoutGeneratedIds($both['alone']));

    if (DB::connection()->getDriverName() === 'sqlite') {
        // To the letter, and to the byte: the body is the very text sent alone.
        expect($both['batched'])->toBe($both['alone'])
            ->and($both['text']['batched'])->toEndWith(',"body":'.($both['text']['alone'] === '' ? 'null' : $both['text']['alone']).'}]}');
    }
}

it('answers the same in a batch as alone', function (Closure $operation, int $status) {
    expectBatchedToMatchAlone(batchBothWays($operation->call($this)), $status);
})->with([
    'a list, filtered, sorted and paged' => [fn () => ['method' => 'GET', 'path' => '/customers?search=a&sort=display_name&direction=asc&per_page=1&page=2'], 200],
    'a sync feed' => [fn () => ['method' => 'GET', 'path' => '/invoices?updated_since=2020-01-01T00%3A00%3A00Z&per_page=2'], 200],
    'a record' => [fn () => ['method' => 'GET', 'path' => "/invoices/{$this->posted->json('data.id')}"], 200],
    'a record that is not there' => [fn () => ['method' => 'GET', 'path' => '/invoices/999999'], 404],
    'a contact asked for under the wrong role' => [fn () => ['method' => 'GET', 'path' => "/vendors/{$this->customer->id}"], 404],
    'a path the API does not have' => [fn () => ['method' => 'GET', 'path' => '/nothing-here'], 404],
    'a method the path does not take' => [fn () => ['method' => 'DELETE', 'path' => '/deletions'], 405],
    'a list with a parameter it refuses' => [fn () => ['method' => 'GET', 'path' => '/invoices?updated_since=yesterday'], 422],
    'a report' => [fn () => ['method' => 'GET', 'path' => '/reports/trial-balance?as_of=2026-05-31'], 200],
    'the deletions feed' => [fn () => ['method' => 'GET', 'path' => '/deletions?per_page=5'], 200],
    'the invoice-line search' => [fn () => ['method' => 'GET', 'path' => '/invoice-lines?description=consult'], 200],

    'a create' => [fn () => ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Northwind Traders', 'email' => 'ap@northwind.example']], 201],
    'a create that posts to the ledger' => [fn () => ['method' => 'POST', 'path' => '/invoices', 'idempotency_key' => 'order-1042', 'body' => [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-21',
        'memo' => 'Order 1042',
        'lines' => [['description' => 'Widget', 'quantity' => '3', 'unit_price_cents' => 1999, 'account_id' => $this->income->id]],
    ]], 201],
    'a create left as a draft' => [fn () => ['method' => 'POST', 'path' => '/invoices', 'body' => [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-21',
        'post' => false,
        'lines' => [['quantity' => '1', 'unit_price_cents' => 2500, 'account_id' => $this->income->id]],
    ]], 201],
    'a create that fails validation' => [fn () => ['method' => 'POST', 'path' => '/invoices', 'body' => ['contact_id' => 999999, 'invoice_date' => 'soon', 'lines' => [['quantity' => 'many']]]], 422],
    'a create with no body' => [fn () => ['method' => 'POST', 'path' => '/invoices'], 422],
    'a create with an Idempotency-Key that is not one' => [fn () => ['method' => 'POST', 'path' => '/customers', 'idempotency_key' => 'has a space', 'body' => ['display_name' => 'Never created']], 422],
    // An empty key or condition is still sent, and refused as an empty header is.
    'a create with an empty Idempotency-Key' => [fn () => ['method' => 'POST', 'path' => '/customers', 'idempotency_key' => '', 'body' => ['display_name' => 'Never created']], 422],
    'an update with an empty If-Match' => [fn () => ['method' => 'PATCH', 'path' => "/payment-terms/{$this->term->json('data.id')}", 'if_match' => '', 'body' => ['name' => 'Net 45', 'days' => 45]], 412],
    'an action with an empty If-Match' => [fn () => ['method' => 'POST', 'path' => "/invoices/{$this->draft->json('data.id')}/post", 'if_match' => ''], 412],
    'a journal entry that does not balance' => [fn () => ['method' => 'POST', 'path' => '/journal-entries', 'body' => [
        'entry_date' => '2026-05-21',
        'lines' => [
            ['account_id' => $this->income->id, 'debit_cents' => 1000, 'credit_cents' => 0],
            ['account_id' => $this->income->id, 'debit_cents' => 0, 'credit_cents' => 900],
        ],
    ]], 422],

    'an update' => [fn () => ['method' => 'PATCH', 'path' => "/payment-terms/{$this->term->json('data.id')}", 'if_match' => $this->term->headers->get('ETag'), 'body' => ['name' => 'Net 45', 'days' => 45]], 200],
    'an update by PUT' => [fn () => ['method' => 'PUT', 'path' => "/payment-terms/{$this->term->json('data.id')}", 'body' => ['name' => 'Net 60', 'days' => 60]], 200],
    'an update refused by If-Match' => [fn () => ['method' => 'PATCH', 'path' => "/payment-terms/{$this->term->json('data.id')}", 'if_match' => '"41"', 'body' => ['name' => 'Net 45', 'days' => 45]], 412],
    'an update of a record someone is editing' => [fn () => ['method' => 'PATCH', 'path' => "/invoices/{$this->held->id}", 'body' => ['memo' => 'From the API']], 423],

    'an action' => [fn () => ['method' => 'POST', 'path' => "/invoices/{$this->draft->json('data.id')}/post", 'idempotency_key' => 'post-draft'], 200],
    'a conditional action' => [fn () => ['method' => 'POST', 'path' => "/invoices/{$this->posted->json('data.id')}/void", 'if_match' => $this->posted->headers->get('ETag')], 200],
    'an action refused by If-Match' => [fn () => ['method' => 'POST', 'path' => "/invoices/{$this->posted->json('data.id')}/void", 'if_match' => '"1"'], 412],
    'an action the record\'s state refuses' => [fn () => ['method' => 'POST', 'path' => "/invoices/{$this->draft->json('data.id')}/void"], 409],
    'an action on a record someone is editing' => [fn () => ['method' => 'POST', 'path' => "/invoices/{$this->held->id}/post"], 423],

    'a delete' => [fn () => ['method' => 'DELETE', 'path' => "/payment-terms/{$this->term->json('data.id')}"], 204],
    'a delete that voids, with its deprecation' => [fn () => ['method' => 'DELETE', 'path' => "/invoices/{$this->posted->json('data.id')}"], 200],
    'a permanent delete with a reason' => [fn () => ['method' => 'DELETE', 'path' => "/invoices/{$this->posted->json('data.id')}?permanent=true", 'body' => ['reason' => 'Duplicate import']], 204],
    'a delete of something still in use' => [fn () => ['method' => 'DELETE', 'path' => "/customers/{$this->customer->id}"], 409],
]);

it('trims strings and empties them to null the same in a batch as alone', function () {
    skipOpenApiValidation('an empty string where the spec wants an email address, sent to show both paths store null');

    // Each request's own middleware does this, so the operation's body reaches
    // it as the client wrote it, not as the batch's middleware left it.
    $both = batchBothWays(['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => '  Padded Name  ', 'email' => '', 'phone' => ' 604-555-0142 ']]);

    expectBatchedToMatchAlone($both, 201);
    expect($both['batched']['body']['data'])->toMatchArray(['display_name' => 'Padded Name', 'email' => null, 'phone' => '604-555-0142']);
});

it('treats a blank if_match or idempotency_key as the empty header it would be alone', function (string $blank) {
    // A header of nothing but blanks reaches the server empty. The batch's own
    // middleware would have turned either field into null, and the operation
    // would have run unconditionally, or unkeyed.
    $term = $this->term->json('data.id');

    $batch = $this->postJson('/api/v1/batch', ['operations' => [
        ['method' => 'PATCH', 'path' => "/payment-terms/{$term}", 'if_match' => $blank, 'body' => ['name' => 'Changed', 'days' => 1]],
        ['method' => 'POST', 'path' => '/customers', 'idempotency_key' => $blank, 'body' => ['display_name' => 'Unkeyed']],
        ['method' => 'DELETE', 'path' => "/payment-terms/{$term}", 'if_match' => $blank],
    ]], $this->h)->assertOk();

    $unconditional = $this->patchJson("/api/v1/payment-terms/{$term}", ['name' => 'Changed', 'days' => 1], $this->h + ['If-Match' => '']);
    $unkeyed = $this->postJson('/api/v1/customers', ['display_name' => 'Unkeyed'], $this->h + ['Idempotency-Key' => '']);

    expect($batch->json('data.*.status'))->toBe([412, 422, 412])
        ->and($unconditional->getStatusCode())->toBe(412)
        ->and($unkeyed->getStatusCode())->toBe(422)
        ->and($batch->json('data.0.body'))->toBe($unconditional->json())
        ->and($batch->json('data.0.headers'))->toBe(['ETag' => $unconditional->headers->get('ETag')])
        ->and($batch->json('data.1.body'))->toBe($unkeyed->json())
        ->and($batch->json('data.1.body.errors'))->toHaveKey('Idempotency-Key')
        // Nothing ran: the term is as it was and no customer was made.
        ->and($this->getJson("/api/v1/payment-terms/{$term}", $this->h)->json('data.name'))->toBe('Net 30')
        ->and(Contact::query()->withoutGlobalScopes()->where('display_name', 'Unkeyed')->exists())->toBeFalse();
})->with(['empty' => '', 'blanks' => '   ', 'a tab and blanks' => " \t "]);

it('refuses a posting in a closed period the same in a batch as alone', function () {
    $this->company->update(['lock_date' => '2026-06-30']);

    $both = batchBothWays(['method' => 'POST', 'path' => '/invoices', 'body' => [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-21',
        'lines' => [['quantity' => '1', 'unit_price_cents' => 2500, 'account_id' => $this->income->id]],
    ]]);

    expectBatchedToMatchAlone($both, 422);
    expect(basename($both['batched']['body']['type']))->toBe('period-locked');
});

it('refuses what a key\'s scopes don\'t cover the same in a batch as alone', function () {
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Read only', $this->owner->id, ['sales:read']);
    $headers = ['Authorization' => "Bearer {$plain}"];

    expectBatchedToMatchAlone(batchBothWays(['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Refused']], $headers), 403);
    expectBatchedToMatchAlone(batchBothWays(['method' => 'GET', 'path' => '/bills'], $headers), 403);
    expectBatchedToMatchAlone(batchBothWays(['method' => 'GET', 'path' => '/customers'], $headers), 200);
});

it('refuses what a key\'s creator may not do the same in a batch as alone', function () {
    $clerk = grantedMember($this->company, [Activity::Customers->value => Grant::full()]);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Clerk key', $clerk->id);
    $headers = ['Authorization' => "Bearer {$plain}"];

    expectBatchedToMatchAlone(batchBothWays(['method' => 'GET', 'path' => '/invoices'], $headers), 403);
    expectBatchedToMatchAlone(batchBothWays(['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Allowed']], $headers), 201);
    // An account's balance is a figure this clerk may not see: hidden either way.
    expectBatchedToMatchAlone(batchBothWays(['method' => 'GET', 'path' => '/reports/trial-balance'], $headers), 403);
});

it('answers a client that asks for problem+json the same in a batch as alone', function () {
    $both = batchBothWays(['method' => 'GET', 'path' => '/invoices/999999'], ['Accept' => 'application/problem+json']);

    expectBatchedToMatchAlone($both, 404);
});
