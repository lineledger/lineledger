<?php

namespace App\Services\Reporting\Reports;

use App\Enums\AccountType;
use App\Models\Company;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonInterface;

/**
 * Balance-sheet totals as of a date: assets, liabilities, and equity split into
 * the equity accounts, prior years' retained earnings and this year's net
 * income. Shared by the MCP balance-sheet tool and
 * GET /api/v1/reports/balance-sheet.
 */
final class BalanceSheetReport
{
    public function __construct(private readonly ReportCalculator $calculator) {}

    /**
     * @return array{assets_cents: int, liabilities_cents: int, equity_accounts_cents: int, prior_retained_earnings_cents: int, net_income_cents: int, total_equity_cents: int, liabilities_and_equity_cents: int}
     */
    public function build(Company $company, CarbonInterface $asOf): array
    {
        $assets = $this->calculator->totalForTypeAsOf($company, AccountType::Asset, $asOf);
        $liabilities = $this->calculator->totalForTypeAsOf($company, AccountType::Liability, $asOf);
        $equityPosted = $this->calculator->totalForTypeAsOf($company, AccountType::Equity, $asOf);
        $prior = $this->calculator->priorRetainedEarnings($company, $asOf);
        $netIncome = $this->calculator->netIncomeYtd($company, $asOf);
        $totalEquity = $equityPosted + $prior + $netIncome;

        return [
            'assets_cents' => $assets,
            'liabilities_cents' => $liabilities,
            'equity_accounts_cents' => $equityPosted,
            'prior_retained_earnings_cents' => $prior,
            'net_income_cents' => $netIncome,
            'total_equity_cents' => $totalEquity,
            'liabilities_and_equity_cents' => $liabilities + $totalEquity,
        ];
    }
}
