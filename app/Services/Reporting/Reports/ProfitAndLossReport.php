<?php

namespace App\Services\Reporting\Reports;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Company;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonInterface;

/**
 * Income and expenses for a period, by account (accounts with no activity
 * left out), in account-code order. Shared by the MCP profit-and-loss tool and
 * GET /api/v1/reports/profit-and-loss.
 */
final class ProfitAndLossReport
{
    public function __construct(private readonly ReportCalculator $calculator) {}

    /**
     * @return array{income: list<array{account: Account, amount_cents: int}>, expenses: list<array{account: Account, amount_cents: int}>, total_income_cents: int, total_expense_cents: int, net_income_cents: int}
     */
    public function build(Company $company, CarbonInterface $start, CarbonInterface $end): array
    {
        $income = $this->activityByAccount(AccountType::Income, $start, $end);
        $expenses = $this->activityByAccount(AccountType::Expense, $start, $end);

        $totalIncome = array_sum(array_column($income, 'amount_cents'));
        $totalExpense = array_sum(array_column($expenses, 'amount_cents'));

        return [
            'income' => $income,
            'expenses' => $expenses,
            'total_income_cents' => $totalIncome,
            'total_expense_cents' => $totalExpense,
            'net_income_cents' => $totalIncome - $totalExpense,
        ];
    }

    /**
     * @return list<array{account: Account, amount_cents: int}>
     */
    private function activityByAccount(AccountType $type, CarbonInterface $start, CarbonInterface $end): array
    {
        return Account::query()
            ->where('type', $type)
            ->orderBy('code')
            ->get()
            ->map(fn (Account $account): array => [
                'account' => $account,
                'amount_cents' => $this->calculator->periodChange($account, $start, $end),
            ])
            ->reject(fn (array $line): bool => $line['amount_cents'] === 0)
            ->values()
            ->all();
    }
}
