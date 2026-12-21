<?php

namespace App\Support\Payroll;

use App\Services\Payroll\Data\YtdTotals;
use App\Support\Payroll\Constants\PayrollConstantSet;
use App\Support\Payroll\Constants\PayrollConstantsRepository;

/**
 * The most EI an employee pays in the year. Quebec has its own, lower rate, so it
 * depends on where the year's insurable earnings were paid: "When an employee changes
 * province or territory of employment during the year but stays with the same
 * employer, the maximum premium for the year is based on the provinces or territories
 * where the first $68,900 of insurable earnings is paid" (T4127, Chapter 7). Its
 * example: $30,000 in Ontario at 1.63%, then $38,900 of $40,000 in Quebec at 1.30%,
 * is $994.70.
 *
 * The EI tax credit keeps the province's own maximum after a move: T4127's factors
 * K2R and K2RQ, for transferred employees, print the same one as K2 and K2Q.
 */
final class EiAnnualMaximum
{
    public static function premiumCents(PayrollConstantsRepository $constants, PayrollConstantSet $c, YtdTotals $ytd): int
    {
        $elsewhere = min($c->eiMaxInsurableCents(), $c->isQuebec() ? $ytd->outsideQuebecInsurableCents : $ytd->quebecInsurableCents);

        if ($elsewhere <= 0) {
            return $c->eiMaxPremiumCents();
        }

        return RoundingPolicy::centsTimesRate($elsewhere, $constants->acrossQuebecBorder($c)->eiRate())
            + RoundingPolicy::centsTimesRate($c->eiMaxInsurableCents() - $elsewhere, $c->eiRate());
    }
}
