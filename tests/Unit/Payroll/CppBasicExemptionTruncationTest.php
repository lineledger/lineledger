<?php

use App\Services\Payroll\Calculators\CppCalculator;
use App\Support\Payroll\Constants\PayrollConstantsRepository;
use Carbon\CarbonImmutable;

/*
 * T4127 Chapter 1 ("Rounding procedures"): the per-period CPP basic exemption
 * is the annual $3,500 divided by the pay periods, with the third digit after
 * the decimal point dropped. Revenu Québec's TP-1015.F-V does the same for
 * QPP. Keeping the exemption at full precision instead is a cent off whenever
 * the contribution lands just under a half cent; these pays are such points.
 */
function cppExemptionContribution(string $province, int $grossCents, int $periods): int
{
    $constants = (new PayrollConstantsRepository)->resolve($province, CarbonImmutable::parse('2026-07-15'));

    return (new CppCalculator)
        ->compute($constants, $grossCents, $periods, 0, 0, 0, false)
        ->cppEmployeeCents;
}

it('truncates the per-period CPP basic exemption to the cent, as T4127 does', function (int $gross, int $periods, int $expected) {
    expect(cppExemptionContribution('ON', $gross, $periods))->toBe($expected);
})->with([
    // Biweekly $1,511.00 at 5.95%: 3,500 / 26 = 134.615… → 134.61;
    // (1,511.00 − 134.61) × 0.0595 = 81.895205 → $81.90.
    // (Full precision: 1,376.384615… × 0.0595 = 81.894884… → $81.89.)
    'biweekly' => [151100, 26, 8190],
    // Weekly $1,001.00 at 5.95%: 3,500 / 52 = 67.307… → 67.30;
    // (1,001.00 − 67.30) × 0.0595 = 55.55515 → $55.56.
    // (Full precision: 933.692307… × 0.0595 = 55.554692… → $55.55.)
    'weekly' => [100100, 52, 5556],
    // Semi-monthly $1,556.00 at 5.95%: 3,500 / 24 = 145.833… → 145.83;
    // (1,556.00 − 145.83) × 0.0595 = 83.905115 → $83.91.
    // (Full precision: 1,410.166666… × 0.0595 = 83.904916… → $83.90.)
    'semi-monthly' => [155600, 24, 8391],
    // Monthly $3,002.00 at 5.95%: 3,500 / 12 = 291.666… → 291.66;
    // (3,002.00 − 291.66) × 0.0595 = 161.26523 → $161.27.
    // (Full precision: 2,710.333333… × 0.0595 = 161.264833… → $161.26.)
    'monthly' => [300200, 12, 16127],
]);

it('truncates the per-period QPP basic exemption to the cent, as Revenu Québec does', function () {
    // Biweekly $1,500.25 at the 2026 QPP rate of 6.30%: 3,500 / 26 = 134.61;
    // (1,500.25 − 134.61) × 0.0630 = 86.03532 → $86.04.
    // (Full precision: 1,365.634615… × 0.0630 = 86.034980… → $86.03.)
    expect(cppExemptionContribution('QC', 150025, 26))->toBe(8604);
});

it('truncates the exemption at the 2027 CPP rate too', function () {
    // Weekly $1,250.00 at 5.75% (T4127 124th edition): 3,500 / 52 → 67.30;
    // (1,250.00 − 67.30) × 0.0575 = 68.00525 → $68.01.
    // (Full precision: 1,182.692307… × 0.0575 = 68.004807… → $68.00.)
    $constants = (new PayrollConstantsRepository)->resolve('ON', CarbonImmutable::parse('2027-01-15'));

    expect((new CppCalculator)->compute($constants, 125000, 52, 0, 0, 0, false)->cppEmployeeCents)->toBe(6801);
});

it('still counts a pay within the basic exemption as pensionable, and charges CPP2 on it', function () {
    // CPP2 has no exemption (T4127: C2 = (PIYTD + PI − W) × 4%): past the 2027
    // YMPE of $76,700, a biweekly pay of $100.00, under the $134.61 exemption,
    // owes 100.00 × 4% = $4.00, and its earnings belong in T4 box 26.
    $constants = (new PayrollConstantsRepository)->resolve('ON', CarbonImmutable::parse('2027-12-15'));
    $aboveCeiling = (new CppCalculator)->compute($constants, 10000, 26, 7670000, 420900, 0, false);
    $belowCeiling = (new CppCalculator)->compute($constants, 10000, 26, 0, 0, 0, false);

    expect($aboveCeiling->cppEmployeeCents)->toBe(0)
        ->and($aboveCeiling->cpp2EmployeeCents)->toBe(400)
        ->and($aboveCeiling->pensionableUsedCents)->toBe(10000)
        ->and($belowCeiling->cppEmployeeCents)->toBe(0)
        ->and($belowCeiling->cpp2EmployeeCents)->toBe(0)
        ->and($belowCeiling->pensionableUsedCents)->toBe(10000);
});
