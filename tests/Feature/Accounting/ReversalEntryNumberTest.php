<?php

use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Services\Posting\EntryNumberGenerator;
use App\Services\Posting\JournalPoster;
use Illuminate\Support\Carbon;

/*
| journal_entries.entry_no holds 40 characters. MySQL refuses a longer number,
| SQLite doesn't, so the length is asserted rather than left to the database.
*/

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    Carbon::setTestNow('2026-12-20 08:15:30');

    $this->posted = function (string $entryNo): JournalEntry {
        $account = fn (AccountSubtype $subtype): int => Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail()->id;
        $entry = JournalEntry::create(['entry_no' => $entryNo, 'entry_date' => now()->toDateString()]);
        $entry->lines()->create(['account_id' => $account(AccountSubtype::Expense), 'debit_cents' => 1_000, 'credit_cents' => 0, 'line_order' => 0]);
        $entry->lines()->create(['account_id' => $account(AccountSubtype::Bank), 'debit_cents' => 0, 'credit_cents' => 1_000, 'line_order' => 1]);

        return app(JournalPoster::class)->post($entry);
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
    Carbon::setTestNow();
});

it('numbers a void after the entry it reverses, within the length of the column', function (string $entryNo, string $expected) {
    $reversal = app(JournalPoster::class)->void(($this->posted)($entryNo));

    expect($reversal->entry_no)->toBe($expected)
        ->and(mb_strlen($reversal->entry_no))->toBeLessThanOrEqual(40)
        ->and($reversal->memo)->toBe("Reversal of {$entryNo}");
})->with([
    'a number we gave it' => ['JE-000042', 'REV-JE-000042-20261220081530'],
    'the longest that fits whole' => ['2026-10-ACCRUAL-PAYRL', 'REV-2026-10-ACCRUAL-PAYRL-20261220081530'],
    'one that has to be cut' => ['2026-10-ACCRUAL-PAYROLL', 'REV-2026-10-ACCRUAL-PAYRO-20261220081530'],
    'the longest the form takes' => [str_repeat('A', 40), 'REV-'.str_repeat('A', 21).'-20261220081530'],
    'accented letters' => [str_repeat('é', 40), 'REV-'.str_repeat('é', 21).'-20261220081530'],
]);

it('gives two long numbers that start alike reversals of their own within one second', function () {
    $poster = app(JournalPoster::class);
    $numbers = collect(['MAIN', 'WEST', 'EAST'])->map(
        fn (string $branch): string => $poster->void(($this->posted)("DEPRECIATION-BUILDINGS-{$branch}"))->entry_no,
    );

    expect($numbers->all())->toBe([
        'REV-DEPRECIATION-BUILDING-20261220081530',
        'REV-DEPRECIATION-BUILDI-20261220081530-2',
        'REV-DEPRECIATION-BUILDI-20261220081530-3',
    ]);
});

it('does not count on from a typed number with more digits than an integer holds', function () {
    ($this->posted)('JE-000007');
    ($this->posted)('JE-'.str_repeat('9', 30));

    expect(app(EntryNumberGenerator::class)->next($this->company))->toBe('JE-000001');
});
