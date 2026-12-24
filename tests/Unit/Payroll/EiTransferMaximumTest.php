<?php

/*
 * The year's EI maximum for an employee whose employer moves them between Quebec and
 * another province.
 *
 * T4127, Chapter 7: "When an employee changes province or territory of employment
 * during the year but stays with the same employer, the maximum premium for the year is
 * based on the provinces or territories where the first $68,900 of insurable earnings
 * is paid", with the example of $30,000 in Ontario, then $40,000 in Quebec: $994.70.
 */

use App\Services\Payroll\Calculators\CppCalculator;
use App\Services\Payroll\Calculators\EiCalculator;
use App\Services\Payroll\Calculators\IncomeTaxCalculator;
use App\Services\Payroll\Calculators\QpipCalculator;
use App\Services\Payroll\Data\EarningsBreakdown;
use App\Services\Payroll\Data\EmployeePayrollContext;
use App\Services\Payroll\Data\PayrollDeductionResult;
use App\Services\Payroll\Data\YtdTotals;
use App\Services\Payroll\PayrollDeductionEngine;
use App\Support\Payroll\Constants\PayrollConstantsRepository;
use Carbon\CarbonImmutable;

function payrollSlipsEiPay(string $province, string $payDate, int $cents, YtdTotals $ytd): PayrollDeductionResult
{
    $engine = new PayrollDeductionEngine(new PayrollConstantsRepository, new CppCalculator, new EiCalculator, new IncomeTaxCalculator, new QpipCalculator);

    return $engine->compute(new EmployeePayrollContext(
        province: $province,
        payPeriodsPerYear: 26,
        payDate: CarbonImmutable::parse($payDate),
        federalClaimCents: 1645200,
        provincialClaimCents: $province === 'QC' ? 1895200 : 1298900,
    ), new EarningsBreakdown($cents, $cents, $cents, $cents), $ytd);
}

/**
 * Pay $5,000 biweekly in each province in turn, and add up the EI.
 *
 * @param  array<int, array{0: string, 1: int}>  $stints  [province, pays]
 * @return array{employee: array<string, int>, insurable: array<string, int>}
 */
function payrollSlipsEiYear(int $year, array $stints): array
{
    $employee = $insurable = ['QC' => 0, 'ON' => 0];
    $payDate = CarbonImmutable::parse("{$year}-01-09");

    foreach ($stints as [$province, $pays]) {
        for ($pay = 0; $pay < $pays; $pay++, $payDate = $payDate->addWeeks(2)) {
            $result = payrollSlipsEiPay($province, $payDate->toDateString(), 500000, new YtdTotals(
                insurableCents: array_sum($insurable),
                eiEmployeeCents: array_sum($employee),
                quebecInsurableCents: $insurable['QC'],
                outsideQuebecInsurableCents: $insurable['ON'],
            ));
            $employee[$province] += $result->eiEmployeeCents;
            $insurable[$province] += $result->insurableUsedCents;

            expect($result->eiEmployerCents)->toBe((int) round($result->eiEmployeeCents * 1.4));
        }
    }

    return ['employee' => $employee, 'insurable' => $insurable];
}

it('bases the maximum premium on where the first insurable earnings were paid', function (int $year, array $stints, array $employee, array $insurable) {
    expect(payrollSlipsEiYear($year, $stints))->toBe(['employee' => $employee, 'insurable' => $insurable]);
})->with([
    // T4127's own examples: $489.00 + $505.70 = $994.70, and $492.00 + $467.67 = $959.67.
    'to Quebec, 2026' => [2026, [['ON', 6], ['QC', 8]], ['QC' => 50570, 'ON' => 48900], ['QC' => 3890000, 'ON' => 3000000]],
    'to Quebec, 2025' => [2025, [['ON', 6], ['QC', 8]], ['QC' => 46767, 'ON' => 49200], ['QC' => 3570000, 'ON' => 3000000]],
    // $30,000 × 1.30% + $38,900 × 1.63%.
    'from Quebec, 2026' => [2026, [['QC', 6], ['ON', 8]], ['QC' => 39000, 'ON' => 63407], ['QC' => 3000000, 'ON' => 3890000]],
    // $20,000 in Ontario, $20,000 in Quebec, then $28,900 more in Ontario.
    'there and back, 2026' => [2026, [['ON', 4], ['QC', 4], ['ON', 8]], ['QC' => 26000, 'ON' => 79707], ['QC' => 2000000, 'ON' => 4890000]],
    // The whole $68,900 was paid before the move, so nothing is left after it.
    'from Quebec at the maximum' => [2026, [['QC', 14], ['ON', 4]], ['QC' => 89570, 'ON' => 0], ['QC' => 6890000, 'ON' => 0]],
    'to Quebec at the maximum' => [2026, [['ON', 14], ['QC', 4]], ['QC' => 0, 'ON' => 112307], ['QC' => 0, 'ON' => 6890000]],
    'no move' => [2026, [['ON', 18]], ['QC' => 0, 'ON' => 112307], ['QC' => 0, 'ON' => 6890000]],
]);

it('keeps the province’s own maximum on the EI tax credit after a move, as T4127 does', function (string $province) {
    // Factors K2R and K2RQ, for transferred employees: "(P × EI, maximum $1,123.07)" and
    // "(P × EI, maximum $895.70)", the same as K2 and K2Q.
    $ytd = fn (int $quebec): YtdTotals => new YtdTotals(insurableCents: 2000000, eiEmployeeCents: 26000, quebecInsurableCents: $quebec, outsideQuebecInsurableCents: 2000000 - $quebec);

    expect(payrollSlipsEiPay($province, '2026-06-05', 500000, $ytd(0))->federalTaxCents)
        ->toBe(payrollSlipsEiPay($province, '2026-06-05', 500000, $ytd(2000000))->federalTaxCents);
})->with(['ON', 'QC']);

it('leaves the stored fingerprint of an employee who never moved as it was', function () {
    $before = new YtdTotals(insurableCents: 3000000, eiEmployeeCents: 48900);

    expect((new YtdTotals(insurableCents: 3000000, eiEmployeeCents: 48900, outsideQuebecInsurableCents: 3000000))->fingerprint())->toBe($before->fingerprint())
        ->and((new YtdTotals(insurableCents: 3000000, eiEmployeeCents: 48900, quebecInsurableCents: 3000000))->fingerprint())->toBe($before->fingerprint())
        ->and((new YtdTotals(insurableCents: 3000000, eiEmployeeCents: 48900, quebecInsurableCents: 1000000, outsideQuebecInsurableCents: 2000000))->fingerprint())->not->toBe($before->fingerprint());
});
