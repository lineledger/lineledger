<?php

use App\Enums\AccountType;
use App\Models\Classification;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\Location;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Two organizations post in the same period. The all-accounts General Ledger of
 * each adds up its own entries: the totals and the line count under the rows are
 * those of the rows, whatever else is on the installation.
 */

beforeEach(function () {
    foreach (['own' => 10000, 'other' => 777700] as $key => $cents) {
        $company = Company::factory()->create(['features_classes' => true, 'features_locations' => true]);
        $class = Classification::create(['company_id' => $company->id, 'name' => 'Retail', 'is_active' => true]);
        $location = Location::create(['company_id' => $company->id, 'name' => 'Halifax', 'is_active' => true]);

        // Three entries in the period, of which the first is tagged, and one before it.
        foreach (['2026-03-10' => $cents, '2026-03-20' => $cents * 2, '2026-03-31' => $cents * 3, '2026-02-28' => $cents * 50] as $date => $amount) {
            postEntry($company, $date, [
                ['account' => acctOfType($company, AccountType::Asset), 'debit' => $amount],
                ['account' => acctOfType($company, AccountType::Income), 'credit' => $amount],
            ]);
        }

        JournalLine::query()
            ->whereRelation('journalEntry', 'company_id', $company->id)
            ->whereDate('entry_date', '2026-03-10')
            ->update(['class_id' => $class->id, 'location_id' => $location->id]);

        $this->{$key} = (object) ['company' => $company, 'cents' => $cents, 'class' => $class, 'location' => $location];
    }

    $this->start = CarbonImmutable::parse('2026-03-01');
    $this->end = CarbonImmutable::parse('2026-03-31');
});

afterEach(fn () => app()->forgetInstance('current_company'));

dataset('ledger filters', [
    'no filter' => [null, 6, 6, 3],
    'a class' => ['class', 1, 2, 1],
    'a location' => ['location', 1, 2, 1],
]);

it('totals only the organization\'s own entries', function (?string $filter, int $times, int $lines, int $entries) {
    foreach ([$this->own, $this->other] as $books) {
        app()->instance('current_company', $books->company);

        $report = app(ReportCalculator::class)->generalLedgerAllAccountsPaginated(
            $this->start,
            $this->end,
            25,
            $filter === 'class' ? $books->class->id : null,
            $filter === 'location' ? $books->location->id : null,
        );

        expect($report['total_debit'])->toBe($books->cents * $times)
            ->and($report['total_credit'])->toBe($books->cents * $times)
            ->and($report['line_count'])->toBe($lines)
            ->and($report['entry_count'])->toBe($entries)
            ->and($report['total_debit'])->toBe($report['entries']->sum('total_debit'))
            ->and($report['line_count'])->toBe($report['entries']->sum(fn (array $entry) => count($entry['lines'])));
    }
})->with('ledger filters');

it('keeps counting the lines of an account deleted since', function () {
    app()->instance('current_company', $this->own->company);
    acctOfType($this->own->company, AccountType::Income)->delete();

    $report = app(ReportCalculator::class)->generalLedgerAllAccountsPaginated($this->start, $this->end, 25);

    expect($report['total_credit'])->toBe($this->own->cents * 6)
        ->and($report['line_count'])->toBe(6);
});

it('shows the organization\'s own grand total on the page', function (?string $filter, int $times) {
    foreach ([$this->own, $this->other] as $books) {
        $owner = actAsCompanyOwner($books->company);
        app()->instance('current_company', $books->company);
        $total = number_format($books->cents * $times / 100, 2);

        Livewire::actingAs($owner)
            ->test('pages::reports.general-ledger', ['company' => $books->company])
            ->set('startDate', $this->start->toDateString())
            ->set('endDate', $this->end->toDateString())
            ->set('classId', $filter === 'class' ? $books->class->id : null)
            ->set('locationId', $filter === 'location' ? $books->location->id : null)
            ->assertSeeHtml('data-test="gl-grand-debit">'.$total.'<');
    }
})->with('ledger filters');

it('counts and totals the same entries in the export', function (?string $filter, int $times, int $lines, int $entries) {
    foreach ([$this->own, $this->other] as $books) {
        app()->instance('current_company', $books->company);

        $report = app(ReportCalculator::class)->generalLedgerAllAccountsStreamReport(
            $this->start,
            $this->end,
            $filter === 'class' ? $books->class->id : null,
            $filter === 'location' ? $books->location->id : null,
        );
        $rows = collect(iterator_to_array($report['entries']));

        expect($report['total_debit'])->toBe($books->cents * $times)
            ->and($report['total_credit'])->toBe($books->cents * $times)
            ->and($report['line_count'])->toBe($lines)
            ->and($report['entry_count'])->toBe($entries)
            ->and($rows)->toHaveCount($entries)
            ->and($rows->sum('total_debit'))->toBe($report['total_debit']);
    }
})->with('ledger filters');

it('finds the lines to total through an index', function () {
    app()->instance('current_company', $this->own->company);

    DB::enableQueryLog();
    app(ReportCalculator::class)->generalLedgerAllAccountsPaginated($this->start, $this->end, 25);
    $totals = collect(DB::getQueryLog())->last();
    DB::disableQueryLog();

    expect($totals['query'])->toContain('COUNT(*) as n');

    $plan = collect(DB::select('EXPLAIN QUERY PLAN '.$totals['query'], $totals['bindings']))->pluck('detail')->implode("\n");

    expect($plan)->toContain('journal_lines USING INDEX')->not->toContain('SCAN');
})->skip(fn () => DB::getDriverName() !== 'sqlite', 'Reads SQLite\'s query plan; MySQL picks another for a handful of rows.');
