<?php

namespace App\Services\Insights\Detectors;

use App\Enums\InsightCategory;
use App\Enums\TaxReturnStatus;
use App\Models\Company;
use App\Models\TaxAgency;
use App\Models\TaxReturn;
use App\Services\Insights\Contracts\InsightDetector;
use App\Services\Insights\Detectors\Concerns\FormatsInsightFacts;
use App\Services\Insights\InsightCandidate;
use App\Services\Reporting\ReportCalculator;
use App\Services\Tax\TaxReturnCalculator;
use Carbon\CarbonImmutable;

/**
 * Sales tax collected since the last filed return isn't the company's money.
 * For each agency (bounded — usually one or two), nets collected against input
 * credits from the day after the last FILED return (or fiscal-year start when
 * none) and surfaces the largest positive balance once it tops $500, so the
 * owner sets it aside before filing time.
 *
 * A UK agency on HMRC's Flat Rate Scheme owes a flat percentage of its
 * VAT-inclusive turnover and reclaims no input VAT, so collected less input
 * credits is the wrong figure for it. Its balance is the net owing a tax
 * return for the same days would show ({@see TaxReturnCalculator}); every
 * other agency is netted from the ledger as before.
 */
final class SalesTaxSetAsideDetector implements InsightDetector
{
    use FormatsInsightFacts;

    private const MIN_NET_CENTS = 50_000;

    private const BOOST_ABOVE_CENTS = 500_000;

    public function __construct(
        private readonly ReportCalculator $reports,
        private readonly TaxReturnCalculator $returns,
    ) {}

    public function key(): string
    {
        return 'sales-tax-set-aside';
    }

    public function category(): InsightCategory
    {
        return InsightCategory::Hygiene;
    }

    public function detect(Company $company, CarbonImmutable $today): array
    {
        $this->useCurrencyOf($company);

        $agencies = TaxAgency::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->orderBy('id')
            ->get();

        $best = null;

        foreach ($agencies as $agency) {
            $since = $this->periodStart($company, $agency, $today);

            if ($since->greaterThan($today)) {
                continue;
            }

            $until = $today->startOfDay();
            $onScheme = $agency->flatRateScheme()?->appliesWithin($since, $until) ?? false;

            // Both read the agency's own payable account and documents, so
            // neither needs the current_company binding.
            $net = $onScheme
                ? $this->returns->calculate($agency, $since, $until)->netCents
                : $this->reports->salesTaxForAgency($agency, $since, $until)['net'];

            if ($net <= 0) {
                continue;
            }

            if ($best === null || $net > $best['net']) {
                $best = ['agency' => $agency, 'net' => $net, 'since' => $since, 'flat_rate' => $onScheme];
            }
        }

        if ($best === null || $best['net'] < self::MIN_NET_CENTS) {
            return [];
        }

        $netDisplay = $this->formatWhole($best['net']);
        $sinceDisplay = $this->formatDay($best['since']);

        return [new InsightCandidate(
            key: $this->key(),
            category: $this->category(),
            score: $best['net'] > self::BOOST_ABOVE_CENTS ? 75 : 65,
            facts: [
                'net_cents' => $best['net'],
                'net_display' => $netDisplay,
                'agency_name' => $best['agency']->name,
                'since_date' => $best['since']->toDateString(),
                'since_date_display' => $sinceDisplay,
                // Only a Flat Rate Scheme agency carries the flag, so every
                // other insight's facts read as they always have.
                ...($best['flat_rate'] ? ['flat_rate_scheme' => true] : []),
            ],
            headline: __("You're holding :net in sales tax", ['net' => $netDisplay]),
            body: $best['flat_rate']
                ? __('Since :since, the VAT you owe under the Flat Rate Scheme has reached :net. Setting it aside now makes filing painless.', [
                    'since' => $sinceDisplay,
                    'net' => $netDisplay,
                ])
                : __('Since :since, tax collected has exceeded input credits by :net. Setting it aside now makes filing painless.', [
                    'since' => $sinceDisplay,
                    'net' => $netDisplay,
                ]),
        )];
    }

    /**
     * @return array{route: string, label: string}
     */
    public function cta(Company $company): array
    {
        return ['route' => 'reports.sales-tax', 'label' => __('View sales tax report')];
    }

    /**
     * The day after the agency's last filed return, or fiscal-year start when
     * nothing has been filed yet.
     */
    private function periodStart(Company $company, TaxAgency $agency, CarbonImmutable $today): CarbonImmutable
    {
        $lastFiledEnd = TaxReturn::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('tax_agency_id', $agency->id)
            ->where('status', TaxReturnStatus::Filed->value)
            ->max('period_end');

        if ($lastFiledEnd !== null) {
            return CarbonImmutable::parse((string) $lastFiledEnd)->addDay();
        }

        return $this->reports->fiscalYearStart($company, $today);
    }
}
