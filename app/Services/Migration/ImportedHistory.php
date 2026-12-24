<?php

namespace App\Services\Migration;

use App\Services\Migration\Csv\CsvDates;
use App\Services\Migration\Csv\StreamingGeneralLedgerReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What earlier transaction history imports left in an organization's books, to
 * tell which transactions of a file are already there, and when a file looks like
 * a history that is there with other dates or amounts ({@see conflict()}).
 */
final class ImportedHistory
{
    /**
     * Ways QuickBooks and Excel write a date. Up to LineLedger 1.5 the key held the
     * date as the file wrote it, so an entry is looked for under each of them.
     */
    private const WRITTEN_DATES = ['m/d/Y', 'n/j/Y', 'd/m/Y', 'j/n/Y', 'm/d/y', 'n/j/y', 'd/m/y', 'j/n/y'];

    /**
     * Entry dates (20240305) by key, negative once a file turned out to have the
     * entry. Plain numbers, because a history can have hundreds of thousands.
     *
     * @var array<string, int>
     */
    private array $entries = [];

    /** @var array<string, int> The file's date for entries it has with day and month the other way around, by key. */
    private array $swapped = [];

    /** @var array<string, array{0: int, 1: int}> First and last date of each file. */
    private array $periods = [];

    /** Transactions not found, dated within the imported history. */
    private int $new = 0;

    /** Transactions not found although the books hold an identical one. */
    private int $missedRepeats = 0;

    private int $from = 0;

    private int $to = 0;

    public function __construct(private readonly int $companyId)
    {
        $entries = DB::table('journal_entries')
            ->where('company_id', $companyId)
            ->whereNotNull('source_external_id')
            ->select(['source_external_id', 'entry_date'])
            ->cursor();

        foreach ($entries as $entry) {
            $this->entries[$entry->source_external_id] = (int) str_replace('-', '', substr((string) $entry->entry_date, 0, 10));
        }

        if ($this->entries !== []) {
            $this->from = min($this->entries);
            $this->to = max($this->entries);
        }
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    /**
     * The key an imported transaction is stored under. It goes by the date and
     * amounts the file means rather than how it writes them, and not by the account
     * a name resolves to, so it is the same for the next export and the next run.
     *
     * @param  array<string, mixed>  $block  From {@see StreamingGeneralLedgerReader::read()}.
     * @param  int  $nth  From {@see position()}.
     */
    public function key(array $block, CarbonImmutable $date, int $nth = 1): string
    {
        return $this->keyFor($block, $date->toDateString(), $this->lines($block), $nth);
    }

    /**
     * Which of the identical transactions in its file this is. Without transaction
     * numbers two coffees on one day look the same, and both are real. A number that
     * comes twice is one transaction.
     *
     * @param  array<string, mixed>  $block  From {@see StreamingGeneralLedgerReader::read()}.
     * @param  array<string, int>  $counts  Kept by the caller, from empty for each file it reads.
     */
    public function position(array $block, CarbonImmutable $date, array &$counts): int
    {
        if (StreamingGeneralLedgerReader::isNumbered($block)) {
            return 1;
        }

        $key = $this->key($block, $date);

        return $counts[$key] = ($counts[$key] ?? 0) + 1;
    }

    /**
     * Whether the books already hold a transaction. Keeps count for {@see conflict()}
     * and {@see missedRepeats()}.
     *
     * @param  array<string, mixed>  $block  From {@see StreamingGeneralLedgerReader::read()}.
     * @param  int  $nth  From {@see position()}.
     */
    public function holds(array $block, CarbonImmutable $date, string $file, int $nth = 1): bool
    {
        if ($this->entries === []) {
            return false;
        }

        // One without an amount is never imported, so it can't be missed either.
        if (array_sum(array_column($block['lines'], 'debit_cents')) === 0 && array_sum(array_column($block['lines'], 'credit_cents')) === 0) {
            return false;
        }

        $day = self::day($date);
        [$first, $last] = $this->periods[$file] ?? [$day, $day];
        $this->periods[$file] = [min($first, $day), max($last, $day)];

        $lines = $this->lines($block);
        $swapped = $this->swap($date);
        $own = $this->keyFor($block, $date->toDateString(), $lines, $nth);
        $asWritten = $this->keyFor($block, $block['date'], $lines);
        $other = $swapped === null ? null : $this->keyFor($block, $swapped->toDateString(), $lines, $nth);

        // Unless someone has since corrected the date of the entry in the books.
        $isSwapped = fn (string $key): bool => $swapped !== null
            && abs($this->entries[$key]) !== $day
            && ($key === $other || abs($this->entries[$key]) === self::day($swapped));

        // The first of identical transactions may be stored the way an earlier version
        // did. That one left the others out, so they are only stored as they are now.
        $first = isset($this->entries[$own]) ? null : $this->storedKey($block, $date, $lines);
        $key = $nth === 1 ? $first : $this->firstStored([$other]);

        if (isset($this->entries[$own]) || ($key !== null && ! $isSwapped($key))) {
            $key = isset($this->entries[$own]) ? $own : $key;
            $this->entries[$key] = -abs($this->entries[$key]);

            return true;
        }

        if ($key !== null) {
            $this->swapped[$key] = $day;

            // Stored from the very same text, so certainly the same transaction.
            if ($key === $asWritten) {
                return true;
            }
        }

        if ($nth > 1 && $key === null && $first !== null && (! $isSwapped($first) || $first === $asWritten)) {
            $this->missedRepeats++;
        } elseif ($day >= $this->from && $day <= $this->to) {
            $this->new++;
        }

        return false;
    }

    /**
     * How many transactions the books lack although they hold an identical one.
     * Earlier versions imported only the first of those.
     */
    public function missedRepeats(): int
    {
        return $this->missedRepeats;
    }

    /**
     * Why the files compared look like a history the books already hold with other
     * dates or amounts, so that importing them would add it a second time. Null
     * when they don't: they cover another period, or most of what they share with
     * the books was found.
     */
    public function conflict(): ?string
    {
        // One the file has on its own date too is another transaction.
        $swapped = array_filter($this->swapped, fn (int $day, string $key): bool => $this->entries[$key] > 0, ARRAY_FILTER_USE_BOTH);

        if ($swapped !== []) {
            $key = array_key_first($swapped);

            return __('Transactions in this file that are already in your books with the day and month the other way around: :count. One is dated :file in the file and :books in your books.', [
                'count' => count($swapped),
                'file' => self::label($swapped[$key]),
                'books' => self::label($this->entries[$key]),
            ]);
        }

        $held = $found = $from = $to = 0;

        foreach ($this->entries as $day) {
            $found += $day < 0 && $this->inPeriods(-$day) ? 1 : 0;
            $day = abs($day);

            if ($this->inPeriods($day)) {
                $held++;
                $from = $from === 0 ? $day : min($from, $day);
                $to = max($to, $day);
            }
        }

        // Finding most of either side is a file imported again, or one that overlaps it.
        if ($this->new === 0 || $found * 2 >= $held || $found >= $this->new) {
            return null;
        }

        return __('Your books already hold :held imported transactions from :from to :to, and this file has :found of them. The rest may be the same transactions with other dates or amounts.', [
            'held' => $held,
            'from' => self::label($from),
            'to' => self::label($to),
            'found' => $found,
        ]);
    }

    /**
     * The key the books hold a transaction under, the first when there are identical
     * ones: as it is stored now, or as an earlier version stored it. Also found when
     * that one read day and month in the other order.
     *
     * @param  array<string, mixed>  $block
     */
    private function storedKey(array $block, CarbonImmutable $date, string $lines): ?string
    {
        $key = $this->firstStored([
            $this->keyFor($block, $date->toDateString(), $lines),
            // From a file that wrote the date the same way.
            $this->keyFor($block, $block['date'], $lines),
        ]);

        if ($key !== null) {
            return $key;
        }

        // From a file that wrote the date another way, which counts only if the
        // entry has this date, or else this one with day and month swapped.
        $swapped = $this->swap($date);
        $otherWay = null;

        foreach (self::WRITTEN_DATES as $format) {
            $key = $this->keyFor($block, $date->format($format), $lines);
            $booked = abs($this->entries[$key] ?? 0);

            if ($booked === self::day($date)) {
                return $key;
            }

            if ($swapped !== null && $booked === self::day($swapped)) {
                $otherWay = $key;
            }
        }

        return ($swapped === null ? null : $this->firstStored([$this->keyFor($block, $swapped->toDateString(), $lines)])) ?? $otherWay;
    }

    /**
     * @param  list<?string>  $keys
     */
    private function firstStored(array $keys): ?string
    {
        foreach ($keys as $key) {
            if ($key !== null && isset($this->entries[$key])) {
                return $key;
            }
        }

        return null;
    }

    /** The date with day and month swapped, when that is another date. */
    private function swap(CarbonImmutable $date): ?CarbonImmutable
    {
        return $date->day <= 12 && $date->day !== $date->month
            ? CarbonImmutable::create($date->year, $date->day, $date->month)->startOfDay()
            : null;
    }

    private function inPeriods(int $day): bool
    {
        foreach ($this->periods as [$first, $last]) {
            if ($day >= $first && $day <= $last) {
                return true;
            }
        }

        return false;
    }

    private static function day(CarbonImmutable $date): int
    {
        return $date->year * 10000 + $date->month * 100 + $date->day;
    }

    private static function label(int $day): string
    {
        return CsvDates::label(CarbonImmutable::create(intdiv($day, 10000), intdiv($day, 100) % 100, $day % 100));
    }

    /**
     * @param  array<string, mixed>  $block
     */
    private function lines(array $block): string
    {
        $lines = array_map(
            fn (array $line): string => mb_strtolower($line['account']).':'.$line['debit_cents'].':'.$line['credit_cents'],
            $block['lines'],
        );
        sort($lines);

        return implode(';', $lines);
    }

    /**
     * @param  array<string, mixed>  $block
     */
    private function keyFor(array $block, ?string $date, string $lines, int $nth = 1): string
    {
        return hash('sha256', implode('|', [
            $this->companyId,
            StreamingGeneralLedgerReader::isNumbered($block) ? $block['key'] : StreamingGeneralLedgerReader::unnumberedKey($block, $date),
            $block['type'] ?? '',
            $block['num'] ?? '',
            $date ?? '',
            $lines,
            // The first keeps the key it had before the others were counted.
            ...($nth > 1 ? [$nth] : []),
        ]));
    }
}
