<?php

namespace App\Services\Banking;

use App\Models\Account;
use App\Models\BankStatementLine;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\Posting\JournalPoster;
use Illuminate\Support\Collection;

/**
 * Keeps bank statement lines on their entry while its lines are written anew.
 *
 * Saving a posted entry again, or reposting its document, deletes its lines and
 * writes new ones, and the database clears every `matched_journal_line_id` that
 * named an old one. The statement line then looked as if it had no entry, and
 * the entry as if no statement line had it. {@see JournalPoster} holds the links
 * as it clears the lines and attaches them once the new ones are in place, each
 * to a line on the same account for the same amount. A link whose amount or
 * account changed is let go: the entry isn't that bank transaction any more.
 */
final class StatementLineLinks
{
    /**
     * @var array<int, list<array{account: Account, cents: int, lines: list<int>}>> by entry id: each old line that had
     *                                                                              statement lines, and which
     */
    private array $held = [];

    /** Call it just before an entry's lines are deleted. */
    public function hold(JournalEntry $entry): void
    {
        unset($this->held[$entry->id]);

        $linked = BankStatementLine::query()
            ->whereIn('matched_journal_line_id', JournalLine::query()->where('journal_entry_id', $entry->id)->select('id'))
            ->get(['id', 'account_id', 'matched_journal_line_id']);

        foreach ($linked->groupBy('account_id') as $accountId => $statementLines) {
            $account = Account::query()->find($accountId);

            if ($account === null) {
                continue;
            }

            $byBookLine = $statementLines->groupBy('matched_journal_line_id');

            foreach ($this->amountsOn($entry, $account) as $bookLineId => $cents) {
                if ($byBookLine->has($bookLineId)) {
                    $this->held[$entry->id][] = [
                        'account' => $account,
                        'cents' => $cents,
                        'lines' => array_values($byBookLine->get($bookLineId)->map(fn (BankStatementLine $line): int => (int) $line->id)->all()),
                    ];
                }
            }
        }
    }

    /** Call it once the entry's new lines are saved. Does nothing when no link was held. */
    public function attach(JournalEntry $entry): void
    {
        $held = $this->held[$entry->id] ?? [];
        unset($this->held[$entry->id]);

        foreach (collect($held)->groupBy(fn (array $link): int => (int) $link['account']->id) as $links) {
            $new = $this->amountsOn($entry, $links->first()['account']);

            foreach ($links as $link) {
                $bookLineId = $new->search($link['cents'], strict: true);

                if ($bookLineId === false) {
                    continue;
                }

                $new->forget($bookLineId); // one old line, one new line

                BankStatementLine::query()
                    ->whereKey($link['lines'])
                    ->whereNull('matched_journal_line_id')
                    ->update(['matched_journal_line_id' => $bookLineId]);
            }
        }
    }

    /**
     * What each of the entry's lines on an account moves, in the account's own
     * currency: what a statement line is compared with.
     *
     * @return Collection<int, int> signed cents by journal line id
     */
    private function amountsOn(JournalEntry $entry, Account $account): Collection
    {
        $amounts = AccountCurrencyAmounts::for($account);

        return $amounts->withAmounts(JournalLine::query()
            ->where('journal_entry_id', $entry->id)
            ->where('account_id', $account->id))
            ->orderBy('line_order')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (JournalLine $line): array => [(int) $line->id => $amounts->signedCents($line)]);
    }
}
