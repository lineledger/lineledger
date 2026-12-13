<?php

namespace App\Mcp\Tools;

use App\Enums\Activity;
use App\Mcp\Concerns\AnswersBusinessQuestions;
use App\Services\Reporting\Reports\CashFlowReport;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class CashFlowTool extends Tool
{
    use AnswersBusinessQuestions;

    protected string $title = 'Statement of Cash Flows';

    protected string $description = 'Read-only statement of cash flows for a period. Returns the operating, investing, and financing sections, the net change in cash, and the beginning and ending cash balances. All figures are in the company\'s home currency.';

    public function handle(Request $request): Response
    {
        if ($denied = $this->requireAbility('accounting:read')) {
            return $denied;
        }

        if ($denied = $this->requirePermission(Activity::ReportsFinancial)) {
            return $denied;
        }

        $period = $this->resolvePeriod($request);

        $cashFlow = app(CashFlowReport::class)->build($this->company(), $period['start'], $period['end']);

        $lines = [];
        $lines[] = "Statement of Cash Flows for {$this->company()->name} ({$period['label']})";
        $lines[] = '';

        $lines[] = 'Operating activities:';
        $lines[] = "  Net income: {$this->money($cashFlow['net_income_cents'])}";
        foreach ($cashFlow['operating'] as $row) {
            $lines[] = "  {$row['name']}: {$this->money($row['amount_cents'])}";
        }
        $lines[] = "  Net cash from operating activities: {$this->money($cashFlow['total_operating_cents'])}";
        $lines[] = '';

        $lines[] = 'Investing activities:';
        foreach ($cashFlow['investing'] as $row) {
            $lines[] = "  {$row['name']}: {$this->money($row['amount_cents'])}";
        }
        $lines[] = "  Net cash from investing activities: {$this->money($cashFlow['total_investing_cents'])}";
        $lines[] = '';

        $lines[] = 'Financing activities:';
        foreach ($cashFlow['financing'] as $row) {
            $lines[] = "  {$row['name']}: {$this->money($row['amount_cents'])}";
        }
        $lines[] = "  Net cash from financing activities: {$this->money($cashFlow['total_financing_cents'])}";
        $lines[] = '';

        $lines[] = "Net change in cash: {$this->money($cashFlow['net_change_cents'])}";
        $lines[] = "Cash at beginning of period: {$this->money($cashFlow['cash_beginning_cents'])}";
        $lines[] = "Cash at end of period: {$this->money($cashFlow['cash_ending_cents'])}";

        return Response::text(implode("\n", $lines));
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'period' => $schema->string()
                ->description('Named period: this_month, last_month, this_quarter, last_quarter, this_year, last_year, or ytd (default).'),
            'start' => $schema->string()
                ->description('Explicit start date (ISO 8601, e.g. 2026-01-01). Overrides "period" when used with "end".'),
            'end' => $schema->string()
                ->description('Explicit end date (ISO 8601, e.g. 2026-03-31). Overrides "period" when used with "start".'),
        ];
    }
}
