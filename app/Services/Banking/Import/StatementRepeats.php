<?php

namespace App\Services\Banking\Import;

use App\Enums\StatementLineMatchStatus;
use App\Models\BankStatementLine;
use App\Services\Banking\Import\Support\StatementFingerprint;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Which lines of one statement repeat a transaction the account's other
 * statements already brought in ({@see KnownTransactions::elsewhere()}).
 *
 * Everything is counted: a transaction another statement has accounts for one
 * line of this one, so of three coffees on a day where the other statement
 * shows two, one is new. Ask for the certain repeats first. What they don't
 * account for is left for the possible ones.
 *
 * Where several lines could be the repeat, it is the one already marked so, the
 * one pointing at that transaction's entry, the one with a like description,
 * then the one nobody needs (skipped, undecided, to add, matched), and then the
 * first of those given. A line already added is never it.
 */
final class StatementRepeats
{
    /** @var array<int, KnownTransaction> those no line of this statement accounts for yet */
    private array $left;

    /** @var array<string, list<int>> keys in, by fingerprint */
    private array $byFingerprint = [];

    /** @var array<string, list<int>> keys in, by date and amount */
    private array $byDay = [];

    /**
     * @param  list<KnownTransaction>  $known
     * @param  bool  $hasBankIds  whether this statement's file gives the bank's own ids (OFX)
     * @param  array<int, mixed>  $importsWithBankIds  the other statements whose file does, by import id
     */
    public function __construct(array $known, private readonly bool $hasBankIds, private readonly array $importsWithBankIds)
    {
        $this->left = $known;

        foreach ($known as $i => $transaction) {
            foreach ($transaction->lines as $line) {
                $this->byFingerprint[$line->fingerprint][] = $i;
                $this->byDay[self::day($line)][] = $i;
            }
        }
    }

    /**
     * The lines that are repeats without a doubt: the same line again
     * ({@see StatementFingerprint}), or one of the same date and amount when one
     * of the two files has the bank's own ids and the other hasn't. Those are
     * two formats of one statement, which never describe a line alike.
     *
     * @param  Collection<int, BankStatementLine>  $lines  every line of this statement for the dates and amounts asked about
     * @return array<int, KnownTransaction|null> by line id; null for a line its own file lists twice
     */
    public function certain(Collection $lines): array
    {
        $repeats = [];

        foreach ($lines->groupBy('fingerprint') as $fingerprint => $same) {
            $keys = array_values(array_filter(array_unique($this->byFingerprint[$fingerprint] ?? []), fn (int $i): bool => isset($this->left[$i])));

            $repeats += $same->contains(fn (BankStatementLine $line): bool => $line->hasBankId())
                ? $this->sameBankId($same, $keys)
                : $this->sameLine($same, $keys);
        }

        return $repeats + $this->pair(
            $lines->reject(fn (BankStatementLine $line): bool => array_key_exists($line->id, $repeats)),
            fn (BankStatementLine $line, KnownTransaction $known): bool => ! $known->wasSkipped() && $this->isOtherFormat($known),
        );
    }

    /**
     * The lines that may be repeats, for a person to say: the same date and
     * amount, but two files of one kind that don't agree on the description, or
     * on the bank's id. It may as well be a second transaction. A line that has
     * an entry of its own is not among them.
     *
     * @param  Collection<int, BankStatementLine>  $lines
     * @return array<int, KnownTransaction> by line id
     */
    public function possible(Collection $lines): array
    {
        return $this->pair($lines, fn (BankStatementLine $line, KnownTransaction $known): bool => $line->matched_journal_line_id === null
            || (int) $line->matched_journal_line_id === $known->journalLineId);
    }

    /**
     * Whether an entry another statement has is still free to stand for this line.
     */
    public function offers(BankStatementLine $line, int $journalLineId): bool
    {
        foreach ([...$this->byFingerprint[$line->fingerprint] ?? [], ...$this->byDay[self::day($line)] ?? []] as $i) {
            if (isset($this->left[$i]) && $this->left[$i]->journalLineId === $journalLineId) {
                return true;
            }
        }

        return false;
    }

    /**
     * A bank's own id is one transaction, however often it is listed.
     *
     * @param  Collection<int, BankStatementLine>  $same
     * @param  list<int>  $keys
     * @return array<int, KnownTransaction|null>
     */
    private function sameBankId(Collection $same, array $keys): array
    {
        $repeats = [];

        if ($keys !== []) {
            $known = $this->left[$keys[0]];
            $this->left = array_diff_key($this->left, array_flip($keys));
            $lines = $same->reject(fn (BankStatementLine $line): bool => self::isRejected($line, $known));
        } else {
            $known = null;
            $lines = $same->sortByDesc(self::rank(...))->skip(1);
        }

        foreach ($lines as $line) {
            if ($line->created_journal_entry_id === null) {
                $repeats[$line->id] = $known;
            }
        }

        return $repeats;
    }

    /**
     * Each transaction that looks the same accounts for one line.
     *
     * @param  Collection<int, BankStatementLine>  $same
     * @param  list<int>  $keys
     * @return array<int, KnownTransaction>
     */
    private function sameLine(Collection $same, array $keys): array
    {
        $repeats = [];
        $entries = array_flip(array_filter(array_map(fn (int $i): ?int => $this->left[$i]->journalLineId, $keys)));

        // One added already comes last: it only uses up what the others leave.
        $lines = $same->sortBy(fn (BankStatementLine $line): array => [
            $line->match_status === StatementLineMatchStatus::Duplicate ? 0 : 1,
            isset($entries[(int) $line->matched_journal_line_id]) && $line->created_journal_entry_id === null ? 0 : 1,
            self::rank($line),
        ]);

        foreach ($lines as $line) {
            foreach ($keys as $at => $i) {
                if (self::isRejected($line, $this->left[$i])) {
                    continue;
                }

                if ($line->created_journal_entry_id === null) {
                    $repeats[$line->id] = $this->left[$i];
                }

                unset($this->left[$i], $keys[$at]);

                break;
            }
        }

        return $repeats;
    }

    /**
     * Pair lines with the transactions of their date and amount that are left,
     * one to one, the likeliest first, and take those off the list.
     *
     * @param  Collection<int, BankStatementLine>  $lines
     * @param  callable(BankStatementLine, KnownTransaction): bool  $fits
     * @return array<int, KnownTransaction> by line id
     */
    private function pair(Collection $lines, callable $fits): array
    {
        $options = [];
        $lines = $lines->values();

        foreach ($lines as $at => $line) {
            if ($line->created_journal_entry_id !== null) {
                continue;
            }

            foreach (array_unique($this->byDay[self::day($line)] ?? []) as $i) {
                if (! isset($this->left[$i]) || self::isRejected($line, $this->left[$i]) || ! $fits($line, $this->left[$i])) {
                    continue;
                }

                $likeness = self::likeness($line, $this->left[$i]);

                $options[] = [
                    $line->match_status === StatementLineMatchStatus::Duplicate ? 0 : 1,
                    $line->matched_journal_line_id !== null && (int) $line->matched_journal_line_id === $this->left[$i]->journalLineId ? 0 : 1,
                    $this->left[$i]->journalLineId !== null ? 0 : 1,
                    $likeness >= 60 ? 0 : 1,
                    self::rank($line),
                    -$likeness,
                    $at,
                    $i,
                ];
            }
        }

        sort($options);
        $pairs = [];

        foreach ($options as [, , , , , , $at, $i]) {
            $lineId = (int) $lines[$at]->id;

            if (! isset($pairs[$lineId]) && isset($this->left[$i])) {
                $pairs[$lineId] = $this->left[$i];
                unset($this->left[$i]);
            }
        }

        return $pairs;
    }

    private function isOtherFormat(KnownTransaction $known): bool
    {
        foreach ($known->lines as $line) {
            if (isset($this->importsWithBankIds[$line->bank_statement_import_id]) !== $this->hasBankIds) {
                return true;
            }
        }

        return false;
    }

    /** Somebody said this line is not that entry. */
    private static function isRejected(BankStatementLine $line, KnownTransaction $known): bool
    {
        return $known->entryId !== null && in_array($known->entryId, $line->rejectedJournalEntryIds(), true);
    }

    /** How much someone wants the line in the books, least first. */
    private static function rank(BankStatementLine $line): int
    {
        return match (true) {
            $line->created_journal_entry_id !== null => 5,
            $line->match_status === StatementLineMatchStatus::Duplicate => 0,
            $line->match_status === StatementLineMatchStatus::Ignored => 1,
            $line->match_status === StatementLineMatchStatus::Created => 3,
            $line->match_status === StatementLineMatchStatus::Matched => 4,
            default => 2,
        };
    }

    /** How alike the descriptions are, 0 to 100, going by their words: store and terminal numbers come and go. */
    private static function likeness(BankStatementLine $line, KnownTransaction $known): int
    {
        $words = fn (BankStatementLine $l): string => trim((string) preg_replace('/[^\p{L}]+/u', ' ', mb_strtoupper(mb_substr((string) $l->description, 0, 100))));
        $best = 0.0;

        foreach ($known->lines as $other) {
            similar_text($words($line), $words($other), $percent);
            $best = max($best, $percent);
        }

        return (int) round($best);
    }

    private static function day(BankStatementLine $line): string
    {
        return CarbonImmutable::parse($line->txn_date)->toDateString().'|'.(int) $line->amount_cents;
    }
}
