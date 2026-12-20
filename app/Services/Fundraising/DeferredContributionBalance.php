<?php

namespace App\Services\Fundraising;

use App\Actions\Accounting\RecognizeDeferredContribution as RecognizeFromStatement;
use App\Enums\GrantStatus;
use App\Models\Account;
use App\Models\Grant;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use Illuminate\Database\Eloquent\Builder;

/**
 * How much of a deferred-contribution liability can still be recognized. Two
 * places release it, a grant's own Recognize dialog and the Statement of
 * Operations dialog ({@see RecognizeFromStatement}), and both ask here, so each
 * sees what the other has released.
 *
 * A release lowers the account on its date and on every later one, so what is
 * left is the LOWEST balance from that date on, not the balance on the date: a
 * release dated before another one would otherwise count the same money again.
 *
 * Ask inside the transaction that posts the release, after lock(): a second
 * release then waits for the first, and sees it.
 */
final class DeferredContributionBalance
{
    /**
     * Lock the liability account's row until the transaction ends. Call it before
     * the transaction's first ordinary read: on MySQL that read fixes what the
     * transaction can see, and it has to include the release this one waited for.
     */
    public function lock(int $accountId): ?Account
    {
        return Account::query()->withoutGlobalScopes()->whereKey($accountId)->lockForUpdate()->first();
    }

    /** What can be recognized on a date from the whole account, grants included. */
    public function recognizableCents(Account $liability, string $date): int
    {
        return $this->lowestFrom($liability, $date, JournalLine::query());
    }

    /**
     * What can be recognized on a date without using what the account holds for
     * grants. Every grant and deferred donation may share one account, and a
     * grant counts its own releases: money released past it would leave the
     * grant free to release the same amount again.
     */
    public function recognizableOutsideGrantsCents(Account $liability, string $date): int
    {
        $grants = Grant::query()->withoutGlobalScopes()
            ->where('company_id', $liability->company_id)
            ->where('status', '!=', GrantStatus::Void->value)
            ->select('id');

        $grantEntries = JournalEntry::query()->withoutGlobalScopes()
            ->where('company_id', $liability->company_id)
            ->where('source_type', Grant::class)
            ->whereIn('source_id', $grants)
            ->select('id');

        return $this->lowestFrom($liability, $date, JournalLine::query()->whereNotIn('journal_entry_id', $grantEntries));
    }

    /**
     * The lowest credit balance those lines give the account on the date or any
     * later one.
     *
     * @param  Builder<JournalLine>  $lines
     */
    private function lowestFrom(Account $liability, string $date, Builder $lines): int
    {
        $days = $lines
            ->where('account_id', $liability->id)
            ->where('is_posted', true)
            ->groupBy('entry_date')
            ->orderBy('entry_date')
            ->toBase()
            ->selectRaw('entry_date, SUM(credit_cents - debit_cents) AS net_cents')
            ->get()
            ->groupBy(fn (object $day): string => substr((string) $day->entry_date, 0, 10) <= $date ? 'before' : 'after');

        $balance = $lowest = (int) $days->get('before')?->sum('net_cents');

        foreach ($days->get('after') ?? [] as $day) {
            $balance += (int) $day->net_cents;
            $lowest = min($lowest, $balance);
        }

        return $lowest;
    }
}
