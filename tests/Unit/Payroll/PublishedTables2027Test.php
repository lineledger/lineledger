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
 * The engine against the printed 2027 tables: CRA's T4032 (every province and
 * territory, federal tax for Quebec included) and Revenu Québec's TP-1015.TI-V.
 * The fixture holds rows copied from those PDFs at about $23,000, $27,000,
 * $34,000, $48,000, $62,000 and $75,000 a year, with the claim amounts CRA's
 * claim-code CSVs use for codes 0, 1, 5 and 10 (Quebec: codes 0 and A).
 *
 * A printed table withholds on the middle of its pay range, so the engine is run
 * there. T4127 itself says the tables and the formulas "will not necessarily be
 * the same": CRA rounds the tables to 5 cents and its own federal tables differ
 * by up to 14 cents from one province's guide to the next. Every row is under the
 * CPP/QPP ceiling, because above it the tables spread the capped contribution
 * over the year and the formulas deduct what the pay really contributes.
 */
function publishedTables2027(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../../fixtures/payroll/published-tables-2027.json'), true, flags: JSON_THROW_ON_ERROR);
}

function payrollEngine2027(): PayrollDeductionEngine
{
    return new PayrollDeductionEngine(
        new PayrollConstantsRepository,
        new CppCalculator,
        new EiCalculator,
        new IncomeTaxCalculator,
        new QpipCalculator,
    );
}

it('withholds what the 2027 printed tables do', function (string $province) {
    $tables = publishedTables2027();
    $engine = payrollEngine2027();
    $rows = array_filter($tables['rows'], fn (array $row) => $row['province'] === $province);
    $differences = [];
    $compared = 0;

    foreach ($rows as $row) {
        $gross = (int) round(($row['from'] + $row['to']) * 50);
        $claims = $tables['claim_amounts'][$row['tax'] === 'federal' ? 'federal' : $province];
        $tolerance = $row['tax'] === 'provincial' ? 3 : 15;

        foreach ($row['withheld'] as $code => $expected) {
            $result = $engine->compute(
                new EmployeePayrollContext($province, $row['periods'], CarbonImmutable::parse('2027-01-15'), $claims[$code], $claims[$code]),
                new EarningsBreakdown($gross, $gross, $gross, $gross),
                YtdTotals::none(),
            );
            $actual = match ($row['tax']) {
                'federal' => $result->federalTaxCents,
                'provincial' => $result->provincialTaxCents,
                'quebec' => $result->quebecTaxCents,
            };
            $compared++;

            if (abs($actual - $expected) > $tolerance) {
                $differences[] = "{$row['table']} {$row['tax']}, {$row['periods']} pays, \${$row['from']}-{$row['to']}, code {$code}: table {$expected}, engine {$actual}";
            }
        }
    }

    expect($compared)->toBeGreaterThan(50)
        ->and($differences)->toBe([]);
})->with(['AB', 'BC', 'MB', 'NB', 'NL', 'NS', 'NT', 'NU', 'ON', 'PE', 'QC', 'SK', 'YT']);

it('leaves Ontario and Yukon withholding before 2027 as it was', function (string $province, int $provincialTax) {
    // Factor S for Ontario and K4P for Yukon start with the 2027 tables; earlier
    // pay runs must recompute to the same amounts.
    $result = payrollEngine2027()->compute(
        new EmployeePayrollContext($province, 26, CarbonImmutable::parse('2026-12-31'), 0, 0),
        new EarningsBreakdown(90000, 90000, 90000, 90000),
        YtdTotals::none(),
    );

    expect($result->provincialTaxCents)->toBe($provincialTax);
})->with([
    'Ontario' => ['ON', 4980],
    'Yukon' => ['YT', 5375],
]);
