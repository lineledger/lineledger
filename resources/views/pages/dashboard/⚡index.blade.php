<?php

use App\Concerns\HasReportChart;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\Activity;
use App\Enums\BillPaymentStatus;
use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Enums\ChequeStatus;
use App\Enums\DataMigrationStatus;
use App\Enums\DepositStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PermissionAction;
use App\Enums\ReceiptStatus;
use App\Enums\ScheduledWork;
use App\Livewire\Attributes\Requires;
use App\Livewire\Concerns\FiltersByFiscalYear;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\CustomerReceipt;
use App\Models\DataMigrationRun;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\JournalLine;
use App\Services\Reporting\FinancialMetrics;
use App\Services\Reporting\OpenDocumentHistory;
use App\Services\Reporting\ReportCalculator;
use App\Support\Access\CurrentViewer;
use App\Support\Accounting\HomeCurrency;
use App\Support\Deadlines\DeadlineDates;
use App\Support\Reporting\ChartContext;
use App\Support\Reporting\DateBounds;
use App\Support\Reporting\FiscalYear;
use App\Support\Reporting\ReportChartBuilder;
use App\Support\Reporting\StatementLabels;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Dashboard')] class extends Component {
    use FiltersByFiscalYear;
    use HasReportChart;

    public Company $company;

    public function mount(Company $company): void
    {
        $this->company = $company;
        $this->initFiscalYear(FiscalYear::current($company)->key());
    }

    /** The chosen year once it is over; null on the current year and on all years. */
    #[Computed]
    public function pastFiscalYear(): ?FiscalYear
    {
        $year = $this->selectedFiscalYear;

        return $year !== null && $year->key() !== FiscalYear::current($this->company)->key() ? $year : null;
    }

    /** The day the balances are given for: today, or the last day of a past fiscal year. */
    private function asOf(): CarbonImmutable
    {
        return $this->pastFiscalYear?->end ?? $this->company->currentDateTime();
    }

    /**
     * An in-progress QuickBooks import the user can resume, unless they've
     * permanently dismissed the reminder. Drives the "continue setup" banner.
     */
    #[Computed]
    public function resumableImport(): ?DataMigrationRun
    {
        if (data_get($this->company->settings, 'setup.migration_banner_dismissed')) {
            return null;
        }

        return DataMigrationRun::query()
            ->where('company_id', $this->company->id)
            ->where('status', DataMigrationStatus::InProgress)
            ->first();
    }

    /**
     * Hide the continue-setup banner for good (per company). The import is still
     * resumable from the "Import from QuickBooks" page in company settings.
     */
    #[Requires(Activity::DataImport, PermissionAction::Create)]
    public function dismissSetupBanner(): void
    {
        $settings = $this->company->settings ?? [];
        $settings['setup'] = array_merge($settings['setup'] ?? [], ['migration_banner_dismissed' => true]);

        $this->company->forceFill(['settings' => $settings])->save();

        unset($this->resumableImport);
    }

    /**
     * What a restored copy has on hold, of the pages this viewer can open.
     *
     * @return list<ScheduledWork>
     */
    #[Computed]
    public function pausedScheduledWork(): array
    {
        return array_values(array_filter(
            $this->company->pausedScheduledWork(),
            fn (ScheduledWork $work): bool => CurrentViewer::reaches($work->routeName()),
        ));
    }

    /**
     * Sum of every bank / undeposited-funds account balance as of today, or the
     * end of a past fiscal year, with the percentage change versus 30 days before.
     *
     * @return array{cents: int, changePct: ?float}
     */
    #[Computed]
    public function cashOnHand(): array
    {
        $calc = app(ReportCalculator::class);
        $today = $this->asOf();
        $prior = $today->subDays(30);

        $accounts = Account::query()
            ->whereIn('subtype', array_map(fn ($subtype) => $subtype->value, FinancialMetrics::CASH_SUBTYPES))
            ->get();

        $current = 0;
        $past = 0;

        foreach ($accounts as $account) {
            $current += $calc->balanceAsOf($account, $today);
            $past += $calc->balanceAsOf($account, $prior);
        }

        return ['cents' => $current, 'changePct' => $this->pctChange($past, $current)];
    }

    /**
     * Receivable balance as of today, or the end of a past fiscal year, taken from
     * the AR control account so it reconciles with the AR Aging report and the
     * general ledger (future-dated invoices are not yet receivable). Count is the
     * open invoices behind it, as they stood that day.
     *
     * @return array{cents: int, count: int}
     */
    #[Computed]
    public function accountsReceivable(): array
    {
        $calc = app(ReportCalculator::class);
        $today = $this->asOf();

        $cents = (int) Account::query()
            ->where('subtype', AccountSubtype::AccountsReceivable->value)
            ->get()
            ->sum(fn (Account $a) => $calc->balanceAsOf($a, $today));

        // An invoice's status and paid amount are today's, so a past day needs the history.
        $count = $this->pastFiscalYear !== null ? count(app(OpenDocumentHistory::class)->open($this->company, 'ar', $today)) : Invoice::query()
            ->whereIn('status', [InvoiceStatus::Posted->value, InvoiceStatus::Partial->value])
            ->where('invoice_date', '<=', $today)
            ->whereRaw('total_cents - amount_paid_cents > 0')
            ->count();

        return ['cents' => $cents, 'count' => $count];
    }

    /**
     * Payable balance as of today, or the end of a past fiscal year, from the AP
     * control account (matches AP Aging and the GL), plus how many open bills fall
     * due within 7 days (null for a past year, where that says nothing).
     *
     * @return array{cents: int, dueThisWeek: ?int}
     */
    #[Computed]
    public function accountsPayable(): array
    {
        $calc = app(ReportCalculator::class);
        $today = $this->asOf();

        $cents = (int) Account::query()
            ->where('subtype', AccountSubtype::AccountsPayable->value)
            ->get()
            ->sum(fn (Account $a) => $calc->balanceAsOf($a, $today));

        $dueThisWeek = $this->pastFiscalYear !== null ? null : Bill::query()
            ->whereIn('status', [BillStatus::Posted->value, BillStatus::Partial->value])
            ->where('bill_date', '<=', $today)
            ->whereRaw('total_cents - amount_paid_cents > 0')
            ->whereBetween('due_date', DateBounds::between($today, $today->addDays(7)))
            ->count();

        return ['cents' => $cents, 'dueThisWeek' => $dueThisWeek];
    }

    /**
     * Month-to-date net income (income − expense) with the change versus the
     * equivalent span of the prior month; for a past fiscal year, the whole year's
     * with the change versus the year before it.
     *
     * @return array{cents: int, changePct: ?float}
     */
    #[Computed]
    public function netIncome(): array
    {
        if (($year = $this->pastFiscalYear) !== null) {
            [$start, $end] = [$year->start, $year->end];
            [$priorStart, $priorEnd] = [$start->subYear(), $start->subDay()];
        } else {
            $end = $this->company->currentDateTime();
            $start = $end->startOfMonth();
            $priorStart = $start->subMonthNoOverflow();
            $priorEnd = $priorStart->addDays($start->diffInDays($end));
        }

        $calc = app(ReportCalculator::class);

        $current = $calc->totalForType($this->company, AccountType::Income, $start, $end)
            - $calc->totalForType($this->company, AccountType::Expense, $start, $end);

        $prior = $calc->totalForType($this->company, AccountType::Income, $priorStart, $priorEnd)
            - $calc->totalForType($this->company, AccountType::Expense, $priorStart, $priorEnd);

        return ['cents' => $current, 'changePct' => $this->pctChange($prior, $current)];
    }

    /**
     * Actual cash movement by calendar month, oldest first: the fiscal year so far,
     * all twelve months of a past one, or the last six months on all years.
     * Derived from posted journal lines hitting cash accounts so it stays
     * consistent with "Cash on hand": debits to cash are inflow, credits outflow.
     * This captures deposits, opening balances, receipts, payments and cheques.
     *
     * @return array<int, array{label: string, inflow: int, outflow: int}>
     */
    #[Computed]
    public function cashFlow(): array
    {
        $accountIds = $this->cashAccountIds();
        $rows = [];

        foreach ($this->cashFlowMonths() as $monthStart) {
            $monthEnd = $monthStart->endOfMonth();

            // Net each entry's cash lines so transfers between cash accounts
            // (e.g. undeposited funds → bank on a deposit) cancel out instead of
            // inflating both bars. A positive net is an inflow, negative an outflow.
            $entries = JournalLine::query()
                ->whereIn('account_id', $accountIds)
                ->whereHas('journalEntry', fn ($q) => $q
                    ->where('is_posted', true)
                    ->whereBetween('entry_date', DateBounds::between($monthStart, $monthEnd))
                )
                ->selectRaw('journal_entry_id, SUM(debit_cents - credit_cents) AS net')
                ->groupBy('journal_entry_id')
                ->get();

            $inflow = 0;
            $outflow = 0;

            foreach ($entries as $entry) {
                $net = (int) $entry->net;

                if ($net > 0) {
                    $inflow += $net;
                } elseif ($net < 0) {
                    $outflow += -$net;
                }
            }

            $rows[] = [
                'label' => $monthStart->isoFormat('MMM'),
                'inflow' => $inflow,
                'outflow' => $outflow,
            ];
        }

        return $rows;
    }

    /** @return list<CarbonImmutable> the first day of each month the cash flow chart shows */
    private function cashFlowMonths(): array
    {
        $last = $this->asOf()->startOfMonth();
        $first = $this->selectedFiscalYear?->start ?? $last->subMonths(5);

        // Whole months on the calendar: $last may be in another timezone than $first.
        $count = ($last->year - $first->year) * 12 + $last->month - $first->month + 1;

        return array_map(fn (int $i): CarbonImmutable => $first->addMonths($i), range(0, $count - 1));
    }

    /** What the cash flow and income charts cover, in words. */
    public function chartPeriod(string $onAllYears): string
    {
        return match (true) {
            $this->pastFiscalYear !== null => __('Fiscal year :label', ['label' => $this->pastFiscalYear->label()]),
            $this->selectedFiscalYear !== null => __('Fiscal year to date'),
            default => $onAllYears,
        };
    }

    /** "As of today", or the last day of a past fiscal year. */
    public function asOfLabel(): string
    {
        return $this->pastFiscalYear === null
            ? __('As of today')
            : __('As of :date', ['date' => DeadlineDates::medium($this->pastFiscalYear->end)]);
    }

    /** Chart context for the dashboard (single period, home currency). */
    private function dashboardChartContext(): ChartContext
    {
        return new ChartContext(
            currency: $this->company->currency_code ?? 'USD',
            labels: StatementLabels::for($this->company),
        );
    }

    /**
     * The cash-flow series as a Chart.js grouped bar.
     *
     * @return array<string, array<string, mixed>>
     */
    #[Computed]
    public function cashFlowChart(): array
    {
        return ReportChartBuilder::dashboardCashFlow($this->cashFlow, $this->dashboardChartContext());
    }

    /**
     * Income / expenses / net income for the fiscal year to date, a whole past
     * year, or all dates up to today. Reuses the same grouped totals the net
     * income KPI card already relies on.
     *
     * @return array<string, array<string, mixed>>
     */
    #[Computed]
    public function plSnapshotChart(): array
    {
        $calc = app(ReportCalculator::class);
        $end = $this->asOf();
        $start = $this->selectedFiscalYear?->start ?? CarbonImmutable::create(1970, 1, 1);

        $income = $calc->totalForType($this->company, AccountType::Income, $start, $end);
        $expense = $calc->totalForType($this->company, AccountType::Expense, $start, $end);

        return ReportChartBuilder::plSnapshot($income, $expense, $income - $expense, $this->dashboardChartContext(), $this->chartPeriod(__('All years')));
    }

    /**
     * Cash / receivable / payable position on the same day as the KPI cards, built
     * from figures they already compute (no extra queries).
     *
     * @return array<string, array<string, mixed>>
     */
    #[Computed]
    public function positionChart(): array
    {
        return ReportChartBuilder::positionSnapshot(
            $this->cashOnHand['cents'],
            $this->accountsReceivable['cents'],
            $this->accountsPayable['cents'],
            $this->dashboardChartContext(),
            $this->asOfLabel(),
        );
    }

    /**
     * Which figures this member may see: each card and chart is computed and
     * rendered only for someone allowed it, so a hidden balance never reaches
     * the page or the component's snapshot.
     *
     * @return array{cash: bool, receivables: bool, payables: bool, income: bool}
     */
    #[Computed]
    public function sees(): array
    {
        $permissions = CurrentViewer::permissions($this->company);

        return [
            'cash' => $permissions->canViewBalances(Activity::Banking),
            'receivables' => $permissions->canViewBalances(Activity::Customers),
            'payables' => $permissions->canViewBalances(Activity::Vendors),
            'income' => $permissions->canView(Activity::ReportsFinancial),
        ];
    }

    /**
     * Unified, most-recent feed across invoices, bills, cheques, payments and
     * receipts, within the chosen fiscal year. Inflows are positive in spirit; the sign is derived from `direction`.
     * Amounts are home-currency cents, like every other figure on the dashboard.
     *
     * @return array<int, array{label: string, date: CarbonImmutable, cents: int, direction: 'in'|'out'}>
     */
    #[Computed]
    public function recentTransactions(): array
    {
        $limit = 8;
        $permissions = CurrentViewer::permissions($this->company);
        $none = fn (): Collection => Collection::make();

        $invoices = ! $permissions->canView(Activity::Invoices) ? $none() : Invoice::query()
            ->whereNotIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Void->value])
            ->with('contact')
            ->tap($this->inFiscalYear('invoice_date'))
            ->latest('invoice_date')->limit($limit)->get()
            ->map(fn (Invoice $i) => [
                'label' => trim(__('Invoice').' '.$i->invoice_no.' — '.($i->contact?->display_name ?? __('Customer'))),
                'date' => CarbonImmutable::parse($i->invoice_date),
                'cents' => HomeCurrency::of($this->company, $i, (int) $i->total_cents),
                'direction' => 'in',
                'url' => route('invoices.show', ['company' => $this->company->slug, 'invoice' => $i->id]),
            ]);

        $bills = Bill::query()
            ->whereNotIn('status', [BillStatus::Draft->value, BillStatus::Void->value])
            ->when(! $permissions->canView(Activity::Bills), fn ($query) => $query->where('bill_type', '!=', BillType::Vendor->value))
            ->when(! $permissions->canView(Activity::Reimbursements), fn ($query) => $query->where('bill_type', '!=', BillType::Reimbursement->value))
            ->with('contact')
            ->tap($this->inFiscalYear('bill_date'))
            ->latest('bill_date')->limit($limit)->get()
            ->map(fn (Bill $b) => [
                'label' => trim(__('Bill').' '.$b->bill_no.' — '.($b->contact?->display_name ?? __('Vendor'))),
                'date' => CarbonImmutable::parse($b->bill_date),
                'cents' => HomeCurrency::of($this->company, $b, (int) $b->total_cents),
                'direction' => 'out',
                'url' => $b->bill_type === BillType::Reimbursement
                    ? route('reimbursements.show', ['company' => $this->company->slug, 'bill' => $b->id])
                    : route('bills.show', ['company' => $this->company->slug, 'bill' => $b->id]),
            ]);

        $cheques = ! $permissions->canView(Activity::Cheques) ? $none() : Cheque::query()
            ->where('status', ChequeStatus::Posted->value)
            ->with(['payee', 'bankAccount'])
            ->tap($this->inFiscalYear('cheque_date'))
            ->latest('cheque_date')->limit($limit)->get()
            ->map(fn (Cheque $c) => [
                'label' => trim(__('Cheque').' '.$c->cheque_no.' — '.($c->payee?->display_name ?? $c->payee_name ?? '')),
                'date' => CarbonImmutable::parse($c->cheque_date),
                'cents' => HomeCurrency::of($this->company, $c, (int) $c->amount_cents),
                'direction' => 'out',
                'url' => route('cheques.show', ['company' => $this->company->slug, 'cheque' => $c->id]),
            ]);

        $payments = ! $permissions->canView(Activity::BillPayments) ? $none() : BillPayment::query()
            ->where('status', BillPaymentStatus::Posted->value)
            ->with('contact')
            ->tap($this->inFiscalYear('payment_date'))
            ->latest('payment_date')->limit($limit)->get()
            ->map(fn (BillPayment $p) => [
                'label' => trim(__('Payment').' '.$p->payment_no.' — '.($p->contact?->display_name ?? __('Vendor'))),
                'date' => CarbonImmutable::parse($p->payment_date),
                'cents' => HomeCurrency::of($this->company, $p, (int) $p->amount_cents),
                'direction' => 'out',
                'url' => route('bill-payments.show', ['company' => $this->company->slug, 'payment' => $p->id]),
            ]);

        $receipts = ! $permissions->canView(Activity::Receipts) ? $none() : CustomerReceipt::query()
            ->where('status', ReceiptStatus::Posted->value)
            ->with('contact')
            ->tap($this->inFiscalYear('receipt_date'))
            ->latest('receipt_date')->limit($limit)->get()
            ->map(fn (CustomerReceipt $r) => [
                'label' => trim(__('Receipt').' '.$r->receipt_no.' — '.($r->contact?->display_name ?? __('Customer'))),
                'date' => CarbonImmutable::parse($r->receipt_date),
                'cents' => HomeCurrency::of($this->company, $r, (int) $r->amount_cents),
                'direction' => 'in',
                'url' => route('receipts.show', ['company' => $this->company->slug, 'receipt' => $r->id]),
            ]);

        $deposits = ! $permissions->canView(Activity::Deposits) ? $none() : Deposit::query()
            ->where('status', DepositStatus::Posted->value)
            ->with('bankAccount')
            ->tap($this->inFiscalYear('deposit_date'))
            ->latest('deposit_date')->limit($limit)->get()
            ->map(fn (Deposit $d) => [
                'label' => trim(__('Deposit').' '.$d->deposit_no.($d->memo ? ' — '.$d->memo : '')),
                'date' => CarbonImmutable::parse($d->deposit_date),
                'cents' => HomeCurrency::of($this->company, $d, (int) $d->amount_cents),
                'direction' => 'in',
                'url' => route('deposits.show', ['company' => $this->company->slug, 'deposit' => $d->id]),
            ]);

        return Collection::make()
            ->concat($invoices)->concat($bills)->concat($cheques)
            ->concat($payments)->concat($receipts)->concat($deposits)
            ->sortByDesc(fn (array $row) => $row['date']->getTimestamp())
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * IDs of the accounts that make up "cash" — bank and undeposited funds.
     *
     * @return array<int, int>
     */
    private function cashAccountIds(): array
    {
        return Account::query()
            ->whereIn('subtype', [AccountSubtype::Bank->value, AccountSubtype::UndepositedFunds->value])
            ->pluck('id')
            ->all();
    }

    /**
     * Whole-unit string in the home currency, e.g. "$248,910" or "£248,910".
     * A negative amount puts the minus sign first: "-$252".
     */
    public function formatWhole(int $cents): string
    {
        $units = round($cents / 100);

        return ($units < 0 ? '-' : '').$this->company->currencySymbol().number_format(abs($units));
    }

    private function pctChange(int $old, int $new): ?float
    {
        if ($old === 0) {
            return null;
        }

        return round(($new - $old) / abs($old) * 100, 1);
    }
}; ?>

<section class="w-full">
    {{-- Header --}}
    <div class="mb-5 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-sm text-muted-foreground">{{ $company->name }} · {{ __('Financial overview') }}</p>
            <flux:heading size="xl" level="1">{{ __('Dashboard') }}</flux:heading>
        </div>
        <x-fiscal-year.select :years="$this->fiscalYears" />
    </div>

    {{-- Resume the QuickBooks import if it was left unfinished --}}
    @if ($this->resumableImport)
        <div class="mb-5 flex items-start gap-3 rounded-lg border border-amber-300 bg-amber-50 p-4 dark:border-amber-500/40 dark:bg-amber-500/10">
            <flux:icon name="arrow-down-tray" class="mt-0.5 size-5 shrink-0 text-amber-600 dark:text-amber-400" />
            <div class="flex-1">
                <p class="font-medium text-amber-900 dark:text-amber-200">{{ __('Finish setting up your organization') }}</p>
                <p class="mt-0.5 text-sm text-amber-800/80 dark:text-amber-200/70">{{ __('Your QuickBooks import is still in progress. Pick up where you left off to bring in the rest of your data.') }}</p>
                <div class="mt-3">
                    <flux:button size="sm" variant="primary" :href="route('migration.import', ['company' => $company->slug])" wire:navigate data-test="resume-import">
                        {{ __('Continue import') }}
                    </flux:button>
                </div>
            </div>
            @callable($this, 'dismissSetupBanner')
            <flux:button
                size="sm"
                variant="ghost"
                icon="x-mark"
                wire:click="dismissSetupBanner"
                wire:confirm="{{ __('Hide this reminder for good? You can still finish the import from the Import from QuickBooks page in organization settings.') }}"
                :aria-label="__('Dismiss')"
                data-test="dismiss-import-banner"
            />
            @endcallable
        </div>
    @endif

    {{-- A restored copy next to its original starts with its schedules on hold --}}
    @if ($this->pausedScheduledWork !== [])
        <flux:callout variant="warning" icon="pause-circle" class="mb-5" data-test="paused-scheduled-work">
            <flux:callout.heading>{{ __('Paused in this copy') }}</flux:callout.heading>
            <flux:callout.text>
                {{ __('This organization is a copy restored from a backup. These don’t run on their own until you turn them on:') }}
                <ul class="mt-1 list-disc ps-5">
                    @foreach ($this->pausedScheduledWork as $work)
                        <li><flux:link :href="route($work->routeName(), ['company' => $company->slug])" wire:navigate>{{ $work->label() }}</flux:link></li>
                    @endforeach
                </ul>
            </flux:callout.text>
        </flux:callout>
    @endif

    {{-- Getting-started tips for newly created companies (self-hides when done/dismissed) --}}
    <livewire:onboarding-tips />

    {{-- Today's "Did you know?" insight (hides when none; dismissal lasts the day) --}}
    <livewire:daily-insight />

    <livewire:upcoming-deadlines />

    {{-- KPI cards --}}
    @php
        $cardClass = 'block rounded-lg bg-muted p-4 transition hover:bg-secondary';
        $pastYear = $this->pastFiscalYear;
        // A past year's cards open their reports on that year's dates.
        $asOfQuery = $pastYear ? ['as_of' => $pastYear->end->toDateString()] : [];
        $periodQuery = $pastYear ? ['start' => $pastYear->start->toDateString(), 'end' => $pastYear->end->toDateString()] : [];
    @endphp
    @if ($pastYear)
        <p class="mb-2 text-sm text-muted-foreground" data-test="dashboard-as-of">{{ __('Fiscal year :label', ['label' => $pastYear->label()]) }} · {{ $this->asOfLabel() }}</p>
    @endif
    <div class="mb-3 grid grid-cols-2 gap-3 lg:grid-cols-4">
        @if ($this->sees['cash'])
        {{-- Cash on hand → cash-on-hand report --}}
        <a href="{{ route('reports.cash-on-hand', ['company' => $company->slug, ...$asOfQuery]) }}" wire:navigate class="{{ $cardClass }}">
            <p class="text-sm text-muted-foreground">{{ __('Cash on hand') }}</p>
            <p class="mt-1.5 text-2xl font-medium tabular-nums">{{ $this->formatWhole($this->cashOnHand['cents']) }}</p>
            @php $cashPct = $this->cashOnHand['changePct']; @endphp
            @if ($cashPct !== null)
                <p class="mt-1 text-xs {{ $cashPct >= 0 ? 'text-emerald-600 dark:text-emerald-500' : 'text-red-600 dark:text-red-500' }}">
                    <flux:icon name="{{ $cashPct >= 0 ? 'arrow-up-right' : 'arrow-down-right' }}" variant="micro" class="inline align-text-bottom" />
                    {{ number_format(abs($cashPct), 1) }}%
                </p>
            @else
                <p class="mt-1 text-xs text-muted-foreground">{{ __('No prior data') }}</p>
            @endif
        </a>
        @endif

        @if ($this->sees['receivables'])
        {{-- Accounts receivable → open invoices list --}}
        <a href="{{ route('reports.open-invoices', ['company' => $company->slug, ...$asOfQuery]) }}" wire:navigate class="{{ $cardClass }}">
            <p class="text-sm text-muted-foreground">{{ __('Accounts receivable') }}</p>
            <p class="mt-1.5 text-2xl font-medium tabular-nums">{{ $this->formatWhole($this->accountsReceivable['cents']) }}</p>
            <p class="mt-1 text-xs text-muted-foreground">
                {{ trans_choice(':count open invoice|:count open invoices', $this->accountsReceivable['count'], ['count' => $this->accountsReceivable['count']]) }}
            </p>
        </a>
        @endif

        @if ($this->sees['payables'])
        {{-- Accounts payable → AP aging --}}
        <a href="{{ route('reports.ap-aging', ['company' => $company->slug, ...$asOfQuery]) }}" wire:navigate class="{{ $cardClass }}">
            <p class="text-sm text-muted-foreground">{{ __('Accounts payable') }}</p>
            <p class="mt-1.5 text-2xl font-medium tabular-nums">{{ $this->formatWhole($this->accountsPayable['cents']) }}</p>
            @if ($this->accountsPayable['dueThisWeek'] > 0)
                <p class="mt-1 text-xs text-red-600 dark:text-red-500">
                    {{ trans_choice(':count due this week|:count due this week', $this->accountsPayable['dueThisWeek'], ['count' => $this->accountsPayable['dueThisWeek']]) }}
                </p>
            @elseif ($this->accountsPayable['dueThisWeek'] === 0)
                <p class="mt-1 text-xs text-muted-foreground">{{ __('None due this week') }}</p>
            @endif
        </a>
        @endif

        @if ($this->sees['income'])
        {{-- Net income → income statement --}}
        <a href="{{ route('reports.income-statement', ['company' => $company->slug, ...$periodQuery]) }}" wire:navigate class="{{ $cardClass }}">
            <p class="text-sm text-muted-foreground">{{ $pastYear ? __('Net income') : __('Net income (MTD)') }}</p>
            <p class="mt-1.5 text-2xl font-medium tabular-nums">{{ $this->formatWhole($this->netIncome['cents']) }}</p>
            @php $niPct = $this->netIncome['changePct']; @endphp
            @if ($niPct !== null)
                <p class="mt-1 text-xs {{ $niPct >= 0 ? 'text-emerald-600 dark:text-emerald-500' : 'text-red-600 dark:text-red-500' }}">
                    <flux:icon name="{{ $niPct >= 0 ? 'arrow-up-right' : 'arrow-down-right' }}" variant="micro" class="inline align-text-bottom" />
                    {{ number_format(abs($niPct), 1) }}%
                </p>
            @else
                <p class="mt-1 text-xs text-muted-foreground">{{ __('No prior data') }}</p>
            @endif
        </a>
        @endif
    </div>

    {{-- Charts --}}
    @if ($this->sees['cash'])
    <x-reports.chart-panel
        class="mb-3"
        :charts="$this->cashFlowChart()"
        :heading="__('Cash flow')"
        :title="__('Cash flow')"
        :period="$this->chartPeriod(__('Last 6 months'))"
        :collapsible="false"
    />
    @endif

    @php
        $hasPl = $this->sees['income'] && ! empty($this->plSnapshotChart());
        $hasPosition = $this->sees['cash'] && $this->sees['receivables'] && $this->sees['payables'] && ! empty($this->positionChart());
    @endphp
    @if ($hasPl || $hasPosition)
        <div class="mb-3 grid grid-cols-1 gap-3 {{ $hasPl && $hasPosition ? 'lg:grid-cols-2' : '' }}">
            @if ($hasPl)
                <x-reports.chart-panel
                    :charts="$this->plSnapshotChart()"
                    :heading="__('Income & expenses')"
                    :title="__('Income & expenses')"
                    :period="$this->chartPeriod(__('All years'))"
                    :collapsible="false"
                />
            @endif
            @if ($hasPosition)
                <x-reports.chart-panel
                    :charts="$this->positionChart()"
                    :heading="__('Cash, receivables & payables')"
                    :title="__('Cash, receivables & payables')"
                    :period="$this->asOfLabel()"
                    :collapsible="false"
                />
            @endif
        </div>
    @endif

    {{-- Recent transactions --}}
    <div class="rounded-xl border border-border p-5">
        <p class="mb-3 font-medium">{{ __('Recent transactions') }}</p>
        @if (empty($this->recentTransactions))
            <div class="py-6 text-center text-sm text-muted-foreground"><x-fiscal-year.empty :year="$this->selectedFiscalYear">{{ __('No transactions yet.') }}</x-fiscal-year.empty></div>
        @else
            <div class="text-sm">
                @foreach ($this->recentTransactions as $txn)
                    <a
                        href="{{ $txn['url'] }}"
                        wire:navigate
                        class="-mx-2 flex items-center gap-3 rounded-md border-t border-border px-2 py-2.5 transition first:border-t-0 hover:bg-muted"
                    >
                        <flux:icon
                            name="{{ $txn['direction'] === 'in' ? 'arrow-down-left' : 'arrow-up-right' }}"
                            variant="micro"
                            class="shrink-0 {{ $txn['direction'] === 'in' ? 'text-emerald-600 dark:text-emerald-500' : 'text-muted-foreground' }}"
                        />
                        <span class="flex-1 truncate">{{ $txn['label'] }}</span>
                        <span class="shrink-0 text-muted-foreground">{{ \App\Support\Deadlines\DeadlineDates::short($txn['date']) }}</span>
                        <span class="w-24 shrink-0 text-right tabular-nums">{{ $this->formatWhole($txn['direction'] === 'out' ? -$txn['cents'] : $txn['cents']) }}</span>
                    </a>
                @endforeach
            </div>
        @endif
    </div>

    <x-app-footer class="mt-8 text-center text-xs" />
</section>
