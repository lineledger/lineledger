<?php

use App\Enums\FlatRateTreatment;
use App\Enums\SalesTaxBucket;
use App\Enums\TaxReturnAdjustmentKind;
use App\Enums\TaxReturnStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Livewire\Concerns\GuardsEditLockedForm;
use App\Livewire\NumberedDocumentForm;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Expense;
use App\Models\TaxAgency;
use App\Models\TaxReturn;
use App\Rules\MoneyString;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Tax\TaxReturnCalculator;
use App\Services\Tax\TaxReturnFigures;
use App\Services\Tax\TaxReturnFiler;
use App\Services\Tax\VatDocumentValues;
use App\Support\Accounting\ControlAccountRoles;
use App\Support\Money;
use App\Support\Tax\FlatRateScheme;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;

new #[Title('Tax return')] class extends NumberedDocumentForm {
    use GuardsEditLockedForm;

    public Company $company;

    public ?TaxReturn $taxReturn = null;

    public ?int $tax_agency_id = null;

    public string $tax_return_no = '';

    public string $period_start = '';

    public string $period_end = '';

    public string $filing_reference = '';

    public string $notes = '';

    /**
     * Journal line IDs the user has unchecked — omitted from totals and the
     * filed snapshot. Useful when imported opening balances surface lines that
     * don't belong to the current filing period.
     *
     * @var int[]
     */
    public array $excludedLineIds = [];

    /**
     * Journal line IDs the reviewer has ticked "outside the scheme", for a UK
     * return under HMRC's Flat Rate Scheme: a sale of capital goods whose VAT
     * was reclaimed (its VAT is due in full), or a purchase of capital goods
     * of £2,000 or more including VAT (its VAT is reclaimed). A tick covers
     * the whole document. Like the exclusions, the browser can write this, so
     * only an id on a line the preview still treats as outside is ever saved.
     *
     * @var int[]
     */
    public array $outsideSchemeLineIds = [];

    /**
     * Manual adjustments to the return, as typed: amounts are decimal strings.
     *
     * @var array<int, array{kind: string, account_id: ?int, amount: string, memo: string}>
     */
    public array $adjustments = [];

    /**
     * The filer has reviewed a non-zero difference from the payable account and
     * accepts it. Cleared by any change that could move the figures.
     */
    public bool $acceptDifference = false;

    /** The difference that was on screen when it was accepted. */
    public ?int $acceptedDifferenceCents = null;

    protected function editLockRecord(): ?Model
    {
        return $this->taxReturn;
    }

    protected function numberedDocument(): array
    {
        return ['tax_return_no', TaxReturn::class, $this->taxReturn];
    }

    public function mount(Company $company, ?TaxReturn $tax_return = null): void
    {
        $this->company = $company;

        if ($tax_return && $tax_return->exists) {
            abort_if($tax_return->status !== TaxReturnStatus::Draft, 403, __('Only draft returns can be edited.'));

            $this->taxReturn = $tax_return;
            $this->tax_agency_id = $tax_return->tax_agency_id;
            $this->tax_return_no = $tax_return->tax_return_no;
            $this->period_start = $tax_return->period_start->toDateString();
            $this->period_end = $tax_return->period_end->toDateString();
            $this->filing_reference = $tax_return->filing_reference ?? '';
            $this->notes = $tax_return->notes ?? '';
            $this->excludedLineIds = array_map('intval', $tax_return->excluded_journal_line_ids ?? []);
            $this->outsideSchemeLineIds = array_map('intval', $tax_return->outside_scheme_journal_line_ids ?? []);
            $this->adjustments = $tax_return->adjustments->map(fn ($adjustment) => [
                'kind' => $adjustment->kind->value,
                'account_id' => (int) $adjustment->account_id,
                'amount' => Money::fromCents((int) $adjustment->amount_cents)->toDecimalString(),
                'memo' => $adjustment->memo ?? '',
            ])->all();
        } else {
            $defaultStart = $this->company->currentDateTime()->startOfQuarter()->subQuarter();
            $this->period_start = $defaultStart->toDateString();
            $this->period_end = $defaultStart->copy()->endOfQuarter()->toDateString();
            $this->suggestNumber(app(DocumentNumberGenerator::class)
                ->next($company, TaxReturn::class, 'tax_return_no', 'TR'));
        }
    }

    /**
     * Anything that can move the figures withdraws an accepted difference, so
     * the filer always accepts the number actually on screen.
     */
    public function updated(string $property): void
    {
        if ($property !== 'acceptDifference') {
            $this->resetAcceptance();
        }
    }

    public function updatedAcceptDifference(bool $value): void
    {
        $this->acceptedDifferenceCents = $value ? $this->preview?->differenceCents() : null;
    }

    protected function resetAcceptance(): void
    {
        $this->acceptDifference = false;
        $this->acceptedDifferenceCents = null;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, TaxAgency>
     */
    #[Computed]
    public function agencies()
    {
        return TaxAgency::query()->where('is_active', true)->orderBy('name')->get();
    }

    #[Computed]
    public function agency(): ?TaxAgency
    {
        return $this->tax_agency_id
            ? TaxAgency::query()->with('payableAccount', 'flatRateIncomeAccount', 'flatRateExpenseAccount')->find($this->tax_agency_id)
            : null;
    }

    /**
     * Accounts an adjustment can be coded to: the agency's payable account first
     * (no ledger entry), then every other active account bar the AR/AP control
     * accounts, plus any already on a row.
     *
     * The code and name ride alongside the label for the typeable account
     * picker (<x-account-combo>), which ranks GL-number matches first.
     *
     * @return list<array{id: int, label: string, code: string, name: string}>
     */
    #[Computed]
    public function adjustmentAccountOptions(): array
    {
        $payable = $this->agency?->payableAccount;
        $controlAccountIds = array_keys(ControlAccountRoles::map());
        $onRows = collect($this->adjustments)->pluck('account_id')->filter()->map('intval')->all();

        $accounts = Account::query()
            ->where(function ($q) use ($onRows) {
                $q->where('is_active', true);

                if ($onRows !== []) {
                    $q->orWhereIn('id', $onRows);
                }
            })
            ->whereNotIn('id', $controlAccountIds)
            ->when($payable, fn ($q) => $q->whereKeyNot($payable->id))
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        $options = $accounts->map(fn (Account $account) => [
            'id' => (int) $account->id,
            'label' => "{$account->code} — {$account->displayName()}",
            'code' => (string) $account->code,
            'name' => $account->displayName(),
        ])->all();

        if ($payable) {
            $payableName = "{$payable->name} ".__('(no ledger entry)');

            array_unshift($options, [
                'id' => (int) $payable->id,
                'label' => "{$payable->code} — {$payableName}",
                'code' => (string) $payable->code,
                'name' => $payableName,
            ]);
        }

        return $options;
    }

    /**
     * The adjustment rows the preview can use: a known kind, an account and a
     * non-zero amount that parses. Half-typed rows are simply left out.
     *
     * @return list<array{kind: string, account_id: int, amount_cents: int, memo: ?string}>
     */
    protected function usableAdjustments(): array
    {
        $rows = [];

        foreach ($this->adjustments as $row) {
            $cents = Money::tryFromString((string) ($row['amount'] ?? ''))?->cents ?? 0;

            if (! TaxReturnAdjustmentKind::tryFrom((string) ($row['kind'] ?? '')) || empty($row['account_id']) || $cents === 0) {
                continue;
            }

            $rows[] = [
                'kind' => (string) $row['kind'],
                'account_id' => (int) $row['account_id'],
                'amount_cents' => $cents,
                'memo' => ($row['memo'] ?? '') === '' ? null : (string) $row['memo'],
            ];
        }

        return $rows;
    }

    #[Computed]
    public function preview(): ?TaxReturnFigures
    {
        if (! $this->agency || ! $this->period_start || ! $this->period_end) {
            return null;
        }

        try {
            $start = CarbonImmutable::parse($this->period_start);
            $end = CarbonImmutable::parse($this->period_end);
        } catch (\Throwable) {
            return null;
        }

        return app(TaxReturnCalculator::class)->calculate(
            $this->agency,
            $start,
            $end,
            $this->excludedLineIds,
            $this->usableAdjustments(),
            $this->outsideSchemeLineIds,
        );
    }

    /**
     * Purchases ticked outside the scheme that cost less than £2,000 including
     * VAT. Under the Flat Rate Scheme input VAT can only be reclaimed on a
     * single purchase of capital goods of £2,000 or more including VAT (VAT
     * Notice 733 §15:
     * https://www.gov.uk/guidance/flat-rate-scheme-for-small-businesses-vat-notice-733--2),
     * so these are shown as a warning — never a block, since the form cannot
     * tell what was bought. A vendor credit is a refund, not a purchase, and a
     * manual journal line has no price to test; neither is listed.
     *
     * @return list<array{label: string, gross_cents: int}>
     */
    #[Computed]
    public function smallOutsidePurchases(): array
    {
        $figures = $this->preview;
        $agency = $this->agency;

        if (! $figures?->flatRate || ! $agency) {
            return [];
        }

        $documents = app(VatDocumentValues::class);
        $checked = [];
        $small = [];

        foreach ($figures->includedLines() as $line) {
            $key = VatDocumentValues::documentKey($line['source_type'] ?? null, $line['source_id'] ?? null);

            // Each document once, however many VAT lines it has on the return.
            if ($key === null || isset($checked[$key])
                || $line['bucket'] !== SalesTaxBucket::Paid->value
                || ($line['scheme'] ?? null) !== FlatRateTreatment::Outside->value
                || ! in_array($line['source_type'], [Bill::class, Expense::class, Cheque::class], true)) {
                continue;
            }

            $checked[$key] = true;
            $gross = $documents->purchaseGrossCents($agency, $line['source_type'], $line['source_id']);

            if ($gross !== null && $gross < FlatRateScheme::CAPITAL_GOODS_MINIMUM_CENTS) {
                $small[] = ['label' => \App\Support\Translation\RecordCopy::taxDocument((string) $line['doc_label']), 'gross_cents' => $gross];
            }
        }

        return $small;
    }

    /**
     * Filing needs the return to agree with the ledger, or the difference on
     * screen to have been accepted.
     */
    #[Computed]
    public function canFile(): bool
    {
        $difference = $this->preview?->differenceCents() ?? 0;

        return $difference === 0 || ($this->acceptDifference && $this->acceptedDifferenceCents === $difference);
    }

    public function toggleLine(int $journalLineId): void
    {
        if (in_array($journalLineId, $this->excludedLineIds, true)) {
            $this->excludedLineIds = array_values(array_diff($this->excludedLineIds, [$journalLineId]));
        } else {
            $this->excludedLineIds[] = $journalLineId;
        }

        $this->resetAcceptance();
    }

    /**
     * Move a line's document outside the Flat Rate Scheme, or back into it.
     * Only a line the scheme lets the reviewer move is touched: one on the
     * return, dated on a day on the scheme, and neither output VAT with no
     * sales document behind it (always outside) nor the void of a transaction
     * a filed return accounted for outside the scheme (outside with it).
     */
    public function toggleOutsideScheme(int $journalLineId): void
    {
        $lines = $this->preview?->returnLines() ?? collect();
        $line = $lines->first(fn (array $row) => (int) $row['journal_line_id'] === $journalLineId);

        if ($line === null) {
            return;
        }

        $treatment = FlatRateTreatment::tryFrom((string) ($line['scheme'] ?? ''));

        if ($treatment === null || ! $treatment->canBeChanged()) {
            return;
        }

        $ticked = array_map('intval', $this->outsideSchemeLineIds);

        if ($treatment === FlatRateTreatment::Outside) {
            // A tick covers the whole document, so bringing it back in clears
            // the tick from every line the document has on the return.
            $document = VatDocumentValues::documentKey($line['source_type'] ?? null, $line['source_id'] ?? null);

            $siblings = $lines
                ->filter(fn (array $row) => (int) $row['journal_line_id'] === $journalLineId
                    || ($document !== null && VatDocumentValues::documentKey($row['source_type'] ?? null, $row['source_id'] ?? null) === $document))
                ->pluck('journal_line_id')
                ->map('intval')
                ->all();

            $this->outsideSchemeLineIds = array_values(array_diff($ticked, $siblings));
        } else {
            $this->outsideSchemeLineIds = [...$ticked, $journalLineId];
        }

        // The preview was read above, before the tick changed.
        unset($this->preview, $this->smallOutsidePurchases);
        $this->resetAcceptance();
    }

    public function addAdjustment(): void
    {
        $this->adjustments[] = [
            'kind' => TaxReturnAdjustmentKind::Other->value,
            'account_id' => $this->agency?->payable_account_id ? (int) $this->agency->payable_account_id : null,
            'amount' => '',
            'memo' => '',
        ];

        $this->resetAcceptance();
    }

    public function removeAdjustment(int $i): void
    {
        unset($this->adjustments[$i]);
        $this->adjustments = array_values($this->adjustments);

        $this->resetAcceptance();
    }

    /**
     * @return array<string, mixed>
     */
    protected function validatedAttributes(): array
    {
        return $this->validate([
            'tax_agency_id' => ['required', Rule::exists('tax_agencies', 'id')->where('company_id', $this->company->id)],
            'tax_return_no' => $this->numberRules(),
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'filing_reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'adjustments' => ['array'],
            'adjustments.*.kind' => ['required', Rule::enum(TaxReturnAdjustmentKind::class)],
            'adjustments.*.account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $this->company->id)],
            'adjustments.*.amount' => ['required', new MoneyString, function (string $attribute, mixed $value, \Closure $fail): void {
                if (Money::tryFromString((string) $value)?->cents === 0) {
                    $fail(__('Enter an amount other than zero.'));
                }
            }],
            'adjustments.*.memo' => ['nullable', 'string', 'max:255'],
        ], [], [
            'adjustments.*.kind' => __('type'),
            'adjustments.*.account_id' => __('account'),
            'adjustments.*.amount' => __('amount'),
            'adjustments.*.memo' => __('memo'),
        ]);
    }

    /**
     * Null, with a message, when somebody else has filed or voided the return
     * since this page was opened.
     */
    protected function persistDraft(): ?TaxReturn
    {
        $data = $this->validatedAttributes();

        // Only keep exclusions that match a line currently on the return, so a
        // changed period or agency never leaves orphaned IDs on the record.
        $visibleIds = $this->preview?->returnLines()->pluck('journal_line_id')->map('intval')->all() ?? [];
        $data['excluded_journal_line_ids'] = array_values(array_intersect($this->excludedLineIds, $visibleIds));

        // The same for the outside-the-scheme ticks, and stricter: only a tick
        // on a line the scheme treats as outside right now survives, so one
        // left behind by another agency, another period or a day off the
        // scheme can never come back to life.
        $outsideIds = $this->preview?->returnLines()
            ->filter(fn (array $line) => ($line['scheme'] ?? null) === FlatRateTreatment::Outside->value)
            ->pluck('journal_line_id')
            ->map('intval')
            ->all() ?? [];
        $data['outside_scheme_journal_line_ids'] = array_values(array_intersect(array_map('intval', $this->outsideSchemeLineIds), $outsideIds));

        $data['tax_return_no'] = $this->numberToSave();

        $data['adjustments'] = array_map(fn (array $row) => [
            'kind' => $row['kind'],
            'account_id' => (int) $row['account_id'],
            'amount_cents' => Money::fromString((string) $row['amount'])->cents,
            'memo' => $row['memo'] ?? null,
        ], array_values($this->adjustments));

        try {
            return $this->taxReturn = app(\App\Actions\Tax\SaveTaxReturn::class)->handle($data, $this->taxReturn);
        } catch (PostingValidationException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return null;
        }
    }

    public function saveDraft(): void
    {
        $return = $this->persistDraft();

        if ($return === null) {
            return;
        }

        Flux::toast(variant: 'success', text: __('Draft saved.'));
        $this->redirectRoute('tax-returns.show', ['company' => $this->company->slug, 'tax_return' => $return->id], navigate: true);
    }

    public function fileReturn(TaxReturnFiler $filer): void
    {
        $return = $this->persistDraft();

        if ($return === null) {
            return;
        }

        try {
            $filed = $filer->file($return, $this->acceptDifference ? $this->acceptedDifferenceCents : null);
        } catch (\RuntimeException $e) {
            $this->resetAcceptance();
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __('Tax return filed.'));
        $this->redirectRoute('tax-returns.show', ['company' => $this->company->slug, 'tax_return' => $filed->id], navigate: true);
    }
}; ?>

<section class="w-full">
    @if ($editLockBlocked) <x-edit-lock.blocked :lock="$this->editLockView" /> @else
    <x-edit-lock.status :lock="$this->editLockView" />

    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ $taxReturn ? __('Edit tax return') : __('File a tax return') }}</flux:heading>
            <flux:subheading>{{ __('Pick a tax agency and period, check the figures and adjust them, and reconcile them to the ledger before filing — once filed, the snapshot is permanent and the period is locked for that agency.') }}</flux:subheading>
        </div>
        <div class="flex gap-2">
            <flux:button variant="ghost" :href="route('tax-returns.index', ['company' => $company->slug])" wire:navigate>{{ __('Cancel') }}</flux:button>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
        <flux:select wire:model.live="tax_agency_id" :label="__('Tax agency')" data-test="tax-agency-select">
            <flux:select.option value="">{{ __('Choose an agency…') }}</flux:select.option>
            @foreach ($this->agencies as $agency)
                <flux:select.option :value="$agency->id">{{ $agency->label() }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:input :label="__('Return #')" wire:model="tax_return_no" data-test="tax-return-no-input" />
        <flux:input :label="__('Period start')" type="date" wire:model.live="period_start" data-test="period-start-input" />
        <flux:input :label="__('Period end')" type="date" wire:model.live="period_end" data-test="period-end-input" />
    </div>

    <div class="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2">
        <flux:input :label="__('Filing reference (optional)')" wire:model="filing_reference" placeholder="{{ __('Government confirmation #') }}" />
        <flux:textarea :label="__('Notes')" wire:model="notes" rows="2" />
    </div>

    @php($figures = $this->preview)
    {{-- Set only when HMRC's Flat Rate Scheme covers part of the period. --}}
    @php($flatRate = $figures?->flatRate)

    <div class="mt-8">
        <flux:heading size="lg">{{ __('Preview') }}</flux:heading>
        <flux:subheading>{{ __('Live list of every journal line that will be snapshotted on filing. Uncheck a line to leave it out — handy for imported balances that don’t belong to this period.') }}</flux:subheading>
        @if ($flatRate)
            <flux:subheading data-test="outside-scheme-help">{{ __('Under the Flat Rate Scheme, tick “Outside the scheme” for a sale of capital goods whose VAT you reclaimed, or for a single purchase of capital goods costing :amount or more including VAT. Its VAT is then due or reclaimed in full.', ['amount' => $company->currencySymbol().number_format(FlatRateScheme::CAPITAL_GOODS_MINIMUM_CENTS / 100)]) }}</flux:subheading>
            <flux:subheading data-test="outside-scheme-credits-help">{{ __('Tick a vendor credit or credit memo as well when the bill or invoice it corrects was outside the scheme. The void of a transaction that a filed return accounted for outside the scheme is outside it already.') }}</flux:subheading>
        @endif

        <x-tax-return.tiles :collected="$figures?->collectedCents ?? 0" :paid="$figures?->paidCents ?? 0" :other="$figures?->otherAdjustmentsCents ?? 0" :flat-rate="$flatRate?->effectOnNetCents()" :net="$figures?->netCents ?? 0" test-prefix="preview" />

        <div class="mt-4 overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-sm">
                <thead class="bg-muted">
                    <tr>
                        <th class="px-4 py-2 text-left w-10">{{ __('Include') }}</th>
                        @if ($flatRate)
                            <th class="px-4 py-2 text-left w-10">{{ __('Outside the scheme') }}</th>
                        @endif
                        <th class="px-4 py-2 text-left">{{ __('Date') }}</th>
                        <th class="px-4 py-2 text-left">{{ __('Entry #') }}</th>
                        <th class="px-4 py-2 text-left">{{ __('Document') }}</th>
                        <th class="px-4 py-2 text-left">{{ __('Bucket') }}</th>
                        <th class="px-4 py-2 text-right">{{ __('Amount') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($figures?->returnLines() ?? [] as $line)
                        @php($excluded = $line['excluded'])
                        <tr wire:key="preview-line-{{ $line['journal_line_id'] }}" @class(['opacity-40' => $excluded])>
                            <td class="px-4 py-2">
                                <flux:checkbox
                                    :checked="! $excluded"
                                    wire:click="toggleLine({{ $line['journal_line_id'] }})"
                                    data-test="include-line-{{ $line['journal_line_id'] }}"
                                />
                            </td>
                            @if ($flatRate)
                                @php($treatment = FlatRateTreatment::tryFrom((string) ($line['scheme'] ?? '')))
                                <td class="px-4 py-2">
                                    @if ($treatment === null)
                                        {{-- Dated on a day off the scheme: the normal rules apply to it anyway. --}}
                                        <span class="text-muted-foreground" title="{{ __('Not on the scheme on this date.') }}">—</span>
                                    @elseif (! $treatment->canBeChanged())
                                        <flux:checkbox
                                            checked
                                            disabled
                                            aria-label="{{ __('Outside the scheme') }}"
                                            title="{{ $treatment->fixedReason() }}"
                                            data-test="outside-scheme-fixed-{{ $line['journal_line_id'] }}"
                                        />
                                    @else
                                        {{-- Keyed by its state: a tick covers the whole document, so the
                                             server can change a box the reviewer did not click. --}}
                                        <flux:checkbox
                                            wire:key="outside-scheme-{{ $line['journal_line_id'] }}-{{ $treatment->value }}"
                                            :checked="$treatment->isOutside()"
                                            aria-label="{{ __('Outside the scheme') }}"
                                            wire:click="toggleOutsideScheme({{ $line['journal_line_id'] }})"
                                            data-test="outside-scheme-line-{{ $line['journal_line_id'] }}"
                                        />
                                    @endif
                                </td>
                            @endif
                            <td class="px-4 py-2 whitespace-nowrap">{{ $line['entry_date']->toDateString() }}</td>
                            <td class="px-4 py-2 font-mono">{{ $line['entry_no'] }}</td>
                            <td class="px-4 py-2">{{ \App\Support\Translation\RecordCopy::taxDocument($line['doc_label']) }}</td>
                            <td class="px-4 py-2"><x-tax-return.bucket-badge :bucket="$line['bucket']" /></td>
                            <td class="px-4 py-2 text-right font-mono">{{ number_format($line['amount_cents'] / 100, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $flatRate ? 7 : 6 }}" class="px-4 py-8 text-center text-muted-foreground">{{ __('No transactions in this period for this agency.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($flatRate)
            @if ($this->smallOutsidePurchases !== [])
                <div class="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm dark:border-amber-800 dark:bg-amber-950" data-test="small-outside-purchase-warning">
                    <div class="font-medium">{{ __('Some purchases outside the scheme cost less than :amount including VAT.', ['amount' => $company->currencySymbol().number_format(FlatRateScheme::CAPITAL_GOODS_MINIMUM_CENTS / 100)]) }}</div>
                    <div class="mt-1 text-muted-foreground">{{ __('Under the Flat Rate Scheme, input VAT can only be reclaimed on a single purchase of capital goods at or above that price. You can still file — check each one first.') }}</div>
                    <ul class="mt-2 space-y-1">
                        @foreach ($this->smallOutsidePurchases as $purchase)
                            <li class="flex justify-between gap-4">
                                <span>{{ $purchase['label'] }}</span>
                                <span class="font-mono">{{ $company->currencySymbol() }}{{ number_format($purchase['gross_cents'] / 100, 2) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <x-tax-return.flat-rate
                class="mt-4 !mb-0"
                :figures="$flatRate"
                :symbol="$company->currencySymbol()"
                :filed="false"
                :payable-account="$this->agency?->payableAccount"
                :income-account="$this->agency?->flatRateIncomeAccount"
                :expense-account="$this->agency?->flatRateExpenseAccount"
            />
        @endif
    </div>

    <div class="mt-8">
        <flux:heading size="lg">{{ __('Adjustments') }}</flux:heading>
        <flux:subheading>
            {{ __('Change the tax collected or the ITCs by any amount, or add a commission, fee or correction. Coded to the tax payable account, an adjustment only changes the return — the amount is already in the ledger. Coded to any other account, filing posts it against the tax payable account on the last day of the period.') }}
        </flux:subheading>

        @if ($adjustments !== [])
            <div class="mt-4 overflow-x-auto rounded-lg border border-border">
                <table class="w-full text-sm">
                    <thead class="bg-muted">
                        <tr>
                            <th class="px-4 py-2 text-left">{{ __('Type') }}</th>
                            <th class="px-4 py-2 text-left">{{ __('Account') }}</th>
                            <th class="px-4 py-2 text-right">{{ __('Amount') }}</th>
                            <th class="px-4 py-2 text-left">{{ __('Memo') }}</th>
                            <th class="px-4 py-2 w-10"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <x-account-combo.options key="adjustmentAccounts" :options="$this->adjustmentAccountOptions" />
                        @foreach ($adjustments as $i => $row)
                            <tr wire:key="adjustment-{{ $i }}" class="align-top">
                                <td class="px-4 py-2 min-w-32">
                                    <flux:select wire:model.live="adjustments.{{ $i }}.kind" data-test="adjustment-kind-{{ $i }}">
                                        @foreach (TaxReturnAdjustmentKind::cases() as $kind)
                                            <flux:select.option :value="$kind->value">{{ __($kind->label()) }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    <flux:error name="adjustments.{{ $i }}.kind" />
                                </td>
                                <td class="px-4 py-2 min-w-64">
                                    <x-account-combo model="adjustments.{{ $i }}.account_id" options="adjustmentAccounts" :placeholder="__('Choose an account…')" data-test="adjustment-account-{{ $i }}" />
                                    <flux:error name="adjustments.{{ $i }}.account_id" />
                                </td>
                                <td class="px-4 py-2 min-w-32">
                                    <x-amount-input model="adjustments.{{ $i }}.amount" modifiers=".live.debounce.500ms" class:input="text-right" data-test="adjustment-amount-{{ $i }}" />
                                    <flux:error name="adjustments.{{ $i }}.amount" />
                                </td>
                                <td class="px-4 py-2 min-w-48">
                                    <flux:input wire:model="adjustments.{{ $i }}.memo" placeholder="{{ __('e.g. Collector’s commission') }}" data-test="adjustment-memo-{{ $i }}" />
                                </td>
                                <td class="px-4 py-2">
                                    <flux:button variant="ghost" size="sm" icon="trash" wire:click="removeAdjustment({{ $i }})" data-test="remove-adjustment-{{ $i }}" :aria-label="__('Remove adjustment')" />
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <flux:text class="mt-2 text-xs text-muted-foreground">{{ __('Collected and ITC amounts add to that box. Other amounts are signed by their effect on the net owing — enter a commission you keep as a negative amount.') }}</flux:text>
        @endif

        <div class="mt-3">
            <flux:button size="sm" icon="plus" wire:click="addAdjustment" data-test="add-adjustment">{{ __('Add adjustment') }}</flux:button>
        </div>
    </div>

    @if ($figures)
        <div class="mt-8">
            <x-tax-return.reconciliation
                :reconciliation="$figures->reconciliation"
                :account="$this->agency?->payableAccount"
                :period-start="$period_start"
                :period-end="$period_end"
                :ledger-lines="$figures->ledgerOnlyLines()"
            />

            @if (! $figures->reconciles())
                <div class="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm dark:border-amber-800 dark:bg-amber-950" data-test="difference-warning">
                    <div class="font-medium">{{ __('The return differs from the ledger by :amount.', ['amount' => number_format($figures->differenceCents() / 100, 2)]) }}</div>
                    <div class="mt-1 text-muted-foreground">{{ __('Add an adjustment until the difference is zero, or accept it to file anyway.') }}</div>
                    <div class="mt-3">
                        <flux:checkbox wire:model.live="acceptDifference" :label="__('File with a difference of :amount', ['amount' => number_format($figures->differenceCents() / 100, 2)])" data-test="accept-difference" />
                    </div>
                </div>
            @endif
        </div>
    @endif

    <div class="mt-6 flex justify-end gap-2">
        <flux:button variant="filled" wire:click="saveDraft" data-test="save-draft-button">{{ __('Save draft') }}</flux:button>
        <flux:button variant="primary" wire:click="fileReturn" :disabled="! $this->canFile" wire:confirm="{{ $flatRate ? __('File this return? The snapshot is permanent, the period will be locked for this agency, and the Flat Rate Scheme entry and any adjustments coded to other accounts will post to the ledger.') : __('File this return? The snapshot is permanent, the period will be locked for this agency, and adjustments coded to other accounts will post to the ledger.') }}" data-test="file-return-button">{{ __('File return') }}</flux:button>
    </div>
    @endif
</section>
