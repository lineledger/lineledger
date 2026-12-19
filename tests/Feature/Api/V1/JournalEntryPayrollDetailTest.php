<?php

use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\CompanyRole;
use App\Http\Middleware\EnsureApiPermission;
use App\Http\Middleware\RefuseHiddenPayrollEntries;
use App\Http\Middleware\RejectEditLockedRecords;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\PayrollCheque;
use App\Models\PayrollRemittance;
use App\Models\PayRun;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\Posting\JournalPoster;
use App\Support\Access\Grant;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/**
 * Payroll journal entries over the REST API follow the web journal's rule
 * (PayrollDetail): a key whose creator can't open pay runs lists them as
 * "Payroll" with their totals, and nothing that names an employee or a line's
 * amount; opening or changing one is refused. Everyone else sees them as before.
 */
beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->wages = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $this->employee = Contact::factory()->create(['display_name' => 'Jane Employee', 'is_employee' => true]);

    // Full on the journal, payroll not at all.
    $this->bookkeeper = grantedMember($this->company, [Activity::Journal->value => Grant::full()]);
    $this->payrollClerk = grantedMember($this->company, [Activity::Journal->value => Grant::full(), Activity::PayRuns->value => Grant::full()]);
    $this->owner = User::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);

    $this->run = payrollApiEntry('JE-000101', PayRun::class, 'Payroll PR-0007', [
        [$this->wages, 500_000, 0, 'Wages', $this->employee],
        [$this->bank, 0, 377_123, 'Net pay', $this->employee],
        [$this->bank, 0, 122_877, 'Income tax payable', null],
    ]);
    $this->cheque = payrollApiEntry('JE-000102', PayrollCheque::class, 'Payroll cheque 7 — Jane Employee', [
        [$this->wages, 377_123, 0, 'Net pay', $this->employee],
        [$this->bank, 0, 377_123, 'Payroll cheque 7 — Jane Employee', $this->employee],
    ]);
    $this->remittance = payrollApiEntry('JE-000103', PayrollRemittance::class, 'Payroll remittance, Jane Employee quarter', [
        [$this->wages, 122_877, 0, 'Income tax', null],
        [$this->bank, 0, 122_877, 'Payroll remittance', null],
    ]);
    // Voiding the cheque copies its memos and employee onto an entry with no source of its own.
    $this->reversal = app(JournalPoster::class)->void($this->cheque, null, 'Void of payroll cheque 7 — Jane Employee');
    $this->manual = payrollApiEntry('JE-000200', null, 'Gift for Jane Employee', [
        [$this->wages, 5_000, 0, 'Gift', $this->employee],
        [$this->bank, 0, 5_000, 'Gift', null],
    ]);

    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * @param  list<array{0: Account, 1: int, 2: int, 3: string, 4: ?Contact}>  $lines
 */
function payrollApiEntry(string $entryNo, ?string $source, string $memo, array $lines, array $attributes = []): JournalEntry
{
    $entry = JournalEntry::create([
        'entry_no' => $entryNo,
        'entry_date' => '2026-05-20',
        'memo' => $memo,
        'source_type' => $source,
        'source_id' => $source === null ? null : 1,
        'is_posted' => true,
        'posted_at' => now(),
        ...$attributes,
    ]);

    foreach ($lines as $order => [$account, $debit, $credit, $lineMemo, $contact]) {
        JournalLine::create([
            'journal_entry_id' => $entry->id,
            'account_id' => $account->id,
            'contact_id' => $contact?->id,
            'debit_cents' => $debit,
            'credit_cents' => $credit,
            'memo' => $lineMemo,
            'line_order' => $order,
        ]);
    }

    return $entry->load('lines');
}

/**
 * Call the API with a key $creator made (null: a key with no recorded creator).
 */
function payrollApiCall(?User $creator, string $method, string $path, array $data = []): TestResponse
{
    $token = CompanyApiKey::mint(test()->company, 'Ledger sync', $creator?->id)['plaintext'];

    return test()->withToken($token)->json($method, '/api/v1'.$path, $data);
}

/** The payroll entries and the reversal, by id. */
function payrollApiHiddenIds(): array
{
    return [test()->run->id, test()->cheque->id, test()->remittance->id, test()->reversal->id];
}

/**
 * The whole answer for an entry the key can't see into: nothing in it depends
 * on the entry.
 *
 * @return array{type: string, title: string, status: int, detail: string, message: string}
 */
function hiddenPayrollEntryProblem(): array
{
    $detail = 'This is a payroll entry, and the person who created this API key can\'t open pay runs in the organization.';

    return [
        'type' => url('/docs/api/problems/insufficient-permission'),
        'title' => 'Insufficient permission',
        'status' => 403,
        'detail' => $detail,
        'message' => $detail,
    ];
}

it('lists payroll entries and their reversals as "Payroll", with totals and no lines', function () {
    $response = payrollApiCall($this->bookkeeper, 'GET', '/journal-entries')->assertOk()->assertJsonPath('meta.total', 5);
    $rows = collect($response->json('data'))->keyBy('id');

    foreach (payrollApiHiddenIds() as $id) {
        expect($rows[$id])
            ->memo->toBe('Payroll')
            ->lines->toBe([])
            ->reversed_by_entry_id->toBeNull()
            ->reverses_entry_id->toBeNull();
    }

    // What isn't detail stays: number, date, status and totals that balance.
    expect($rows[$this->run->id])
        ->entry_no->toBe('JE-000101')
        ->entry_date->toBe('2026-05-20')
        ->status->toBe('posted')
        ->total_debits_cents->toBe(500_000)
        ->total_credits_cents->toBe(500_000)
        ->and($rows[$this->cheque->id]['status'])->toBe('void')
        ->and($rows[$this->reversal->id]['total_debits_cents'])->toBe(377_123)
        ->and($rows->sum('total_debits_cents'))->toBe(500_000 + 377_123 + 122_877 + 377_123 + 5_000)
        ->and($rows->sum('total_credits_cents'))->toBe($rows->sum('total_debits_cents'));

    // Not a line's amount, an employee's id or a source anywhere in what was withheld.
    $hidden = (string) json_encode($rows->only(payrollApiHiddenIds())->values());
    expect($hidden)->not->toContain('Jane')->not->toContain('Net pay')->not->toContain('contact_id')->not->toContain('PayRun')->not->toContain('PR-0007');

    // An ordinary entry naming the same person is the caller's to read.
    expect($rows[$this->manual->id])->memo->toBe('Gift for Jane Employee')
        ->and($rows[$this->manual->id]['lines'][0])->contact_id->toBe($this->employee->id)->debit_cents->toBe(5_000);
});

it('withholds the metadata of a payroll entry too, in a list and in a batch', function () {
    foreach ([$this->run, $this->cheque, $this->manual] as $entry) {
        $entry->forceFill(['metadata' => ['paid_to' => 'Jane Employee']])->saveQuietly();
    }

    $list = payrollApiCall($this->bookkeeper, 'GET', '/journal-entries')->assertOk();
    $rows = collect($list->json('data'))->keyBy('id');

    expect($rows[$this->run->id]['metadata'])->toBe([])
        ->and($rows[$this->cheque->id]['metadata'])->toBe([])
        ->and($rows[$this->manual->id]['metadata'])->toBe(['paid_to' => 'Jane Employee'])
        // An object still, as everywhere else.
        ->and($list->getContent())->toContain('"metadata":{}')->not->toContain('"metadata":[]');

    $batch = payrollApiCall($this->bookkeeper, 'POST', '/batch', ['operations' => [['method' => 'GET', 'path' => '/journal-entries?search=JE-000101']]])->assertOk();
    expect($batch->getContent())->toContain('JE-000101')->not->toContain('Jane');

    // Someone who can open pay runs reads it as it was saved.
    $open = collect(payrollApiCall($this->payrollClerk, 'GET', '/journal-entries')->assertOk()->json('data'))->keyBy('id');
    expect($open[$this->run->id]['metadata'])->toBe(['paid_to' => 'Jane Employee']);
});

it('refuses to open a payroll entry or the reversal of one', function () {
    foreach (payrollApiHiddenIds() as $id) {
        $response = payrollApiCall($this->bookkeeper, 'GET', "/journal-entries/{$id}")->assertForbidden();

        expect($response->json())->toBe(hiddenPayrollEntryProblem());
    }

    payrollApiCall($this->bookkeeper, 'GET', "/journal-entries/{$this->manual->id}")->assertOk()->assertJsonPath('data.memo', 'Gift for Jane Employee');
});

it('does not let search confirm what a withheld memo says', function () {
    $found = fn (?User $creator, string $term): array => collect(payrollApiCall($creator, 'GET', '/journal-entries?search='.urlencode($term))->assertOk()->json('data'))->pluck('entry_no')->sort()->values()->all();

    expect($found($this->bookkeeper, 'Jane'))->toBe(['JE-000200'])
        ->and($found($this->bookkeeper, 'Payroll cheque 7'))->toBe([])
        ->and($found($this->bookkeeper, 'PR-0007'))->toBe([])
        ->and(payrollApiCall($this->bookkeeper, 'GET', '/journal-entries?search=Void+of')->json('meta.total'))->toBe(0)
        // The number is shown, so it still finds the entry, memo or not.
        ->and($found($this->bookkeeper, 'JE-000101'))->toBe(['JE-000101'])
        ->and($found($this->bookkeeper, $this->reversal->entry_no))->toBe([$this->reversal->entry_no])
        ->and($found($this->bookkeeper, 'JE-0001'))->toContain('JE-000101', 'JE-000102', 'JE-000103');

    foreach ([$this->payrollClerk, $this->owner, null] as $creator) {
        expect($found($creator, 'Jane'))->toBe(collect([$this->cheque, $this->remittance, $this->reversal, $this->manual])->pluck('entry_no')->sort()->values()->all())
            ->and($found($creator, 'PR-0007'))->toBe(['JE-000101']);
    }
});

it('keeps a withheld memo out of search when a date range and a sort narrow the list', function () {
    $query = http_build_query(['search' => 'Jane', 'from' => '2026-05-20', 'to' => '2026-05-20', 'sort' => 'entry_no', 'direction' => 'asc', 'per_page' => 1]);

    payrollApiCall($this->bookkeeper, 'GET', "/journal-entries?{$query}")->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.entry_no', 'JE-000200');
});

it('refuses every write on a payroll entry without saying what it is', function () {
    $payload = [
        'entry_date' => '2026-05-20',
        'memo' => 'Changed',
        'lines' => [
            ['account_id' => $this->wages->id, 'debit_cents' => 100, 'credit_cents' => 0],
            ['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 100],
        ],
    ];

    foreach (payrollApiHiddenIds() as $id) {
        foreach ([
            ['PATCH', '', $payload],
            ['PUT', '', []], // refused before the body is validated
            ['POST', '/post', []],
            ['POST', '/void', []],
            ['DELETE', '', []],
            ['DELETE', '?permanent=true', []],
        ] as [$method, $suffix, $body]) {
            $response = payrollApiCall($this->bookkeeper, $method, "/journal-entries/{$id}{$suffix}", $body);

            $response->assertForbidden();
            expect($response->json())->toBe(hiddenPayrollEntryProblem());
        }
    }

    expect(JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(5)
        ->and($this->run->fresh()->memo)->toBe('Payroll PR-0007')
        ->and($this->run->fresh()->voided_at)->toBeNull();
});

it('shows everything to a key whose creator can open pay runs, to the owner\'s and to one with no recorded creator', function (string $who) {
    $creator = ['clerk' => $this->payrollClerk, 'owner' => $this->owner, 'nobody' => null][$who];

    $rows = collect(payrollApiCall($creator, 'GET', '/journal-entries')->assertOk()->json('data'))->keyBy('id');

    expect($rows[$this->run->id])->memo->toBe('Payroll PR-0007')
        ->and($rows[$this->run->id]['lines'])->toHaveCount(3)
        ->and($rows[$this->run->id]['lines'][1])->memo->toBe('Net pay')->contact_id->toBe($this->employee->id)->credit_cents->toBe(377_123)
        ->and($rows[$this->cheque->id]['reversed_by_entry_id'])->toBe($this->reversal->id)
        ->and($rows[$this->reversal->id]['reverses_entry_id'])->toBe($this->cheque->id);

    payrollApiCall($creator, 'GET', "/journal-entries/{$this->cheque->id}")->assertOk()
        ->assertJsonPath('data.memo', 'Payroll cheque 7 — Jane Employee')
        ->assertJsonPath('data.lines.0.contact_id', $this->employee->id);

    // And a write still meets the rules it met before, not this one.
    payrollApiCall($creator, 'POST', "/journal-entries/{$this->run->id}/void")->assertStatus(422);
    payrollApiCall($creator, 'DELETE', "/journal-entries/{$this->run->id}?permanent=true")->assertStatus(409);
})->with(['clerk', 'owner', 'nobody']);

it('refuses a key whose creator has left the organization everything, as it does elsewhere', function () {
    $token = CompanyApiKey::mint($this->company, 'Ledger sync', $this->payrollClerk->id)['plaintext'];
    $this->company->memberships()->where('user_id', $this->payrollClerk->id)->delete();

    $this->withToken($token)->getJson('/api/v1/journal-entries')->assertForbidden();
    $this->withToken($token)->getJson("/api/v1/journal-entries/{$this->run->id}")->assertForbidden();
});

it('withholds the detail the moment its creator loses pay runs', function () {
    $token = CompanyApiKey::mint($this->company, 'Ledger sync', $this->payrollClerk->id)['plaintext'];
    $this->withToken($token)->getJson("/api/v1/journal-entries/{$this->run->id}")->assertOk();

    // Every grant on pay runs in the organization, the clerk's included.
    RolePermission::withoutGlobalScopes()->where('company_id', $this->company->id)->where('activity', Activity::PayRuns->value)->delete();

    $this->withToken($token)->getJson("/api/v1/journal-entries/{$this->run->id}")->assertForbidden();
});

it('withholds the reversal of a reversal, which releases before 1.5.0 could write', function () {
    app()->instance('current_company', $this->company);
    $again = payrollApiEntry('JE-000300', null, 'Reversal of the void, Jane Employee', [
        [$this->wages, 377_123, 0, 'Net pay', $this->employee],
        [$this->bank, 0, 377_123, 'Payroll cheque 7 — Jane Employee', $this->employee],
    ], ['reverses_entry_id' => $this->reversal->id]);
    app()->forgetInstance('current_company');

    $rows = collect(payrollApiCall($this->bookkeeper, 'GET', '/journal-entries')->assertOk()->json('data'))->keyBy('id');
    expect($rows[$again->id])->memo->toBe('Payroll')->lines->toBe([])->total_debits_cents->toBe(377_123);

    payrollApiCall($this->bookkeeper, 'GET', "/journal-entries/{$again->id}")->assertForbidden();
    payrollApiCall($this->bookkeeper, 'DELETE', "/journal-entries/{$again->id}")->assertForbidden();
    payrollApiCall($this->bookkeeper, 'GET', '/journal-entries?search=Reversal+of+the+void')->assertOk()->assertJsonPath('meta.total', 0);
    payrollApiCall($this->payrollClerk, 'GET', '/journal-entries?search=Reversal+of+the+void')->assertOk()->assertJsonPath('meta.total', 1);
});

it('carries no payroll detail on any other list, for a key that may read everything but pay runs', function () {
    $grants = collect(Activity::cases())->reject(fn (Activity $activity): bool => $activity === Activity::PayRuns)
        ->mapWithKeys(fn (Activity $activity): array => [$activity->value => Grant::full()])->all();
    app()->instance('current_company', $this->company);
    $member = grantedMember($this->company, $grants);
    app()->forgetInstance('current_company');

    $lists = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => str_starts_with((string) $route->getName(), 'api.v1.') && str_ends_with((string) $route->getName(), '.index'))
        ->map(fn (RoutingRoute $route): string => substr($route->uri(), strlen('api/v1')));

    expect($lists)->toContain('/journal-entries', '/cheques', '/employees', '/accounts', '/bank-reconciliations');

    foreach ($lists as $path) {
        $body = (string) payrollApiCall($member, 'GET', $path)->assertOk()->getContent();
        $carried = array_values(array_filter(['Payroll cheque 7', 'PR-0007', 'Net pay'], fn (string $detail): bool => str_contains($body, $detail)));

        expect($carried)->toBe([], "GET {$path} carries payroll detail.");
    }
});

it('still lists the reversal of an ordinary entry in full', function () {
    app()->instance('current_company', $this->company);
    $reversal = app(JournalPoster::class)->void($this->manual);
    app()->forgetInstance('current_company');

    payrollApiCall($this->bookkeeper, 'GET', "/journal-entries/{$reversal->id}")->assertOk()
        ->assertJsonPath('data.reverses_entry_id', $this->manual->id)
        ->assertJsonPath('data.lines.0.memo', 'Gift');
    payrollApiCall($this->bookkeeper, 'GET', '/journal-entries?search=Gift')->assertOk()->assertJsonPath('meta.total', 1);
    payrollApiCall($this->bookkeeper, 'GET', '/journal-entries?search='.$this->manual->entry_no)->assertOk()->assertJsonPath('meta.total', 2);
});

it('checks every API route that names a journal entry, after the entry is loaded and before the edit lock', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => str_starts_with((string) $route->getName(), 'api.v1.') && in_array('journalEntry', $route->parameterNames(), true));

    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        $stack = array_map(fn (string $middleware): string => explode(':', $middleware)[0], Route::gatherRouteMiddleware($route));
        $at = fn (string $middleware): int|false => array_search($middleware, $stack, true);
        $check = $at(RefuseHiddenPayrollEntries::class);

        expect($check)->not->toBeFalse((string) $route->getName())
            ->toBeGreaterThan($at(EnsureApiPermission::class))
            ->toBeGreaterThan($at(SubstituteBindings::class));

        if (($lock = $at(RejectEditLockedRecords::class)) !== false) {
            expect($check)->toBeLessThan($lock);
        }
    }
});
