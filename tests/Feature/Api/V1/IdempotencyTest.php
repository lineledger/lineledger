<?php

use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Http\Middleware\HandleIdempotencyKey;
use App\Models\Account;
use App\Models\ApiIdempotencyKey;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Services\EditLocks\EditLockManager;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain, 'key' => $this->apiKey] = CompanyApiKey::mint($this->company, 'Test', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

function idempotentInvoiceBody(object $test, int $cents = 5000, array $extra = []): array
{
    return [
        'contact_id' => $test->customer->id,
        'invoice_date' => '2026-05-20',
        'lines' => [['quantity' => '1', 'unit_price_cents' => $cents, 'account_id' => $test->income->id]],
    ] + $extra;
}

function invoiceCount(Company $company): int
{
    return Invoice::query()->withoutGlobalScopes()->where('company_id', $company->id)->count();
}

/**
 * Put a claim in place as if an earlier request had made it.
 *
 * @param  array<string, mixed>  $attributes
 */
function seedIdempotencyClaim(object $test, string $key, array $body, array $attributes = []): ApiIdempotencyKey
{
    $request = Request::create('/api/v1/invoices', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body));

    app()->instance('current_company', $test->company);
    $claim = new ApiIdempotencyKey;
    $claim->forceFill($attributes + [
        'company_id' => $test->company->id,
        'company_api_key_id' => $test->apiKey->id,
        'key' => $key,
        'fingerprint' => HandleIdempotencyKey::fingerprint($request),
        'method' => 'POST',
        'path' => '/api/v1/invoices',
        'status' => ApiIdempotencyKey::IN_PROGRESS,
        'expires_at' => now()->addDay(),
    ])->save();
    app()->forgetInstance('current_company');

    return $claim;
}

function assertProblemTypeIs(TestResponse $response, ProblemType $type, int $status): void
{
    $response->assertStatus($status)->assertJsonPath('type', ProblemResponse::typeUri($type));
}

it('creates once and replays the stored response to a retry with the same key', function () {
    $headers = $this->h + ['Idempotency-Key' => 'inv-2026-05-20-acme'];

    $first = $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $headers)->assertCreated();
    $retry = $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $headers)->assertCreated();

    expect(invoiceCount($this->company))->toBe(1)
        ->and($retry->getContent())->toBe($first->getContent())
        ->and($retry->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($first->headers->has('Idempotent-Replayed'))->toBeFalse()
        ->and($retry->headers->get('Content-Type'))->toBe('application/json');

    $claim = ApiIdempotencyKey::query()->withoutGlobalScopes()->sole();
    expect($claim->status)->toBe(ApiIdempotencyKey::COMPLETED)
        ->and($claim->committed_at)->not->toBeNull()
        ->and($claim->response_status)->toBe(201);
});

it('treats a body with its keys in another order as the same request', function () {
    $headers = $this->h + ['Idempotency-Key' => 'reordered'];
    $body = idempotentInvoiceBody($this);

    $this->postJson('/api/v1/invoices', $body, $headers)->assertCreated();
    $this->postJson('/api/v1/invoices', array_reverse($body, true), $headers)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    expect(invoiceCount($this->company))->toBe(1);
});

it('refuses the same key with a different request, running nothing', function () {
    $headers = $this->h + ['Idempotency-Key' => 'reused'];

    $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this, 5000), $headers)->assertCreated();
    $response = $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this, 7500), $headers);

    assertProblemTypeIs($response, ProblemType::IdempotencyKeyReused, 422);
    expect(invoiceCount($this->company))->toBe(1);
});

it('runs requests with different keys, or without one, separately', function () {
    $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $this->h + ['Idempotency-Key' => 'one'])->assertCreated();
    $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $this->h + ['Idempotency-Key' => 'two'])->assertCreated();
    $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $this->h)->assertCreated();
    $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $this->h)->assertCreated();

    expect(invoiceCount($this->company))->toBe(4);
});

it('takes keys that differ only by case as two keys', function () {
    // On MySQL too, whose usual collation would find the first one's row.
    $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $this->h + ['Idempotency-Key' => 'Order-a'])->assertCreated();
    $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $this->h + ['Idempotency-Key' => 'order-A'])->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
    $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $this->h + ['Idempotency-Key' => 'Order-a'])->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    expect(invoiceCount($this->company))->toBe(2);
});

it('keeps each API key\'s keys to itself', function () {
    ['plaintext' => $other] = CompanyApiKey::mint($this->company, 'Other', $this->owner->id);

    $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $this->h + ['Idempotency-Key' => 'shared'])->assertCreated();
    $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), ['Authorization' => "Bearer {$other}", 'Idempotency-Key' => 'shared'])
        ->assertCreated()
        ->assertHeaderMissing('Idempotent-Replayed');

    expect(invoiceCount($this->company))->toBe(2);
});

it('answers 409 with Retry-After while the first request is still running', function () {
    seedIdempotencyClaim($this, 'running', idempotentInvoiceBody($this));

    $response = $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $this->h + ['Idempotency-Key' => 'running']);

    assertProblemTypeIs($response, ProblemType::IdempotencyRequestInProgress, 409);
    $response->assertHeader('Retry-After', '1');
    expect(invoiceCount($this->company))->toBe(0);
});

it('runs again after a stale claim whose write never committed', function () {
    seedIdempotencyClaim($this, 'crashed', idempotentInvoiceBody($this), ['created_at' => now()->subMinutes(10)]);

    $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $this->h + ['Idempotency-Key' => 'crashed'])->assertCreated();

    expect(invoiceCount($this->company))->toBe(1);
});

it('never re-runs a stale claim whose write committed', function () {
    seedIdempotencyClaim($this, 'committed', idempotentInvoiceBody($this), [
        'created_at' => now()->subMinutes(10),
        'committed_at' => now()->subMinutes(10),
    ]);

    $response = $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $this->h + ['Idempotency-Key' => 'committed']);

    assertProblemTypeIs($response, ProblemType::IdempotencyRequestInProgress, 409);
    expect(invoiceCount($this->company))->toBe(0);
});

it('runs again once a key has expired', function () {
    seedIdempotencyClaim($this, 'old', idempotentInvoiceBody($this), [
        'status' => ApiIdempotencyKey::COMPLETED,
        'response_status' => 201,
        'response_headers' => ['Content-Type' => 'application/json'],
        'response_body' => '{"data":{}}',
        'expires_at' => now()->subMinute(),
    ]);

    $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $this->h + ['Idempotency-Key' => 'old'])
        ->assertCreated()
        ->assertHeaderMissing('Idempotent-Replayed');

    expect(invoiceCount($this->company))->toBe(1);
});

it('rejects a key that is empty, too long or not visible ASCII', function (string $key) {
    $response = $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $this->h + ['Idempotency-Key' => $key]);

    assertProblemTypeIs($response, ProblemType::ValidationFailed, 422);
    expect($response->json('errors'))->toHaveKey('Idempotency-Key')
        ->and(invoiceCount($this->company))->toBe(0);
})->with([
    'too long' => [str_repeat('k', 256)],
    'a space' => ['two words'],
    'non-ASCII' => ['clé'],
]);

it('stores a final refusal and replays it, even once the cause is gone', function () {
    $this->company->forceFill(['lock_date' => '2026-05-31'])->save();
    $headers = $this->h + ['Idempotency-Key' => 'locked'];

    $first = $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $headers);
    assertProblemTypeIs($first, ProblemType::PeriodLocked, 422);

    $this->company->forceFill(['lock_date' => null])->save();
    $retry = $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $headers);

    $retry->assertStatus(422)->assertHeader('Idempotent-Replayed', 'true');
    expect($retry->getContent())->toBe($first->getContent())
        ->and(invoiceCount($this->company))->toBe(0);
});

it('does not store a 423, so the retry runs once the record is free', function () {
    $draft = $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this, extra: ['post' => false]), $this->h)->assertCreated()->json('data.id');
    app()->instance('current_company', $this->company);
    $editor = editLockMember($this->company, CompanyRole::Accountant);
    $invoice = Invoice::query()->findOrFail($draft);
    app()->forgetInstance('current_company');
    $locks = app(EditLockManager::class);
    $lease = $locks->acquire($invoice, $editor);
    $headers = $this->h + ['Idempotency-Key' => 'post-draft'];

    $this->postJson("/api/v1/invoices/{$draft}/post", [], $headers)->assertStatus(423);
    expect(ApiIdempotencyKey::query()->withoutGlobalScopes()->count())->toBe(0);

    $locks->release((string) $lease->token, $editor);

    $this->postJson("/api/v1/invoices/{$draft}/post", [], $headers)->assertOk()->assertJsonPath('data.status', 'posted');
    $this->postJson("/api/v1/invoices/{$draft}/post", [], $headers)->assertOk()->assertHeader('Idempotent-Replayed', 'true');
});

it('replays a completed action instead of running it again', function () {
    $draft = $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this, extra: ['post' => false]), $this->h)->assertCreated()->json('data.id');
    $headers = $this->h + ['Idempotency-Key' => 'post-once'];

    $first = $this->postJson("/api/v1/invoices/{$draft}/post", [], $headers)->assertOk();
    $replay = $this->postJson("/api/v1/invoices/{$draft}/post", [], $headers)->assertOk()->assertHeader('Idempotent-Replayed', 'true');

    expect($replay->getContent())->toBe($first->getContent());

    expect(ApiIdempotencyKey::query()->withoutGlobalScopes()->sole()->committed_at)->not->toBeNull();
});

it('releases the key when the write fails unexpectedly, so the retry runs', function () {
    app()->bind(SaveInvoice::class, fn () => new class
    {
        public function handle(array $data): never
        {
            throw new LogicException('boom');
        }
    });
    $headers = $this->h + ['Idempotency-Key' => 'boom'];

    $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $headers)->assertStatus(500);
    expect(ApiIdempotencyKey::query()->withoutGlobalScopes()->count())->toBe(0);

    app()->offsetUnset(SaveInvoice::class);
    $this->postJson('/api/v1/invoices', idempotentInvoiceBody($this), $headers)->assertCreated();
    expect(invoiceCount($this->company))->toBe(1);
});

it('prunes expired keys only', function () {
    seedIdempotencyClaim($this, 'expired', idempotentInvoiceBody($this), ['expires_at' => now()->subMinute()]);
    seedIdempotencyClaim($this, 'live', idempotentInvoiceBody($this));

    $this->artisan('idempotency:prune')->assertSuccessful();

    expect(ApiIdempotencyKey::query()->withoutGlobalScopes()->pluck('key')->all())->toBe(['live']);
});
