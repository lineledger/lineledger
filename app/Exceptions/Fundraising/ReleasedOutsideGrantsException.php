<?php

namespace App\Exceptions\Fundraising;

use App\Models\Account;
use App\Support\Money;
use InvalidArgumentException;

/**
 * An entry made outside the grants has already released money a deferred account
 * held for them, so nothing more can be recognized from it until that entry is
 * gone: the grant it was for hasn't counted the release.
 */
final class ReleasedOutsideGrantsException extends InvalidArgumentException
{
    public function __construct(
        public readonly Account $account,
        public readonly int $releasedCents,
        /** The first day the account was short of the grants' money. */
        public readonly string $since,
        string $currency,
    ) {
        parent::__construct(__(':amount held for grants in :account has already been released outside the grants, by a manual entry or from the Statement of Operations. Delete or void that entry first, then recognize the revenue from the grant’s own page.', [
            'amount' => Money::fromCents($releasedCents, $currency)->format(),
            'account' => $account->code.' '.$account->displayName(),
        ]));
    }

    /** The account's ledger from the day it happened, where the entry can be opened. */
    public function ledgerUrl(string $companySlug): string
    {
        return route('reports.general-ledger', ['company' => $companySlug, 'account' => $this->account->id, 'start' => $this->since]);
    }
}
