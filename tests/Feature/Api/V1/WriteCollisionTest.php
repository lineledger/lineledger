<?php

use App\Enums\AccountSubtype;
use App\Http\Middleware\HandleIdempotencyKey;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\ApiIdempotencyKey;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Support\Api\ProblemType;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

/*
|--------------------------------------------------------------------------
| Two writes at once: a deadlock, or a lock waited for too long
|--------------------------------------------------------------------------
| The database stops one of them. That one is answered 503 with Retry-After,
| saves nothing, and leaves its Idempotency-Key free for the retry. Never a
| 422, which a client takes as final and the key would replay for a day.
|
| The collision is simulated where it happens: MySQL's own error, thrown by
| the audit chain's insert, deep inside the write's nested transactions.
*/

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain, 'key' => $this->key] = CompanyApiKey::mint($this->company, 'Online store', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    $this->invoiceBody = [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ];

    // The error the next audit row meets, if any, and how many have met one.
    $this->collideWith = null;
    $this->collisions = 0;
    Event::listen('eloquent.creating: '.AccountingAuditLog::class, function (): void {
        if ($this->collideWith !== null) {
            $this->collisions++;

            throw new QueryException('mysql', 'insert into `accounting_audit_logs` …', [], new PDOException($this->collideWith));
        }
    });
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

const WRITE_COLLISION_DEADLOCK = 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction';

function assertWriteCollision(TestResponse $response): void
{
    assertApiProblem($response, ProblemType::HttpError, 503, 'Another write reached the same records at the same moment, so this one was stopped and nothing was saved. Send the same request again.');
    $response->assertHeader('Retry-After', '1');
}

function writeCollisionClaims(): int
{
    return ApiIdempotencyKey::query()->withoutGlobalScopes()->count();
}

it('answers a create :dataset with a 503, saves nothing, and runs the retry under the same key', function (string $error) {
    $headers = $this->h + ['Idempotency-Key' => 'order-10482'];
    $this->collideWith = $error;

    $committedSince = 0;
    Event::listen(TransactionCommitted::class, function () use (&$committedSince): void {
        $committedSince += $this->collisions;
    });

    assertWriteCollision($this->postJson('/api/v1/invoices', $this->invoiceBody, $headers));

    expect($this->collisions)->toBe(1, 'the write is not run again by itself')
        ->and(Invoice::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->exists())->toBeFalse()
        ->and(writeCollisionClaims())->toBe(0)
        // Not even the transaction the middleware puts around a create: after
        // a deadlock there is nothing left of it to commit.
        ->and($committedSince)->toBe(0);

    $this->collideWith = null;
    $this->postJson('/api/v1/invoices', $this->invoiceBody, $headers)->assertCreated()->assertHeaderMissing('Idempotent-Replayed')->assertJsonPath('data.status', 'posted');
    $this->postJson('/api/v1/invoices', $this->invoiceBody, $headers)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
})->with([
    'the database broke a deadlock on' => [WRITE_COLLISION_DEADLOCK],
    'that waited too long for a lock' => ['SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'],
]);

it('answers an action with a 503 too, and doesn\'t keep it under the key', function () {
    $draft = $this->postJson('/api/v1/invoices', ['post' => false] + $this->invoiceBody, $this->h)->assertCreated()->json('data');
    $headers = $this->h + ['Idempotency-Key' => 'post-it'];

    $this->collideWith = WRITE_COLLISION_DEADLOCK;
    assertWriteCollision($this->postJson("/api/v1/invoices/{$draft['id']}/post", [], $headers));
    expect(writeCollisionClaims())->toBe(0);

    $this->collideWith = null;
    $this->getJson("/api/v1/invoices/{$draft['id']}", $this->h)->assertJsonPath('data.status', 'draft')->assertJsonPath('data.row_version', $draft['row_version']);
    $this->postJson("/api/v1/invoices/{$draft['id']}/post", [], $headers)->assertOk()->assertHeaderMissing('Idempotent-Replayed')->assertJsonPath('data.status', 'posted');
});

it('answers the update of a contact, with its metadata, and a delete the same way', function () {
    $customer = $this->postJson('/api/v1/customers', ['display_name' => 'Northwind', 'metadata' => ['id' => '7']], $this->h)->assertCreated()->json('data');
    $changed = ['display_name' => 'Northwind Traders', 'metadata' => ['id' => '8']];

    $this->collideWith = WRITE_COLLISION_DEADLOCK;
    assertWriteCollision($this->patchJson("/api/v1/customers/{$customer['id']}", $changed, $this->h));
    assertWriteCollision($this->deleteJson("/api/v1/customers/{$customer['id']}", [], $this->h));

    $this->collideWith = null;
    expect($this->getJson("/api/v1/customers/{$customer['id']}", $this->h)->assertOk()->json('data'))->toBe($customer);

    // The same request, sent again, saves what it says.
    $this->patchJson("/api/v1/customers/{$customer['id']}", $changed, $this->h)
        ->assertOk()
        ->assertJsonPath('data.display_name', 'Northwind Traders')
        ->assertJsonPath('data.metadata', ['id' => '8']);
});

it('stops only its own operation in a batch, whose key then works in the next', function () {
    $operations = [
        ['method' => 'POST', 'path' => '/payment-terms', 'body' => ['name' => 'Net 45', 'days' => 45], 'idempotency_key' => 'terms'],
        ['method' => 'POST', 'path' => '/invoices', 'body' => $this->invoiceBody, 'idempotency_key' => 'order-10482'],
        ['method' => 'GET', 'path' => '/invoices'],
    ];

    // A payment term writes no audit row, so it meets no collision.
    $this->collideWith = WRITE_COLLISION_DEADLOCK;
    $first = $this->postJson('/api/v1/batch', ['operations' => $operations], $this->h)->assertOk();
    expect($first->json('data.*.status'))->toBe([201, 503, 200])
        ->and($first->json('data.1.headers'))->toBe(['Retry-After' => '1'])
        ->and($first->json('data.2.body.data'))->toBe([]);

    $this->collideWith = null;
    $again = $this->postJson('/api/v1/batch', ['operations' => $operations], $this->h)->assertOk();
    expect($again->json('data.*.status'))->toBe([201, 201, 200])
        ->and($again->json('data.0.headers'))->toHaveKey('Idempotent-Replayed')
        ->and($again->json('data.1.headers'))->not->toHaveKey('Idempotent-Replayed');
});

it('frees the key when the transaction around the request can\'t be opened or committed', function () {
    app()->instance('current_company', $this->company);
    app()->instance('current_api_key', $this->key);
    $request = Request::create('/api/v1/invoices', 'POST');
    $request->headers->set(HandleIdempotencyKey::HEADER, 'order-10482');

    // Nothing the request itself throws gets here: the pipeline answers it.
    $fails = fn (): never => throw new QueryException('mysql', 'COMMIT', [], new PDOException(WRITE_COLLISION_DEADLOCK));

    expect(fn () => app(HandleIdempotencyKey::class)->handle($request, $fails))->toThrow(QueryException::class)
        ->and(writeCollisionClaims())->toBe(0);
});

it('still answers any other database error in a posting as posting-failed', function () {
    $this->collideWith = 'SQLSTATE[HY000]: General error: 1364 Field \'x\' doesn\'t have a default value';

    $response = $this->postJson('/api/v1/invoices', $this->invoiceBody, $this->h)->assertUnprocessable();
    expect($response->json('type'))->toEndWith(ProblemType::PostingFailed->value);
});
