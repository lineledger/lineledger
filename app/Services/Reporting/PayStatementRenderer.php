<?php

namespace App\Services\Reporting;

use App\Models\Company;
use App\Models\PayRunLine;
use App\Support\Locales;
use App\Support\Payroll\PayStatementJurisdiction;
use Closure;
use Illuminate\Http\Response;

/**
 * One employee's pay statement for one pay run, as the PDF the pay run page and
 * the employee portal open and the pay statement email attaches. Who may have it
 * is the caller's decision.
 */
class PayStatementRenderer
{
    private const VIEW = 'pdf.reports.pay-stub';

    public function __construct(
        private readonly PdfExporter $pdf,
        private readonly PayStatementYtdCalculator $ytd,
    ) {}

    public function inline(Company $company, PayRunLine $payRunLine): Response
    {
        return $this->inEmployeeLanguage($company, $payRunLine, fn (): Response => $this->pdf->inline(
            self::VIEW, $this->viewData($company, $payRunLine), $this->filename($payRunLine),
        ));
    }

    public function raw(Company $company, PayRunLine $payRunLine): string
    {
        return $this->inEmployeeLanguage($company, $payRunLine, fn (): string => $this->pdf->raw(
            self::VIEW, $this->viewData($company, $payRunLine),
        ));
    }

    public function filename(PayRunLine $payRunLine): string
    {
        return 'pay-statement-'.preg_replace('/[^A-Za-z0-9_-]/', '', (string) $payRunLine->payRun->run_no).'-'.$payRunLine->contact_id.'.pdf';
    }

    /**
     * The labels are translated as the data is built, so the data is built in
     * the employee's language too.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function inEmployeeLanguage(Company $company, PayRunLine $payRunLine, Closure $callback): mixed
    {
        return Locales::forContactDocument($payRunLine->contact, $company, $callback);
    }

    /**
     * Assemble the province-aware statement view data: the jurisdiction profile,
     * YTD figures, item visibility, statutory deductions, and the cash-vs-benefit
     * earnings split. Public so it can be rendered and asserted in isolation.
     *
     * @return array<string, mixed>
     */
    public function viewData(Company $company, PayRunLine $payRunLine): array
    {
        $payRunLine->loadMissing('contact', 'earnings', 'deductions', 'contributions', 'accruals', 'payRun', 'profile');

        $province = (string) $payRunLine->province_of_employment;
        $federal = (bool) $company->payroll_federally_regulated;
        $isQuebec = mb_strtoupper($province) === 'QC';

        // The statement name, legislation and required-item set for the jurisdiction
        // where the work is performed (or the federal CLC when federally regulated).
        $jurisdiction = PayStatementJurisdiction::forProvince($province, $federal);

        $ytd = $this->ytd->forLine($payRunLine);

        // Item visibility: a legislatively required item is locked on; an optional
        // item follows the employer's toggle (default on). benefits_section isn't a
        // legislated line, so it's purely the employer's preference.
        $show = [];
        foreach (['ytd', 'rate', 'hours', 'employer_address', 'occupation'] as $key) {
            $show[$key] = PayStatementJurisdiction::requires($province, $key, $federal)
                || $company->payStatementSetting($key, true);
        }
        $show['benefits_section'] = $company->payStatementSetting('benefits_section', true);

        // Statutory employee deductions with YTD, in statement order, zeros dropped
        // (so a rest-of-Canada statement shows CPP, a Quebec one shows QPP/QPIP).
        $s = $ytd['statutory'];
        $statutory = collect([
            $isQuebec
                ? $this->stat(__('QPP'), $s['qpp_employee'], $s['qpp2_employee'])
                : $this->stat(__('CPP'), $s['cpp_employee'], $s['cpp2_employee']),
            $this->stat(__('EI'), $s['ei_employee']),
            $isQuebec ? $this->stat(__('QPIP'), $s['qpip_employee']) : ['label' => __('QPIP'), 'current' => 0, 'ytd' => 0],
            $this->stat(__('Income tax'), $s['income_tax']),
        ])->filter(fn (array $row) => $row['current'] > 0 || $row['ytd'] > 0)->values()->all();

        // Split earnings: cash (Earnings section) vs non-cash taxable benefits. A
        // bases-only earning that shares a code with a contribution is already shown
        // in the benefits section via that contribution, so it's not repeated here.
        $contributionCodes = array_keys($ytd['benefits']);
        $cashEarnings = array_filter($ytd['earnings'], fn (array $e) => ! $e['add_to_bases_only']);
        $benefitEarnings = array_filter(
            $ytd['earnings'],
            fn (array $e, string $code) => $e['add_to_bases_only'] && ! in_array($code, $contributionCodes, true),
            ARRAY_FILTER_USE_BOTH,
        );

        // A column nobody's pay has a figure for (a salaried employee's hours) is
        // left out rather than printed empty.
        $show['hours'] = $show['hours'] && array_filter($cashEarnings, fn (array $e): bool => $e['hours'] > 0) !== [];
        $show['rate'] = $show['rate'] && array_filter($cashEarnings, fn (array $e): bool => $e['rate_cents'] !== null) !== [];

        return [
            'company' => $company,
            'line' => $payRunLine,
            'jurisdiction' => $jurisdiction,
            'ytd' => $ytd,
            'show' => $show,
            'statutory' => $statutory,
            'isQuebec' => $isQuebec,
            'cashEarnings' => $cashEarnings,
            'benefitEarnings' => $benefitEarnings,
        ];
    }

    /**
     * One statutory row {label, current, ytd}, optionally summing two components
     * (e.g. CPP + CPP2) that share a statement line.
     *
     * @param  array{current: int, ytd: int}  $a
     * @param  array{current: int, ytd: int}|null  $b
     * @return array{label: string, current: int, ytd: int}
     */
    private function stat(string $label, array $a, ?array $b = null): array
    {
        return [
            'label' => $label,
            'current' => $a['current'] + ($b['current'] ?? 0),
            'ytd' => $a['ytd'] + ($b['ytd'] ?? 0),
        ];
    }
}
