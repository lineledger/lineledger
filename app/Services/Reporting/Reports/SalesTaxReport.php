<?php

namespace App\Services\Reporting\Reports;

use App\Models\Company;
use App\Models\TaxAgency;
use App\Services\Reporting\ReportCalculator;
use App\Services\Tax\FlatRateFigures;
use App\Services\Tax\TaxReturnCalculator;
use App\Services\Tax\TaxReturnFigures;
use Carbon\CarbonInterface;

/**
 * Sales tax collected, paid and owed per agency for a period. An agency on
 * HMRC's Flat Rate Scheme for any day of it takes its figures from the tax
 * return's own sums (its net owed isn't collected less paid); every other
 * agency is summed from the ledger. Shared by the MCP sales-tax tool and
 * GET /api/v1/reports/sales-tax.
 */
final class SalesTaxReport
{
    public function __construct(
        private readonly ReportCalculator $calculator,
        private readonly TaxReturnCalculator $returns,
    ) {}

    /**
     * @return array{agencies: list<array{agency: TaxAgency, collected_cents: int, paid_cents: int, net_cents: int, flat_rate: FlatRateFigures|null}>, total_collected_cents: int, total_paid_cents: int, total_net_cents: int, flat_rate_effect_cents: int|null}
     */
    public function build(Company $company, CarbonInterface $start, CarbonInterface $end): array
    {
        $rows = [];
        $collectedTotal = 0;
        $paidTotal = 0;
        $netTotal = 0;
        $flatRateEffect = null;

        foreach (TaxAgency::all() as $agency) {
            $flatRate = $this->flatRate($agency, $start, $end);

            if ($flatRate !== null) {
                [$collected, $paid, $net, $figures] = [$flatRate['figures']->collectedCents, $flatRate['figures']->paidCents, $flatRate['figures']->netCents, $flatRate['figures']->flatRate];
                $flatRateEffect = ($flatRateEffect ?? 0) + (int) $figures?->effectOnNetCents();
            } else {
                $ledger = $this->calculator->salesTaxForAgency($agency, $start, $end);
                [$collected, $paid, $net, $figures] = [$ledger['collected'], $ledger['paid'], $ledger['net'], null];
            }

            $rows[] = ['agency' => $agency, 'collected_cents' => $collected, 'paid_cents' => $paid, 'net_cents' => $net, 'flat_rate' => $figures];
            $collectedTotal += $collected;
            $paidTotal += $paid;
            $netTotal += $net;
        }

        return [
            'agencies' => $rows,
            'total_collected_cents' => $collectedTotal,
            'total_paid_cents' => $paidTotal,
            'total_net_cents' => $netTotal,
            'flat_rate_effect_cents' => $flatRateEffect,
        ];
    }

    /**
     * The tax return's figures for an agency on the Flat Rate Scheme for any
     * day of the period; null for every other agency.
     *
     * @return array{figures: TaxReturnFigures}|null
     */
    private function flatRate(TaxAgency $agency, CarbonInterface $start, CarbonInterface $end): ?array
    {
        $scheme = $agency->flatRateScheme();

        if ($scheme === null || ! $scheme->appliesWithin($start, $end)) {
            return null;
        }

        $figures = $this->returns->calculate($agency, $start, $end);

        return $figures->flatRate !== null ? ['figures' => $figures] : null;
    }
}
