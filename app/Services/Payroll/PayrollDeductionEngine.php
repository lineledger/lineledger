<?php

namespace App\Services\Payroll;

use App\Services\Payroll\Calculators\CppCalculator;
use App\Services\Payroll\Calculators\EiCalculator;
use App\Services\Payroll\Calculators\IncomeTaxCalculator;
use App\Services\Payroll\Calculators\QpipCalculator;
use App\Services\Payroll\Data\EarningsBreakdown;
use App\Services\Payroll\Data\EmployeePayrollContext;
use App\Services\Payroll\Data\PayrollDeductionResult;
use App\Services\Payroll\Data\QpipResult;
use App\Services\Payroll\Data\YtdTotals;
use App\Support\Payroll\Constants\PayrollConstantsRepository;
use App\Support\Payroll\EiAnnualMaximum;
use App\Support\Payroll\PensionPlanAges;
use App\Support\Payroll\PensionPlanTransfer;

/**
 * The single entry point for Canadian source-deduction calculation. Given an
 * employee context, the pay-period earnings breakdown, and the employee's
 * year-to-date totals, returns every CPP/EI/tax component for the period.
 *
 * For Quebec the same CppCalculator/EiCalculator produce QPP and Quebec-rate EI
 * (the constant set returns Quebec rates), QpipCalculator adds QPIP, and the
 * pension/tax results are mapped into the QPP and Quebec-tax fields while the
 * CPP and provincial-tax fields stay 0 — so downstream sums are filter-free.
 *
 * Pure and deterministic — no database access — so it can be exhaustively
 * unit-tested against CRA's PDOC and Revenu Québec's WebRAS.
 */
class PayrollDeductionEngine
{
    public function __construct(
        private PayrollConstantsRepository $constants,
        private CppCalculator $cpp,
        private EiCalculator $ei,
        private IncomeTaxCalculator $tax,
        private QpipCalculator $qpip,
    ) {}

    public function compute(
        EmployeePayrollContext $context,
        EarningsBreakdown $earnings,
        YtdTotals $ytd,
        int $voluntaryDeductionsCents = 0,
    ): PayrollDeductionResult {
        $c = $this->constants->resolve($context->province, $context->payDate);
        $isQc = $c->isQuebec();

        // Pension: one call. For QC the constant set returns QPP rates and the
        // YTD comes from the QPP accumulators (cpp_* stays 0 for QC lines), with
        // what the other plan took this year before a move counted in.
        [$ytdPension, $ytdPension2] = PensionPlanTransfer::towardMaximums($this->constants, $c, $ytd);

        $pension = $this->cpp->compute(
            $c,
            $earnings->pensionableCents,
            $context->payPeriodsPerYear,
            $ytd->pensionableCents,
            $ytdPension,
            $ytdPension2,
            $context->cppExempt || PensionPlanAges::exempts($context->payDate, $isQc, $context->dateOfBirth, $context->cpt30ElectionDate),
        );

        // EI: one call; the rate is the Quebec reduced rate for QC.
        $ei = $this->ei->compute(
            $c,
            $earnings->insurableCents,
            $ytd->eiEmployeeCents,
            $ytd->insurableCents,
            $context->eiExempt,
            EiAnnualMaximum::premiumCents($this->constants, $c, $ytd),
        );

        // QPIP: Quebec only. Its insurable base may diverge from EI's per item
        // flag (null mirrors EI, the pre-split behaviour).
        $qpip = $isQc
            ? $this->qpip->compute($c, $earnings->qpipInsurableCents ?? $earnings->insurableCents, $ytd->qpipEmployeeCents, $ytd->qpipInsurableCents, $context->qpipExempt)
            : QpipResult::zero();

        // T4127 bonus method: bonus/retro lumps are NOT annualized as period
        // income. Regular tax is computed on the period income WITHOUT the
        // lump; the lump's withholding is the annual-tax delta it causes on
        // top of (annualized regular income + bonuses already paid this year).
        // The deductible enhanced CPP is apportioned between the two shares
        // (T4127's F5A/F5B split). Federal and provincial income are worked out
        // apart: a pay item can be taxable on one side only.
        [$bonus, $enhancedBonus] = $this->bonusShare($earnings->taxableCents, $earnings->bonusTaxableCents, $pension->enhancedDeductibleCents);
        $regularTaxable = $earnings->taxableCents - $bonus;
        $enhancedRegular = $pension->enhancedDeductibleCents - $enhancedBonus;

        $provincialTaxable = $earnings->provincialTaxableCents ?? $earnings->taxableCents;
        [$bonusProv, $enhancedBonusProv] = $this->bonusShare($provincialTaxable, $earnings->provincialBonusTaxableCents ?? $earnings->bonusTaxableCents, $pension->enhancedDeductibleCents);
        $provincialPeriodIncome = $provincialTaxable - $bonusProv
            - ($earnings->provincialDeductionsPerPeriodCents ?? $earnings->deductionsPerPeriodCents)
            - ($pension->enhancedDeductibleCents - $enhancedBonusProv);

        $creditAdjustment = PensionPlanTransfer::baseCreditAdjustment($this->constants, $c, $ytd);

        $taxArgs = fn (int $annualLump, int $provincialAnnualLump) => $this->tax->compute(
            $c,
            $regularTaxable,
            $context->payPeriodsPerYear,
            $earnings->deductionsPerPeriodCents,
            $enhancedRegular,
            $context->annualDeductionsCents,
            $context->federalClaimCents,
            $context->provincialClaimCents,
            $pension->baseCppEmployeeCents,
            $ei->eiEmployeeCents,
            $qpip->qpipEmployeeCents,
            $context->incomeTaxExempt,
            $annualLump,
            $provincialPeriodIncome,
            $provincialAnnualLump,
            $creditAdjustment,
        );

        $tax = $taxArgs(0, 0);

        $bonusFederal = 0;
        $bonusProvincial = 0;
        $bonusQuebec = 0;

        if (($bonus > 0 || $bonusProv > 0) && ! $context->incomeTaxExempt) {
            $ytdBonus = max(0, $ytd->bonusTaxableCents);
            $ytdBonusProv = max(0, $ytd->provincialBonusTaxableCents ?? $ytd->bonusTaxableCents);
            $with = $taxArgs($ytdBonus + $bonus - $enhancedBonus, $ytdBonusProv + $bonusProv - $enhancedBonusProv);
            $without = $taxArgs($ytdBonus, $ytdBonusProv);

            $bonusFederal = max(0, $with->federalAnnualTaxCents - $without->federalAnnualTaxCents);
            $bonusProvincial = max(0, $with->provincialAnnualTaxCents - $without->provincialAnnualTaxCents);
            $bonusQuebec = max(0, $with->quebecAnnualTaxCents - $without->quebecAnnualTaxCents);
        }

        return new PayrollDeductionResult(
            grossCents: $earnings->grossCents,
            taxablePensionableUsedCents: $pension->pensionableUsedCents,
            insurableUsedCents: $ei->insurableUsedCents,
            // CPP fields carry the pension for ROC; QPP fields for Quebec.
            cppEmployeeCents: $isQc ? 0 : $pension->cppEmployeeCents,
            cppEmployerCents: $isQc ? 0 : $pension->cppEmployerCents,
            cpp2EmployeeCents: $isQc ? 0 : $pension->cpp2EmployeeCents,
            cpp2EmployerCents: $isQc ? 0 : $pension->cpp2EmployerCents,
            eiEmployeeCents: $ei->eiEmployeeCents,
            eiEmployerCents: $ei->eiEmployerCents,
            federalTaxCents: $tax->federalTaxCents + $bonusFederal,
            provincialTaxCents: $tax->provincialTaxCents + $bonusProvincial,
            additionalTaxCents: $context->additionalTaxPerPeriodCents,
            voluntaryDeductionsCents: $voluntaryDeductionsCents,
            qppEmployeeCents: $isQc ? $pension->cppEmployeeCents : 0,
            qppEmployerCents: $isQc ? $pension->cppEmployerCents : 0,
            qpp2EmployeeCents: $isQc ? $pension->cpp2EmployeeCents : 0,
            qpp2EmployerCents: $isQc ? $pension->cpp2EmployerCents : 0,
            qpipEmployeeCents: $qpip->qpipEmployeeCents,
            qpipEmployerCents: $qpip->qpipEmployerCents,
            qpipInsurableUsedCents: $qpip->insurableUsedCents,
            quebecTaxCents: $tax->quebecTaxCents + $bonusQuebec,
        );
    }

    /**
     * The bonus-method part of $taxable, and the share of the deductible enhanced
     * CPP/QPP that goes with it.
     *
     * @return array{0: int, 1: int}
     */
    private function bonusShare(int $taxable, int $bonusTaxable, int $enhanced): array
    {
        $bonus = min(max(0, $bonusTaxable), $taxable);

        return [$bonus, $taxable > 0 ? (int) round($enhanced * $bonus / $taxable) : 0];
    }
}
