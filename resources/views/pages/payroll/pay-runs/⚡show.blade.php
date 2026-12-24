<?php

use App\Actions\Payroll\AdjustPayRunLine;
use App\Actions\Payroll\EmailPayStatements;
use App\Enums\AccountSubtype;
use App\Enums\PayrollChequeStatus;
use App\Enums\PayRunStatus;
use App\Enums\PermissionAction;
use App\Exceptions\Payroll\MissingPayrollConstantsException;
use App\Livewire\Attributes\GuardsEditLock;
use App\Livewire\Attributes\Requires;
use App\Livewire\Concerns\DeletesTransaction;
use App\Livewire\Concerns\ShowsEditLock;
use App\Models\Account;
use App\Models\Company;
use App\Models\PayRun;
use App\Models\PayrollCheque;
use App\Models\PayRunLine;
use App\Rules\MoneyString;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Payroll\CalculatePayRun;
use App\Services\Posting\PayrollChequePoster;
use App\Services\Posting\PayRunPoster;
use App\Support\Money;
use App\Support\Payroll\Constants\PayrollConstantsRepository;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Pay run')] class extends Component {
    use DeletesTransaction;
    use ShowsEditLock;

    public Company $company;

    public PayRun $payRun;

    /** The payroll cheque the Delete dialog is about; null for the run itself. */
    #[Locked]
    public ?int $deletingChequeId = null;

    /** The Adjust dialog's field for each deduction on a pay run line. */
    private const ADJUSTMENTS = [
        'cpp_employee' => 'adj_cpp',
        'cpp2_employee' => 'adj_cpp2',
        'qpp_employee' => 'adj_qpp',
        'qpp2_employee' => 'adj_qpp2',
        'ei_employee' => 'adj_ei',
        'qpip_employee' => 'adj_qpip',
        'federal_tax' => 'adj_federal',
        'provincial_tax' => 'adj_provincial',
        'quebec_tax' => 'adj_quebec',
        'additional_tax' => 'adj_additional',
    ];

    /** @var array<int, int|string> The pay run lines ticked in the Email pay statements dialog. */
    public array $emailLineIds = [];

    // Adjustment modal state.
    public ?int $adjustLineId = null;

    public string $adj_cpp = '';

    public string $adj_cpp2 = '';

    public string $adj_qpp = '';

    public string $adj_qpp2 = '';

    public string $adj_ei = '';

    public string $adj_qpip = '';

    public string $adj_federal = '';

    public string $adj_provincial = '';

    public string $adj_quebec = '';

    public string $adj_additional = '';

    public string $startingChequeNumber = '';

    public ?int $bankAccountId = null;

    protected function editLockRecord(): ?Model
    {
        return $this->payRun;
    }

    public function mount(Company $company, PayRun $payRun): void
    {
        $this->company = $company;

        abort_unless($company->usesPayroll(), 404);

        $payRun->load(['lines.contact', 'schedule', 'bankAccount', 'cheques.payee']);
        $this->payRun = $payRun;
        $this->bankAccountId = $payRun->bank_account_id;
    }

    #[Computed]
    public function bankAccounts()
    {
        return Account::query()
            ->where(function ($q) {
                $q->where(fn ($inner) => $inner->where('subtype', AccountSubtype::Bank->value)->where('is_active', true));

                if ($this->bankAccountId) {
                    $q->orWhere('id', $this->bankAccountId);
                }
            })
            ->orderBy('code')
            ->get();
    }

    #[Computed]
    public function cheques()
    {
        return $this->payRun->cheques()->with('payee')->orderBy('cheque_no')->get();
    }

    /**
     * Why this unposted run can't be calculated or posted, when no loaded tax
     * table covers its pay date for one of its employees' provinces; else null.
     */
    #[Computed]
    public function missingTablesMessage(): ?string
    {
        if (! $this->payRun->status->isEditable()) {
            return null;
        }

        foreach ($this->payRun->lines->pluck('province_of_employment')->filter()->unique() as $province) {
            try {
                app(PayrollConstantsRepository::class)->resolve((string) $province, $this->payRun->pay_date);
            } catch (MissingPayrollConstantsException $e) {
                return $e->userMessage();
            }
        }

        return null;
    }

    #[Requires(null, PermissionAction::Modify)]
    #[GuardsEditLock]
    public function post(PayRunPoster $poster): void
    {
        try {
            $poster->post($this->payRun);
        } catch (MissingPayrollConstantsException $e) {
            Flux::toast(variant: 'danger', text: $e->userMessage());

            return;
        } catch (\Throwable $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        $this->payRun->refresh()->load(['lines.contact', 'cheques.payee']);
        Flux::toast(variant: 'success', text: __('Pay run posted.'));
    }

    #[Requires(null, PermissionAction::Modify)]
    #[Requires(null, PermissionAction::Create)]
    #[GuardsEditLock]
    public function writeCheques(\App\Actions\Payroll\IssuePayrollCheques $issuer): void
    {
        $this->validate([
            'startingChequeNumber' => ['required', 'integer', 'min:1'],
            'bankAccountId' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Bank->value)],
        ]);

        try {
            $issuer->handle($this->payRun, (int) $this->startingChequeNumber, $this->bankAccountId);
        } catch (\Throwable $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        $this->payRun->refresh()->load(['lines.contact', 'cheques.payee']);
        unset($this->cheques);
        Flux::modal('write-cheques')->close();
        Flux::toast(variant: 'success', text: __('Cheques written.'));
    }

    #[Requires(null, PermissionAction::Delete)]
    #[GuardsEditLock]
    public function voidRun(PayRunPoster $poster): void
    {
        try {
            $poster->void($this->payRun);
        } catch (\Throwable $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        $this->payRun->refresh()->load(['lines.contact', 'cheques.payee']);
        Flux::toast(variant: 'success', text: __('Pay run voided.'));
    }

    #[Requires(null, PermissionAction::Modify)]
    #[GuardsEditLock]
    public function recalculate(CalculatePayRun $calculate): void
    {
        abort_unless($this->payRun->status->isEditable(), 403);

        try {
            $calculate->calculate($this->payRun);
        } catch (MissingPayrollConstantsException $e) {
            // The calculation rolled back; drop anything it left on the loaded models.
            $this->payRun->refresh()->load('lines.contact');
            Flux::toast(variant: 'danger', text: $e->userMessage());

            return;
        }

        $this->payRun->refresh()->load('lines.contact');

        Flux::toast(variant: 'success', text: __('Pay run recalculated.'));
    }

    /**
     * The Adjust dialog's fields for the line it is open on: property => label.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function adjustFields(): array
    {
        $line = $this->payRun->lines->firstWhere('id', $this->adjustLineId);

        if ($line === null) {
            return [];
        }

        $labels = [
            'cpp_employee' => __('CPP'),
            'cpp2_employee' => __('CPP2'),
            'qpp_employee' => __('QPP'),
            'qpp2_employee' => __('QPP2'),
            'ei_employee' => __('EI'),
            'qpip_employee' => __('QPIP'),
            'federal_tax' => __('Federal tax'),
            'provincial_tax' => __('Provincial tax'),
            'quebec_tax' => __('Quebec tax'),
            'additional_tax' => __('Additional tax'),
        ];

        $fields = [];

        foreach ($line->adjustableComponents() as $component) {
            $fields[self::ADJUSTMENTS[$component]] = $labels[$component];
        }

        return $fields;
    }

    /**
     * Whether anyone on the run is paid under Quebec's deductions.
     */
    #[Computed]
    public function hasQuebecLines(): bool
    {
        return $this->payRun->lines->contains(fn (PayRunLine $line): bool => $line->isQuebec()
            || array_intersect(PayRunLine::QUEBEC_COMPONENTS, $line->adjustableComponents()) !== []);
    }

    /**
     * The deduction columns of the employee table, each a label and the amount
     * on every line. A run with nobody in Quebec has the four usual ones. One
     * with Quebec employees adds theirs, leaves out CPP and provincial tax when
     * they apply to nobody, and shows other deductions so each row adds up.
     *
     * @return list<array{label: string, amounts: array<int, int>}>
     */
    #[Computed]
    public function deductionColumns(): array
    {
        $quebec = $this->hasQuebecLines;
        $lines = $this->payRun->lines->loadMissing('deductions');
        $restOfCanada = ! $quebec || $lines->contains(fn (PayRunLine $line): bool => ! $line->isQuebec()
            || array_intersect(PayRunLine::REST_OF_CANADA_COMPONENTS, $line->adjustableComponents()) !== []);

        $columns = [
            [$restOfCanada, __('CPP'), fn (PayRunLine $line): int => $line->cppEmployeeCents() + $line->cpp2EmployeeCents()],
            [$quebec, __('QPP'), fn (PayRunLine $line): int => $line->qppEmployeeCents() + $line->qpp2EmployeeCents()],
            [true, __('EI'), fn (PayRunLine $line): int => $line->eiEmployeeCents()],
            [$quebec, __('QPIP'), fn (PayRunLine $line): int => $line->qpipEmployeeCents()],
            [true, __('Fed tax'), fn (PayRunLine $line): int => $line->federalTaxCents() + $line->additionalTaxCents()],
            [$restOfCanada, __('Prov tax'), fn (PayRunLine $line): int => $line->provincialTaxCents()],
            [$quebec, __('Quebec tax'), fn (PayRunLine $line): int => $line->quebecTaxCents()],
            [
                $quebec && $lines->contains(fn (PayRunLine $line): bool => $line->voluntaryDeductionsCents() !== 0),
                __('Other ded.'),
                fn (PayRunLine $line): int => $line->voluntaryDeductionsCents(),
            ],
        ];

        $shown = [];

        foreach ($columns as [$visible, $label, $amount]) {
            if ($visible) {
                $shown[] = ['label' => $label, 'amounts' => $lines->mapWithKeys(fn (PayRunLine $line): array => [$line->id => $amount($line)])->all()];
            }
        }

        return $shown;
    }

    public function openAdjust(int $lineId): void
    {
        $line = $this->payRun->lines->firstWhere('id', $lineId);
        abort_if($line === null, 404);

        $this->adjustLineId = $lineId;

        foreach (self::ADJUSTMENTS as $component => $property) {
            $this->{$property} = Money::fromCents($line->effective($component))->toDecimalString();
        }

        Flux::modal('adjust-line')->show();
    }

    #[Requires(null, PermissionAction::Modify)]
    #[GuardsEditLock]
    public function saveAdjust(AdjustPayRunLine $adjust): void
    {
        abort_unless($this->payRun->status->isEditable(), 403);

        $line = PayRunLine::findOrFail($this->adjustLineId);
        abort_unless($line->pay_run_id === $this->payRun->id, 403);

        $fields = array_intersect_key(self::ADJUSTMENTS, array_flip($line->adjustableComponents()));

        $this->validate(array_fill_keys(array_values($fields), ['required', 'string', new MoneyString]));

        $adjust->handle($line, array_map(fn (string $property): int => Money::fromString($this->{$property})->cents, $fields));

        $this->payRun->refresh()->load('lines.contact');

        Flux::modal('adjust-line')->close();
        Flux::toast(variant: 'success', text: __('Adjustment saved.'));
    }

    #[Requires(null, PermissionAction::Modify)]
    #[GuardsEditLock]
    public function resetAdjust(AdjustPayRunLine $adjust): void
    {
        abort_unless($this->payRun->status->isEditable(), 403);

        $line = PayRunLine::findOrFail($this->adjustLineId);
        abort_unless($line->pay_run_id === $this->payRun->id, 403);

        $adjust->reset($line);

        $this->payRun->refresh()->load('lines.contact');

        Flux::modal('adjust-line')->close();
        Flux::toast(variant: 'success', text: __('Reset to calculated amounts.'));
    }

    #[Requires(null, PermissionAction::Delete)]
    #[GuardsEditLock]
    public function voidCheque(int $chequeId, PayrollChequePoster $poster): void
    {
        $cheque = PayrollCheque::findOrFail($chequeId);
        abort_unless((int) $cheque->pay_run_id === $this->payRun->id, 403);

        try {
            $poster->void($cheque);
        } catch (\Throwable $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        $this->payRun->refresh()->load(['lines.contact', 'cheques.payee']);
        unset($this->cheques);
        Flux::toast(variant: 'success', text: __('Cheque voided.'));
    }

    /**
     * Each employee on the run for the Email pay statements dialog: the address
     * their statement would go to, or why it can't.
     *
     * @return list<array{line: PayRunLine, problem: ?string}>
     */
    #[Computed]
    public function statementRecipients(): array
    {
        if (! $this->payRun->isPosted()) {
            return [];
        }

        $emailer = app(EmailPayStatements::class);
        $lines = $this->payRun->lines()->with('contact.payrollProfile')->get();

        return $lines->map(fn (PayRunLine $line): array => [
            'line' => $line,
            'problem' => $emailer->problemWith($this->company, $line),
        ])->values()->all();
    }

    /**
     * Open the dialog with one employee ticked, or everyone who can be emailed
     * and hasn't been yet.
     */
    #[Requires(null, PermissionAction::Print)]
    public function openEmailStatements(?int $lineId = null): void
    {
        abort_unless($this->payRun->isPosted(), 403);
        $this->resetErrorBag('emailLineIds');

        $this->emailLineIds = collect($this->statementRecipients)
            ->filter(fn (array $row): bool => $row['problem'] === null
                && ($lineId === null ? $row['line']->statement_emailed_at === null : $row['line']->id === $lineId))
            ->map(fn (array $row): string => (string) $row['line']->id)
            ->values()
            ->all();

        Flux::modal('email-statements')->show();
    }

    #[Requires(null, PermissionAction::Print)]
    public function emailStatements(EmailPayStatements $emailer): void
    {
        $this->validate([
            'emailLineIds' => ['required', 'array'],
            'emailLineIds.*' => ['integer'],
        ], ['emailLineIds.required' => __('Choose at least one employee.')]);

        $count = $emailer->handle($this->company, $this->payRun, array_map(intval(...), $this->emailLineIds));

        $this->payRun->refresh()->load(['lines.contact', 'cheques.payee']);
        unset($this->statementRecipients);
        $this->emailLineIds = [];

        Flux::modal('email-statements')->close();
        Flux::toast(variant: 'success', text: trans_choice(':count pay statement queued for delivery.|:count pay statements queued for delivery.', $count, ['count' => $count]));
    }

    /**
     * Open the Delete dialog for the pay run.
     */
    #[Requires(null, PermissionAction::Delete)]
    public function prepareDeleteRun(TransactionDeleter $deleter): void
    {
        $this->deletingChequeId = null;

        $this->prepareDelete($deleter);
    }

    /**
     * Open the Delete dialog for one of the run's payroll cheques.
     */
    #[Requires(null, PermissionAction::Delete)]
    public function prepareDeleteCheque(int $chequeId, TransactionDeleter $deleter): void
    {
        $cheque = PayrollCheque::query()->where('pay_run_id', $this->payRun->id)->findOrFail($chequeId);
        $this->deletingChequeId = (int) $cheque->id;

        $this->prepareDelete($deleter);
    }

    protected function deletableDocument(): Model
    {
        return $this->deletingChequeId !== null
            ? PayrollCheque::query()->where('pay_run_id', $this->payRun->id)->findOrFail($this->deletingChequeId)
            : $this->payRun;
    }

    /**
     * The run or cheque the Delete dialog is open for.
     */
    #[Computed]
    public function deletingDocument(): Model
    {
        return $this->deletableDocument();
    }

    public function money(int $cents): string
    {
        return Money::fromCents($cents)->format();
    }
}; ?>

<section class="w-full">
    <x-edit-lock.banner :lock="$this->editLockBanner" />

    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <flux:button variant="ghost" size="sm" icon="arrow-left" :href="route('pay-runs.index')" wire:navigate>
                {{ __('Back to pay runs') }}
            </flux:button>
            <div class="mt-3 flex items-center gap-3">
                <flux:heading size="xl" level="1">{{ $payRun->run_no }}</flux:heading>
                <flux:badge :color="match($payRun->status) { \App\Enums\PayRunStatus::Draft => 'zinc', \App\Enums\PayRunStatus::Calculated => 'amber', \App\Enums\PayRunStatus::Posted => 'blue', \App\Enums\PayRunStatus::Paid => 'emerald', \App\Enums\PayRunStatus::Void => 'red' }">{{ $payRun->status->label() }}</flux:badge>
            </div>
            <flux:subheading>
                {{ __('Pay date :date · period :start – :end', ['date' => $payRun->pay_date->toDateString(), 'start' => $payRun->period_start_date->toDateString(), 'end' => $payRun->period_end_date->toDateString()]) }}
            </flux:subheading>
            @if ($payRun->pay_periods_per_year && $payRun->pay_periods_per_year !== $payRun->schedule?->periods_per_year)
                <flux:text class="mt-1 text-sm text-muted-foreground" data-test="pay-periods-note">
                    {{ $this->hasQuebecLines
                        ? __('Tax and CPP/QPP are based on :count pay periods in :year.', ['count' => $payRun->pay_periods_per_year, 'year' => $payRun->pay_date->year])
                        : __('Tax and CPP are based on :count pay periods in :year.', ['count' => $payRun->pay_periods_per_year, 'year' => $payRun->pay_date->year]) }}
                </flux:text>
            @endif
        </div>

        <div class="flex flex-wrap gap-2">
            @if ($payRun->status->isEditable())
                @reaches('pay-runs.edit')
                <flux:button variant="ghost" icon="pencil" :href="route('pay-runs.edit', $payRun)" wire:navigate>{{ __('Edit') }}</flux:button>
                @endreaches
                @callable($this, 'recalculate')
                <flux:button variant="ghost" icon="calculator" wire:click="recalculate">{{ __('Recalculate') }}</flux:button>
                @endcallable
            @endif
            @if ($payRun->status === \App\Enums\PayRunStatus::Calculated)
                @callable($this, 'post')
                <flux:button variant="primary" icon="check" wire:click="post" wire:confirm="{{ __('Post this pay run to the general ledger?') }}">{{ __('Post pay run') }}</flux:button>
                @endcallable
            @endif
            @if ($payRun->status === \App\Enums\PayRunStatus::Posted)
                <flux:button variant="primary" icon="banknotes" wire:click="$set('startingChequeNumber', ''); $flux.modal('write-cheques').show()">{{ __('Write cheques') }}</flux:button>
            @endif
            @if ($payRun->isPosted())
                @callable($this, 'openEmailStatements')
                <flux:button variant="ghost" icon="envelope" wire:click="openEmailStatements" data-test="email-statements-button">{{ __('Email pay statements') }}</flux:button>
                @endcallable
            @endif
            @if (in_array($payRun->status, [\App\Enums\PayRunStatus::Posted, \App\Enums\PayRunStatus::Paid], true))
                @callable($this, 'voidRun')
                <flux:button variant="ghost" icon="x-mark" wire:click="voidRun" wire:confirm="{{ __('Void this pay run? Its journal entry will be reversed.') }}">{{ __('Void') }}</flux:button>
                @endcallable
            @endif
            @if ($payRun->journal_entry_id === null || $company->allowsTransactionDeletion())
                @callable($this, 'prepareDeleteRun')
                <flux:button variant="ghost" icon="trash" wire:click="prepareDeleteRun" data-test="delete-transaction-button">{{ __('Delete') }}</flux:button>
                @endcallable
            @endif
        </div>
    </div>

    @if ($this->missingTablesMessage)
        <flux:callout variant="warning" icon="exclamation-triangle" class="mb-6" data-test="pay-run-missing-tables">
            <flux:callout.heading>{{ __('This pay run can’t be calculated or posted') }}</flux:callout.heading>
            <flux:callout.text>{{ $this->missingTablesMessage }}</flux:callout.text>
        </flux:callout>
    @endif

    {{-- Totals --}}
    <div class="mb-6 grid grid-cols-2 gap-4 sm:grid-cols-4">
        <div class="rounded-lg border border-border p-4">
            <div class="text-sm text-muted-foreground">{{ __('Gross') }}</div>
            <div class="font-mono text-lg font-semibold">{{ $this->money($payRun->gross_cents) }}</div>
        </div>
        <div class="rounded-lg border border-border p-4">
            <div class="text-sm text-muted-foreground">{{ __('Deductions') }}</div>
            <div class="font-mono text-lg font-semibold">{{ $this->money($payRun->total_deductions_cents) }}</div>
        </div>
        <div class="rounded-lg border border-border p-4">
            <div class="text-sm text-muted-foreground">{{ __('Net pay') }}</div>
            <div class="font-mono text-lg font-semibold">{{ $this->money($payRun->net_cents) }}</div>
        </div>
        <div class="rounded-lg border border-border p-4">
            <div class="text-sm text-muted-foreground">{{ __('Employer cost') }}</div>
            <div class="font-mono text-lg font-semibold">{{ $this->money($payRun->total_employer_cost_cents) }}</div>
        </div>
    </div>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-3 py-2 text-left">{{ __('Employee') }}</th>
                    <th class="px-3 py-2 text-right">{{ __('Gross') }}</th>
                    @foreach ($this->deductionColumns as $column)
                        <th class="px-3 py-2 text-right">{{ $column['label'] }}</th>
                    @endforeach
                    <th class="px-3 py-2 text-right">{{ __('Net') }}</th>
                    <th class="px-3 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($payRun->lines as $line)
                    <tr>
                        <td class="px-3 py-2 font-medium">
                            {{ $line->contact->display_name }}
                            @if ($line->statement_emailed_at)
                                <div class="text-xs font-normal text-muted-foreground" data-test="statement-emailed-{{ $line->id }}">{{ __('Email queued :date to :email', ['date' => $line->statement_emailed_at->timezone($company->timezone)->toDateString(), 'email' => $line->statement_emailed_to]) }}</div>
                            @endif
                        </td>
                        <td class="px-3 py-2 text-right font-mono">{{ $this->money($line->gross_cents) }}</td>
                        @foreach ($this->deductionColumns as $column)
                            <td class="px-3 py-2 text-right font-mono">{{ $this->money($column['amounts'][$line->id]) }}</td>
                        @endforeach
                        <td class="px-3 py-2 text-right font-mono font-semibold">{{ $this->money($line->net_cents) }}</td>
                        <td class="px-3 py-2 text-right">
                            <div class="flex items-center justify-end gap-1">
                                @if ($payRun->status->isEditable())
                                    <flux:button size="xs" variant="ghost" icon="adjustments-horizontal" wire:click="openAdjust({{ $line->id }})">{{ __('Adjust') }}</flux:button>
                                @endif
                                @if ($payRun->status !== PayRunStatus::Draft)
                                    <flux:button size="xs" variant="ghost" icon="document-text" :href="route('payroll.pay-stub.preview', $line)" target="_blank">{{ __('Stub') }}</flux:button>
                                @endif
                                @if ($payRun->isPosted())
                                    @callable($this, 'openEmailStatements')
                                    <flux:button size="xs" variant="ghost" icon="envelope" wire:click="openEmailStatements({{ $line->id }})" :aria-label="__('Email the pay statement')" :title="__('Email the pay statement')" data-test="email-statement-{{ $line->id }}" />
                                    @endcallable
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-3 py-8 text-center text-muted-foreground">{{ __('This pay run has no employees.') }}</td></tr>
                @endforelse
            </tbody>
            @if ($this->hasQuebecLines)
                <tfoot class="bg-muted/50 font-semibold" data-test="pay-run-totals">
                    <tr>
                        <td class="px-3 py-2">{{ __('Total') }}</td>
                        <td class="px-3 py-2 text-right font-mono">{{ $this->money($payRun->gross_cents) }}</td>
                        @foreach ($this->deductionColumns as $column)
                            <td class="px-3 py-2 text-right font-mono">{{ $this->money(array_sum($column['amounts'])) }}</td>
                        @endforeach
                        <td class="px-3 py-2 text-right font-mono">{{ $this->money($payRun->net_cents) }}</td>
                        <td class="px-3 py-2"></td>
                    </tr>
                </tfoot>
            @endif
        </table>
    </div>

    @if ($payRun->status === PayRunStatus::Calculated)
        <flux:callout class="mt-6" icon="information-circle">
            {{ __('Review the amounts above, then post the pay run to record it in the general ledger.') }}
        </flux:callout>
    @endif

    {{-- Cheques --}}
    @if ($this->cheques->isNotEmpty())
        <div class="mt-8">
            <flux:heading size="lg" class="mb-3">{{ __('Cheques') }}</flux:heading>
            <div class="overflow-x-auto rounded-lg border border-border">
                <table class="w-full text-sm">
                    <thead class="bg-muted">
                        <tr>
                            <th class="px-4 py-2 text-left">{{ __('Cheque #') }}</th>
                            <th class="px-4 py-2 text-left">{{ __('Payee') }}</th>
                            <th class="px-4 py-2 text-right">{{ __('Amount') }}</th>
                            <th class="px-4 py-2 text-left">{{ __('Status') }}</th>
                            <th class="px-4 py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($this->cheques as $cheque)
                            <tr class="@if ($cheque->status->value === 'void') opacity-50 @endif">
                                <td class="px-4 py-2 font-mono">{{ $cheque->cheque_no }}</td>
                                <td class="px-4 py-2">{{ $cheque->payee_name }}</td>
                                <td class="px-4 py-2 text-right font-mono">{{ $this->money($cheque->amount_cents) }}</td>
                                <td class="px-4 py-2"><flux:badge size="sm" :color="$cheque->status->value === 'posted' ? 'emerald' : ($cheque->status->value === 'void' ? 'red' : 'zinc')">{{ $cheque->status->label() }}</flux:badge></td>
                                <td class="px-4 py-2 text-right">
                                    <div class="flex items-center justify-end gap-1">
                                        <flux:button size="xs" variant="ghost" icon="printer" :href="route('payroll-cheques.print', $cheque)" target="_blank">{{ __('Print') }}</flux:button>
                                        @if ($cheque->status === PayrollChequeStatus::Posted)
                                            @callable($this, 'voidCheque')
                                            <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="voidCheque({{ $cheque->id }})" wire:confirm="{{ __('Void cheque #:no for :payee? This reverses the bank entry.', ['no' => $cheque->cheque_no, 'payee' => $cheque->payee_name]) }}">{{ __('Void') }}</flux:button>
                                            @endcallable
                                        @endif
                                        @if ($cheque->journal_entry_id === null || $company->allowsTransactionDeletion())
                                            @callable($this, 'prepareDeleteCheque')
                                            <flux:button size="xs" variant="ghost" icon="trash" wire:click="prepareDeleteCheque({{ $cheque->id }})" :aria-label="__('Delete')" data-test="delete-payroll-cheque-button" />
                                            @endcallable
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- Write cheques modal --}}
    <flux:modal name="write-cheques" class="max-w-sm">
        <form wire:submit="writeCheques" class="space-y-6">
            <flux:heading size="lg">{{ __('Write cheques') }}</flux:heading>
            <flux:text class="text-sm text-muted-foreground">{{ __('One cheque is written per employee with positive net pay, numbered sequentially.') }}</flux:text>
            <flux:select wire:model="bankAccountId" :label="__('Bank account')">
                @foreach ($this->bankAccounts as $account)
                    <flux:select.option value="{{ $account->id }}">{{ $account->code }} · {{ $account->displayName() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input type="number" wire:model="startingChequeNumber" :label="__('Starting cheque number')" min="1" required />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="filled">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button variant="primary" type="submit">{{ __('Write cheques') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Email pay statements modal --}}
    @if ($payRun->isPosted())
        @callable($this, 'emailStatements')
        <flux:modal name="email-statements" class="max-w-lg">
            <form wire:submit="emailStatements" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Email pay statements') }}</flux:heading>
                    @php($emailContents = $company->payStatementEmailContents())
                    <flux:text class="mt-1 text-sm text-muted-foreground">
                        {{ match (true) {
                            $emailContents['pdf'] && $emailContents['link'] => __('Each employee gets their own statement as a PDF, with a link to the employee portal.'),
                            $emailContents['pdf'] => __('Each employee gets their own statement as a PDF.'),
                            default => __('Each employee gets a link to the employee portal, where they sign in to see their statement.'),
                        } }}
                        @reaches('settings.payroll')
                            {{ __('Change this under') }} <flux:link :href="route('settings.payroll', ['company' => $company])" wire:navigate>{{ __('Payroll settings') }}</flux:link>.
                        @endreaches
                    </flux:text>
                </div>

                <x-two-factor-required :feature="\App\Enums\SensitiveFeature::CustomerEmail" :company="$company" />

                <flux:checkbox.group wire:model="emailLineIds" class="max-h-80 overflow-y-auto">
                    @foreach ($this->statementRecipients as $row)
                        <flux:checkbox
                            wire:key="email-line-{{ $row['line']->id }}"
                            value="{{ $row['line']->id }}"
                            :label="$row['line']->contact->display_name"
                            :description="$row['problem'] ?? ($row['line']->statement_emailed_at
                                ? __(':email, last queued :date', ['email' => $row['line']->contact->email, 'date' => $row['line']->statement_emailed_at->timezone($company->timezone)->toDateString()])
                                : $row['line']->contact->email)"
                            :disabled="$row['problem'] !== null"
                        />
                    @endforeach
                </flux:checkbox.group>
                <flux:error name="emailLineIds" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="filled">{{ __('Cancel') }}</flux:button></flux:modal.close>
                    <flux:button variant="primary" type="submit" icon="paper-airplane" data-test="email-statements-submit">{{ __('Send') }}</flux:button>
                </div>
            </form>
        </flux:modal>
        @endcallable
    @endif

    {{-- Adjust modal --}}
    <flux:modal name="adjust-line" class="max-w-md">
        <div class="space-y-6">
            <flux:heading size="lg">{{ __('Adjust deductions') }}</flux:heading>
            <flux:text class="text-sm text-muted-foreground">{{ __('Override any calculated amount. Leave equal to the calculated value to keep it automatic.') }}</flux:text>

            <div class="grid grid-cols-2 gap-4">
                @foreach ($this->adjustFields as $property => $label)
                    <flux:input wire:model="{{ $property }}" wire:key="{{ $property }}" :label="$label" inputmode="decimal" />
                @endforeach
            </div>

            <div class="flex justify-between gap-2">
                @callable($this, 'resetAdjust')
                <flux:button variant="ghost" wire:click="resetAdjust">{{ __('Reset to calculated') }}</flux:button>
                @endcallable
                <div class="flex gap-2">
                    <flux:modal.close><flux:button variant="filled">{{ __('Cancel') }}</flux:button></flux:modal.close>
                    @callable($this, 'saveAdjust')
                    <flux:button variant="primary" wire:click="saveAdjust">{{ __('Save') }}</flux:button>
                    @endcallable
                </div>
            </div>
        </div>
    </flux:modal>
    <x-transaction-delete-dialog :preview="$deletionPreview" :document="$this->deletingDocument" />
    <x-period-lock-override :company="$company" :message="$periodLockMessage" />
</section>
