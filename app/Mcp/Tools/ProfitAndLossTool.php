<?php

namespace App\Mcp\Tools;

use App\Enums\Activity;
use App\Mcp\Concerns\AnswersBusinessQuestions;
use App\Models\Account;
use App\Services\Reporting\Reports\ProfitAndLossReport;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class ProfitAndLossTool extends Tool
{
    use AnswersBusinessQuestions;

    protected string $title = 'Profit and loss';

    protected string $description = 'An income statement for a period: income and expenses broken down by account, with the resulting net profit or loss. Accepts a friendly period (e.g. last_quarter) or explicit start/end dates. All figures are in the company\'s home currency.';

    public function handle(Request $request): Response
    {
        if ($denied = $this->requireAbility('accounting:read')) {
            return $denied;
        }

        if ($denied = $this->requirePermission(Activity::ReportsFinancial)) {
            return $denied;
        }

        $period = $this->resolvePeriod($request);
        $report = app(ProfitAndLossReport::class)->build($this->company(), $period['start'], $period['end']);

        $incomeLines = $report['income'];
        $expenseLines = $report['expenses'];
        $totalIncome = $report['total_income_cents'];
        $totalExpense = $report['total_expense_cents'];
        $net = $report['net_income_cents'];

        $out = ["Profit & loss for {$this->company()->name} ({$period['label']}):", ''];

        $out[] = 'Income';
        $out = array_merge($out, $this->renderLines($incomeLines));
        $out[] = "  Total income: {$this->money($totalIncome)}";
        $out[] = '';

        $out[] = 'Expenses';
        $out = array_merge($out, $this->renderLines($expenseLines));
        $out[] = "  Total expenses: {$this->money($totalExpense)}";
        $out[] = '';

        $out[] = ($net >= 0 ? 'Net profit: ' : 'Net loss: ').$this->money(abs($net));

        return Response::text(implode("\n", $out));
    }

    /**
     * @param  list<array{account: Account, amount_cents: int}>  $lines
     * @return array<int, string>
     */
    private function renderLines(array $lines): array
    {
        if ($lines === []) {
            return ['  (no activity)'];
        }

        return array_map(fn (array $line): string => "  {$line['account']->name}: {$this->money($line['amount_cents'])}", $lines);
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'period' => $schema->string()
                ->description('A friendly reporting window: this_month, last_month, this_quarter, last_quarter, this_year, last_year, or ytd (default).'),
            'start' => $schema->string()
                ->description('Optional explicit period start (ISO date). Use with "end" instead of "period".'),
            'end' => $schema->string()
                ->description('Optional explicit period end (ISO date). Use with "start" instead of "period".'),
        ];
    }
}
