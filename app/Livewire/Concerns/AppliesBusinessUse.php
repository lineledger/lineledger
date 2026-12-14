<?php

namespace App\Livewire\Concerns;

use App\Enums\AccountType;
use App\Models\Account;
use App\Support\Tax\BusinessUseShare;

/**
 * Host side of the Business % cell (`<x-business-use-cell>`) on the expense,
 * cheque, bill and reimbursement forms: a mixed-use cost (a home phone used 60%
 * for work) is entered as its full receipt, and the line books only the
 * business share of the amount and of each tax. See {@see BusinessUseShare}.
 *
 * The host declares `public Company $company` and `public array $lines`, each
 * line carrying a `business_use_percent` string ('' = 100%). Inputs on a line
 * (amount, quantity × price, typed taxes) stay receipt figures; the host's
 * recalcLine() runs its usual maths and passes the result through
 * {@see businessShareOf()} for the totals it shows, so the form previews what
 * the Action will store and the poster will post.
 */
trait AppliesBusinessUse
{
    /**
     * Whether the Business % column shows: the company tracks business use, or
     * a line already carries a percent (so editing an older document after the
     * switch went off still shows, and keeps, what it books).
     */
    public function showsBusinessUse(): bool
    {
        if ($this->company->tracksBusinessUse()) {
            return true;
        }

        foreach ($this->lines as $line) {
            if (BusinessUseShare::tryNormalize($line['business_use_percent'] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The percent a line picks up from its account: the account's Business use
     * %, while the company tracks it; '' (100%) otherwise.
     */
    protected function businessUseDefaultFor(mixed $accountId): string
    {
        if (! $accountId || ! $this->company->tracksBusinessUse()) {
            return '';
        }

        $account = Account::query()->find($accountId, ['id', 'type', 'business_use_percent']);

        if ($account === null || $account->type !== AccountType::Expense || $account->business_use_percent === null) {
            return '';
        }

        return BusinessUseShare::label($account->business_use_percent);
    }

    /**
     * Picking an account on a line brings that account's percent, replacing
     * whatever the line had: the percent belongs to the account. The user can
     * change it on the line afterwards.
     */
    protected function applyBusinessUseDefault(int $i, mixed $accountId): void
    {
        $this->lines[$i]['business_use_percent'] = $this->businessUseDefaultFor($accountId);
    }

    /**
     * The line's percent as stored (null = 100%), forgiving a value still being
     * typed.
     */
    protected function businessUsePercentOf(int $i): ?string
    {
        return BusinessUseShare::tryNormalize($this->lines[$i]['business_use_percent'] ?? null);
    }

    /**
     * The business share of a receipt figure on line $i.
     */
    protected function businessShareOf(int $i, int $cents): int
    {
        return BusinessUseShare::of($cents, $this->businessUsePercentOf($i));
    }

    /**
     * A stored percent as the form shows it: '' for 100%, else "60" / "33.33".
     */
    protected static function businessUseInput(mixed $storedPercent): string
    {
        return $storedPercent === null ? '' : BusinessUseShare::label((string) $storedPercent);
    }

    /**
     * The percent a save sends to the Action: the line's own, blank as null.
     * The Action validates and normalizes it (100 → null).
     *
     * @param  array<string, mixed>  $line
     */
    protected function businessUseForSave(array $line): ?string
    {
        $value = trim((string) ($line['business_use_percent'] ?? ''));

        return $value === '' ? null : $value;
    }

    /**
     * Validation rules for the per-line percent.
     *
     * @return array<string, list<string>>
     */
    protected function businessUseRules(string $prefix = 'lines'): array
    {
        return [
            $prefix.'.*.business_use_percent' => ['nullable', 'numeric', 'gt:0', 'max:100'],
        ];
    }
}
