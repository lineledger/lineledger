<?php

use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\ItemType;
use App\Enums\SalesReceiptStatus;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\ReceiptOnDepositException;
use App\Exceptions\Posting\SalesReceiptRefundedException;
use App\Livewire\Concerns\EntersExchangeRate;
use App\Enums\SalesDocumentKind;
use App\Livewire\Concerns\ComputesSalesLines;
use App\Livewire\Concerns\GuardsEditLockedForm;
use App\Livewire\Concerns\HandlesPeriodLockOverride;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Item;
use App\Models\PaymentMethod;
use App\Models\SalesReceipt;
use App\Models\TaxCode;
use App\Rules\MoneyString;
use App\Rules\PaymentDepositAccount;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\SalesReceiptPoster;
use App\Support\Money;
use App\Support\Quantity;
use App\Support\Tax\LineTaxBreakdown;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use App\Support\Access\RecordRedirect;

new #[Title('Sales receipt')] class extends Component {
    use EntersExchangeRate;
    use ComputesSalesLines;
    use GuardsEditLockedForm;
    use HandlesPeriodLockOverride;

    public Company $company;

    public ?SalesReceipt $receipt = null;

    public ?int $contact_id = null;

    public string $contact_query = '';

    public bool $contact_creating = false;

    public string $new_contact_name = '';

    public string $sales_receipt_no = '';

    public string $receipt_date = '';

    public ?int $deposit_to_account_id = null;

    public ?int $payment_method_id = null;

    public string $reference = '';

    public string $memo = '';

    /**
     * The lines' prices are gross: the tax is taken out of each line's amount
     * rather than added to it (see ComputesSalesLines).
     */
    public bool $prices_include_tax = false;

    /**
     * @var array<int, array{item_id: ?int, account_id: ?int, description: string, quantity: string, unit_price: string, discount_pct: string, tax_code_id: ?int, subtotal: int, tax: int, total: int}>
     */
    public array $lines = [];

    protected function editLockRecord(): ?Model
    {
        return $this->receipt;
    }

    protected function exchangeRateDocument(): ?Model
    {
        return $this->receipt;
    }

    protected function exchangeRateCurrencyCode(): ?string
    {
        return $this->currencyOfDocumentOrContact($this->contact_id);
    }

    protected function exchangeRateDate(): string
    {
        return $this->receipt_date;
    }

    public function mount(Company $company, ?SalesReceipt $receipt = null): void
    {
        $this->company = $company;

        if ($receipt && $receipt->exists) {
            abort_if($receipt->status === SalesReceiptStatus::Void, 403, 'Voided sales receipts cannot be edited.');

            $this->receipt = $receipt->load('lines');
            $this->contact_id = $receipt->contact_id;
            $this->sales_receipt_no = $receipt->sales_receipt_no;
            $this->receipt_date = $receipt->receipt_date->toDateString();
            $this->deposit_to_account_id = $receipt->deposit_to_account_id;
            $this->payment_method_id = $receipt->payment_method_id;
            $this->reference = $receipt->reference ?? '';
            $this->memo = $receipt->memo ?? '';
            $this->prices_include_tax = (bool) $receipt->prices_include_tax;

            $this->lines = $receipt->lines->map(fn ($l) => [
                'item_id' => $l->item_id,
                'account_id' => $l->account_id,
                'description' => $l->description ?? '',
                'quantity' => Quantity::format($l->quantity),
                'unit_price' => Money::fromCents((int) $l->unit_price_cents)->toDecimalString(),
                'discount_pct' => $l->line_discount_pct !== null ? rtrim(rtrim((string) $l->line_discount_pct, '0'), '.') : '',
                'tax_code_id' => $l->tax_code_id,
                'secondary_tax_code_id' => $l->secondary_tax_code_id,
                'tax_code_ids' => array_values(array_filter([$l->tax_code_id, $l->secondary_tax_code_id])),
                'subtotal' => (int) $l->line_subtotal_cents,
                'tax' => (int) $l->line_tax_cents,
                'secondary_tax' => (int) $l->secondary_tax_cents,
                'total' => (int) $l->line_total_cents,
                ...$this->specialLineState($l),
                ...$this->statedLineState($l),
                ...$this->unshownLineFields($l),
            ])->all();
            $this->fillSalesLineAmounts();
            $this->stampStatedTaxBasis();

            $this->syncExchangeRate();

            return;
        }

        $this->receipt_date = $this->company->currentDateTime()->toDateString();
        $this->sales_receipt_no = app(DocumentNumberGenerator::class)->next($company, SalesReceipt::class, 'sales_receipt_no', 'SR');

        $undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->where('is_active', true)->first();
        $this->deposit_to_account_id = $undeposited?->id ?? $this->depositToOptions->first()?->id;

        $this->lines = [$this->emptyLine()];

        $this->syncExchangeRate();
    }

    /**
     * @return array{item_id: ?int, account_id: ?int, description: string, quantity: string, unit_price: string, discount_pct: string, tax_code_id: ?int, subtotal: int, tax: int, total: int}
     */
    protected function emptyLine(): array
    {
        return [
            'item_id' => null,
            'account_id' => $this->company->invoiceSettingsOrNew()->activeDefaultSalesAccountId(),
            'description' => '',
            'quantity' => '1',
            'unit_price' => '0.00',
            'discount_pct' => '',
            'tax_code_id' => null,
            'secondary_tax_code_id' => null,
            'tax_code_ids' => [],
            'subtotal' => 0,
            'tax' => 0,
            'secondary_tax' => 0,
            'total' => 0,
            ...$this->specialLineDefaults(),
            ...$this->statedLineDefaults(),
            ...$this->unshownLineFields(),
        ];
    }

    /**
     * What a line can hold that this form has no input for: its service date,
     * class, location and fund. The API sets them, so the form carries them
     * through an edit, or saving here would clear them.
     *
     * @return array{service_date: string, class_id: ?int, location_id: ?int, fund_id: ?int}
     */
    protected function unshownLineFields(?object $line = null): array
    {
        return [
            'service_date' => $line?->service_date?->toDateString() ?? '',
            'class_id' => $line?->class_id,
            'location_id' => $line?->location_id,
            'fund_id' => $line?->fund_id,
        ];
    }

    public function addLine(): void
    {
        $this->lines[] = $this->emptyLine();
    }

    public function removeLine(int $i): void
    {
        if (count($this->lines) <= 1) {
            return;
        }
        unset($this->lines[$i]);
        $this->lines = array_values($this->lines);
    }

    public function updatedLines(mixed $value, ?string $key = null): void
    {
        if ($key === null) {
            return;
        }

        if (! str_ends_with($key, '.item_id')) {
            if ($this->handleSalesLineUpdate($key)) {
                return;
            }

            $i = (int) explode('.', $key)[0];

            if (str_ends_with($key, '.tax_code_ids')) {
                $ids = array_slice(array_values(array_unique(array_filter(
                    array_map('intval', (array) $this->lines[$i]['tax_code_ids'])
                ))), 0, 2);
                $this->lines[$i]['tax_code_id'] = $ids[0] ?? null;
                $this->lines[$i]['secondary_tax_code_id'] = $ids[1] ?? null;
            }

            $this->recalcLine($i);

            return;
        }

        $i = (int) explode('.', $key)[0];

        if ($value) {
            $item = Item::find($value);

            if ($this->applySpecialSalesItem($i, $item)) {
                return;
            }

            if ($item && $item->type === ItemType::Bundle) {
                $this->expandBundle($i, $item);

                return;
            }

            if ($item) {
                $this->lines[$i]['account_id'] = $item->income_account_id;
                $this->lines[$i]['description'] = $item->description ?? $item->name;
                $this->lines[$i]['unit_price'] = Money::fromCents((int) $item->default_price_cents)->toDecimalString();
                [$this->lines[$i]['tax_code_id'], $this->lines[$i]['secondary_tax_code_id']] = TaxCode::defaultsForSales($item->default_tax_code_id, $item->default_secondary_tax_code_id);
            }
        }

        $this->recalcLine($i);
    }

    /**
     * Replace the picked bundle line with one prefilled line per component.
     */
    protected function expandBundle(int $i, Item $bundle): void
    {
        $bundle->loadMissing('components.component');

        $newLines = [];

        foreach ($bundle->components as $component) {
            $comp = $component->component;

            if (! $comp) {
                continue;
            }

            $line = $this->emptyLine();
            $line['item_id'] = $comp->id;
            $line['account_id'] = $comp->income_account_id;
            $line['description'] = $comp->description ?? $comp->name;
            $line['quantity'] = Quantity::format($component->quantity);
            $line['unit_price'] = Money::fromCents((int) $comp->default_price_cents)->toDecimalString();
            [$line['tax_code_id'], $line['secondary_tax_code_id']] = TaxCode::defaultsForSales($comp->default_tax_code_id, $comp->default_secondary_tax_code_id);

            $newLines[] = $line;
        }

        if ($newLines === []) {
            $this->lines[$i]['item_id'] = null;

            return;
        }

        array_splice($this->lines, $i, 1, $newLines);
        $this->lines = array_values($this->lines);

        for ($idx = $i, $end = $i + count($newLines); $idx < $end; $idx++) {
            $this->recalcLine($idx);
        }
    }

    public function selectContact(int $id): void
    {
        $this->contact_id = $id;
        $this->contact_creating = false;
        $this->new_contact_name = '';
        $this->contact_query = '';
        $this->resetErrorBag(['contact_id', 'new_contact_name']);

        $preferred = Contact::query()->whereKey($id)->value('preferred_payment_method_id');
        if ($preferred) {
            $this->payment_method_id = (int) $preferred;
        }

        // Default each empty line's tax code to the customer's default.
        $defaultTax = TaxCode::defaultForSales(Contact::query()->whereKey($id)->value('default_tax_code_id'));
        if ($defaultTax) {
            foreach ($this->lines as $i => $line) {
                if (! $line['tax_code_id']) {
                    $this->lines[$i]['tax_code_id'] = $defaultTax;
                    $this->recalcLine($i);
                }
            }
        }

        $this->syncExchangeRate();
    }

    public function startNewContact(): void
    {
        $this->new_contact_name = trim($this->contact_query);
        $this->contact_creating = true;
        $this->contact_id = null;
        $this->contact_query = '';
        $this->resetErrorBag(['contact_id', 'new_contact_name']);
        $this->syncExchangeRate();
    }

    public function clearContact(): void
    {
        $this->contact_id = null;
        $this->contact_creating = false;
        $this->new_contact_name = '';
        $this->contact_query = '';
        $this->resetErrorBag(['contact_id', 'new_contact_name']);
        $this->syncExchangeRate();
    }

    /**
     * Ticking or clearing "Amounts include tax" changes what every price
     * means, so every line is worked out again. A tax stated for a line stays:
     * it is what the shop charged whichever way the prices are meant.
     */
    public function updatedPricesIncludeTax(): void
    {
        $this->recalcSalesLines();
    }

    /**
     * A new date brings the rate on file for it, filled in unless a rate was
     * typed (see EntersExchangeRate).
     */
    public function updatedReceiptDate(): void
    {
        $this->syncExchangeRate();
    }

    public function updatedContactId(): void
    {
        $this->syncExchangeRate();
    }

    public function saveDraft(): void
    {
        if ($this->receipt?->journal_entry_id) {
            $this->addError('lines', __('This sales receipt is posted. Use Save to update it in place.'));

            return;
        }

        $this->persist();
        Flux::toast(variant: 'success', text: __('Draft saved.'));
        $this->redirectRoute(RecordRedirect::route('sales-receipts.edit'), ['company' => $this->company->slug, 'receipt' => $this->receipt->id], navigate: true);
    }

    public function post(SalesReceiptPoster $poster): void
    {
        $wasPosted = $this->receipt?->journal_entry_id !== null;

        try {
            // SaveSalesReceipt refuses a new rate while a deposit holds the
            // receipt; the form shows that rate read-only, so this is a race.
            if (! $this->persist()) {
                return;
            }
        } catch (ReceiptOnDepositException|SalesReceiptRefundedException $e) {
            // A new total, or another account, for a receipt a deposit holds;
            // or a total below what has been refunded from it.
            $this->addError('lines', $e->getMessage());

            return;
        } catch (PostingValidationException $e) {
            $this->addError('fx_rate', $e->getMessage());

            return;
        }

        try {
            $wasPosted ? $poster->repost($this->receipt) : $poster->post($this->receipt);
        } catch (PeriodLockedException $e) {
            if (! $this->offerPeriodLockOverride($e, 'post')) {
                $this->addError('lines', $e->getMessage());
            }

            return;
        } catch (RuntimeException $e) {
            $this->addError('lines', $e->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: $wasPosted ? __('Sales receipt updated.') : __('Sales receipt posted.'));
        $this->redirectRoute('sales-receipts.show', ['company' => $this->company->slug, 'receipt' => $this->receipt->id], navigate: true);
    }

    protected function persist(): bool
    {
        $companyId = $this->company->id;

        if ($this->contact_creating) {
            $this->validate(
                ['new_contact_name' => ['required', 'string', 'max:255']],
                attributes: ['new_contact_name' => __('customer name')],
            );

            $contact = Contact::create([
                'display_name' => trim($this->new_contact_name),
                'is_customer' => true,
                'is_active' => true,
            ]);

            $this->contact_id = $contact->id;
            $this->contact_creating = false;
            $this->new_contact_name = '';
            $this->syncExchangeRate();
        }

        $validated = $this->validate([
            'contact_id' => ['nullable', 'integer', Rule::exists('contacts', 'id')->where('company_id', $companyId)->where('is_customer', true)],
            'sales_receipt_no' => [
                'required', 'string', 'max:40',
                Rule::unique('sales_receipts', 'sales_receipt_no')
                    ->where('company_id', $companyId)
                    ->ignore($this->receipt?->id),
            ],
            'receipt_date' => ['required', 'date'],
            'deposit_to_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId), new PaymentDepositAccount($this->receipt?->deposit_to_account_id)],
            'payment_method_id' => ['nullable', 'integer', Rule::exists('payment_methods', 'id')->where('company_id', $companyId)],
            'reference' => ['nullable', 'string', 'max:100'],
            'memo' => ['nullable', 'string'],
            'prices_include_tax' => ['boolean'],
            'lines' => ['array', 'min:1'],
            'lines.*.item_id' => ['nullable', 'integer', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'lines.*.account_id' => ['required_unless:lines.*.line_type,subtotal', 'nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'lines.*.description' => ['nullable', 'string'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0'],
            'lines.*.unit_price' => ['required', 'string', new MoneyString],
            'lines.*.line_type' => ['nullable', 'string'],
            'lines.*.rate_pct' => ['nullable', 'numeric', 'between:0,100'],
            'lines.*.discount_pct' => ['nullable', 'numeric', 'between:0,100'],
            'lines.*.tax_code_id' => ['nullable', 'integer', Rule::exists('tax_codes', 'id')->where('company_id', $companyId)],
            'lines.*.secondary_tax_code_id' => ['nullable', 'integer', Rule::exists('tax_codes', 'id')->where('company_id', $companyId)],
            // Carried through from the saved line (see unshownLineFields()).
            'lines.*.service_date' => ['nullable', 'date'],
            'lines.*.class_id' => ['nullable', 'integer', Rule::exists('classifications', 'id')->where('company_id', $companyId)],
            'lines.*.location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('company_id', $companyId)],
            'lines.*.fund_id' => ['nullable', 'integer', Rule::exists('funds', 'id')->where('company_id', $companyId)],
            // Carried through from the saved line too (see ComputesSalesLines).
            ...$this->statedLineRules(),
            ...$this->exchangeRateRules(),
        ], $this->exchangeRateMessages());

        $lines = array_values($validated['lines']);
        $stated = $this->statedLineFields($lines);

        $this->receipt = app(SaveSalesReceipt::class)->handle([
            'contact_id' => $validated['contact_id'] ?: null,
            'sales_receipt_no' => $validated['sales_receipt_no'],
            'receipt_date' => $validated['receipt_date'],
            'deposit_to_account_id' => $validated['deposit_to_account_id'],
            'payment_method_id' => $validated['payment_method_id'] ?: null,
            'reference' => $validated['reference'] ?: null,
            'memo' => $validated['memo'] ?: null,
            'prices_include_tax' => (bool) $validated['prices_include_tax'],
            'fx_rate' => $this->exchangeRateForSave(),
            'lines' => array_map(fn (array $line, int $position): array => [
                'item_id' => $line['item_id'] ?? null,
                'account_id' => $line['account_id'] ?? null,
                'description' => $line['description'] ?? '',
                'quantity' => $line['quantity'],
                ...$this->salesLinePriceFields($line),
                'line_discount_pct' => ($line['discount_pct'] ?? '') !== '' ? $line['discount_pct'] : null,
                'tax_code_id' => $line['tax_code_id'] ?? null,
                'secondary_tax_code_id' => $line['secondary_tax_code_id'] ?? null,
                ...$stated[$position],
                'service_date' => ($line['service_date'] ?? '') ?: null,
                'class_id' => $line['class_id'] ?? null,
                'location_id' => $line['location_id'] ?? null,
                'fund_id' => $line['fund_id'] ?? null,
            ], $lines, array_keys($lines)),
        ], $this->receipt);

        return true;
    }

    #[Computed]
    public function customers()
    {
        $query = Contact::query()->where('is_customer', true)->where('is_active', true);

        if (trim($this->contact_query) !== '') {
            $query->where('display_name', 'like', '%'.trim($this->contact_query).'%');
        }

        return $query->orderBy('display_name')->limit(50)->get(['id', 'display_name']);
    }

    #[Computed]
    public function selectedContactName(): ?string
    {
        return $this->contact_id
            ? Contact::query()->where('id', $this->contact_id)->value('display_name')
            : null;
    }

    #[Computed]
    public function itemOptions()
    {
        return Item::query()->allowedOn(SalesDocumentKind::SalesReceipt)->with('category')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'sku', 'item_category_id'])
            ->map(fn ($i) => ['id' => $i->id, 'name' => $i->name, 'sku' => $i->sku, 'category' => $i->category?->name]);
    }

    #[Computed]
    public function accountOptions()
    {
        $lineAccountIds = collect($this->lines)->pluck('account_id')->filter()->all();

        return Account::query()
            ->where(function ($q) use ($lineAccountIds) {
                $q->where(fn ($inner) => $inner->selectableForItemAccount()->where('is_active', true));

                if ($lineAccountIds !== []) {
                    $q->orWhereIn('id', $lineAccountIds);
                }
            })
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

    #[Computed]
    public function taxCodeOptions()
    {
        return TaxCode::query()->offeredForSales(TaxCode::idsOnLines($this->lines))->orderBy('code')->get();
    }

    #[Computed]
    public function depositToOptions()
    {
        return Account::query()
            ->where(function ($q) {
                $q->where(fn ($inner) => $inner->paymentDepositAccounts()->where('is_active', true));

                if ($this->deposit_to_account_id) {
                    $q->orWhere('id', $this->deposit_to_account_id);
                }
            })
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'subtype']);
    }

    #[Computed]
    public function paymentMethodOptions()
    {
        return PaymentMethod::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
    }

    /**
     * @return array{subtotal: int, tax: int, total: int}
     */
    #[Computed]
    public function totals(): array
    {
        $sub = array_sum(array_column($this->lines, 'subtotal'));
        $tax = array_sum(array_column($this->lines, 'tax')) + array_sum(array_column($this->lines, 'secondary_tax'));

        return ['subtotal' => $sub, 'tax' => $tax, 'total' => $sub + $tax];
    }

    /**
     * Per-tax-code breakdown of the live line tax, so the footer can show each tax
     * (e.g. GST and PST) on its own row rather than one combined "Tax" total. Mirrors
     * {@see LineTaxBreakdown} but reads the unsaved component state.
     *
     * @return array<int, array{label: string, rate: float, tax_cents: int}>
     */
    #[Computed]
    public function taxBreakdown(): array
    {
        $codes = $this->taxCodeOptions->keyBy('id');
        $rows = [];

        foreach ($this->lines as $line) {
            foreach ([
                [$line['tax_code_id'] ?? null, (int) ($line['tax'] ?? 0)],
                [$line['secondary_tax_code_id'] ?? null, (int) ($line['secondary_tax'] ?? 0)],
            ] as [$id, $cents]) {
                if (! $id || $cents === 0) {
                    continue;
                }

                $code = $codes[$id] ?? null;
                $rows[$id] ??= [
                    'label' => $code?->displayName() ?? '',
                    'rate' => $code ? $code->ratePercent() : 0.0,
                    'tax_cents' => 0,
                ];
                $rows[$id]['tax_cents'] += $cents;
            }
        }

        return array_values($rows);
    }
}; ?>

<section class="w-full">
    @if ($editLockBlocked) <x-edit-lock.blocked :lock="$this->editLockView" /> @else
    <x-edit-lock.status :lock="$this->editLockView" />

    <flux:heading size="xl" level="1" class="mb-6">{{ $receipt?->id ? __('Edit sales receipt') : __('New sales receipt') }}</flux:heading>

    <form wire:submit="post" class="space-y-6">
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
            <x-contact-combo
                :label="__('Customer (optional)')"
                :placeholder="__('Search, or leave blank for a cash sale…')"
                :add-label="__('customer')"
                :options="$this->customers"
                :selected-id="$contact_id"
                :selected-name="$this->selectedContactName"
                :query="$contact_query"
                :creating="$contact_creating"
                :new-name="$new_contact_name"
                data-test="sales-receipt-customer-combo"
            />

            <flux:input wire:model="sales_receipt_no" :label="__('Sales receipt #')" required data-test="sales-receipt-no-input" />
            <flux:input type="date" wire:model.live="receipt_date" :label="__('Date')" required data-test="sales-receipt-date-input" />

            <flux:select wire:model="deposit_to_account_id" :label="__('Deposit to')" required data-test="sales-receipt-deposit-select">
                <flux:select.option value="">{{ __('— Select —') }}</flux:select.option>
                @foreach ($this->depositToOptions as $opt)
                    <flux:select.option :value="$opt->id">{{ $opt->code }} — {{ $opt->displayName() }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model="payment_method_id" :label="__('Payment method')" data-test="sales-receipt-method-select">
                <flux:select.option value="">{{ __('— Select —') }}</flux:select.option>
                @foreach ($this->paymentMethodOptions as $m)
                    <flux:select.option :value="$m->id">{{ $m->displayName() }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:input wire:model="reference" :label="__('Reference')" :placeholder="$company->jurisdiction->chequeLabel('ref')" />
        </div>

        <flux:input wire:model="memo" :label="__('Memo')" />

        <flux:checkbox wire:model.live="prices_include_tax" :label="__('Amounts include tax')" :description="__('Each price already includes its tax. The tax is taken out of each amount instead of added to it.')" data-test="prices-include-tax" />

        <div class="overflow-x-auto rounded-lg border border-border">
            <table
                class="w-full text-sm"
                x-resizable-columns="'sales-receipt-lines'"
                wire:ignore.self
                x-on:keydown.tab.capture="tabAddRow($event)"
                x-data="{
                    addRowAndFocus(next) {
                        this.$wire.addLine().then(() => {
                            this.$nextTick(() => this.$root.querySelector('[data-item-input=&quot;' + next + '&quot;], [data-line-first=&quot;' + next + '&quot;]')?.focus());
                        });
                    },
                    tabAddRow(event) {
                        if (event.shiftKey) return;
                        const row = event.target.closest('tr');
                        if (! row || ! row.parentElement) return;
                        const fields = [...row.querySelectorAll('input:not([type=hidden]), select, textarea, [data-test=&quot;line-tax&quot;]')].filter((el) => ! el.disabled && el.offsetParent !== null);
                        if (! fields.length || event.target !== fields[fields.length - 1]) return;
                        const rows = [...row.parentElement.querySelectorAll(':scope > tr')];
                        if (row !== rows[rows.length - 1]) return;
                        event.preventDefault();
                        this.addRowAndFocus(rows.length);
                    },
                }"
            >
                <thead class="hidden bg-muted lg:table-header-group">
                    <tr>
                        <th class="relative px-2 py-2 text-left w-44" data-col="item" data-col-min="120" wire:ignore.self>{{ __('Item') }}<x-col-resize-handle /></th>
                        <th class="px-2 py-2 text-left" data-col-flex>{{ __('Description') }}</th>
                        <th class="relative px-2 py-2 text-left w-64" data-col="account" data-col-min="120" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Account') }}</th>
                        <th class="relative px-2 py-2 text-right w-20" data-col="qty" data-col-min="56" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Qty') }}</th>
                        <th class="relative px-2 py-2 text-right w-28" data-col="unit-price" data-col-min="88" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Unit price') }}</th>
                        <th class="relative px-2 py-2 text-right w-20" data-col="discount" data-col-min="56" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Disc %') }}</th>
                        <th class="relative px-2 py-2 text-left w-32" data-col="tax" data-col-min="128" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Tax') }}</th>
                        <th class="relative px-2 py-2 text-right w-28" data-col="amount" data-col-min="88" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Amount') }}</th>
                        <th class="px-2 py-2 w-15"></th>
                    </tr>
                </thead>
                <tbody class="lg:divide-y lg:divide-border">
                    <x-account-combo.options key="accounts" :options="$this->accountOptions" />
                    @foreach ($lines as $i => $line)
                        @php($lineType = $line['line_type'] ?? 'standard')
                        <tr wire:key="sr-line-{{ $i }}" data-test="sales-receipt-line-row" data-line-type="{{ $lineType }}" @class(['block border-b border-border p-3 lg:table-row lg:border-0 lg:p-0', 'bg-muted/60' => $lineType === 'subtotal'])>
                            <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Item') }}</span>
                                <x-line-item-combo :index="$i" :items="$this->itemOptions" />
                            </td>
                            <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Description') }}</span>
                                <flux:input wire:model="lines.{{ $i }}.description" />
                            </td>
                            <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Account') }}</span>
                                @if (in_array($lineType, ['standard', 'discount'], true))
                                    <x-account-combo model="lines.{{ $i }}.account_id" options="accounts" data-test="sr-line-account" />
                                @endif
                                @error('lines.'.$i.'.account_id') <flux:text class="mt-1 text-xs text-red-600">{{ __('Account is required.') }}</flux:text> @enderror
                            </td>
                            <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Qty') }}</span>
                                @if ($lineType === 'standard')
                                    <flux:input wire:model.live="lines.{{ $i }}.quantity" class="lg:text-right" data-test="sr-line-qty" />
                                @endif
                            </td>
                            <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Unit price') }}</span>
                                <x-sales-line.rate :index="$i" :line="$line" test="sr-line-unit-price" />
                            </td>
                            <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Disc %') }}</span>
                                @if ($lineType === 'standard')
                                    <x-sales-line.discount :index="$i" :line="$line" test="sr-line-discount-pct" />
                                @endif
                            </td>
                            <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Tax') }}</span>
                                @php($selectedTaxIds = $line['tax_code_ids'] ?? [])
                                @if (in_array($lineType, ['standard', 'discount'], true))
                                <flux:dropdown>
                                    <flux:button variant="outline" size="sm" icon:trailing="chevron-down" class="w-full justify-between font-normal" data-test="line-tax">
                                        <span class="truncate">{{ $this->taxCodeOptions->whereIn('id', $selectedTaxIds)->map->label()->implode(', ') ?: __('Select tax') }}</span>
                                    </flux:button>
                                    <flux:menu>
                                        <flux:menu.checkbox.group wire:model.live="lines.{{ $i }}.tax_code_ids">
                                            @foreach ($this->taxCodeOptions as $opt)
                                                <flux:menu.checkbox value="{{ $opt->id }}" :disabled="count($selectedTaxIds) === 2 && ! in_array($opt->id, $selectedTaxIds)" keep-open>{{ $opt->label() }}</flux:menu.checkbox>
                                            @endforeach
                                        </flux:menu.checkbox.group>
                                    </flux:menu>
                                </flux:dropdown>
                                @endif
                            </td>
                            <td class="flex items-center justify-between px-2 py-1 font-mono lg:table-cell lg:py-2 lg:text-right" data-test="sr-line-total">
                                <span class="text-xs font-medium text-muted-foreground lg:hidden">{{ __('Amount') }}</span>
                                <x-sales-line.amount :line="$line" />
                            </td>
                            <td class="block px-2 pt-2 text-right lg:table-cell lg:p-2">
                                <flux:button variant="ghost" size="sm" icon="x-mark" type="button" tabindex="-1" wire:click="removeLine({{ $i }})">
                                    <span class="lg:hidden">{{ __('Remove line') }}</span>
                                </flux:button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="hidden bg-muted lg:table-footer-group">
                    <tr>
                        <td colspan="6" class="px-2 py-2 text-right font-medium">{{ __('Subtotal') }}</td>
                        <td class="px-2 py-2 text-right font-mono" data-test="sales-receipt-subtotal">{{ number_format($this->totals['subtotal'] / 100, 2) }}</td>
                        <td></td>
                    </tr>
                    @forelse ($this->taxBreakdown as $taxRow)
                        <tr data-test="sales-receipt-tax-row">
                            <td colspan="6" class="px-2 py-2 text-right font-medium">{{ LineTaxBreakdown::labelWithRate($taxRow['label'], $taxRow['rate']) }}</td>
                            <td class="px-2 py-2 text-right font-mono">{{ number_format($taxRow['tax_cents'] / 100, 2) }}</td>
                            <td></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-2 py-2 text-right font-medium">{{ __('Tax') }}</td>
                            <td class="px-2 py-2 text-right font-mono" data-test="sales-receipt-tax">{{ number_format($this->totals['tax'] / 100, 2) }}</td>
                            <td></td>
                        </tr>
                    @endforelse
                    <tr class="text-base">
                        <td colspan="6" class="px-2 py-2 text-right font-semibold">{{ __('Total') }}</td>
                        <td class="px-2 py-2 text-right font-mono font-semibold" data-test="sales-receipt-total">{{ number_format($this->totals['total'] / 100, 2) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>

            <div class="space-y-1 border-t border-border bg-muted px-3 py-3 text-sm lg:hidden">
                <div class="flex justify-between"><span class="font-medium">{{ __('Subtotal') }}</span><span class="font-mono">{{ number_format($this->totals['subtotal'] / 100, 2) }}</span></div>
                @forelse ($this->taxBreakdown as $taxRow)
                    <div class="flex justify-between"><span class="font-medium">{{ LineTaxBreakdown::labelWithRate($taxRow['label'], $taxRow['rate']) }}</span><span class="font-mono">{{ number_format($taxRow['tax_cents'] / 100, 2) }}</span></div>
                @empty
                    <div class="flex justify-between"><span class="font-medium">{{ __('Tax') }}</span><span class="font-mono">{{ number_format($this->totals['tax'] / 100, 2) }}</span></div>
                @endforelse
                <div class="flex justify-between text-base"><span class="font-semibold">{{ __('Total') }}</span><span class="font-mono font-semibold">{{ number_format($this->totals['total'] / 100, 2) }}</span></div>
            </div>
        </div>

        @if ($this->exchangeRateCurrency() !== null)
            <x-exchange-rate-field
                :currency="$this->exchangeRateCurrency()"
                :home="$company->currency_code"
                :rate="$fx_rate"
                :amount-cents="$this->totals['total']"
                :on-file="$fxRateOnFile"
                :fixed="$fxRateFixed"
                :help="__('Filled in with the rate on file for the date. Type another rate to use it on this transaction only; the rates in Settings stay as they are.')"
            />
        @endif

        @error('lines') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
        <x-sales-line.stated-tax-errors />

        <div class="flex items-center justify-between">
            <flux:button variant="filled" type="button" icon="plus" wire:click="addLine">{{ __('Add line') }}</flux:button>

            <div class="flex gap-2">
                @if ($receipt?->journal_entry_id)
                    <flux:button variant="primary" type="submit" data-test="post-sales-receipt-button">{{ __('Save changes') }}</flux:button>
                @else
                    <flux:button variant="filled" type="button" wire:click="saveDraft" data-test="save-sales-receipt-draft-button">{{ __('Save draft') }}</flux:button>
                    <flux:button variant="primary" type="submit" data-test="post-sales-receipt-button">{{ __('Save & post') }}</flux:button>
                @endif
            </div>
        </div>
    </form>

    <x-period-lock-override :company="$company" :message="$periodLockMessage" />
    @endif
</section>
