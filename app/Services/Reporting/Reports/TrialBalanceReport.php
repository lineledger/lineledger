<?php

namespace App\Services\Reporting\Reports;

use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\Company;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonInterface;

/**
 * A trial balance as of a date: every account with a non-zero balance in its
 * debit or credit column. Shared by the MCP trial-balance tool and
 * GET /api/v1/reports/trial-balance, so the two can't disagree.
 */
final class TrialBalanceReport
{
    public function __construct(private readonly ReportCalculator $calculator) {}

    /**
     * @return array{rows: list<array{account: Account, debit_cents: int, credit_cents: int, in_debit_column: bool}>, total_debit_cents: int, total_credit_cents: int}
     */
    public function build(Company $company, CarbonInterface $asOf): array
    {
        $rows = [];
        $debits = 0;
        $credits = 0;

        foreach ($this->calculator->trialBalance($company, $asOf) as $row) {
            /** @var Account $account */
            $account = $row['account'];
            $balance = (int) $row['balance'];
            $amount = abs($balance);
            $inDebit = self::landsInDebitColumn($account->normal_balance, $balance);

            $rows[] = [
                'account' => $account,
                'debit_cents' => $inDebit ? $amount : 0,
                'credit_cents' => $inDebit ? 0 : $amount,
                'in_debit_column' => $inDebit,
            ];

            $inDebit ? $debits += $amount : $credits += $amount;
        }

        return ['rows' => $rows, 'total_debit_cents' => $debits, 'total_credit_cents' => $credits];
    }

    /**
     * A positive balance sits on the account's normal side; a negative (contra)
     * balance flips to the opposite column.
     */
    public static function landsInDebitColumn(NormalBalance $normalBalance, int $balance): bool
    {
        $normalIsDebit = $normalBalance === NormalBalance::Debit;

        return $balance >= 0 ? $normalIsDebit : ! $normalIsDebit;
    }
}
