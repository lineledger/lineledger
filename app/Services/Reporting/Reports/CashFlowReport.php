<?php

namespace App\Services\Reporting\Reports;

use App\Models\Company;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonInterface;

/**
 * The statement of cash flows for a period, flattened to rows per activity.
 * Shared by the MCP cash-flow tool and GET /api/v1/reports/cash-flow.
 */
final class CashFlowReport
{
    public function __construct(private readonly ReportCalculator $calculator) {}

    /**
     * @return array{net_income_cents: int, operating: list<array{name: string, amount_cents: int}>, total_operating_cents: int, investing: list<array{name: string, amount_cents: int}>, total_investing_cents: int, financing: list<array{name: string, amount_cents: int}>, total_financing_cents: int, net_change_cents: int, cash_beginning_cents: int, cash_ending_cents: int}
     */
    public function build(Company $company, CarbonInterface $start, CarbonInterface $end): array
    {
        $flow = $this->calculator->cashFlow($company, $start, $end);

        return [
            'net_income_cents' => (int) $flow['net_income'],
            'operating' => self::rows($flow['operating']),
            'total_operating_cents' => (int) $flow['total_operating'],
            'investing' => self::rows($flow['investing']),
            'total_investing_cents' => (int) $flow['total_investing'],
            'financing' => self::rows($flow['financing']),
            'total_financing_cents' => (int) $flow['total_financing'],
            'net_change_cents' => (int) $flow['net_change'],
            'cash_beginning_cents' => (int) $flow['cash_beginning'],
            'cash_ending_cents' => (int) $flow['cash_ending'],
        ];
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $section
     * @return list<array{name: string, amount_cents: int}>
     */
    private static function rows(array $section): array
    {
        $rows = [];

        foreach ($section as $block) {
            foreach ($block['rows'] ?? [] as $row) {
                $rows[] = ['name' => (string) $row['name'], 'amount_cents' => (int) $row['current']];
            }
        }

        return $rows;
    }
}
