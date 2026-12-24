<?php

use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\InvoiceStatus;
use App\Http\Requests\Api\V1\StoreContactRequest;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\User;
use App\Support\Api\Batch\BatchAllowance;
use App\Support\Api\Batch\BatchRunner;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/*
|--------------------------------------------------------------------------
| What a batch may cost: memory, time, the size of its request and of its
| answer, and the key's operations allowance
|--------------------------------------------------------------------------
| A batch is fifty requests in one process. It must not hold fifty responses
| at once, collect more text than PHP has memory to send, run past the point
| where PHP or a proxy cuts it off and leaves the client guessing, or let the
| allowance drift when a minute ends under it.
*/

beforeEach(function () {
    $this->company = Company::factory()->create();
    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    ['plaintext' => $plain, 'key' => $this->apiKey] = CompanyApiKey::mint($this->company, 'Storefront sync', $owner->id);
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

// ---- Memory ----------------------------------------------------------------

it('holds a batch of list reads to a small multiple of the memory of one', function () {
    skipOpenApiValidation('the validator decodes every body it checks, which is the cost being measured here');

    // Fifty draft invoices of twenty lines: one page of them is a few hundred
    // kilobytes of JSON built from several megabytes of models.
    app()->instance('current_company', $this->company);
    $lines = [];
    for ($i = 0; $i < 20; $i++) {
        $lines[] = ['description' => "Line {$i} ".str_repeat('x', 40), 'quantity' => '1', 'unit_price_cents' => 100 + $i, 'account_id' => $this->income->id];
    }
    for ($i = 0; $i < 50; $i++) {
        app(SaveInvoice::class)->handle(['contact_id' => $this->customer->id, 'invoice_date' => '2026-05-20', 'due_date' => '2026-06-19', 'lines' => $lines]);
    }
    app()->forgetInstance('current_company');

    // The peak while the app answers. What the test does with the answer
    // afterwards (decoding it to look inside) is not the app's memory.
    $peakOf = function (Closure $send): array {
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $response = $send();

        return [memory_get_peak_usage() - $before, $response];
    };

    // Warm up first, so neither measurement pays for loading classes.
    $this->getJson('/api/v1/invoices?per_page=50', $this->h)->assertOk()->assertJsonCount(50, 'data');

    [$one, $alone] = $peakOf(fn () => $this->getJson('/api/v1/invoices?per_page=50', $this->h));
    [$twelve, $batch] = $peakOf(fn () => $this->postJson('/api/v1/batch', [
        'operations' => array_fill(0, 12, ['method' => 'GET', 'path' => '/invoices?per_page=50']),
    ], $this->h));

    $page = strlen($alone->assertOk()->getContent());
    $body = strlen($batch->assertOk()->getContent());

    expect(substr_count($batch->getContent(), '"status":200,"headers":{},"body":{"data":[{"id":'))->toBe(12);

    // Twelve pages come back...
    expect($body)->toBeGreaterThan(12 * $page)
        // ...for the memory of one read plus the text of the answer. Holding
        // each operation's response (the paginator and its models) to the end
        // costs a dozen times one read, and decoding every body more still.
        ->and($twelve)->toBeLessThan(3 * $one)
        ->and($twelve)->toBeLessThan($one + 3 * $body);
});

// ---- Time ------------------------------------------------------------------

/**
 * An operation that takes $seconds, by the clock a batch's budget is kept on.
 */
function batchOperationThatTakes(int $seconds): void
{
    Route::post('api/v1/takes-a-while', function () use ($seconds) {
        Carbon::setTestNow(now()->addSeconds($seconds));

        return response()->json(['data' => ['took' => $seconds]]);
    })->middleware(['api', 'auth.api_key']);
}

it('starts no operation once the time budget is spent, and answers for every one', function () {
    skipOpenApiValidation('a throwaway route that is not in the spec');
    $this->freezeSecond();
    batchOperationThatTakes(21);

    $create = fn (string $name) => ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => $name], 'idempotency_key' => "create-{$name}"];

    $response = $this->postJson('/api/v1/batch', ['operations' => [
        $create('Before'),
        ['method' => 'POST', 'path' => '/takes-a-while'],
        $create('After'),
        ['method' => 'GET', 'path' => '/customers'],
    ]], $this->h)->assertOk();

    $notRun = 'This operation was not run: the batch had been running for 20 seconds, and starts no more after that. Nothing was changed by it. Send it again in another batch.';

    // The operation that overran was finished; the two after it never started.
    expect($response->json('data.*.status'))->toBe([201, 200, 503, 503])
        ->and($response->json('data.2'))->toBe([
            'status' => 503,
            'headers' => ['Retry-After' => '1'],
            'body' => [
                'type' => ProblemResponse::typeUri(ProblemType::OperationNotRun),
                'title' => 'Operation not run',
                'status' => 503,
                'detail' => $notRun,
                'message' => $notRun,
            ],
        ])
        ->and($response->json('data.3'))->toBe($response->json('data.2'))
        ->and(Contact::query()->withoutGlobalScopes()->where('display_name', 'After')->exists())->toBeFalse();

    // Four were drawn from the key's allowance and two did not run: they are given back.
    $response->assertHeader('RateLimit', '"key";r=59, "operations";r=598');

    // Sent again, the ones left run; the one that ran is replayed, not repeated.
    $again = $this->postJson('/api/v1/batch', ['operations' => [$create('Before'), $create('After')]], $this->h)->assertOk();

    expect($again->json('data.*.status'))->toBe([201, 201])
        ->and($again->json('data.0.headers.Idempotent-Replayed'))->toBe('true')
        ->and($again->json('data.1.headers'))->not->toHaveKey('Idempotent-Replayed')
        ->and(Contact::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->whereIn('display_name', ['Before', 'After'])->count())->toBe(2);
});

it('takes the time budget from configuration, and always runs the first operation', function () {
    skipOpenApiValidation('a throwaway route that is not in the spec');
    $this->freezeSecond();
    batchOperationThatTakes(6);

    $slow = ['method' => 'POST', 'path' => '/takes-a-while'];

    // Twenty seconds by default: three operations of six seconds fit, with two to spare for a fourth to start.
    expect($this->postJson('/api/v1/batch', ['operations' => array_fill(0, 5, $slow)], $this->h)->json('data.*.status'))->toBe([200, 200, 200, 200, 503]);

    config(['api.batch.time_budget_seconds' => 10]);

    expect($this->postJson('/api/v1/batch', ['operations' => array_fill(0, 5, $slow)], $this->h)->json('data.*.status'))->toBe([200, 200, 503, 503, 503]);

    // Never less than a second, so a batch always gets somewhere.
    config(['api.batch.time_budget_seconds' => 0]);

    $shortest = $this->postJson('/api/v1/batch', ['operations' => array_fill(0, 3, $slow)], $this->h);

    expect($shortest->json('data.*.status'))->toBe([200, 503, 503])
        ->and($shortest->json('data.1.body.detail'))->toStartWith('This operation was not run: the batch had been running for 1 second, and');
});

// ---- The size of the answer -----------------------------------------------------

/**
 * Draft invoices with a memo of 64,000 bytes, the most MySQL's column holds:
 * 'é' is two bytes there and six as JSON, so each is about 190 KB in a list.
 */
function batchInvoicesWithLongMemos(int $count, int $characters = 32000): void
{
    for ($i = 0; $i < $count; $i++) {
        DB::table('invoices')->insert([
            'company_id' => test()->company->id,
            'contact_id' => test()->customer->id,
            'invoice_no' => "LONG-{$i}",
            'invoice_date' => '2026-05-20',
            'due_date' => '2026-05-20',
            'status' => InvoiceStatus::Draft->value,
            'memo' => str_repeat('é', $characters),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

/**
 * @return array<string, mixed>
 */
function batchCreateCustomer(string $name): array
{
    return ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => $name], 'idempotency_key' => "create-{$name}"];
}

/**
 * An invoice whose answer is over a megabyte: 200 lines of 1,000 characters.
 *
 * @return array<string, mixed>
 */
function batchLargeInvoice(): array
{
    return ['method' => 'POST', 'path' => '/invoices', 'idempotency_key' => 'large-invoice', 'body' => [
        'contact_id' => test()->customer->id,
        'invoice_date' => '2026-05-20',
        'lines' => array_fill(0, 200, ['quantity' => '1', 'unit_price_cents' => 100, 'account_id' => test()->income->id, 'description' => str_repeat('é', 1000)]),
    ]];
}

function batchCustomerExists(string $name): bool
{
    return Contact::query()->withoutGlobalScopes()->where('company_id', test()->company->id)->where('display_name', $name)->exists();
}

it('starts no operation once the answers reach the response budget, and reports every one that ran in full', function () {
    skipOpenApiValidation('the validator decodes megabytes of answers; the entries are asserted here');
    $this->freezeSecond();
    config(['api.batch.response_budget_mb' => 1]);
    batchInvoicesWithLongMemos(4);

    // About three quarters of a megabyte: the second one passes the budget.
    $page = ['method' => 'GET', 'path' => '/invoices?per_page=4'];
    $alone = $this->getJson('/api/v1/invoices?per_page=4', $this->h)->assertOk()->getContent();
    expect(strlen($alone))->toBeGreaterThan(700 * 1024)->toBeLessThan(1024 * 1024);

    $operations = [batchCreateCustomer('Before'), $page, $page, batchCreateCustomer('After'), $page];
    $response = $this->postJson('/api/v1/batch', ['operations' => $operations], $this->h)->assertOk();

    $notRun = 'This operation was not run: the answers to the operations before it had reached 1 MB, and the batch starts no more after that. Nothing was changed by it. Send it again in another batch, without the operations that ran.';

    expect($response->json('data.*.status'))->toBe([201, 200, 200, 503, 503])
        ->and(substr_count($response->getContent(), '"body":'.$alone))->toBe(2)
        ->and($response->json('data.3'))->toBe([
            'status' => 503,
            'headers' => ['Retry-After' => '1'],
            'body' => [
                'type' => ProblemResponse::typeUri(ProblemType::OperationNotRun),
                'title' => 'Operation not run',
                'status' => 503,
                'detail' => $notRun,
                'message' => $notRun,
            ],
        ])
        ->and($response->json('data.4'))->toBe($response->json('data.3'))
        ->and(batchCustomerExists('Before'))->toBeTrue()
        ->and(batchCustomerExists('After'))->toBeFalse();

    // The two that did not run are given back to the key's allowance.
    $response->assertHeader('RateLimit', '"key";r=58, "operations";r=597');

    // Sent again whole, the batch fills up at the same place: nothing runs
    // twice, and nothing more runs. Sent without the ones that ran, the rest do.
    $whole = $this->postJson('/api/v1/batch', ['operations' => $operations], $this->h)->assertOk();

    expect($whole->json('data.*.status'))->toBe([201, 200, 200, 503, 503])
        ->and($whole->json('data.0.headers.Idempotent-Replayed'))->toBe('true')
        ->and(batchCustomerExists('After'))->toBeFalse();

    $rest = $this->postJson('/api/v1/batch', ['operations' => array_slice($operations, 3)], $this->h)->assertOk();

    expect($rest->json('data.*.status'))->toBe([201, 200])
        ->and(batchCustomerExists('After'))->toBeTrue();
});

it('answers a read larger than the whole budget with a problem, wherever it comes, and runs the rest', function () {
    skipOpenApiValidation('the validator decodes megabytes of answers; the entries are asserted here');
    $this->freezeSecond();
    config(['api.batch.response_budget_mb' => 1]);
    batchInvoicesWithLongMemos(6);

    $tooLarge = ['method' => 'GET', 'path' => '/invoices?per_page=6'];
    $fits = ['method' => 'GET', 'path' => '/invoices?per_page=4'];

    $response = $this->postJson('/api/v1/batch', ['operations' => [
        $tooLarge, batchCreateCustomer('Between'), $fits, $tooLarge, ['method' => 'GET', 'path' => '/payment-terms?per_page=1'],
    ]], $this->h)->assertOk();

    $detail = 'The answer to this operation is over the 1 MB a batch can hold, so it is left out. Send it as a request of its own, or ask for less at a time (per_page).';

    // First, or with three quarters of the room taken: the same entry, and
    // the operations after it are run, since it took no room from them.
    expect($response->json('data.*.status'))->toBe([422, 201, 200, 422, 200])
        ->and($response->json('data.0'))->toBe([
            'status' => 422,
            'headers' => [],
            'body' => [
                'type' => ProblemResponse::typeUri(ProblemType::ResponseTooLarge),
                'title' => 'Response too large',
                'status' => 422,
                'detail' => $detail,
                'message' => $detail,
            ],
        ])
        ->and($response->json('data.3'))->toBe($response->json('data.0'))
        ->and(batchCustomerExists('Between'))->toBeTrue();

    // Every operation ran, so every one counts; and on its own the read answers in full.
    $response->assertHeader('RateLimit', '"key";r=59, "operations";r=595');
    $this->getJson('/api/v1/invoices?per_page=6', $this->h)->assertOk()->assertJsonCount(6, 'data');
});

it('reports a write whose answer is too large with its own status and headers, and the id', function () {
    skipOpenApiValidation('the validator decodes megabytes of answers; the entries are asserted here');
    $this->freezeSecond();
    config(['api.batch.response_budget_mb' => 1]);

    // The request that creates it is over a megabyte too, as \u00e9 escapes.
    config(['api.batch.max_request_kb' => 2048]);

    $write = batchLargeInvoice();
    $first = $this->postJson('/api/v1/batch', ['operations' => [$write, batchCreateCustomer('After')]], $this->h)->assertOk();
    $invoice = Invoice::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->sole();

    // A success, shaped like one: no problem that could pass for a failure.
    expect($first->json('data.*.status'))->toBe([201, 201])
        ->and($first->json('data.0.headers'))->toBe(['ETag' => "\"{$invoice->row_version}\""])
        ->and($first->json('data.0.body'))->toBe([
            'data' => ['id' => $invoice->id],
            'meta' => [
                'response_too_large' => true,
                'message' => 'This operation went through, but its answer is over the 1 MB a batch can hold, so it is left out. Don\'t send the operation again as a new one: read the record in a request of its own.',
            ],
        ]);

    // Replayed in another batch, in another place: the same entry, marked.
    $again = $this->postJson('/api/v1/batch', ['operations' => [['method' => 'GET', 'path' => '/payment-terms'], $write]], $this->h)->assertOk();

    expect($again->json('data.1.status'))->toBe(201)
        ->and($again->json('data.1.body'))->toBe($first->json('data.0.body'))
        ->and($again->json('data.1.headers'))->toEqualCanonicalizing(['ETag' => "\"{$invoice->row_version}\"", 'Idempotent-Replayed' => 'true']);

    // Replayed on its own: the whole stored answer, which was never cut down.
    $alone = $this->postJson('/api/v1/invoices', $write['body'], $this->h + ['Idempotency-Key' => 'large-invoice'])
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.id', $invoice->id)
        ->assertJsonCount(200, 'data.lines');

    expect(strlen($alone->getContent()))->toBeGreaterThan(1024 * 1024)
        ->and(Invoice::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(1);
});

it('keeps the status of a refusal whose list of errors is too large', function () {
    skipOpenApiValidation('the validator decodes megabytes of answers; the entries are asserted here');
    $this->freezeSecond();
    config(['api.batch.response_budget_mb' => 1]);

    // A list over its cap is refused with one error (CappedListRulesTest), so this takes a route of its own.
    Route::post('api/v1/finds-fault', fn () => ProblemResponse::make(ProblemType::ValidationFailed, 'Nothing about this is right.', [
        'errors' => array_fill_keys(array_map(fn (int $i): string => "field_{$i}", range(1, 9000)), [str_repeat('x', 120)]),
    ]))->middleware(['api', 'auth.api_key', 'api.idempotency']);

    $refused = ['method' => 'POST', 'path' => '/finds-fault', 'idempotency_key' => 'too-many-errors'];
    $response = $this->postJson('/api/v1/batch', ['operations' => [$refused, batchCreateCustomer('After'), $refused]], $this->h)->assertOk();

    $detail = 'This operation answered 422. The rest of what it answered is over the 1 MB a batch can hold, so it is left out. Send the operation as a request of its own to read it.';
    $body = ['type' => ProblemResponse::typeUri(ProblemType::ResponseTooLarge), 'title' => 'Response too large', 'status' => 422, 'detail' => $detail, 'message' => $detail];

    expect($response->json('data.*.status'))->toBe([422, 201, 422])
        ->and($response->json('data.0'))->toBe(['status' => 422, 'headers' => [], 'body' => $body])
        ->and($response->json('data.2'))->toBe(['status' => 422, 'headers' => ['Idempotent-Replayed' => 'true'], 'body' => $body]);

    // On its own: the refusal itself, with its errors.
    $this->postJson('/api/v1/finds-fault', [], $this->h + ['Idempotency-Key' => 'too-many-errors'])
        ->assertUnprocessable()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::ValidationFailed))
        ->assertJsonCount(9000, 'errors');
});

it('gives a write too large to show a null record when its answer names none', function () {
    skipOpenApiValidation('a throwaway route that is not in the spec');
    config(['api.batch.response_budget_mb' => 1]);
    Route::post('api/v1/talks-too-much', fn () => response()->json(['data' => array_fill(0, 2000, str_repeat('x', 1000))]))->middleware(['api', 'auth.api_key']);

    $response = $this->postJson('/api/v1/batch', ['operations' => [['method' => 'POST', 'path' => '/talks-too-much']]], $this->h)->assertOk();

    expect($response->json('data.0.status'))->toBe(200)
        ->and($response->json('data.0.body.data'))->toBeNull()
        ->and($response->json('data.0.body.meta.response_too_large'))->toBeTrue();
});

it('has a response budget of 16 MB by default, and never less than one', function () {
    expect(BatchRunner::responseBudgetMegabytes())->toBe(16);

    config(['api.batch.response_budget_mb' => 0]);

    expect(BatchRunner::responseBudgetMegabytes())->toBe(1);
});

it('answers for every operation of a batch of huge reads without running out of memory', function (int $characters, array $statuses, int $megabytes) {
    skipOpenApiValidation('the validator decodes every body it checks, which is the cost being measured here');
    // The clock stands still, so only the size of the answers can stop the batch.
    $this->freezeSecond();
    batchInvoicesWithLongMemos(100, $characters);

    // Warm up first, so the measurement doesn't pay for loading classes.
    $this->getJson('/api/v1/invoices?per_page=1', $this->h)->assertOk();
    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();

    $response = $this->postJson('/api/v1/batch', [
        'operations' => [batchCreateCustomer('Written-first'), ...array_fill(0, 49, ['method' => 'GET', 'path' => '/invoices?per_page=100'])],
    ], $this->h);

    $peak = memory_get_peak_usage() - $before;

    // Fifty entries, the write's among them. Held to the end, these pages
    // would be hundreds of megabytes, and twice that to send.
    expect(array_count_values($response->assertOk()->json('data.*.status')))->toBe($statuses)
        ->and($response->json('data.0.status'))->toBe(201)
        ->and(batchCustomerExists('Written-first'))->toBeTrue()
        ->and(strlen($response->getContent()))->toBeLessThan($megabytes * 1024 * 1024)
        // PHP's own default memory_limit is 128 MB; the app takes some twenty of them.
        ->and($peak)->toBeLessThan(96 * 1024 * 1024);
})->with([
    'each too large for any batch (19 MB)' => [32000, [201 => 1, 422 => 49], 1],
    'the largest that fit, two to a reply (15.9 MB)' => [26500, [201 => 1, 200 => 2, 503 => 47], 32],
]);

it('runs a full batch of fifty ordinary creates well inside the budget', function () {
    // Not by the clock: a slow machine must not turn this into a test of the time budget.
    $this->freezeSecond();

    $invoice = fn (int $i): array => ['method' => 'POST', 'path' => '/invoices', 'idempotency_key' => "order-{$i}", 'body' => [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'memo' => "Order {$i}",
        'lines' => array_fill(0, 5, ['quantity' => '2', 'unit_price_cents' => 1999, 'account_id' => $this->income->id, 'description' => "A thing somebody bought in order {$i}"]),
    ]];

    $response = $this->postJson('/api/v1/batch', ['operations' => array_map($invoice, range(1, 50))], $this->h)->assertOk();

    expect($response->json('data.*.status'))->toBe(array_fill(0, 50, 201))
        ->and($response->json('data.*.body.data.memo'))->toBe(array_map(fn (int $i): string => "Order {$i}", range(1, 50)))
        ->and(collect($response->json('data.*.body.data.lines'))->map(fn (array $lines): int => count($lines))->unique()->all())->toBe([5])
        ->and(strlen($response->getContent()))->toBeLessThan(1024 * 1024)
        ->and(Invoice::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(50);
});

// ---- The size of the request ------------------------------------------------------

/**
 * A batch of one create, as JSON of exactly $bytes bytes.
 */
function batchJsonOf(int $bytes, string $name): string
{
    $json = json_encode(['operations' => [['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => $name, 'ignored' => '']]]]);

    return substr_replace($json, str_repeat('x', $bytes - strlen($json)), strrpos($json, '""') + 1, 0);
}

function sendBatchJson(string $json): TestResponse
{
    return test()->call('POST', '/api/v1/batch', server: test()->transformHeadersToServerVars(test()->h + ['Content-Type' => 'application/json', 'Accept' => 'application/json']), content: $json);
}

it('refuses a batch of more JSON than the limit before anything runs', function () {
    $this->freezeSecond();

    // 512 KB by default, to the byte.
    $fits = batchJsonOf(512 * 1024, 'Fits');
    $over = batchJsonOf(512 * 1024 + 1, 'Over');

    expect(strlen($fits))->toBe(512 * 1024)
        ->and(sendBatchJson($fits)->assertOk()->json('data.*.status'))->toBe([201]);

    $message = 'A batch can be at most 512 KB, and this one is 513 KB. Nothing was run. Split it into smaller batches.';
    $refused = sendBatchJson($over);

    assertApiProblem($refused, ProblemType::ValidationFailed, 422, $message, ['errors' => ['operations' => [$message]]]);

    // Nothing ran, and nothing was drawn from the operations allowance.
    expect(batchCustomerExists('Fits'))->toBeTrue()
        ->and(batchCustomerExists('Over'))->toBeFalse();
    $refused->assertHeader('RateLimit', '"key";r=58');
});

it('takes the size of the request from configuration, and measures one that isn\'t JSON too', function () {
    skipOpenApiValidation('a batch sent as a form, which the spec does not describe');
    config(['api.batch.max_request_kb' => 2]);

    expect(sendBatchJson(batchJsonOf(2048, 'Fits'))->assertOk()->json('data.*.status'))->toBe([201]);
    sendBatchJson(batchJsonOf(2049, 'Over'))->assertUnprocessable()->assertJsonPath('detail', 'A batch can be at most 2 KB, and this one is 3 KB. Nothing was run. Split it into smaller batches.');

    // PHP reads a multipart form itself and leaves no content behind: only its length says how long it was.
    $this->call('POST', '/api/v1/batch', ['operations' => [['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Form']]]], server: $this->transformHeadersToServerVars($this->h + ['Content-Type' => 'multipart/form-data; boundary=x', 'Accept' => 'application/json']) + ['CONTENT_LENGTH' => '4096'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.operations.0', 'A batch can be at most 2 KB, and this one is 4 KB. Nothing was run. Split it into smaller batches.');

    // Never less than a kilobyte, so that a batch can be sent at all.
    config(['api.batch.max_request_kb' => 0]);
    expect(sendBatchJson(batchJsonOf(1024, 'Smallest'))->assertOk()->json('data.*.status'))->toBe([201])
        ->and(batchCustomerExists('Over'))->toBeFalse()
        ->and(batchCustomerExists('Form'))->toBeFalse();
});

it('keeps the densest JSON a batch may hold within the memory PHP has', function () {
    $this->freezeSecond();

    // Lists of one number: four bytes each, and some two hundred once parsed.
    $json = json_encode(['operations' => [
        batchCreateCustomer('Before'),
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Dense', 'ignored' => '@']],
        batchCreateCustomer('After'),
    ]]);
    $dense = str_replace('"@"', '['.implode(',', array_fill(0, intdiv(512 * 1024 - strlen($json) - 10, 4), '[1]')).']', $json);

    // Warm up first, so the measurement doesn't pay for loading classes.
    sendBatchJson($json)->assertOk();
    unset($json);
    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();

    $response = sendBatchJson($dense);
    $peak = memory_get_peak_usage() - $before;

    // While an operation runs, on top of the app itself; memory_limit may be 256 MB.
    expect($response->assertOk()->json('data.*.status'))->toBe([201, 201, 201])
        ->and($peak)->toBeLessThan(190 * 1024 * 1024);
});

it('lets go of what an operation sent before the reply is built', function () {
    $sent = [];
    $this->app->afterResolving(StoreContactRequest::class, function (StoreContactRequest $request) use (&$sent): void {
        $sent[] = WeakReference::create($request);
    });

    // PHP may look for cycles by itself at any moment; only the batch's own look counts here.
    gc_disable();

    try {
        sendBatchJson(json_encode(['operations' => [batchCreateCustomer('One'), batchCreateCustomer('Two')]]))->assertOk();

        expect($sent)->toHaveCount(2)
            ->and(array_filter($sent, fn (WeakReference $request): bool => $request->get() !== null))->toBe([]);
    } finally {
        gc_enable();
    }
});

// ---- The operations allowance ------------------------------------------------

it('neither loses nor gains operations when the minute ends under a refusal', function () {
    config(['api.batch.operations_per_minute' => 5]);

    // The refusal adds its operations and takes them back. This limiter lets
    // the minute end between the two, when it is armed.
    $limiter = new class(app('cache')->store()) extends RateLimiter
    {
        public bool $minuteEndsBeforeTheTakeBack = false;

        public function decrement($key, $decaySeconds = 60, $amount = 1)
        {
            if ($this->minuteEndsBeforeTheTakeBack) {
                $this->minuteEndsBeforeTheTakeBack = false;
                Carbon::setTestNow(now()->addSeconds(61));
            }

            return parent::decrement($key, $decaySeconds, $amount);
        }
    };

    $this->freezeSecond();
    $allowance = new BatchAllowance($limiter);

    expect($allowance->draw($this->apiKey, 3, new Request))->toBe(['limit' => 5, 'remaining' => 2, 'retry_after' => null]);

    // Three more don't fit this minute. But by the time they are taken back
    // it is the next minute, which has room: they are drawn from that one,
    // rather than leaving it three below zero and the caller told to wait
    // sixty seconds for a window that has just opened.
    $limiter->minuteEndsBeforeTheTakeBack = true;

    expect($allowance->draw($this->apiKey, 3, new Request))->toBe(['limit' => 5, 'remaining' => 2, 'retry_after' => null]);

    // The new minute allows five in all, no more: two are left.
    expect($allowance->draw($this->apiKey, 3, new Request))->toMatchArray(['remaining' => 2, 'retry_after' => 60])
        ->and($allowance->draw($this->apiKey, 2, new Request))->toBe(['limit' => 5, 'remaining' => 0, 'retry_after' => null])
        ->and($allowance->draw($this->apiKey, 1, new Request))->toMatchArray(['remaining' => 0, 'retry_after' => 60]);
});

it('gives back only what is still in the minute it was drawn from', function () {
    config(['api.batch.operations_per_minute' => 10]);
    $this->freezeSecond();

    $allowance = app(BatchAllowance::class);
    $request = new Request;

    $allowance->draw($this->apiKey, 8, $request);
    $allowance->giveBack($this->apiKey, 3, $request);

    // The batch's response reports what is left after the give-back.
    expect($request->attributes->get(BatchAllowance::ATTRIBUTE))->toBe(['limit' => 10, 'remaining' => 5, 'retry_after' => null]);

    // Drawn in a minute that has ended since: there is nothing left to give
    // back, and the new minute must not start with more than its ten.
    $this->travel(61)->seconds();
    $allowance->giveBack($this->apiKey, 5, $request);

    expect($request->attributes->get(BatchAllowance::ATTRIBUTE))->toBe(['limit' => 10, 'remaining' => 10, 'retry_after' => null])
        ->and($allowance->draw($this->apiKey, 10, new Request))->toBe(['limit' => 10, 'remaining' => 0, 'retry_after' => null])
        ->and($allowance->draw($this->apiKey, 1, new Request)['retry_after'])->not->toBeNull();

    // Nothing to give back is nothing done.
    $untouched = new Request;
    $allowance->giveBack($this->apiKey, 0, $untouched);

    expect($untouched->attributes->has(BatchAllowance::ATTRIBUTE))->toBeFalse();
});
