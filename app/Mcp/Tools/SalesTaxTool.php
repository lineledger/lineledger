<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Activity;
use App\Mcp\Concerns\AnswersBusinessQuestions;
use App\Models\TaxAgency;
use App\Services\Reporting\ReportCalculator;
use App\Services\Tax\FlatRateFigures;
use App\Services\Tax\TaxReturnCalculator;
use App\Services\Tax\TaxReturnFigures;
use App\Support\Tax\FlatRateScheme;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class SalesTaxTool extends Tool
{
    use AnswersBusinessQuestions;

    protected string $title = 'Sales Tax Summary';

    protected string $description = 'Summarizes sales tax collected, paid, and net owed per tax agency for a period. All figures are in the company\'s home currency. This tool is read-only and never modifies data.';

    public function handle(Request $request): Response
    {
        if ($denied = $this->requireAbility('tax:read')) {
            return $denied;
        }

        if ($denied = $this->requirePermission(Activity::TaxReturns)) {
            return $denied;
        }

        $period = $this->resolvePeriod($request);

        $agencies = TaxAgency::all();

        if ($agencies->isEmpty()) {
            return Response::text("No tax agencies are configured for {$this->company()->name}.");
        }

        $calculator = app(ReportCalculator::class);
        $returns = app(TaxReturnCalculator::class);

        $totalCollected = 0;
        $totalPaid = 0;
        $totalNet = 0;
        $totalFlatRate = null;

        $lines = [
            "Company: {$this->company()->name}",
            "Period: {$period['label']}",
            'Sales tax by agency (collected / paid / net owed):',
            '',
        ];

        foreach ($agencies as $agency) {
            $onScheme = $this->schemeFigures($returns, $agency, $period['start'], $period['end']);

            if ($onScheme !== null) {
                // Under HMRC's Flat Rate Scheme the net owing is not collected
                // less paid, so it comes from the tax return's own sums.
                [$collected, $paid, $net] = [$onScheme->collectedCents, $onScheme->paidCents, $onScheme->netCents];
                $totalFlatRate = ($totalFlatRate ?? 0) + (int) $onScheme->flatRate?->effectOnNetCents();
            } else {
                $figures = $calculator->salesTaxForAgency($agency, $period['start'], $period['end']);

                $collected = (int) ($figures['collected'] ?? 0);
                $paid = (int) ($figures['paid'] ?? 0);
                $net = (int) ($figures['net'] ?? 0);
            }

            $totalCollected += $collected;
            $totalPaid += $paid;
            $totalNet += $net;

            $lines[] = "- {$agency->name}: collected {$this->money($collected)}, paid {$this->money($paid)}, net owed {$this->money($net)}";

            if ($onScheme?->flatRate !== null) {
                array_push($lines, ...$this->flatRateLines($onScheme->flatRate));
            }
        }

        $lines[] = '';
        $lines[] = "Total collected: {$this->money($totalCollected)}";
        $lines[] = "Total paid: {$this->money($totalPaid)}";

        if ($totalFlatRate !== null) {
            // The row that makes the totals add up when an agency is on the scheme.
            $lines[] = "Flat Rate Scheme effect on net owed: {$this->money($totalFlatRate)}";
        }

        $lines[] = "Total net owed: {$this->money($totalNet)}";

        return Response::text(implode("\n", $lines));
    }

    /**
     * The tax return's figures for an agency that is on HMRC's Flat Rate
     * Scheme for any day of the period, with nothing left off or ticked as
     * outside the scheme; null for every other agency, which is summed from
     * the ledger as it always has been.
     */
    private function schemeFigures(TaxReturnCalculator $returns, TaxAgency $agency, CarbonInterface $start, CarbonInterface $end): ?TaxReturnFigures
    {
        $scheme = $agency->flatRateScheme();

        if ($scheme === null || ! $scheme->appliesWithin($start, $end)) {
            return null;
        }

        $figures = $returns->calculate($agency, $start, $end);

        return $figures->flatRate !== null ? $figures : null;
    }

    /**
     * Why a Flat Rate Scheme agency's net owing is not its collected less
     * paid: the flat rate VAT on each stretch of the period, then what is
     * accounted for under the normal rules.
     *
     * @return list<string>
     */
    private function flatRateLines(FlatRateFigures $flatRate): array
    {
        $lines = ['  VAT Flat Rate Scheme: net owed is the flat rate VAT, plus VAT due outside the scheme, less input VAT reclaimed outside it.'];

        foreach ($flatRate->schemeSegments() as $segment) {
            $from = CarbonImmutable::parse($segment['from'])->toFormattedDateString();
            $to = CarbonImmutable::parse($segment['to'])->toFormattedDateString();
            $percent = FlatRateScheme::percent($segment['basis_points']);

            $lines[] = "    Flat rate VAT {$this->money($segment['flat_rate_vat_cents'])}: {$percent}% of {$this->money($segment['turnover_cents'])} turnover including VAT ({$from} – {$to})";
        }

        $lines[] = "    VAT due in full outside the scheme: {$this->money($flatRate->outsideVatOnSalesCents())}";
        $lines[] = "    Input VAT reclaimed outside the scheme: {$this->money($flatRate->outsideInputVatCents())}";
        $lines[] = "    Replaced by the flat rate: {$this->money($flatRate->vatChargedCents())} of VAT charged on sales. Not reclaimed: {$this->money($flatRate->inputVatNotReclaimedCents())} of input VAT.";

        if (! $flatRate->coversWholePeriod()) {
            $lines[] = '    Part of this period is off the scheme; those days are under the normal VAT rules and counted in the outside figures.';
        }

        return $lines;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'period' => $schema->string()->description('Named period: this_month, last_month, this_quarter, last_quarter, this_year, last_year, or ytd (default).'),
            'start' => $schema->string()->description('Explicit start date (ISO 8601, e.g. 2025-01-01). Overrides period when combined with end.'),
            'end' => $schema->string()->description('Explicit end date (ISO 8601, e.g. 2025-03-31). Overrides period when combined with start.'),
        ];
    }
}
