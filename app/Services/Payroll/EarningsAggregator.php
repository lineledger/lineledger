<?php

namespace App\Services\Payroll;

use App\Services\Payroll\Data\EarningsBreakdown;

/**
 * Reduces a pay-period's earning and pre-tax deduction lines into the
 * {@see EarningsBreakdown} the engine consumes, driven entirely by per-line
 * flags so new earning/deduction types need no calculator changes.
 */
class EarningsAggregator
{
    /**
     * A line's is_taxable (or a deduction's reduces_taxable) covers both income
     * taxes unless it carries its own federal or provincial flag.
     *
     * @param  array<int, array{amount_cents: int, is_pensionable?: bool, is_insurable?: bool, is_qpip_insurable?: bool, is_taxable?: bool, taxable_federal?: bool, taxable_provincial?: bool, is_bonus_method?: bool, is_wcb_eligible?: bool, add_to_bases_only?: bool}>  $earnings
     * @param  array<int, array{amount_cents: int, reduces_taxable?: bool, pre_tax_federal?: bool, pre_tax_provincial?: bool}>  $preTaxDeductions
     */
    public function aggregate(array $earnings, array $preTaxDeductions = []): EarningsBreakdown
    {
        $gross = 0;
        $pensionable = 0;
        $insurable = 0;
        $qpipInsurable = 0;
        $workersComp = 0;
        $workersCompInsurable = 0;
        $taxable = ['federal' => 0, 'provincial' => 0];
        $bonusTaxable = ['federal' => 0, 'provincial' => 0];

        foreach ($earnings as $line) {
            $amount = (int) $line['amount_cents'];
            $wcbEligible = $line['is_wcb_eligible'] ?? true;

            // A bases-only earning is a taxable employer benefit: it feeds the
            // statutory bases below (per its flags) so the tax is taken out of net
            // pay, but it is non-cash, so it never adds to gross.
            if (! ($line['add_to_bases_only'] ?? false)) {
                $gross += $amount;

                if ($wcbEligible) {
                    $workersComp += $amount;
                }
            }

            if ($line['is_pensionable'] ?? true) {
                $pensionable += $amount;
            }

            $insurableLine = $line['is_insurable'] ?? true;

            if ($insurableLine) {
                $insurable += $amount;

                if ($wcbEligible) {
                    $workersCompInsurable += $amount;
                }
            }

            // QPIP's base follows the EI flag unless the item says otherwise.
            if ($line['is_qpip_insurable'] ?? $insurableLine) {
                $qpipInsurable += $amount;
            }

            foreach (['federal', 'provincial'] as $tax) {
                if ($line['taxable_'.$tax] ?? $line['is_taxable'] ?? true) {
                    $taxable[$tax] += $amount;

                    // Bonus/retro lumps taxed by the T4127 bonus method.
                    if ($line['is_bonus_method'] ?? false) {
                        $bonusTaxable[$tax] += $amount;
                    }
                }
            }
        }

        $preTax = ['federal' => 0, 'provincial' => 0];

        foreach ($preTaxDeductions as $deduction) {
            foreach (['federal', 'provincial'] as $tax) {
                if ($deduction['pre_tax_'.$tax] ?? $deduction['reduces_taxable'] ?? false) {
                    $preTax[$tax] += (int) $deduction['amount_cents'];
                }
            }
        }

        return new EarningsBreakdown(
            grossCents: $gross,
            pensionableCents: $pensionable,
            insurableCents: $insurable,
            // GROSS taxable earnings: the income-tax calculator subtracts the
            // T4127 F factor (deductionsPerPeriodCents) exactly once. Netting
            // it here too double-deducted every pre-tax deduction and
            // systematically under-withheld income tax.
            taxableCents: max(0, $taxable['federal']),
            deductionsPerPeriodCents: $preTax['federal'],
            qpipInsurableCents: $qpipInsurable,
            // Pre-tax deductions net against REGULAR income (T4127's F factor),
            // so the bonus slice is clamped to what remains after them.
            bonusTaxableCents: min($bonusTaxable['federal'], max(0, $taxable['federal'] - $preTax['federal'])),
            provincialTaxableCents: max(0, $taxable['provincial']),
            provincialDeductionsPerPeriodCents: $preTax['provincial'],
            provincialBonusTaxableCents: min($bonusTaxable['provincial'], max(0, $taxable['provincial'] - $preTax['provincial'])),
            workersCompCents: $workersComp,
            workersCompInsurableCents: $workersCompInsurable,
        );
    }
}
