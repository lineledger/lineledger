<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Account;
use App\Services\Reporting\OpenDocumentAgingBuilder;
use App\Services\Reporting\ReportCalculator;
use App\Services\Reporting\Reports\BalanceSheetReport;
use App\Services\Reporting\Reports\CashFlowReport;
use App\Services\Reporting\Reports\ProfitAndLossReport;
use App\Services\Reporting\Reports\SalesTaxReport;
use App\Services\Reporting\Reports\TrialBalanceReport;
use App\Support\Access\ApiViewer;
use App\Support\Access\PayrollDetail;
use App\Support\Access\PermissionSet;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * GET /reports/*: the organization's reports as JSON, figures in integer cents
 * of the home currency, computed from the posted general ledger. Each report
 * shares its calculation with the matching MCP tool
 * (app/Services/Reporting/Reports) or, for the agings, with the web reports
 * (OpenDocumentAgingBuilder), so the three surfaces can't disagree.
 *
 * Envelope: {data, meta: {company: {name}, currency, as_of | start + end, generated_at}}.
 */
class ReportController extends ApiController
{
    public function trialBalance(Request $request, TrialBalanceReport $report): JsonResponse
    {
        $asOf = $this->asOf($request);
        $built = $report->build($this->company(), $asOf);

        return $this->report([
            'rows' => array_map(fn (array $row): array => [
                'account' => self::account($row['account']),
                'debit_cents' => $row['debit_cents'],
                'credit_cents' => $row['credit_cents'],
            ], $built['rows']),
            'total_debit_cents' => $built['total_debit_cents'],
            'total_credit_cents' => $built['total_credit_cents'],
        ], ['as_of' => $asOf->toDateString()]);
    }

    public function profitAndLoss(Request $request, ProfitAndLossReport $report): JsonResponse
    {
        [$start, $end] = $this->period($request);
        $built = $report->build($this->company(), $start, $end);
        $lines = fn (array $rows): array => array_map(fn (array $row): array => [
            'account' => self::account($row['account']),
            'amount_cents' => $row['amount_cents'],
        ], $rows);

        return $this->report([
            'income' => $lines($built['income']),
            'expenses' => $lines($built['expenses']),
            'total_income_cents' => $built['total_income_cents'],
            'total_expense_cents' => $built['total_expense_cents'],
            'net_income_cents' => $built['net_income_cents'],
        ], ['start' => $start->toDateString(), 'end' => $end->toDateString()]);
    }

    public function balanceSheet(Request $request, BalanceSheetReport $report): JsonResponse
    {
        $asOf = $this->asOf($request);

        return $this->report($report->build($this->company(), $asOf), ['as_of' => $asOf->toDateString()]);
    }

    public function cashFlow(Request $request, CashFlowReport $report): JsonResponse
    {
        [$start, $end] = $this->period($request);

        return $this->report($report->build($this->company(), $start, $end), ['start' => $start->toDateString(), 'end' => $end->toDateString()]);
    }

    public function arAging(Request $request, OpenDocumentAgingBuilder $aging): JsonResponse
    {
        return $this->aging($request, $aging, 'ar');
    }

    public function apAging(Request $request, OpenDocumentAgingBuilder $aging): JsonResponse
    {
        return $this->aging($request, $aging, 'ap');
    }

    public function salesTax(Request $request, SalesTaxReport $report): JsonResponse
    {
        [$start, $end] = $this->period($request);
        $built = $report->build($this->company(), $start, $end);

        return $this->report([
            'agencies' => array_map(fn (array $row): array => [
                'agency' => ['id' => (int) $row['agency']->id, 'name' => (string) $row['agency']->name],
                'collected_cents' => $row['collected_cents'],
                'paid_cents' => $row['paid_cents'],
                'net_cents' => $row['net_cents'],
                'flat_rate_effect_cents' => $row['flat_rate']?->effectOnNetCents(),
            ], $built['agencies']),
            'total_collected_cents' => $built['total_collected_cents'],
            'total_paid_cents' => $built['total_paid_cents'],
            'flat_rate_effect_cents' => $built['flat_rate_effect_cents'],
            'total_net_cents' => $built['total_net_cents'],
        ], ['start' => $start->toDateString(), 'end' => $end->toDateString()]);
    }

    /**
     * One account's posted ledger lines for a period, oldest first, with the
     * opening, closing and a running balance that stays right across pages.
     * Payroll lines show "Payroll" instead of their memo unless the key's
     * creator may open pay runs (PayrollDetail).
     */
    public function generalLedger(Request $request, ReportCalculator $calculator): JsonResponse
    {
        $request->validate([
            'account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $this->company()->id)],
            'per_page' => ['sometimes', 'integer', 'min:1'],
        ]);

        [$start, $end] = $this->period($request);
        $account = Account::query()->findOrFail((int) $request->integer('account_id'));
        $perPage = max(1, min((int) $request->integer('per_page', 100), 500));
        $ledger = $calculator->generalLedgerPaginated($account, $start, $end, $perPage);
        $viewer = app()->bound(ApiViewer::BINDING) ? app(ApiViewer::BINDING) : null;

        $lines = $ledger['lines']->map(function (array $line) use ($viewer): array {
            $hidden = $viewer instanceof PermissionSet && PayrollDetail::hides($line['source_type'], $viewer);

            return [
                'date' => $line['date'],
                'entry_no' => $line['entry_no'],
                'memo' => $hidden ? PayrollDetail::label() : $line['memo'],
                'split' => $line['split'],
                'debit_cents' => $line['debit'],
                'credit_cents' => $line['credit'],
                'balance_cents' => $line['running'],
            ];
        })->all();

        $paginator = $ledger['paginator']->withQueryString();

        return $this->report([
            'account' => self::account($account),
            'opening_balance_cents' => $ledger['opening'],
            'page_opening_balance_cents' => $ledger['page_opening'],
            'closing_balance_cents' => $ledger['closing'],
            'lines' => $lines,
        ], [
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'next_page_url' => $paginator->nextPageUrl(),
        ]);
    }

    private function aging(Request $request, OpenDocumentAgingBuilder $aging, string $kind): JsonResponse
    {
        $request->validate(['owing_only' => ['sometimes', 'boolean']]);
        $asOf = $this->asOf($request);
        $summary = $aging->summary($this->company(), $kind, $asOf, $request->boolean('owing_only'));
        $buckets = fn (array $row): array => [
            'current_cents' => (int) $row['current'],
            'days_1_30_cents' => (int) $row['b1_30'],
            'days_31_60_cents' => (int) $row['b31_60'],
            'days_61_90_cents' => (int) $row['b61_90'],
            'days_over_90_cents' => (int) $row['b90_plus'],
            'total_cents' => (int) $row['total'],
        ];

        return $this->report([
            'rows' => array_map(fn (array $row): array => [
                // 0 is the builder's row for amounts no contact carries.
                'contact_id' => $row['contact_id'] === 0 ? null : (int) $row['contact_id'],
                'name' => (string) $row['name'],
            ] + $buckets($row), $summary['rows']),
            'totals' => $buckets($summary['totals']),
        ], ['as_of' => $asOf->toDateString()]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $meta
     */
    private function report(array $data, array $meta): JsonResponse
    {
        $company = $this->company();

        return response()->json([
            'data' => $data,
            'meta' => [
                'company' => ['name' => (string) $company->name],
                'currency' => (string) $company->currency_code,
                ...$meta,
                'generated_at' => now()->utc()->toIso8601String(),
            ],
        ]);
    }

    private function asOf(Request $request): CarbonImmutable
    {
        $request->validate(['as_of' => ['sometimes', 'date_format:Y-m-d']]);

        return $request->filled('as_of')
            ? CarbonImmutable::parse((string) $request->query('as_of'))->startOfDay()
            : CarbonImmutable::parse($this->company()->currentDateTime())->startOfDay();
    }

    /**
     * `start` / `end` (YYYY-MM-DD, inclusive). Without them: the fiscal year to date.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function period(Request $request): array
    {
        $request->validate([
            'start' => ['sometimes', 'date_format:Y-m-d'],
            'end' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:start'],
        ]);

        $today = CarbonImmutable::parse($this->company()->currentDateTime())->startOfDay();
        $end = $request->filled('end') ? CarbonImmutable::parse((string) $request->query('end'))->startOfDay() : $today;
        $start = $request->filled('start')
            ? CarbonImmutable::parse((string) $request->query('start'))->startOfDay()
            : app(ReportCalculator::class)->fiscalYearStart($this->company(), $end);

        return [$start, $end];
    }

    /**
     * @return array{id: int, code: string|null, name: string}
     */
    private static function account(Account $account): array
    {
        return ['id' => (int) $account->id, 'code' => $account->code, 'name' => (string) $account->name];
    }
}
