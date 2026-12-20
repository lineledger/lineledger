<?php

namespace App\Support\Payroll;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * When an employee's age, or their election to stop, takes a pay out of the
 * Canada or Québec Pension Plan:
 *
 *  - Neither plan applies up to and including the month the employee turns 18
 *    (T4127, Chapter 6; TP-1015.G-V, 4.5.1).
 *  - CPP applies "up to and including the last pay dated in the month in which
 *    the employee turns 70" (T4127, Chapter 6).
 *  - QPP applies until December 31 of the year the employee turns 72: "Stop
 *    withholding employee QPP contributions as of January 1 of the year
 *    following the year the employee turned 72" (TP-1015.G-V, 4.5.5, in the
 *    2025, 2026 and 2027 editions, every year LineLedger has tables for).
 *  - A CPT30 election (ages 65 to 70) stops CPP on the first day of the month
 *    after the employer receives it. Quebec's own election, form RR-50-V, isn't
 *    recorded here: turn on QPP exempt for that employee.
 *
 * The on/off date is applied per pay; the year's maximum contribution isn't
 * prorated for the year an employee turns 18 or 70.
 */
final class PensionPlanAges
{
    /** The last year of age for which QPP is withheld, to December 31. */
    private const QPP_LAST_AGE = 72;

    public static function exempts(CarbonInterface $payDate, bool $isQuebec, ?CarbonInterface $dateOfBirth, ?CarbonInterface $cpt30ElectionDate): bool
    {
        $payDate = CarbonImmutable::parse($payDate);

        if ($dateOfBirth !== null) {
            $born = CarbonImmutable::parse($dateOfBirth);

            if ($payDate->lt($born->addYears(18)->addMonthNoOverflow()->startOfMonth())) {
                return true;
            }

            $tooOld = $isQuebec
                ? $payDate->year > $born->year + self::QPP_LAST_AGE
                : $payDate->gte($born->addYears(70)->addMonthNoOverflow()->startOfMonth());

            if ($tooOld) {
                return true;
            }
        }

        return ! $isQuebec
            && $cpt30ElectionDate !== null
            && $payDate->gte(CarbonImmutable::parse($cpt30ElectionDate)->addMonthNoOverflow()->startOfMonth());
    }
}
