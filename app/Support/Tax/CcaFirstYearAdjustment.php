<?php

namespace App\Support\Tax;

use App\Enums\CcaClass;
use Carbon\CarbonInterface;

/**
 * How much of an addition's cost is added to (or taken off) the amount a CCA
 * class's rate applies to, in the year the property becomes available for use.
 *
 * The T2125's Area A does the same sum: columns 15 and 17 add the incentive's
 * factor × cost, column 18 takes off the half-year rule's 50%, and column 19 is
 * the base the rate applies to. The factors are elements A, A.1 and F of the
 * formula in subsection 1100(2) of the Income Tax Regulations, so each addition
 * is worked out on its own dates. A fiscal period that spans two factors needs
 * nothing more: the blended factor subsection 1100(2.011) asks for comes to the
 * same amount.
 *
 * Every rule below was checked on 2026-12-20 against:
 * - S.C. 2026, c. 3 (Bill C-15, royal assent 2026-03-26, in force from 2025-01-01),
 *   s. 103 for the factors and s. 106 for the two definitions:
 *   https://www.parl.ca/Content/Bills/451/Government/C-15/C-15_4/C-15_4.PDF
 * - CRA, Accelerated investment incentive (factors for property acquired before 2025):
 *   https://www.canada.ca/en/revenue-agency/services/tax/businesses/topics/sole-proprietorships-partnerships/report-business-income-expenses/claiming-capital-cost-allowance/accelerated-investment-incentive.html
 * - CRA guide T4002 (2025), chapter 4, columns 11 to 19 of Area A:
 *   https://www.canada.ca/content/dam/cra-arc/formspubs/pub/t4002/t4002-25e.pdf
 * S.C. 2026, c. 22 (Bill C-30) and c. 33 (Bill C-31) changed only greenhouses and
 * manufacturing buildings, which this schedule doesn't single out.
 *
 * Bill C-43 (Budget 2026), at committee in the House of Commons on that date, would
 * give a full write-off to most property acquired on or after 2026-09-15 (s. 75 and
 * 78). It isn't law, so the schedule only mentions it. When it passes, add it here
 * by date; don't change the rules already listed.
 */
final class CcaFirstYearAdjustment
{
    /** Element F: CCA on half the cost, for property under neither incentive. */
    public const array HALF_YEAR_RULE = [-1, 2];

    /** No incentive on top, but no half-year rule either. */
    private const array NONE = [0, 1];

    /**
     * The factor, as a [numerator, denominator] of the addition's cost.
     *
     * @param  CarbonInterface  $acquired  no later than $availableForUse
     * @param  bool  $formerClass53  in Class 43, property acquired after 2025 that would
     *                               have been in Class 53 if it had been acquired in 2025
     * @return array{int, int}
     */
    public static function factor(CcaClass $class, CarbonInterface $acquired, CarbonInterface $availableForUse, bool $formerClass53 = false): array
    {
        $bought = $acquired->toDateString();
        $available = $availableForUse->toDateString();

        return match (true) {
            // "Reaccelerated investment incentive property", Regulation 1104(4.01).
            $bought >= '2025-01-01' && $available < '2034-01-01' => self::reaccelerated($class, $available, $formerClass53),
            // "Accelerated investment incentive property", Regulation 1104(4).
            $bought >= '2018-11-21' && $bought < '2025-01-01' && $available < '2028-01-01' => self::accelerated($class, $bought, $available),
            default => self::HALF_YEAR_RULE,
        };
    }

    /**
     * The adjustment in cents for a total cost of additions that share a factor.
     *
     * @param  array{int, int}  $factor
     */
    public static function amount(int $costCents, array $factor): int
    {
        [$numerator, $denominator] = $factor;

        return $numerator < 0
            ? intdiv($costCents * $numerator, $denominator)
            : intdiv(2 * $costCents * $numerator + $denominator, 2 * $denominator);
    }

    /**
     * Element A: acquired from November 21, 2018 to the end of 2024.
     *
     * @return array{int, int}
     */
    private static function accelerated(CcaClass $class, string $bought, string $available): array
    {
        return match (true) {
            // Already 100%: no factor, and no half-year rule.
            $class === CcaClass::Class12 => self::NONE,
            // 100% of the cost, then 75%, then 55% (rate 50%).
            $class === CcaClass::Class53 => match (true) {
                $available < '2024-01-01' => [1, 1],
                $available < '2026-01-01' => [1, 2],
                default => [1, 10],
            },
            // 100% of the cost (rate 55%), acquired after April 15, 2024: paragraph (c.3).
            $class === CcaClass::Class50 && $bought >= '2024-04-16' && $available < '2027-01-01' => [9, 11],
            $available < '2024-01-01' => [1, 2],
            default => self::NONE,
        };
    }

    /**
     * Element A.1: acquired after 2024.
     *
     * @return array{int, int}
     */
    private static function reaccelerated(CcaClass $class, string $available, bool $formerClass53): array
    {
        return match (true) {
            $class === CcaClass::Class12 => self::NONE,
            // Paragraph (e): 100% of the cost (rate 55%).
            $class === CcaClass::Class50 => $available < '2027-01-01' ? [9, 11] : self::NONE,
            // Paragraph (f)(i): 100% (rate 50%).
            $class === CcaClass::Class53 => [1, 1],
            // Paragraph (f)(ii) to (iv): 100%, then 75%, then 55% (rate 30%).
            $class === CcaClass::Class43 && $formerClass53 => match (true) {
                $available < '2030-01-01' => [7, 3],
                $available < '2032-01-01' => [3, 2],
                default => [5, 6],
            },
            // Paragraph (a): every other class here.
            $available < '2030-01-01' => [1, 2],
            default => self::NONE,
        };
    }
}
