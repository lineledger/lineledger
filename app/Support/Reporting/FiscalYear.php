<?php

namespace App\Support\Reporting;

use App\Models\Company;
use App\Models\JournalEntry;
use App\Support\Deadlines\DeadlineDates;
use Carbon\CarbonImmutable;

/**
 * One fiscal year of an organization, from its fiscal year start month. It is
 * identified by the calendar year it starts in, as budgets and the Deadlines
 * page do. Picking one only narrows what a page shows; the books are one
 * continuous ledger.
 */
final readonly class FiscalYear
{
    public CarbonImmutable $start;

    public CarbonImmutable $end;

    public function __construct(int $startYear, int $startMonth)
    {
        $this->start = CarbonImmutable::create($startYear, $startMonth, 1);
        $this->end = $this->start->addYear()->subDay();
    }

    /** The fiscal year today falls in, on the organization's own calendar. */
    public static function current(Company $company): self
    {
        return self::containing($company, $company->currentDateTime());
    }

    public static function containing(Company $company, CarbonImmutable $date): self
    {
        $month = self::startMonth($company);

        return new self(ReportDatePresets::fiscalYearStart($date, $month)->year, $month);
    }

    /**
     * The years a page offers, newest first: the current one, and each earlier
     * one with a posted entry. It steps back from entry to entry, one indexed
     * lookup a year, so an entry misdated 1926 adds a single year to the list.
     *
     * @return list<self>
     */
    public static function offered(Company $company): array
    {
        $years = [$year = self::current($company)];

        while (($last = self::lastEntryDateBefore($year->start)) !== null) {
            $years[] = $year = self::containing($company, $last);
        }

        return $years;
    }

    /** The value a picker and the URL carry, e.g. "2027". */
    public function key(): string
    {
        return (string) $this->start->year;
    }

    /** "2027", or "Apr 2026 – Mar 2027" when the year spans two. */
    public function label(): string
    {
        return $this->start->year === $this->end->year
            ? (string) $this->start->year
            : DeadlineDates::monthYear($this->start).' – '.DeadlineDates::monthYear($this->end);
    }

    /** @return array{0: string, 1: string} for whereBetween() */
    public function bounds(): array
    {
        return DateBounds::between($this->start, $this->end);
    }

    private static function startMonth(Company $company): int
    {
        return (int) ($company->fiscal_year_start_month ?: 1);
    }

    private static function lastEntryDateBefore(CarbonImmutable $date): ?CarbonImmutable
    {
        $last = JournalEntry::query()
            ->where('is_posted', true)
            ->where('entry_date', '<', DateBounds::from($date))
            ->max('entry_date');

        return $last === null ? null : CarbonImmutable::parse(DateBounds::from((string) $last));
    }
}
