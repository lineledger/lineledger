<?php

namespace App\Actions\Accounting;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Services\Fundraising\DeferredContributionBalance;
use App\Services\Posting\JournalPoster;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Recognizes a previously deferred restricted contribution as revenue under the
 * ASNPO deferral method: DR the deferred-contribution liability / CR the matching
 * revenue account. Builds a balanced two-line entry through {@see SaveJournalEntry}
 * and posts it via {@see JournalPoster}, so balance and period-lock enforcement
 * apply. Refuses to take the liability below zero on the recognition date or any
 * later one, or to use what it holds for grants, which are recognized from their
 * own page ({@see DeferredContributionBalance}).
 */
final class RecognizeDeferredContribution
{
    public function __construct(
        protected SaveJournalEntry $saveJournalEntry,
        protected JournalPoster $poster,
        protected DeferredContributionBalance $deferred,
    ) {}

    public function handle(
        Company $company,
        int $liabilityAccountId,
        int $revenueAccountId,
        int $amountCents,
        string $date,
        ?string $memo = null,
    ): JournalEntry {
        if ($amountCents <= 0) {
            throw new InvalidArgumentException(__('The amount to recognize must be greater than zero.'));
        }

        $date = CarbonImmutable::parse($date)->toDateString();

        return DB::transaction(function () use ($company, $liabilityAccountId, $revenueAccountId, $amountCents, $date, $memo): JournalEntry {
            $liability = $this->ensureAccount($this->deferred->lock($liabilityAccountId), $company, $liabilityAccountId, AccountType::Liability);
            $revenue = $this->ensureAccount(Account::withoutGlobalScopes()->find($revenueAccountId), $company, $revenueAccountId, AccountType::Income);

            $this->ensureStillDeferred($company, $liability, $amountCents, $date);

            $entry = $this->saveJournalEntry->handle([
                'entry_date' => $date,
                'memo' => $memo ?: __('Recognize deferred contribution'),
                'lines' => [
                    ['account_id' => $liability->id, 'debit_cents' => $amountCents, 'credit_cents' => 0],
                    ['account_id' => $revenue->id, 'debit_cents' => 0, 'credit_cents' => $amountCents],
                ],
            ]);

            return $this->poster->post($entry);
        });
    }

    protected function ensureStillDeferred(Company $company, Account $liability, int $amountCents, string $date): void
    {
        $this->deferred->ensureGrantsAreWhole($liability, (string) $company->currency_code);

        $money = fn (int $cents): string => Money::fromCents(max(0, $cents), (string) $company->currency_code)->format();
        $left = $this->deferred->recognizableCents($liability, $date);

        if ($amountCents > $left) {
            throw new InvalidArgumentException(__('Only :amount can be recognized on :date. More would take the deferred account below zero on that date or later, so the rest may already have been recognized.', [
                'amount' => $money($left),
                'date' => $date,
            ]));
        }

        $outsideGrants = $this->deferred->recognizableOutsideGrantsCents($liability, $date);

        if ($amountCents > $outsideGrants) {
            throw new InvalidArgumentException(__('Only :amount can be recognized here. The rest of this account is held for grants: open the grant and select Recognize revenue.', [
                'amount' => $money($outsideGrants),
            ]));
        }
    }

    /**
     * Refuse an account that isn't the company's, or isn't the type it has to be.
     */
    protected function ensureAccount(?Account $account, Company $company, int $accountId, AccountType $type): Account
    {
        if ($account === null || (int) $account->company_id !== (int) $company->id || $account->type !== $type) {
            throw new InvalidArgumentException(__('Account :account is not a valid :type account for this organization.', ['account' => $accountId, 'type' => $type->value]));
        }

        return $account;
    }
}
