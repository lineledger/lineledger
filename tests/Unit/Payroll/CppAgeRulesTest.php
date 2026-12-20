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

function ageEngine(): PayrollDeductionEngine
{
    return new PayrollDeductionEngine(
        new PayrollConstantsRepository,
        new CppCalculator,
        new EiCalculator,
        new IncomeTaxCalculator,
        new QpipCalculator,
    );
}

/**
 * @param  array<string, mixed>  $overrides
 */
function ageContext(string $province, string $payDate, array $overrides = []): EmployeePayrollContext
{
    return new EmployeePayrollContext(
        province: $province,
        payPeriodsPerYear: 26,
        payDate: CarbonImmutable::parse($payDate),
        federalClaimCents: 1612900,
        provincialClaimCents: $province === 'QC' ? 1857100 : 2232300,
        dateOfBirth: isset($overrides['dob']) ? CarbonImmutable::parse($overrides['dob']) : null,
        cpt30ElectionDate: isset($overrides['cpt30']) ? CarbonImmutable::parse($overrides['cpt30']) : null,
    );
}

function ageEarnings(int $cents): EarningsBreakdown
{
    return new EarningsBreakdown($cents, $cents, $cents, $cents);
}

it('does not deduct CPP before the month after the employee turns 18', function () {
    // Born 2007-03-10 → turns 18 on 2025-03-10 → CPP begins 2025-04-01.
    $before = ageEngine()->compute(ageContext('AB', '2025-03-15', ['dob' => '2007-03-10']), ageEarnings(200000), YtdTotals::none());
    $after = ageEngine()->compute(ageContext('AB', '2025-04-15', ['dob' => '2007-03-10']), ageEarnings(200000), YtdTotals::none());

    expect($before->cppEmployeeCents)->toBe(0)
        ->and($after->cppEmployeeCents)->toBeGreaterThan(0)
        // EI is never affected by age.
        ->and($before->eiEmployeeCents)->toBeGreaterThan(0);
});

it('stops CPP the month after the employee turns 70', function () {
    // Born 1955-03-10 → turns 70 on 2025-03-10 → CPP stops 2025-04-01.
    $before = ageEngine()->compute(ageContext('AB', '2025-03-15', ['dob' => '1955-03-10']), ageEarnings(200000), YtdTotals::none());
    $after = ageEngine()->compute(ageContext('AB', '2025-04-15', ['dob' => '1955-03-10']), ageEarnings(200000), YtdTotals::none());

    expect($before->cppEmployeeCents)->toBeGreaterThan(0)
        ->and($after->cppEmployeeCents)->toBe(0)
        ->and($after->eiEmployeeCents)->toBeGreaterThan(0);
});

it('stops CPP from the month after a CPT30 election is filed', function () {
    // 68-year-old; election filed 2025-02-10 → effective 2025-03-01.
    $emp = ['dob' => '1957-01-01', 'cpt30' => '2025-02-10'];
    $before = ageEngine()->compute(ageContext('AB', '2025-02-15', $emp), ageEarnings(200000), YtdTotals::none());
    $after = ageEngine()->compute(ageContext('AB', '2025-03-15', $emp), ageEarnings(200000), YtdTotals::none());

    expect($before->cppEmployeeCents)->toBeGreaterThan(0)
        ->and($after->cppEmployeeCents)->toBe(0);
});

it('keeps QPP running past 70 and ignores a CPT30 election for Quebec', function () {
    // QPP runs to the end of the year the employee turns 72; CPT30 is a CPP form.
    $over70 = ageEngine()->compute(ageContext('QC', '2025-04-15', ['dob' => '1955-03-10']), ageEarnings(200000), YtdTotals::none());
    $withCpt30 = ageEngine()->compute(ageContext('QC', '2025-03-15', ['dob' => '1957-01-01', 'cpt30' => '2025-02-10']), ageEarnings(200000), YtdTotals::none());

    expect($over70->qppEmployeeCents)->toBeGreaterThan(0)
        ->and($withCpt30->qppEmployeeCents)->toBeGreaterThan(0);
});

it('does not deduct QPP before the month after a Quebec employee turns 18', function () {
    $before = ageEngine()->compute(ageContext('QC', '2025-03-15', ['dob' => '2007-03-10']), ageEarnings(200000), YtdTotals::none());
    $after = ageEngine()->compute(ageContext('QC', '2025-04-15', ['dob' => '2007-03-10']), ageEarnings(200000), YtdTotals::none());

    expect($before->qppEmployeeCents)->toBe(0)
        ->and($after->qppEmployeeCents)->toBeGreaterThan(0);
});

it('stops QPP from January 1 of the year after a Quebec employee turns 72', function (string $dob, string $payDate, bool $deducted) {
    // TP-1015.G-V, 4.5.5: "You must withhold QPP contributions until December 31 of
    // the year in which an employee turns 72. Stop withholding employee QPP
    // contributions as of January 1 of the year following".
    $r = ageEngine()->compute(ageContext('QC', $payDate, ['dob' => $dob]), ageEarnings(200000), YtdTotals::none());

    expect($r->qppEmployeeCents > 0)->toBe($deducted)
        ->and($r->qppEmployerCents)->toBe($r->qppEmployeeCents)
        ->and($r->taxablePensionableUsedCents > 0)->toBe($deducted)
        // EI and QPIP have no age limit.
        ->and($r->eiEmployeeCents)->toBeGreaterThan(0)
        ->and($r->qpipEmployeeCents)->toBeGreaterThan(0);
})->with([
    'the last pay of the year they turn 72' => ['1954-01-02', '2026-12-31', true],
    'the first pay of the next year' => ['1954-01-02', '2027-01-01', false],
    'a December birthday' => ['1953-12-31', '2026-01-02', false],
    'several years on' => ['1951-05-10', '2026-03-20', false],
    'the 2025 tables' => ['1952-06-01', '2025-01-03', false],
]);

it('doesn’t apply the Quebec age to CPP, or the CPP age to QPP', function () {
    $born = ['dob' => '1955-03-10']; // 71 in 2026
    $cpp = ageEngine()->compute(ageContext('AB', '2026-04-15', $born), ageEarnings(200000), YtdTotals::none());
    $qpp = ageEngine()->compute(ageContext('QC', '2026-04-15', $born), ageEarnings(200000), YtdTotals::none());

    expect($cpp->cppEmployeeCents)->toBe(0)
        ->and($qpp->qppEmployeeCents)->toBeGreaterThan(0);
});
