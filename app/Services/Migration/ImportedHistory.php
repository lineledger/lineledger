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
     */
    public function key(array $block, CarbonImmutable $date): string
    {
        return $this->keyFor($block, $date->toDateString(), $this->lines($block));
    }

    /**
     * Whether the books already hold a transaction. Keeps count for {@see conflict()}.
     *
     * @param  array<string, mixed>  $block  From {@see StreamingGeneralLedgerReader::read()}.
     */
    public function holds(array $block, CarbonImmutable $date, string $file): bool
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
        $swapped = $date->day <= 12 && $date->day !== $date->month
            ? CarbonImmutable::create($date->year, $date->day, $date->month)->startOfDay()
            : null;

        $key = $this->keyFor($block, $date->toDateString(), $lines);

        if (isset($this->entries[$key])) {
            return $this->found($key);
        }

        // As an earlier version stored it, from a file that wrote the date the same
        // way. That one may have read it in the other order.
        $key = $this->keyFor($block, $block['date'], $lines);

        if (isset($this->entries[$key])) {
            if ($swapped === null || $this->entries[$key] !== self::day($swapped)) {
                return $this->found($key);
            }

            $this->swapped[$key] = $day;

            return true;
        }

        // As an earlier version stored it, from a file that wrote the date another way.
        $otherWay = null;

        foreach (self::WRITTEN_DATES as $format) {
            $key = $this->keyFor($block, $date->format($format), $lines);
            $booked = abs($this->entries[$key] ?? 0);

            if ($booked === $day) {
                return $this->found($key);
            }

            if ($swapped !== null && $booked === self::day($swapped)) {
                $otherWay = $key;
            }
        }

        if ($swapped !== null && isset($this->entries[$key = $this->keyFor($block, $swapped->toDateString(), $lines)])) {
            $otherWay = $key;
        }

        if ($otherWay !== null) {
            $this->swapped[$otherWay] = $day;
        }

        if ($day >= $this->from && $day <= $this->to) {
            $this->new++;
        }

        return false;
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

    private function found(string $key): bool
    {
        $this->entries[$key] = -abs($this->entries[$key]);

        return true;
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
    private function keyFor(array $block, ?string $date, string $lines): string
    {
        return hash('sha256', implode('|', [
            $this->companyId,
            $block['key'] === StreamingGeneralLedgerReader::unnumberedKey($block, $block['date'])
                ? StreamingGeneralLedgerReader::unnumberedKey($block, $date)
                : $block['key'],
            $block['type'] ?? '',
            $block['num'] ?? '',
            $date ?? '',
            $lines,
        ]));
    }
}
