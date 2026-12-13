<?php

use App\Services\Payroll\Calculators\CppCalculator;
use App\Services\Payroll\Calculators\EiCalculator;
use App\Services\Payroll\Calculators\IncomeTaxCalculator;
use App\Services\Payroll\Calculators\QpipCalculator;
use App\Services\Payroll\Data\EarningsBreakdown;
use App\Services\Payroll\Data\EmployeePayrollContext;
use App\Services\Payroll\Data\YtdTotals;
use App\Services\Payroll\PayrollDeductionEngine;
use App\Support\Payroll\Constants\PayrollConstantsRepository;
use Carbon\CarbonImmutable;

/*
 * Revenu Québec's own worked example in TP-1015.F-V (2027-01), "Formulas to
 * Calculate Source Deductions and Contributions": an employee paid $4,100 every
 * two weeks (26 pays, $106,600 a year), with a $200 RPP contribution each pay and
 * $21,830 on line 10 of TP-1015.3-V. Appendix 3 works the QPP for pays 19 to 22;
 * Appendix 1 works the income tax. Pays 1 to 21 of Appendix 1 also carry
 * labour-fund share credits (Q, Q1) that the engine doesn't model, so only the
 * 22nd and later pays are compared for income tax.
 */

function quebecExample2027(YtdTotals $ytd)
{
    $engine = new PayrollDeductionEngine(
        new PayrollConstantsRepository,
        new CppCalculator,
        new EiCalculator,
        new IncomeTaxCalculator,
        new QpipCalculator,
    );

    return $engine->compute(
        new EmployeePayrollContext('QC', 26, CarbonImmutable::parse('2027-01-15'), 1687900, 2183000),
        new EarningsBreakdown(410000, 410000, 410000, 410000, deductionsPerPeriodCents: 20000),
        $ytd,
    );
}

it('matches Revenu Québec\'s 2027 QPP example pay by pay', function (YtdTotals $ytd, int $qpp, int $qpp2) {
    $result = quebecExample2027($ytd);

    expect($result->qppEmployeeCents)->toBe($qpp)
        ->and($result->qpp2EmployeeCents)->toBe($qpp2);
})->with([
    // 19th pay: 18 pays gave $4,496.76 of QPP on $73,800, so QPP takes the last
    // $114.84 of the $4,611.60 maximum and QPP2 0.04 × ($73,800 + $4,100 − $76,700).
    '19th pay' => [new YtdTotals(pensionableCents: 7380000, qppEmployeeCents: 449676), 11484, 4800],
    // 20th pay: QPP is maxed; QPP2 is 4% of the whole $4,100.
    '20th pay' => [new YtdTotals(pensionableCents: 7790000, qppEmployeeCents: 461160, qpp2EmployeeCents: 4800), 0, 16400],
    // 22nd pay: $376 of the $428 QPP2 maximum is paid, so $52 is left.
    '22nd pay' => [new YtdTotals(pensionableCents: 8610000, qppEmployeeCents: 461160, qpp2EmployeeCents: 37600), 0, 5200],
]);

it('matches Revenu Québec\'s 2027 income-tax example to the cent', function (YtdTotals $ytd, int $quebecTax) {
    expect(quebecExample2027($ytd)->quebecTaxCents)->toBe($quebecTax);
})->with([
    // I = 26 × ($4,100 − $200 − $57.50 − $52) = $98,553;
    // Y = 0.19 × $98,553 − $2,802 − 0.14 × $21,830 = $12,866.87; ÷ 26 = $494.88.
    '22nd pay (CSA = the last $52 of QPP2)' => [new YtdTotals(pensionableCents: 8610000, qppEmployeeCents: 461160, qpp2EmployeeCents: 37600), 49488],
    // I = 26 × ($4,100 − $200 − $57.50) = $99,905; Y = $13,123.75; ÷ 26 = $504.76.
    'last 4 pays (QPP and QPP2 maxed)' => [new YtdTotals(pensionableCents: 9020000, qppEmployeeCents: 461160, qpp2EmployeeCents: 42800), 50476],
]);

it('uses Revenu Québec\'s published $2,802 constant, not the exact $2,802.75', function () {
    // With the constant derived from the bracket edges, 0.05 × $56,055 = $2,802.75,
    // the annual tax would be $0.75 lower and each pay $0.03 short: $504.73.
    expect(quebecExample2027(new YtdTotals(pensionableCents: 9020000, qppEmployeeCents: 461160, qpp2EmployeeCents: 42800))->quebecTaxCents)
        ->toBe(50476)
        ->not->toBe(50473);
});
