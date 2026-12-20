<?php

namespace App\Services\Fundraising;

use App\Actions\Accounting\RecognizeDeferredContribution as RecognizeFromStatement;
use App\Enums\AccountType;
use App\Enums\GrantStatus;
use App\Exceptions\Fundraising\ReleasedOutsideGrantsException;
use App\Models\Account;
use App\Models\Grant;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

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
 * Neither page releases anything while money held for grants is already gone from
 * the account by another entry ({@see self::ensureGrantsAreWhole()}).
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
        return $this->lowestFrom($liability, $date, JournalLine::query()->whereNotIn('journal_entry_id', $this->grantEntries($liability)));
    }

    /**
     * Refuse any release while an entry outside the grants has taken money the
     * account held for them: the grant it was for hasn't counted it, so the same
     * amount would be recognized again, out of another grant's or a donor's money.
     *
     * This looks at every day, not at today's balance: a gift received after such
     * an entry covers the shortfall but doesn't give the grant its money back. An
     * entry that does (a void, or one that takes the revenue back) undoes the
     * release, whenever it is dated.
     *
     * @throws ReleasedOutsideGrantsException
     */
    public function ensureGrantsAreWhole(Account $liability, string $currency): void
    {
        $outsideLines = fn (): Builder => JournalLine::query()->whereNotIn('journal_entry_id', $this->grantEntries($liability));

        $grants = $this->netByDay($liability, JournalLine::query()->whereIn('journal_entry_id', $this->grantEntries($liability)));
        $outside = $this->netByDay($liability, $outsideLines());
        $putBack = $this->netByDay($liability, $outsideLines()
            ->where('credit_cents', '>', 0)
            ->whereIn('journal_entry_id', JournalLine::query()
                ->where('debit_cents', '>', 0)
                ->whereIn('account_id', Account::query()->withoutGlobalScopes()
                    ->where('company_id', $liability->company_id)
                    ->where('type', AccountType::Income->value)
                    ->select('id'))
                ->select('journal_entry_id')));

        $held = $missing = 0;
        $since = null;
        $free = (int) $putBack->sum();

        foreach ($grants->keys()->merge($outside->keys())->unique()->sort() as $day) {
            $held += $grants->get($day, 0);
            $free += $outside->get($day, 0) - $putBack->get($day, 0);
            $taken = min(max(0, $held), max(0, -$free));

            if ($taken > 0) {
                $since ??= $day;
                $missing = max($missing, $taken);
            }
        }

        if ($since !== null) {
            throw new ReleasedOutsideGrantsException($liability, $missing, $since, $currency);
        }
    }

    /**
     * The entries of the grants that aren't void: awards and their releases.
     *
     * @return Builder<JournalEntry>
     */
    private function grantEntries(Account $liability): Builder
    {
        return JournalEntry::query()->withoutGlobalScopes()
            ->where('company_id', $liability->company_id)
            ->where('source_type', Grant::class)
            ->whereIn('source_id', Grant::query()->withoutGlobalScopes()
                ->where('company_id', $liability->company_id)
                ->where('status', '!=', GrantStatus::Void->value)
                ->select('id'))
            ->select('id');
    }

    /**
     * The lowest credit balance those lines give the account on the date or any
     * later one.
     *
     * @param  Builder<JournalLine>  $lines
     */
    private function lowestFrom(Account $liability, string $date, Builder $lines): int
    {
        [$before, $after] = $this->netByDay($liability, $lines)->partition(fn (int $cents, string $day): bool => $day <= $date);

        $balance = $lowest = (int) $before->sum();

        foreach ($after as $cents) {
            $balance += $cents;
            $lowest = min($lowest, $balance);
        }

        return $lowest;
    }

    /**
     * What those posted lines add to the account's credit balance each day, oldest first.
     *
     * @param  Builder<JournalLine>  $lines
     * @return Collection<string, int>
     */
    private function netByDay(Account $liability, Builder $lines): Collection
    {
        return $lines
            ->where('account_id', $liability->id)
            ->where('is_posted', true)
            ->groupBy('entry_date')
            ->orderBy('entry_date')
            ->toBase()
            ->selectRaw('entry_date, SUM(credit_cents - debit_cents) AS net_cents')
            ->get()
            ->mapWithKeys(fn (object $day): array => [substr((string) $day->entry_date, 0, 10) => (int) $day->net_cents]);
    }
}
