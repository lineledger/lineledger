<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\Validation\CappedListValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Fluent;

/*
|--------------------------------------------------------------------------
| A list over its cap is refused before its items are looked at
|--------------------------------------------------------------------------
| Laravel writes out a rule like lines.*.account_id once per line sent before
| it counts the lines, so a short request with a very long list could use more
| memory than PHP has, alone or in a batch whose earlier operations were
| already saved. CappedListValidator counts first, by the list's own `max`.
|
| The first two tests are the guard: they read the rules of every API request,
| so a new one that checks the items of a list has to give the list a cap (or
| a reason here), and the cap has to be one the validator can read.
*/

/**
 * Lists with rules for their items and no cap, and why that is safe.
 *
 * @var array<string, string>
 */
const UNCAPPED_API_LISTS = [
    'StoreTaxReturnRequest.excluded_journal_line_ids' => 'Ids with one cheap rule each (50,000 take 36 MB); a period can have thousands of lines, and v1 never limited how many are left off.',
    'StoreTaxReturnRequest.outside_scheme_journal_line_ids' => 'As excluded_journal_line_ids.',
    'UpdateTaxReturnRequest.excluded_journal_line_ids' => 'As excluded_journal_line_ids.',
    'UpdateTaxReturnRequest.outside_scheme_journal_line_ids' => 'As excluded_journal_line_ids.',
];

beforeEach(function () {
    $this->company = Company::factory()->create();
    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $this->h = ['Authorization' => 'Bearer '.CompanyApiKey::mint($this->company, 'Sync', $owner->id)['plaintext']];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * The rules of every request class of the API.
 *
 * @return array<string, array<string, mixed>> by class basename
 */
function apiRequestRules(): array
{
    $rules = [];

    foreach (File::files(app_path('Http/Requests/Api/V1')) as $file) {
        $class = 'App\\Http\\Requests\\Api\\V1\\'.$file->getBasename('.php');

        if (! is_subclass_of($class, FormRequest::class)) {
            continue;
        }

        // A validator of its own could be one that doesn't count first.
        expect(method_exists($class, 'validator'))->toBeFalse("{$class} builds its own validator: use rules() instead.");

        // An update's rules read the record in the address.
        $request = $class::create('/api/v1/anything', 'POST');
        $request->setContainer(app());
        $request->setRouteResolver(fn () => new class
        {
            public function parameter(string $name, mixed $default = null): Fluent
            {
                return new Fluent(['id' => 1]);
            }
        });

        $rules[class_basename($class)] = app()->call([$request, 'rules']);
    }

    return $rules;
}

/**
 * The lists whose items $rules look at: `lines` for `lines.*.account_id`.
 *
 * @param  array<string, mixed>  $rules
 * @return list<string>
 */
function listsWithItemRules(array $rules): array
{
    $lists = [];

    foreach (array_keys($rules) as $attribute) {
        for ($at = strpos($attribute, '.*'); $at !== false; $at = strpos($attribute, '.*', $at + 2)) {
            $lists[] = substr($attribute, 0, $at);
        }
    }

    return array_values(array_unique($lists));
}

it('gives every list whose items an API request checks a cap', function () {
    $requests = apiRequestRules();
    $uncapped = [];
    $capped = 0;

    foreach ($requests as $name => $rules) {
        foreach (listsWithItemRules($rules) as $list) {
            if (CappedListValidator::capOf($rules[$list] ?? null) === null) {
                $uncapped[] = "{$name}.{$list}";
            } else {
                $capped++;
            }
        }
    }

    sort($uncapped);

    // A new name here: add max:N to the list's rules, next to 'array'.
    expect($uncapped)->toBe(array_keys(UNCAPPED_API_LISTS))
        ->and(count($requests))->toBeGreaterThan(50)
        ->and($capped)->toBeGreaterThan(25);
});

it('refuses each of those lists by its cap alone, whatever is in it', function () {
    foreach (apiRequestRules() as $name => $rules) {
        foreach (listsWithItemRules($rules) as $list) {
            $cap = CappedListValidator::capOf($rules[$list] ?? null);

            if ($cap === null) {
                continue;
            }

            $data = [];
            Arr::set($data, str_replace('*', '0', $list), array_fill(0, $cap + 1, []));

            $validator = Validator::make($data, $rules);
            $inside = array_filter(array_keys($validator->getRules()), fn (string $attribute): bool => str_starts_with($attribute, str_replace('*', '0', $list).'.'));

            expect($validator)->toBeInstanceOf(CappedListValidator::class)
                ->and($inside)->toBe([], "{$name} writes out rules for the items of {$list}")
                ->and($validator->errors()->get(str_replace('*', '0', $list)))->toBe([
                    trans('validation.max.array', ['attribute' => str_replace('_', ' ', $list), 'max' => $cap]),
                ], "{$name}.{$list}");
        }
    }
});

it('validates items only in request classes, where the guard above sees them', function () {
    foreach (File::allFiles(app_path('Http/Controllers/Api')) as $file) {
        expect(preg_match('/[\'"][\w.]+\.\*(\.[\w.*]+)?[\'"]\s*=>/', $file->getContents()))->toBe(0, $file->getRelativePathname().' validates the items of a list: move its rules to a request class.');
    }
});

dataset('lists over their cap', [
    'journal entry lines' => ['/journal-entries', fn (): array => ['entry_date' => '2026-05-20'], 'lines', 1000],
    'invoice lines' => ['/invoices', fn (): array => ['contact_id' => test()->customer->id, 'invoice_date' => '2026-05-20'], 'lines', 1000],
    'sales order lines, read before they are validated' => ['/sales-orders', fn (): array => ['contact_id' => test()->customer->id, 'order_date' => '2026-05-20'], 'lines', 1000],
    'sales receipt lines' => ['/sales-receipts', fn (): array => [], 'lines', 1000],
    'payment applications' => ['/receipts', fn (): array => [], 'applications', 1000],
    'tax return adjustments' => ['/tax-returns', fn (): array => ['period_start' => '2026-01-01', 'period_end' => '2026-03-31'], 'adjustments', 1000],
    'webhook events' => ['/webhook-endpoints', fn (): array => [], 'events', 200],
]);

it('answers a list over its cap with that one error, alone and in a batch', function (string $path, Closure $body, string $list, int $cap) {
    skipOpenApiValidation('requests that break the spec on purpose');
    app()->forgetInstance('current_company');

    $body = $body() + [$list => array_fill(0, $cap + 1, ['description' => 'x'])];
    $message = "The {$list} field must not have more than {$cap} items.";

    $alone = $this->postJson("/api/v1{$path}", $body, $this->h)->assertUnprocessable();

    expect($alone->json('errors')[$list])->toBe([$message])
        ->and(array_filter(array_keys($alone->json('errors')), fn (string $field): bool => str_starts_with($field, $list.'.')))->toBe([]);

    $batch = $this->postJson('/api/v1/batch', ['operations' => [
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Before']],
        ['method' => 'POST', 'path' => $path, 'body' => $body],
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'After']],
    ]], $this->h)->assertOk();

    expect($batch->json('data.*.status'))->toBe([201, 422, 201])
        ->and($batch->json('data.1.body'))->toBe($alone->json());
})->with('lists over their cap');

it('keeps the field, the message and the status a list over its cap has always had', function () {
    skipOpenApiValidation('requests that break the spec on purpose');
    app()->forgetInstance('current_company');

    $this->postJson('/api/v1/journal-entries', ['entry_date' => '2026-05-20', 'lines' => array_fill(0, 1001, [])], $this->h)
        ->assertUnprocessable()
        ->assertJsonPath('detail', 'The lines field must not have more than 1000 items.')
        ->assertJsonPath('errors', ['lines' => ['The lines field must not have more than 1000 items.']]);
});

it('refuses fifty thousand lines without the memory to check them', function () {
    skipOpenApiValidation('requests that break the spec on purpose');
    app()->forgetInstance('current_company');

    $send = fn (int $lines) => $this->postJson('/api/v1/batch', ['operations' => [
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => "Before {$lines}"]],
        ['method' => 'POST', 'path' => '/journal-entries', 'body' => ['entry_date' => '2026-05-20', 'lines' => array_fill(0, $lines, (object) [])]],
    ]], $this->h);

    // Warm up first, so the measurement doesn't pay for loading classes.
    $send(1001)->assertOk();
    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();

    $response = $send(50000);
    $peak = memory_get_peak_usage() - $before;

    // Writing out the rules for every line took some 390 MB.
    expect($response->assertOk()->json('data.*.status'))->toBe([201, 422])
        ->and($peak)->toBeLessThan(64 * 1024 * 1024);
});

it('still checks every item of a list at its cap', function () {
    skipOpenApiValidation('requests that break the spec on purpose');
    app()->forgetInstance('current_company');

    $lines = [
        ...array_fill(0, 500, ['account_id' => $this->income->id, 'debit_cents' => 100, 'credit_cents' => 0]),
        ...array_fill(0, 500, ['account_id' => $this->income->id, 'debit_cents' => 0, 'credit_cents' => 100]),
    ];
    $broken = $lines;
    $broken[999]['account_id'] = 0;

    $this->postJson('/api/v1/journal-entries', ['entry_date' => '2026-05-20', 'lines' => $broken], $this->h)
        ->assertUnprocessable()
        ->assertJsonPath('errors', ['lines.999.account_id' => ['The selected lines.999.account_id is invalid.']]);

    $this->postJson('/api/v1/journal-entries', ['entry_date' => '2026-05-20', 'lines' => $lines], $this->h)
        ->assertCreated()
        ->assertJsonCount(1000, 'data.lines');

    expect(JournalEntry::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(1);
});
