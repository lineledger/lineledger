<?php

namespace App\Services\Banking\Import;

use App\Enums\BankStatementImportStatus;
use App\Enums\StatementLineMatchStatus;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Services\Banking\AccountCurrencyAmounts;
use App\Services\Banking\ClosestDatePairs;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Pre-ticks a statement against the ledger. For each parsed line it finds the best
 * uncleared posted journal line on the same bank account and records the verdict —
 * but never touches the ledger itself. The user reviews on the reconcile screen and
 * the existing complete() path does the actual clearing.
 *
 * Sign convention: a statement line's amount_cents is a signed book-delta in the
 * account's currency, compared directly to a candidate's signed amount in that
 * currency ({@see AccountCurrencyAmounts}): debit_cents - credit_cents on a
 * home-currency account, the foreign memo on a foreign one. Matching is one-to-one
 * (a book line goes to at most one statement line, and one another statement's line
 * has is not looked at: {@see BookLineClaims}), highest confidence first: exact
 * (amount + date) → amount + near date → amount only, the closest dates first.
 *
 * A line another statement already brought in is a duplicate, and one that may be
 * is suggested the entry the other has, for a person to say. They are counted, so two
 * identical transactions on one statement stay two ({@see KnownTransactions}).
 */
class StatementMatcher
{
    /** The confidence from which a match is made without asking. */
    public const int SURE = 85;

    public function __construct(
        protected StatementSuggestionPipeline $suggestions,
        protected UnclearedBookLines $bookLines,
        protected BookLineClaims $claims,
        protected KnownTransactions $known,
    ) {}

    /**
     * @return array{matched: int, suggested: int, unmatched: int, duplicate: int}
     */
    public function match(BankStatementImport $import): array
    {
        $tolerance = (int) config('banking.statement_import.match.date_tolerance_days', 4);

        $lines = $import->lines()->orderBy('txn_date')->orderBy('id')->get();

        $account = $import->account()->firstOrFail();
        $this->claims->relink($account);
        $repeats = $this->known->elsewhere($import, $lines);
        $available = $this->claims->withoutTaken($this->bookLines->byAmount($account), $account, $import);

        $summary = ['matched' => 0, 'suggested' => 0, 'unmatched' => 0, 'duplicate' => 0];

        // First split out the duplicates, so they never claim a candidate or get
        // proposed as an add.
        $duplicates = $repeats->certain($lines);
        $active = [];
        foreach ($lines as $line) {
            if (! array_key_exists($line->id, $duplicates)) {
                $active[] = $line;

                continue;
            }

            $this->record($line, StatementLineMatchStatus::Duplicate, null, null, $duplicates[$line->id] === null
                ? __('Listed more than once in this file.')
                : __('Already imported in a previous statement.'));
            $summary['duplicate']++;
        }

        // Pass A — exact amount and date.
        foreach ($this->closest($active, $available, 0) as $i => $pick) {
            $this->record($active[$i], StatementLineMatchStatus::Matched, $pick['id'], 100, __('Exact amount and date.'));
            $summary['matched']++;
            unset($active[$i]);
        }

        // Then the lines another statement has for the same date and amount, though
        // they don't look the same. Only a person can tell: confirming the entry the
        // other one has makes the line a duplicate. One that has none yet can't be
        // offered, so the line only says so.
        $alike = $repeats->possible(collect($active));
        $notes = [];
        foreach ($active as $i => $line) {
            $known = $alike[$line->id] ?? null;

            if ($known?->journalLineId !== null) {
                $this->record($line, StatementLineMatchStatus::Suggested, $known->journalLineId, 60, KnownTransactions::question());
                $summary['suggested']++;
                unset($active[$i]);
            } elseif ($known !== null) {
                $notes[] = $line->id;
            }
        }

        // Pass B — amount with date within tolerance; a line with one candidate
        // auto-matches, one with several gets a suggestion the user confirms.
        foreach ($this->closest($active, $available, $tolerance) as $i => $pick) {
            if ($pick['candidates'] === 1) {
                $this->record($active[$i], StatementLineMatchStatus::Matched, $pick['id'], self::SURE, __(':n-day amount match.', ['n' => $tolerance]));
                $summary['matched']++;
            } else {
                $this->record($active[$i], StatementLineMatchStatus::Suggested, $pick['id'], 60, __('Amount matches several nearby entries.'));
                $summary['suggested']++;
            }

            unset($active[$i]);
        }

        // Pass C — amount matches somewhere in the ledger but outside the date window.
        foreach ($this->closest($active, $available, null) as $i => $pick) {
            $this->record($active[$i], StatementLineMatchStatus::Suggested, $pick['id'], 50, __('Amount matches an entry on a different date.'));
            $summary['suggested']++;
            unset($active[$i]);
        }

        foreach ($active as $line) {
            $this->record($line, StatementLineMatchStatus::Unmatched, null, null, __('No matching entry — add it.'));
            $summary['unmatched']++;
        }

        // Pre-fill a suggested category on the remaining unmatched lines: company
        // bank rules first, then history, then an AI guess (each only filling
        // lines still without a suggestion). The user confirms on review.
        $this->suggestions->fill($import);

        $import->lines()
            ->whereIn('id', $notes)
            ->where('match_status', StatementLineMatchStatus::Unmatched->value)
            ->update(['match_reason' => __('Another statement also has a transaction with this date and amount, which is not in your books. Skip this one if it is the same.')]);

        $this->persistCounts($import, $summary, $lines->count());

        return $summary;
    }

    /**
     * Pair the lines with the book lines of their amount at most $within days
     * away (any date when null), closest first, and take those off the list. A
     * book line suggested to another statement's line is used only where nothing
     * else fits and the match is sure enough to make by itself.
     *
     * @param  array<int, BankStatementLine>  $lines
     * @param  array<int, array<int, array{id: int, entry_id: int, date: CarbonImmutable, claims: list<array{sure: bool, waiting_on: string|null}>}>>  $available
     * @return array<int, array{id: int, candidates: int}> by key in $lines: the book line, and how many it could have been
     */
    private function closest(array $lines, array &$available, ?int $within): array
    {
        $options = [];
        $candidates = [];
        $sameAmount = array_count_values(array_map(fn (BankStatementLine $line): int => (int) $line->amount_cents, $lines));

        foreach ($lines as $i => $line) {
            $cents = (int) $line->amount_cents;
            $date = CarbonImmutable::parse($line->txn_date);
            $day = $date->toDateString();
            $free = [];
            $suggested = [];

            foreach ($available[$cents] ?? [] as $bookLine) {
                $days = ClosestDatePairs::daysApart($bookLine['date'], $date);

                if ($within !== null && $days > $within) {
                    continue;
                }

                $standing = BookLineClaims::standing($bookLine, $day);

                if ($standing === BookLineClaims::CLAIMED) {
                    continue;
                }

                if ($standing === BookLineClaims::SUGGESTED) {
                    $suggested[] = [$i, $bookLine['id'], $days];
                } else {
                    $free[] = [$i, $bookLine['id'], $days];
                }
            }

            $candidates[$i] = count($free) + count($suggested);
            $sure = $within === 0 || ($within !== null && $candidates[$i] === 1);
            $usable = $free === [] && $sure ? $suggested : $free;

            // The other lines of this amount can take no more than one each, so
            // the line gets one of its nearest; the rest only take up memory.
            if (count($usable) > $sameAmount[$cents]) {
                usort($usable, fn (array $a, array $b): int => [$a[2], $a[1]] <=> [$b[2], $b[1]]);
                $usable = array_slice($usable, 0, $sameAmount[$cents]);
            }

            array_push($options, ...$usable);
        }

        $closest = [];

        foreach (ClosestDatePairs::pick($options) as $i => $pick) {
            $closest[$i] = ['id' => $pick['right'], 'candidates' => $candidates[$i]];
            $cents = (int) $lines[$i]->amount_cents;
            $available[$cents] = array_filter($available[$cents], fn (array $bookLine): bool => $bookLine['id'] !== $pick['right']);
        }

        return $closest;
    }

    private function record(BankStatementLine $line, StatementLineMatchStatus $status, ?int $journalLineId, ?int $confidence, string $reason): void
    {
        $line->forceFill([
            'match_status' => $status->value,
            'matched_journal_line_id' => $journalLineId,
            'match_confidence' => $confidence,
            'match_reason' => $reason,
        ])->save();
    }

    /**
     * @param  array{matched: int, suggested: int, unmatched: int, duplicate: int}  $summary
     */
    private function persistCounts(BankStatementImport $import, array $summary, int $lineCount): void
    {
        DB::transaction(function () use ($import, $summary, $lineCount) {
            $import->forceFill([
                'line_count' => $lineCount,
                'matched_count' => $summary['matched'],
                'duplicate_count' => $summary['duplicate'],
                'status' => BankStatementImportStatus::Ready->value,
            ])->save();
        });
    }
}
