<?php

namespace App\Services\Banking\Import;

use App\Actions\Banking\ResolvePossibleMatch;
use App\Enums\BankStatementImportStatus;
use App\Enums\StatementLineMatchStatus;
use App\Models\Account;
use App\Models\BankStatementLine;
use App\Services\Banking\ClosestDatePairs;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Finds the entries of lines waiting in For Review that reached the books after
 * their statement was matched: a customer payment or a deposit recorded while
 * the bank line waited, or the same transaction added from another statement.
 * {@see StatementMatcher} only looks while a file is being imported, so without
 * this the line stays an ordinary one and accepting it counts the money twice.
 *
 * A line whose amount is the same and whose date is within the import's
 * tolerance becomes a Possible match, which a person confirms or rejects
 * ({@see ResolvePossibleMatch}); nothing is matched by itself and nothing
 * posts. An entry another statement line already has ({@see BookLineClaims}) is
 * offered only to a line that may be the same transaction
 * ({@see KnownTransactions}), and one rejected for a line before is not offered
 * to it again. Each entry goes to the line closest to it in date.
 */
final class LateMatchFinder
{
    public function __construct(
        private readonly UnclearedBookLines $bookLines,
        private readonly BookLineClaims $claims,
        private readonly KnownTransactions $known,
    ) {}

    /**
     * Look again at every line of the current organization waiting in For Review.
     *
     * @return int lines that became a possible match
     */
    public function run(): int
    {
        $waiting = BankStatementLine::query()
            ->forReview()
            ->where('match_status', StatementLineMatchStatus::Unmatched->value)
            ->whereHas('import', fn ($q) => $q->whereIn('status', [BankStatementImportStatus::Ready->value, BankStatementImportStatus::Committed->value]))
            ->with(['account.company', 'import'])
            ->orderBy('txn_date')
            ->orderBy('id')
            ->get();

        return $waiting->groupBy('account_id')->sum(fn (Collection $lines): int => $this->findFor($lines));
    }

    /**
     * @param  Collection<int, BankStatementLine>  $lines  one account's, oldest first
     */
    private function findFor(Collection $lines): int
    {
        $account = $lines->first()?->account;

        if ($account === null) {
            return 0;
        }

        $this->claims->relink($account);

        $found = 0;
        [$certain, $possible] = $this->addedElsewhere($lines);

        // A statement still being reviewed was matched to the books when it was
        // uploaded, and is checked again when it is imported.
        $imported = $lines->filter(fn (BankStatementLine $line): bool => $line->import?->isCommitted() === true && ! isset($certain[$line->id]));
        $picks = $this->recordedSince($imported, $account);

        foreach ($lines as $line) {
            $pick = $picks[$line->id] ?? null;
            $elsewhere = $certain[$line->id] ?? ($pick !== null && $pick['days'] === 0 ? null : $possible[$line->id] ?? null);

            $found += match (true) {
                $elsewhere !== null => $this->offer($line, $elsewhere, 60, KnownTransactions::question()),
                $pick !== null => $this->offer($line, $pick['id'], $pick['days'] === 0 ? 100 : 85, __('Found in your books after the statement was imported.')),
                default => 0,
            };
        }

        return $found;
    }

    /**
     * The entries another statement's line has that may be these lines too.
     *
     * @param  Collection<int, BankStatementLine>  $lines
     * @return array{0: array<int, int>, 1: array<int, int>} journal line ids by line id: the certain repeats, and those only a person can tell
     */
    private function addedElsewhere(Collection $lines): array
    {
        $certain = [];
        $possible = [];

        foreach ($lines->groupBy('bank_statement_import_id') as $waiting) {
            $import = $waiting->first()?->import;

            if ($import === null) {
                continue;
            }

            // All of the statement's lines for these amounts, so they can be counted.
            $amounts = $waiting->pluck('amount_cents')->unique()->values();
            $here = $import->lines()->when($amounts->count() <= 1000, fn ($q) => $q->whereIn('amount_cents', $amounts))->orderBy('id')->get();

            $elsewhere = $this->known->elsewhere($import, $here, inBooks: true);
            $repeats = $elsewhere->certain($here);
            $alike = $elsewhere->possible($here->reject(fn (BankStatementLine $line): bool => array_key_exists($line->id, $repeats)
                || $line->match_status === StatementLineMatchStatus::Ignored));

            $certain += array_filter(array_map(fn (?KnownTransaction $known): ?int => $known?->journalLineId, $repeats));
            $possible += array_filter(array_map(fn (KnownTransaction $known): ?int => $known->journalLineId, $alike));
        }

        return [$certain, $possible];
    }

    /**
     * The entries no statement line has that were recorded since.
     *
     * @param  Collection<int, BankStatementLine>  $lines
     * @return array<int, array{id: int, days: int}> by line id
     */
    private function recordedSince(Collection $lines, Account $account): array
    {
        if ($lines->isEmpty()) {
            return [];
        }

        $tolerance = (int) config('banking.statement_import.match.date_tolerance_days', 4);
        $dates = $lines->map(fn (BankStatementLine $line): string => CarbonImmutable::parse($line->txn_date)->toDateString());

        $candidates = $this->claims->withoutTaken($this->bookLines->byAmount(
            $account,
            CarbonImmutable::parse((string) $dates->min())->subDays($tolerance),
            CarbonImmutable::parse((string) $dates->max())->addDays($tolerance),
        ), $account);

        if ($candidates === []) {
            return [];
        }

        $options = [];

        foreach ($lines as $line) {
            $date = CarbonImmutable::parse($line->txn_date);

            foreach ($candidates[(int) $line->amount_cents] ?? [] as $candidate) {
                $days = ClosestDatePairs::daysApart($candidate['date'], $date);

                if ($days <= $tolerance
                    && BookLineClaims::standing($candidate, $date->toDateString()) === BookLineClaims::FREE
                    && ! in_array($candidate['entry_id'], $line->rejectedJournalEntryIds(), true)) {
                    $options[] = [(int) $line->id, $candidate['id'], $days];
                }
            }
        }

        return array_map(fn (array $pick): array => ['id' => $pick['right'], 'days' => $pick['days']], ClosestDatePairs::pick($options));
    }

    private function offer(BankStatementLine $line, int $journalLineId, int $confidence, string $reason): int
    {
        // Compare-and-set: someone may be accepting the line right now.
        return BankStatementLine::query()
            ->whereKey($line->id)
            ->where('match_status', StatementLineMatchStatus::Unmatched->value)
            ->whereNull('created_journal_entry_id')
            ->update([
                'match_status' => StatementLineMatchStatus::Suggested->value,
                'matched_journal_line_id' => $journalLineId,
                'match_confidence' => $confidence,
                'match_reason' => $reason,
            ]);
    }
}
