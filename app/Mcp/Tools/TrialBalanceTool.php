<?php

namespace App\Mcp\Tools;

use App\Enums\Activity;
use App\Mcp\Concerns\AnswersBusinessQuestions;
use App\Services\Reporting\Reports\TrialBalanceReport;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class TrialBalanceTool extends Tool
{
    use AnswersBusinessQuestions;

    protected string $title = 'Trial balance';

    protected string $description = 'A trial balance as of a given date: every account with a non-zero balance shown in either its debit or credit column, followed by total debits and total credits (which always equal each other in a balanced ledger). Accepts an optional "as_of" ISO date and defaults to the company\'s current date. This is a read-only report and all figures are in the company\'s home currency.';

    public function handle(Request $request): Response
    {
        if ($denied = $this->requireAbility('accounting:read')) {
            return $denied;
        }

        if ($denied = $this->requirePermission(Activity::ReportsFinancial)) {
            return $denied;
        }

        $asOf = $this->resolveAsOf($request);
        $report = app(TrialBalanceReport::class)->build($this->company(), $asOf);
        $totalDebits = $report['total_debit_cents'];
        $totalCredits = $report['total_credit_cents'];

        $lines = [];

        foreach ($report['rows'] as $row) {
            $debit = $row['in_debit_column'] ? $this->money($row['debit_cents']) : '';
            $credit = $row['in_debit_column'] ? '' : $this->money($row['credit_cents']);

            $label = trim("{$row['account']->code} {$row['account']->name}");
            $lines[] = "• {$label} — Debit: ".($debit !== '' ? $debit : '—').', Credit: '.($credit !== '' ? $credit : '—');
        }

        $out = [
            "Trial balance for {$this->company()->name} as of {$asOf->toFormattedDateString()}:",
            '',
        ];

        if ($lines === []) {
            $out[] = '(No accounts have a non-zero balance.)';
        } else {
            $out = array_merge($out, $lines);
        }

        $out[] = '';
        $out[] = "Total debits: {$this->money($totalDebits)}";
        $out[] = "Total credits: {$this->money($totalCredits)}";
        $out[] = $totalDebits === $totalCredits
            ? 'The trial balance is in balance (total debits equal total credits).'
            : 'Warning: total debits do not equal total credits.';

        return Response::text(implode("\n", $out));
    }

    /**
     * The reporting date: an explicit "as_of" ISO date or the company's current date.
     */
    private function resolveAsOf(Request $request): CarbonImmutable
    {
        $asOf = $request->get('as_of');

        if (is_string($asOf) && $asOf !== '') {
            return CarbonImmutable::parse($asOf)->startOfDay();
        }

        return CarbonImmutable::parse($this->company()->currentDateTime())->startOfDay();
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'as_of' => $schema->string()
                ->description('Optional reporting date (ISO date, e.g. 2026-05-31). Defaults to the company\'s current date.'),
        ];
    }
}
