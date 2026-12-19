<?php

use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesOrder;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\PredefinedRole;
use App\Enums\SensitiveFeature;
use App\Exceptions\Inventory\InsufficientStockException;
use App\Exceptions\Posting\LinkedJournalEntryException;
use App\Exceptions\Posting\PostedDocumentDeletionException;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\ReconciliationLockedException;
use App\Exceptions\Posting\TaxPeriodFiledException;
use App\Exceptions\Posting\TaxReturnOutOfBalanceException;
use App\Exceptions\Posting\UnbalancedJournalException;
use App\Exceptions\Security\TwoFactorRequiredException;
use App\Http\Middleware\HandleIdempotencyKey;
use App\Models\Account;
use App\Models\ApiIdempotencyKey;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Item;
use App\Models\SalesOrder;
use App\Services\EditLocks\EditLockManager;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * Every problem object carries the RFC 9457 members, v1's message equal to
 * detail, and a type URI on APP_URL for its slug.
 */
function assertProblemShape(TestResponse $response, ProblemType $type, int $status): void
{
    $response->assertStatus($status)
        ->assertJsonPath('type', ProblemResponse::typeUri($type))
        ->assertJsonPath('title', $type->title())
        ->assertJsonPath('status', $status);

    expect($response->json('detail'))->toBeString()->not->toBe('')
        ->and($response->json('message'))->toBe($response->json('detail'));
}

/**
 * Throw $exception from a test-only /api route, for refusals that are costly
 * or impossible to reach through a real endpoint. The route is not in the
 * spec, so the traffic check is off for the test.
 */
function problemFromThrowing(Throwable $exception): TestResponse
{
    skipOpenApiValidation('test-only route that throws an exception to check how it renders');

    Route::middleware('api')->get('api/v1/__problem', fn () => throw $exception);

    return test()->getJson('/api/v1/__problem');
}

function journalEntryBody(Account $debit, Account $credit, int $cents = 1000, array $extra = []): array
{
    return [
        'entry_date' => '2026-05-20',
        'memo' => 'Owner contribution',
        'lines' => [
            ['account_id' => $debit->id, 'debit_cents' => $cents, 'credit_cents' => 0],
            ['account_id' => $credit->id, 'debit_cents' => 0, 'credit_cents' => $cents],
        ],
    ] + $extra;
}

it('answers unauthenticated without a key', function () {
    assertProblemShape($this->getJson('/api/v1/invoices'), ProblemType::Unauthenticated, 401);
});

it('answers insufficient-scope for a key without the scope', function () {
    ['plaintext' => $readOnly] = CompanyApiKey::mint($this->company, 'Read', $this->owner->id, ['sales:read']);

    assertProblemShape($this->postJson('/api/v1/invoices', [], ['Authorization' => "Bearer {$readOnly}"]), ProblemType::InsufficientScope, 403);
});

it('answers insufficient-permission when the key\'s creator may not do it', function () {
    $salesperson = predefinedRoleMember($this->company, PredefinedRole::Sales);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Sales', $salesperson->id);

    $response = $this->postJson('/api/v1/journal-entries', journalEntryBody($this->bank, $this->income), ['Authorization' => "Bearer {$plain}"]);

    assertProblemShape($response, ProblemType::InsufficientPermission, 403);
});

it('answers organization-read-only to a write in a read-only organization', function () {
    makeCompanyReadOnly($this->company);

    assertProblemShape($this->postJson('/api/v1/invoices', [], $this->h), ProblemType::OrganizationReadOnly, 403);
});

it('answers not-found for an unknown id', function () {
    assertProblemShape($this->getJson('/api/v1/invoices/999999', $this->h), ProblemType::NotFound, 404);
});

it('answers method-not-allowed for a method the path does not take', function () {
    skipOpenApiValidation('PUT on a collection is not an operation of the spec, which is the point');

    assertProblemShape($this->putJson('/api/v1/invoices', [], $this->h), ProblemType::MethodNotAllowed, 405);
});

it('answers validation-failed with the field errors', function () {
    $response = $this->postJson('/api/v1/invoices', [], $this->h);

    assertProblemShape($response, ProblemType::ValidationFailed, 422);
    expect($response->json('errors.contact_id.0'))->toBeString();
});

it('answers period-locked for a date on or before the closing date', function () {
    $this->company->forceFill(['lock_date' => '2026-05-31'])->save();

    $response = $this->postJson('/api/v1/journal-entries', journalEntryBody($this->bank, $this->income), $this->h);

    assertProblemShape($response, ProblemType::PeriodLocked, 422);
});

it('answers zero-total for a cheque that adds up to nothing', function () {
    app()->instance('current_company', $this->company);
    $expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->first();
    app()->forgetInstance('current_company');

    $response = $this->postJson('/api/v1/cheques', [
        'bank_account_id' => $this->bank->id,
        'cheque_no' => '1001',
        'cheque_date' => '2026-05-20',
        'payee_name' => 'Hydro',
        'lines' => [['account_id' => $expense->id, 'amount_cents' => 0]],
    ], $this->h);

    assertProblemShape($response, ProblemType::ZeroTotal, 422);
});

it('answers posting-failed, generically, when posting fails for an internal reason', function () {
    app()->bind(SaveInvoice::class, fn () => new class
    {
        public function handle(array $data): never
        {
            throw new RuntimeException('internal-leak-canary: control account 1100 missing');
        }
    });

    $response = $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'lines' => [['quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ], $this->h);

    assertApiProblem($response, ProblemType::PostingFailed, 422, 'This document could not be posted.');
});

it('answers already-posted when posting a posted entry again', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalEntryBody($this->bank, $this->income), $this->h)->assertCreated()->json('data.id');

    assertProblemShape($this->postJson("/api/v1/journal-entries/{$id}/post", [], $this->h), ProblemType::AlreadyPosted, 409);
});

it('answers already-voided when voiding a voided entry again', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalEntryBody($this->bank, $this->income), $this->h)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/journal-entries/{$id}/void", [], $this->h)->assertOk();

    assertProblemShape($this->postJson("/api/v1/journal-entries/{$id}/void", [], $this->h), ProblemType::AlreadyVoided, 409);
});

it('answers invalid-state when voiding a draft', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalEntryBody($this->bank, $this->income, extra: ['post' => false]), $this->h)->assertCreated()->json('data.id');

    assertProblemShape($this->postJson("/api/v1/journal-entries/{$id}/void", [], $this->h), ProblemType::InvalidState, 409);
});

it('answers deletion-blocked when deleting an account that has transactions', function () {
    $this->postJson('/api/v1/journal-entries', journalEntryBody($this->bank, $this->income), $this->h)->assertCreated();

    assertProblemShape($this->deleteJson("/api/v1/accounts/{$this->income->id}", [], $this->h), ProblemType::DeletionBlocked, 409);
});

it('answers precondition-failed with the current ETag when If-Match is stale', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalEntryBody($this->bank, $this->income, extra: ['post' => false]), $this->h)->assertCreated()->json('data.id');

    $response = $this->postJson("/api/v1/journal-entries/{$id}/post", [], $this->h + ['If-Match' => '"99"']);

    assertProblemShape($response, ProblemType::PreconditionFailed, 412);
    expect($response->headers->get('ETag'))->toMatch('/^"\d+"$/');
});

it('answers record-being-edited with Retry-After while someone edits the record', function () {
    app()->instance('current_company', $this->company);
    $editor = editLockMember($this->company, CompanyRole::Accountant);
    $invoice = editLockDraftInvoice($this->company);
    app()->forgetInstance('current_company');
    app(EditLockManager::class)->acquire($invoice, $editor);

    $response = $this->patchJson("/api/v1/invoices/{$invoice->id}", ['memo' => 'From the API'], $this->h);

    assertProblemShape($response, ProblemType::RecordBeingEdited, 423);
    $response->assertHeader('Retry-After');
});

it('answers idempotency-key-reused to the same key on a different request', function () {
    $headers = $this->h + ['Idempotency-Key' => 'one-key'];
    $this->postJson('/api/v1/journal-entries', journalEntryBody($this->bank, $this->income), $headers)->assertCreated();

    assertProblemShape($this->postJson('/api/v1/journal-entries', journalEntryBody($this->bank, $this->income, 2000), $headers), ProblemType::IdempotencyKeyReused, 422);
});

it('answers idempotency-request-in-progress while the key\'s first request runs', function () {
    app()->instance('current_company', $this->company);
    ApiIdempotencyKey::query()->forceCreate([
        'company_api_key_id' => CompanyApiKey::query()->firstOrFail()->id,
        'key' => 'busy',
        'fingerprint' => str_repeat('0', 64),
        'method' => 'POST',
        'path' => '/api/v1/journal-entries',
        'status' => ApiIdempotencyKey::IN_PROGRESS,
        'expires_at' => now()->addDay(),
    ]);
    app()->forgetInstance('current_company');

    // A different fingerprint would be idempotency-key-reused, so match it.
    ApiIdempotencyKey::query()->withoutGlobalScopes()->update([
        'fingerprint' => HandleIdempotencyKey::fingerprint(Request::create('/api/v1/journal-entries', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(journalEntryBody($this->bank, $this->income)))),
    ]);

    assertProblemShape($this->postJson('/api/v1/journal-entries', journalEntryBody($this->bank, $this->income), $this->h + ['Idempotency-Key' => 'busy']), ProblemType::IdempotencyRequestInProgress, 409);
});

it('answers connect-code-invalid for a connect code that can\'t be swapped for a key', function () {
    $response = $this->postJson('/api/v1/connect/token', [
        'code' => 'never-issued',
        'code_verifier' => str_repeat('a', 43),
        'redirect_uri' => 'https://shop.example/callback',
    ]);

    assertProblemShape($response, ProblemType::ConnectCodeInvalid, 400);
});

it('answers connect-link-disabled where the connect link is turned off', function () {
    config(['api.connect.enabled' => false]);

    $response = $this->postJson('/api/v1/connect/token', [
        'code' => 'never-issued',
        'code_verifier' => str_repeat('a', 43),
        'redirect_uri' => 'https://shop.example/callback',
    ]);

    assertProblemShape($response, ProblemType::ConnectLinkDisabled, 404);
});

it('answers rate-limited with Retry-After, X-RateLimit-* and the RateLimit fields', function () {
    for ($i = 0; $i < 60; $i++) {
        $this->getJson('/api/v1/payment-terms', $this->h)->assertOk();
    }

    $response = $this->getJson('/api/v1/payment-terms', $this->h);

    assertProblemShape($response, ProblemType::RateLimited, 429);
    $response->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', '60')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('RateLimit-Policy', '"key";q=60;w=60, "ip";q=120;w=60');

    expect($response->headers->get('RateLimit'))->toMatch('/^"key";r=0;t=\d+$/');
});

it('answers operation-not-run, in its place, for a batch operation there was no time to start', function () {
    skipOpenApiValidation('a throwaway route that is not in the spec');

    // Like response-too-large below, this never answers a request of its own:
    // it stands in a batch's reply for an operation the batch didn't start.
    Route::post('api/v1/outlasts-the-batch', function () {
        CarbonImmutable::setTestNow(now()->addSeconds(config('api.batch.time_budget_seconds') + 1));

        return response()->json(['data' => ['done' => true]]);
    })->middleware(['api', 'auth.api_key']);

    $response = $this->postJson('/api/v1/batch', ['operations' => [
        ['method' => 'POST', 'path' => '/outlasts-the-batch'],
        ['method' => 'GET', 'path' => '/payment-terms'],
    ]], $this->h)->assertOk();

    $problem = $response->json('data.1.body');

    expect($response->json('data.*.status'))->toBe([200, ProblemType::OperationNotRun->status()])
        ->and($response->json('data.1.headers'))->toBe(['Retry-After' => '1'])
        ->and(array_keys($problem))->toBe(['type', 'title', 'status', 'detail', 'message'])
        ->and($problem['type'])->toBe(ProblemResponse::typeUri(ProblemType::OperationNotRun))
        ->and($problem['title'])->toBe(ProblemType::OperationNotRun->title())
        ->and($problem['status'])->toBe(503)
        ->and($problem['message'])->toBe($problem['detail']);
});

it('answers response-too-large, in its place, for a batch operation whose answer is over the budget', function () {
    skipOpenApiValidation('a throwaway route that is not in the spec');
    config(['api.batch.response_budget_mb' => 1]);

    Route::get('api/v1/outgrows-the-batch', fn () => response()->json(['data' => str_repeat('x', 1024 * 1024)]))->middleware(['api', 'auth.api_key']);

    $response = $this->postJson('/api/v1/batch', ['operations' => [
        ['method' => 'GET', 'path' => '/outgrows-the-batch'],
        ['method' => 'GET', 'path' => '/payment-terms'],
    ]], $this->h)->assertOk();

    $problem = $response->json('data.0.body');

    expect($response->json('data.*.status'))->toBe([ProblemType::ResponseTooLarge->status(), 200])
        ->and($response->json('data.0.headers'))->toBe([])
        ->and(array_keys($problem))->toBe(['type', 'title', 'status', 'detail', 'message'])
        ->and($problem['type'])->toBe(ProblemResponse::typeUri(ProblemType::ResponseTooLarge))
        ->and($problem['title'])->toBe(ProblemType::ResponseTooLarge->title())
        ->and($problem['status'])->toBe(422)
        ->and($problem['message'])->toBe($problem['detail']);
});

it('answers internal-error, generically, for anything unexpected', function () {
    app()->bind(SaveSalesOrder::class, fn () => new class
    {
        public function handle(array $data, ?SalesOrder $salesOrder = null): SalesOrder
        {
            throw new RuntimeException('internal-leak-canary');
        }
    });

    $response = $this->postJson('/api/v1/sales-orders', [
        'contact_id' => $this->customer->id,
        'order_date' => '2026-05-20',
        'lines' => [['quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ], $this->h);

    assertApiProblem($response, ProblemType::InternalError, 500, 'This request could not be completed.');
});

it('renders each refusal exception as its own problem type', function (Closure $exception, ProblemType $type, int $status) {
    assertProblemShape(problemFromThrowing($exception()), $type, $status);
})->with([
    'two-factor-required' => [fn () => new TwoFactorRequiredException(SensitiveFeature::Ai, 'Turn on two-factor authentication to use AI features.'), ProblemType::TwoFactorRequired, 422],
    'bad-request' => [fn () => new BadRequestHttpException('The request body is not valid JSON.'), ProblemType::BadRequest, 400],
    'tax-period-filed' => [fn () => TaxPeriodFiledException::for('Canada Revenue Agency', CarbonImmutable::parse('2026-02-01'), CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-03-31')), ProblemType::TaxPeriodFiled, 422],
    'unbalanced-entry' => [fn () => UnbalancedJournalException::from(1000, 900), ProblemType::UnbalancedEntry, 422],
    'posting-rejected' => [fn () => new PostingValidationException('Transfer amounts must be greater than zero.'), ProblemType::PostingRejected, 422],
    'insufficient-stock' => [fn () => InsufficientStockException::for(new Item(['name' => 'Widget', 'sku' => 'W-1']), '5', '1'), ProblemType::InsufficientStock, 422],
    'reconciled-line' => [fn () => ReconciliationLockedException::for('Chequing', CarbonImmutable::parse('2026-04-30')), ProblemType::ReconciledLine, 422],
    'tax-return-out-of-balance' => [fn () => TaxReturnOutOfBalanceException::from(1250, null), ProblemType::TaxReturnOutOfBalance, 422],
    'linked-journal-entry' => [fn () => new LinkedJournalEntryException('This entry is managed by Invoice and can\'t be edited from the general journal; edit it from that record instead.'), ProblemType::LinkedJournalEntry, 422],
    'posted-document-not-deletable' => [fn () => new PostedDocumentDeletionException('internal detail'), ProblemType::PostedDocumentNotDeletable, 422],
    'http-error' => [fn () => new HttpException(413, 'The request is too large.'), ProblemType::HttpError, 413],
]);

it('answers reconciliation-out-of-balance when completing an unbalanced reconciliation', function () {
    $id = $this->postJson('/api/v1/bank-reconciliations', [
        'account_id' => $this->bank->id,
        'statement_date' => '2026-05-31',
        'ending_balance_cents' => 5000,
    ], $this->h)->assertCreated()->json('data.id');

    assertProblemShape($this->postJson("/api/v1/bank-reconciliations/{$id}/complete", [], $this->h), ProblemType::ReconciliationOutOfBalance, 422);
});

it('has a test above for every problem type', function () {
    $source = (string) file_get_contents(__FILE__);
    $untested = array_filter(ProblemType::cases(), fn (ProblemType $type): bool => ! str_contains($source, 'ProblemType::'.$type->name.',') && ! str_contains($source, 'ProblemType::'.$type->name.')'));

    expect(array_map(fn (ProblemType $type) => $type->value, array_values($untested)))->toBe([]);
});

it('sends application/problem+json only to a client that asks for it', function () {
    $this->getJson('/api/v1/invoices/999999', $this->h)
        ->assertHeader('Content-Type', 'application/json');

    $this->getJson('/api/v1/invoices/999999', $this->h + ['Accept' => 'application/problem+json, application/json'])
        ->assertStatus(404)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::NotFound));
});

it('adds the RateLimit fields to ordinary responses too', function () {
    $response = $this->getJson('/api/v1/payment-terms', $this->h)->assertOk();

    $response->assertHeader('RateLimit-Policy', '"key";q=60;w=60, "ip";q=120;w=60')
        ->assertHeader('RateLimit', '"key";r=59')
        ->assertHeader('X-RateLimit-Remaining', '59');
});

it('serves a public page for every problem type, and 404 for an unknown one', function () {
    foreach (ProblemType::cases() as $type) {
        $this->get(route('docs.api.problem', ['problem' => $type->value]))
            ->assertOk()
            ->assertSee($type->title())
            ->assertSee(ProblemResponse::typeUri($type));
    }

    $this->get('/docs/api/problems/no-such-problem')->assertNotFound();
});

it('lists in the spec every problem type an operation can answer with', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->json();

    $listed = [];
    foreach ($spec['components']['responses'] as $response) {
        array_push($listed, ...($response['x-problem-types'] ?? []));
    }

    $values = array_map(fn (ProblemType $type) => $type->value, ProblemType::cases());
    $generic = [ProblemType::BadRequest->value, ProblemType::MethodNotAllowed->value, ProblemType::HttpError->value];

    expect(array_values(array_diff($listed, $values)))->toBe([], 'The spec lists a problem type the API does not have.')
        ->and(array_values(array_diff($values, $listed, $generic)))->toBe([], 'A problem type is missing from every response\'s x-problem-types.')
        ->and($spec['components']['schemas']['Problem']['required'])->toBe(['type', 'title', 'status', 'detail', 'message']);
});
