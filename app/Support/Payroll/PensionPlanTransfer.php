<?php

namespace App\Support\Payroll;

use App\Services\Payroll\Data\YtdTotals;
use App\Support\Payroll\Constants\PayrollConstantSet;
use App\Support\Payroll\Constants\PayrollConstantsRepository;
use Carbon\CarbonImmutable;

/**
 * CPP and QPP for an employee whose employer moves them between Quebec and another
 * province during the year. Contributions already withheld for the other plan
 * count toward this plan's maximum, converted at the ratio of the two rates:
 *
 *  - To Quebec: "$4,479.30 × (PM/12) – [(D × (0.0630/0.0595)) + DQ]"; from Quebec:
 *    "$4,230.45 × (PM/12) – [(DQ × (0.0595/0.0630)) + D]". CPP2 and QPP2 share one
 *    rate, so they count one for one (T4127, Chapter 6).
 *  - "You must multiply the total CPP contributions withheld since the beginning of
 *    the year by the ratio of the QPP contribution rate for the year to the CPP
 *    contribution rate for the year" (TP-1015.G-V, 4.5.9).
 *
 * The pensionable earnings ceilings and the basic exemption are the same for both
 * plans, so the year's pensionable earnings carry over as they are.
 */
final class PensionPlanTransfer
{
    /**
     * The year's contributions that count toward $c's maximums: its own plan's, plus
     * the other plan's converted.
     *
     * @return array{0: int, 1: int} [CPP or QPP, CPP2 or QPP2]
     */
    public static function towardMaximums(PayrollConstantsRepository $constants, PayrollConstantSet $c, YtdTotals $ytd): array
    {
        [$own, $ownSecond, $other, $otherSecond] = self::split($c, $ytd);

        if ($other === 0 && $otherSecond === 0) {
            return [$own, $ownSecond];
        }

        $o = self::otherPlan($constants, $c);

        return [
            $own + self::convert($other, $c->cppRate(), $o->cppRate()),
            $ownSecond + self::convert($otherSecond, $c->cpp2Rate(), $o->cpp2Rate()),
        ];
    }

    /**
     * What a move changes in the most base CPP or QPP the tax credit can count: the
     * other plan's contributions are credited at that plan's base rate. T4127,
     * factors K2R and K2RP: "– (DQ × (0.0495/0.0630)) + (DQ × (0.0530/0.0630))"; and
     * K2RQ: "– (D × (0.0530/0.0595)) + (D × (0.0495/0.0595))".
     */
    public static function baseCreditAdjustment(PayrollConstantsRepository $constants, PayrollConstantSet $c, YtdTotals $ytd): int
    {
        $other = self::split($c, $ytd)[2];

        if ($other === 0) {
            return 0;
        }

        $o = self::otherPlan($constants, $c);

        return self::convert($other, bcsub($o->cppBaseRate(), $c->cppBaseRate(), 10), $o->cppRate());
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} [own, own second, other, other second] */
    private static function split(PayrollConstantSet $c, YtdTotals $ytd): array
    {
        $cpp = [$ytd->cppEmployeeCents, $ytd->cpp2EmployeeCents];
        $qpp = [$ytd->qppEmployeeCents, $ytd->qpp2EmployeeCents];

        return $c->isQuebec() ? [...$qpp, ...$cpp] : [...$cpp, ...$qpp];
    }

    /** QPP's constants outside Quebec, CPP's (the same in every other province) in Quebec. */
    private static function otherPlan(PayrollConstantsRepository $constants, PayrollConstantSet $c): PayrollConstantSet
    {
        return $constants->resolve($c->isQuebec() ? 'ON' : 'QC', CarbonImmutable::parse($c->payDate));
    }

    private static function convert(int $cents, string $rate, string $otherRate): int
    {
        return RoundingPolicy::roundBcToCents(bcdiv(bcmul((string) $cents, $rate, 10), $otherRate, 8));
    }
}
