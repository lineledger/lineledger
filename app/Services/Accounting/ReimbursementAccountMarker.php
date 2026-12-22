<?php

namespace App\Services\Accounting;

use App\Enums\AccountRole;
use App\Enums\AccountSubtype;
use App\Enums\BillType;
use App\Enums\PayrollAccount;
use App\Models\Account;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Gives an organization's Employee Reimbursements Payable account its role
 * where it has none: until 1.6.0 the account was found by its name, so one that
 * had been renamed was lost.
 *
 * It is never guessed. The account is the one still named that, or else the one
 * system account the organization's reimbursements were posted to, or else, with
 * none posted, the one that has the code it was seeded with while every other
 * system account like it is a payroll account under its own code.
 */
final class ReimbursementAccountMarker
{
    private const SEEDED_CODE = '2300';

    /**
     * @return array{marked: list<int>, unclear: bool} the accounts given the role, and whether there
     *                                                 is one that can't be told from the others
     */
    public function mark(int $companyId, bool $dryRun = false): array
    {
        $accounts = Account::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->where('is_system', true)
            ->where('subtype', AccountSubtype::CurrentLiability->value)
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'system_role']);

        if ($accounts->contains(fn (Account $account): bool => $account->getAttribute('system_role') === AccountRole::EmployeeReimbursements)) {
            return ['marked' => [], 'unclear' => false];
        }

        $payrollCodes = $this->payrollCodes();
        $others = $accounts->reject(fn (Account $account): bool => $account->getAttribute('system_role') !== null || in_array((string) $account->code, $payrollCodes, true));
        $ids = $this->find($accounts, $others, $payrollCodes, $companyId);

        if ($ids !== [] && ! $dryRun) {
            DB::table('accounts')->whereIn('id', $ids)->update(['system_role' => AccountRole::EmployeeReimbursements->value]);
        }

        return ['marked' => $ids, 'unclear' => $ids === [] && $others->isNotEmpty()];
    }

    /**
     * @param  Collection<int, Account>  $accounts  the organization's system current liabilities
     * @param  Collection<int, Account>  $others  those of them that don't have a payroll account's code
     * @param  list<string>  $payrollCodes
     * @return list<int>
     */
    private function find(Collection $accounts, Collection $others, array $payrollCodes, int $companyId): array
    {
        $named = $accounts->where('name', AccountRole::EmployeeReimbursements->seededName());

        if ($named->isNotEmpty()) {
            return $this->ids($named);
        }

        $used = $this->usedByReimbursements($companyId, $this->ids($accounts));

        if ($used !== []) {
            return count($used) === 1 ? $used : [];
        }

        // A payroll account that has lost its code could be the one left over.
        $payroll = $accounts->count() - $others->count();

        return $others->count() === 1
            && (string) $others->first()?->code === self::SEEDED_CODE
            && ($payroll === 0 || $payroll === count($payrollCodes))
                ? $this->ids($others)
                : [];
    }

    /**
     * Which of these accounts reimbursements were credited to, or paid from.
     *
     * @param  list<int>  $accountIds
     * @return list<int>
     */
    private function usedByReimbursements(int $companyId, array $accountIds): array
    {
        $owed = DB::table('journal_lines as l')
            ->join('bills as d', 'd.journal_entry_id', '=', 'l.journal_entry_id')
            ->where('d.company_id', $companyId)
            ->where('d.bill_type', BillType::Reimbursement->value)
            ->whereIn('l.account_id', $accountIds)
            ->where('l.credit_cents', '>', 0)
            ->distinct()
            ->pluck('l.account_id');

        $paid = DB::table('journal_lines as l')
            ->join('bill_payments as d', 'd.journal_entry_id', '=', 'l.journal_entry_id')
            ->where('d.company_id', $companyId)
            ->where('d.payment_type', BillType::Reimbursement->value)
            ->whereIn('l.account_id', $accountIds)
            ->where('l.debit_cents', '>', 0)
            ->distinct()
            ->pluck('l.account_id');

        return array_values($owed->concat($paid)->map(fn ($id): int => (int) $id)->unique()->all());
    }

    /**
     * The codes of the system current liabilities payroll is seeded with.
     *
     * @return list<string>
     */
    private function payrollCodes(): array
    {
        return array_values(array_map(
            fn (PayrollAccount $account): string => $account->code(),
            array_filter(
                PayrollAccount::cases(),
                fn (PayrollAccount $account): bool => $account->isSystem() && $account->subtype() === AccountSubtype::CurrentLiability,
            ),
        ));
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @return list<int>
     */
    private function ids(Collection $accounts): array
    {
        return array_values($accounts->map(fn (Account $account): int => (int) $account->id)->all());
    }
}
