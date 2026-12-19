<?php

use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\User;
use App\Support\Api\Batch\BatchAllowance;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| What a batch may cost: memory, time, and the key's operations allowance
|--------------------------------------------------------------------------
| A batch is fifty requests in one process. It must not hold fifty responses
| at once, run past the point where PHP or a proxy cuts it off and leaves the
| client guessing, or let the allowance drift when a minute ends under it.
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
