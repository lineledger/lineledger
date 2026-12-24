<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Activity;
use App\Mcp\Concerns\AnswersBusinessQuestions;
use App\Models\TaxAgency;
use App\Services\Reporting\Reports\SalesTaxReport;
use App\Services\Tax\FlatRateFigures;
use App\Support\Tax\FlatRateScheme;
use Carbon\CarbonImmutable;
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

        if (TaxAgency::query()->doesntExist()) {
            return Response::text("No tax agencies are configured for {$this->company()->name}.");
        }

        $report = app(SalesTaxReport::class)->build($this->company(), $period['start'], $period['end']);
        $totalCollected = $report['total_collected_cents'];
        $totalPaid = $report['total_paid_cents'];
        $totalNet = $report['total_net_cents'];
        $totalFlatRate = $report['flat_rate_effect_cents'];

        $lines = [
            "Company: {$this->company()->name}",
            "Period: {$period['label']}",
            'Sales tax by agency (collected / paid / net owed):',
            '',
        ];

        foreach ($report['agencies'] as $row) {
            $lines[] = "- {$row['agency']->name}: collected {$this->money($row['collected_cents'])}, paid {$this->money($row['paid_cents'])}, net owed {$this->money($row['net_cents'])}";

            if ($row['flat_rate'] !== null) {
                array_push($lines, ...$this->flatRateLines($row['flat_rate']));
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
