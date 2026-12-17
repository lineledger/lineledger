<?php

namespace App\Services\Banking\Import;

use App\Actions\Banking\ResolvePossibleMatch;
use App\Enums\BankStatementImportStatus;
use App\Enums\StatementLineMatchStatus;
use App\Models\BankStatementLine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Finds entries that reached the books after their statement was imported: a
 * customer payment or a deposit recorded while its bank line waited in For
 * Review. {@see StatementMatcher} only looks while a file is being imported, so
 * without this the line stays an ordinary one and accepting it counts the
 * money twice.
 *
 * A line whose amount is the same and whose date is within the import's
 * tolerance becomes a Possible match, which a person confirms or rejects
 * ({@see ResolvePossibleMatch}); nothing is matched by itself and nothing
 * posts. An entry another statement line already has, or one rejected for this
 * line before, is not offered.
 */
final class LateMatchFinder
{
    public function __construct(private readonly UnclearedBookLines $bookLines) {}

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
            ->whereHas('import', fn ($q) => $q->where('status', BankStatementImportStatus::Committed->value))
            ->with('account.company')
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

        $tolerance = (int) config('banking.statement_import.match.date_tolerance_days', 4);
        $dates = $lines->map(fn (BankStatementLine $line): string => CarbonImmutable::parse($line->txn_date)->toDateString());

        $candidates = $this->bookLines->byAmount(
            $account,
            CarbonImmutable::parse((string) $dates->min())->subDays($tolerance),
            CarbonImmutable::parse((string) $dates->max())->addDays($tolerance),
        );

        if ($candidates === []) {
            return 0;
        }

        $taken = BankStatementLine::query()
            ->where('account_id', $account->id)
            ->whereNotNull('matched_journal_line_id')
            ->where('match_status', '!=', StatementLineMatchStatus::Ignored->value)
            ->pluck('matched_journal_line_id')
            ->mapWithKeys(fn ($id): array => [(int) $id => true])
            ->all();

        $found = 0;

        foreach ($lines as $line) {
            $date = CarbonImmutable::parse($line->txn_date);
            $best = null;

            foreach ($candidates[(int) $line->amount_cents] ?? [] as $candidate) {
                $days = (int) abs($candidate['date']->diffInDays($date));

                if ($days <= $tolerance
                    && ! isset($taken[$candidate['id']])
                    && ! in_array($candidate['entry_id'], $line->rejectedJournalEntryIds(), true)
                    && ($best === null || $days < $best['days'])) {
                    $best = ['id' => $candidate['id'], 'days' => $days];
                }
            }

            if ($best === null) {
                continue;
            }

            // Compare-and-set: someone may be accepting the line right now.
            $updated = BankStatementLine::query()
                ->whereKey($line->id)
                ->where('match_status', StatementLineMatchStatus::Unmatched->value)
                ->whereNull('created_journal_entry_id')
                ->update([
                    'match_status' => StatementLineMatchStatus::Suggested->value,
                    'matched_journal_line_id' => $best['id'],
                    'match_confidence' => $best['days'] === 0 ? 100 : 85,
                    'match_reason' => __('Found in your books after the statement was imported.'),
                ]);

            if ($updated > 0) {
                $taken[$best['id']] = true;
                $found++;
            }
        }

        return $found;
    }
}
