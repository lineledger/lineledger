<?php

/*
 * CPP and QPP for an employee whose employer moves them between Quebec and another
 * province during the year.
 *
 * T4127, Chapter 6: to Quebec, the maximum left is "$4,479.30 × (PM/12) – [(D ×
 * (0.0630/0.0595)) + DQ]"; from Quebec, "$4,230.45 × (PM/12) – [(DQ × (0.0595/0.0630))
 * + D]"; CPP2 and QPP2 count one for one. Revenu Québec, TP-1015.G-V, 4.5.9: "you must
 * multiply the total CPP contributions withheld since the beginning of the year by the
 * ratio of the QPP contribution rate for the year to the CPP contribution rate".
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

function payrollSlipsTransferPay(string $province, string $payDate, int $cents, YtdTotals $ytd): PayrollDeductionResult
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
 * A year of 26 biweekly pays, the first $before of them in $from and the rest in $to.
 *
 * @return array{cpp: int, cpp2: int, qpp: int, qpp2: int, pensionable: int}
 */
function payrollSlipsTransferYear(int $cents, string $from, string $to, int $before): array
{
    $year = ['cpp' => 0, 'cpp2' => 0, 'qpp' => 0, 'qpp2' => 0, 'pensionable' => 0];

    for ($pay = 0; $pay < 26; $pay++) {
        $result = payrollSlipsTransferPay($pay < $before ? $from : $to, CarbonImmutable::parse('2026-01-09')->addWeeks(2 * $pay)->toDateString(), $cents, new YtdTotals(
            pensionableCents: $year['pensionable'], insurableCents: $pay * $cents,
            cppEmployeeCents: $year['cpp'], cpp2EmployeeCents: $year['cpp2'],
            qppEmployeeCents: $year['qpp'], qpp2EmployeeCents: $year['qpp2'],
        ));
        $year['cpp'] += $result->cppEmployeeCents;
        $year['cpp2'] += $result->cpp2EmployeeCents;
        $year['qpp'] += $result->qppEmployeeCents;
        $year['qpp2'] += $result->qpp2EmployeeCents;
        $year['pensionable'] += $result->taxablePensionableUsedCents;

        expect($result->cppEmployerCents)->toBe($result->cppEmployeeCents)
            ->and($result->qppEmployerCents)->toBe($result->qppEmployeeCents);
    }

    return $year;
}

it('matches Revenu Québec’s worked example for an employee transferred to Quebec', function (string $payDate, int $cpp, int $qpp, int $pensionable, int $qppPay, int $qpp2Pay) {
    $ytd = new YtdTotals(pensionableCents: $pensionable, cppEmployeeCents: $cpp, qppEmployeeCents: $qpp);
    $result = payrollSlipsTransferPay('QC', $payDate, 400000, $ytd);

    expect($result->qppEmployeeCents)->toBe($qppPay)
        ->and($result->qpp2EmployeeCents)->toBe($qpp2Pay)
        ->and($result->cppEmployeeCents)->toBe(0);
})->with([
    // TP-1015.G-V (2026-01), 4.5.9: $1,839.93 of CPP counts as $1,948.16 of QPP.
    '2026, 19th pay' => ['2026-09-18', 183993, 243520, 7200000, 9594, 5600],
    // TP-1015.G-V (2025-01), 4.5.9: $1,609.93 of CPP counts as $1,731.69 of QPP.
    '2025, 18th pay' => ['2025-09-05', 160993, 247380, 6800000, 13371, 2800],
]);

it('counts QPP already withheld at the CPP rate after a transfer from Quebec', function () {
    $ytd = new YtdTotals(pensionableCents: 4000000, qppEmployeeCents: 243520);
    $result = payrollSlipsTransferPay('ON', '2026-06-05', 3500000, $ytd);

    // $4,230.45 − $2,435.20 × (0.0595 / 0.0630) = $1,930.54.
    expect($result->cppEmployeeCents)->toBe(193054)
        ->and($result->qppEmployeeCents)->toBe(0);
});

it('shares one CPP2 and QPP2 maximum between the plans', function (string $province, YtdTotals $ytd) {
    // $100.00 withheld by the other plan and $200.00 by this one leave $116.00 of $416.00.
    $result = payrollSlipsTransferPay($province, '2026-11-13', 1000000, $ytd);

    expect($result->cpp2EmployeeCents + $result->qpp2EmployeeCents)->toBe(11600);
})->with([
    'to Quebec' => ['QC', new YtdTotals(pensionableCents: 7460000, cppEmployeeCents: 423045, cpp2EmployeeCents: 10000, qpp2EmployeeCents: 20000)],
    'from Quebec' => ['ON', new YtdTotals(pensionableCents: 7460000, qppEmployeeCents: 447930, qpp2EmployeeCents: 10000, cpp2EmployeeCents: 20000)],
]);

it('reaches the second plan’s maximums and no more over a year', function (int $pay, string $from, string $to, int $before, int $second) {
    $year = payrollSlipsTransferYear($pay, $from, $to, $before);

    $counted = $to === 'QC'
        ? $year['qpp'] + $year['cpp'] * 0.0630 / 0.0595
        : $year['cpp'] + $year['qpp'] * 0.0595 / 0.0630;

    // Rounding each pay to the cent can leave the total a fraction of a cent away.
    expect(abs($counted - ($to === 'QC' ? 447930 : 423045)))->toBeLessThan(1)
        ->and($year['cpp2'] + $year['qpp2'])->toBe($second);
})->with([
    // $78,000: $3,400 over the $74,600 ceiling, at 4%.
    '$78,000 to Quebec in April' => [300000, 'ON', 'QC', 7, 13600],
    '$78,000 from Quebec in April' => [300000, 'QC', 'ON', 7, 13600],
    // $104,000: past the $85,000 additional ceiling, so the $416.00 maximum.
    '$104,000 to Quebec in October' => [400000, 'ON', 'QC', 20, 41600],
    '$104,000 from Quebec in October' => [400000, 'QC', 'ON', 20, 41600],
]);

it('gives an employee under the ceiling one basic exemption over the year', function (string $from, string $to) {
    $year = payrollSlipsTransferYear(200000, $from, $to, 10);
    $rates = ['ON' => '0.0595', 'QC' => '0.0630'];
    $each = fn (string $province): int => (int) round((200000 - 13461) * (float) $rates[$province]);

    // $3,500 / 26 = $134.61 off each pay, whichever plan it falls under.
    expect($year[$from === 'QC' ? 'qpp' : 'cpp'])->toBe(10 * $each($from))
        ->and($year[$to === 'QC' ? 'qpp' : 'cpp'])->toBe(16 * $each($to))
        ->and($year['cpp2'] + $year['qpp2'])->toBe(0);
})->with([['ON', 'QC'], ['QC', 'ON']]);

it('moves the most the pension credit can be by the difference in base rates', function (string $province, YtdTotals $same, YtdTotals $moved, int $annualCredit) {
    // T4127, K2R and K2RQ. The same room is left in both, so only the credit differs.
    $stayed = payrollSlipsTransferPay($province, '2026-06-05', 400000, $same);
    $transferred = payrollSlipsTransferPay($province, '2026-06-05', 400000, $moved);

    expect($transferred->cppEmployeeCents + $transferred->qppEmployeeCents)->toBe($stayed->cppEmployeeCents + $stayed->qppEmployeeCents)
        ->and(abs(26 * ($stayed->federalTaxCents - $transferred->federalTaxCents) - $annualCredit))->toBeLessThan(26);
})->with([
    // $2,435.20 × (0.0530 − 0.0495) / 0.0630 = $135.29 more, at 14% = $18.94.
    'from Quebec' => ['ON', new YtdTotals(pensionableCents: 4000000, cppEmployeeCents: 229991), new YtdTotals(pensionableCents: 4000000, qppEmployeeCents: 243520), 1894],
    // $2,299.91 × (0.0530 − 0.0495) / 0.0595 = $135.29 less, at 14% less the 16.5% abatement = $15.82.
    'to Quebec' => ['QC', new YtdTotals(pensionableCents: 4000000, qppEmployeeCents: 243520), new YtdTotals(pensionableCents: 4000000, cppEmployeeCents: 229991), -1582],
]);
