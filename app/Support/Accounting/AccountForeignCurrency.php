<?php

namespace App\Support\Accounting;

use App\Models\Account;
use App\Models\Company;

/**
 * The foreign currency of a bank or card account, for the transactions that
 * take their currency from one (cheques, expenses, deposits) rather than from
 * a customer or vendor.
 */
final class AccountForeignCurrency
{
    /**
     * The account's currency code when it is a foreign one, upper-cased; null
     * when the account is in the home currency, or is not one of this
     * organization's accounts.
     */
    public static function of(Company $company, mixed $accountId): ?string
    {
        $code = $accountId === null ? null : Account::query()->whereKey($accountId)->value('currency_code');

        return $code === null || $company->isHomeCurrency($code) ? null : mb_strtoupper((string) $code);
    }
}
