<?php

use App\Actions\Sales\SaveEstimate;
use App\Enums\AccountType;
use App\Enums\EstimateStatus;
use App\Enums\PermissionAction;
use App\Enums\SalesDocumentKind;
use App\Livewire\Attributes\Requires;
use App\Livewire\Concerns\ComputesSalesLines;
use App\Livewire\Concerns\GuardsEditLockedForm;
use App\Models\Account;
use App\Models\Classification;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\InvoiceSetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\PaymentTerm;
use App\Models\TaxCode;
use App\Rules\MoneyString;
use App\Services\Posting\DocumentNumberGenerator;
use App\Support\Money;
use App\Support\Quantity;
use App\Support\Tax\LineTaxBreakdown;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Estimate')] class extends Component
{
    use ComputesSalesLines;
    use GuardsEditLockedForm;

    public Company $company;

    public ?Estimate $estimate = null;

    public ?int $contact_id = null;

    public string $contact_query = '';

    public bool $contact_creating = false;

    public string $new_contact_name = '';

    public string $estimate_no = '';

    public string $estimate_date = '';

    public string $expires_on = '';

    public ?int $terms_id = null;

    public ?int $sales_rep_id = null;

    public string $customer_po = '';

    public string $contract_contact = '';

    public string $memo = '';

    public string $customer_message = '';

    /**
     * @var array<int, array{
     *     item_id: ?int,
     *     account_id: ?int,
     *     description: string,
     *     service_date: string,
     *     quantity: string,
     *     unit_price: string,
     *     discount_pct: string,
     *     tax_code_id: ?int,
     *     class_id: ?int,
     *     location_id: ?int,
     *     subtotal: int,
     *     tax: int,
     *     total: int
     * }>
     */
    public array $lines = [];

    /**
     * Which optional header fields and line columns are shown on this form,
     * read from and saved to the per-company InvoiceSetting that invoices and
     * credit memos use, which also decides what the PDF prints.
     *
     * @var array<string, bool>
     */
    public array $fieldVisibility = [];

    /**
     * The toggleable fields, keyed by the property name used in $fieldVisibility,
     * mapped to the InvoiceSetting column that persists them.
     *
     * @var array<string, string>
     */
    protected const VISIBILITY_MAP = [
        'terms' => 'show_terms',
        'sales_rep' => 'show_sales_rep',
        'customer_po' => 'show_customer_po',
        'contract_contact' => 'show_contract_contact',
        'memo' => 'show_memo',
        'customer_message' => 'show_customer_message',
        'item_column' => 'show_item_column',
        'qty_column' => 'show_qty_column',
        'tax_column' => 'show_tax_column',
        'service_date_column' => 'show_service_date_column',
        'account_column' => 'show_account_column',
        'discount_column' => 'show_discount_column',
        'class_column' => 'show_class_column',
        'location_column' => 'show_location_column',
    ];

    protected function editLockRecord(): ?Model
    {
        return $this->estimate;
    }

    public function mount(Company $company, ?Estimate $estimate = null): void
    {
        $this->company = $company;
        $this->loadFieldVisibility();

        if ($estimate && $estimate->exists) {
            abort_if($estimate->status === EstimateStatus::Converted, 403, 'Converted estimates cannot be edited.');

            $this->estimate = $estimate->load('lines');
            $this->contact_id = $estimate->contact_id;
            $this->estimate_no = $estimate->estimate_no;
            $this->estimate_date = $estimate->estimate_date->toDateString();
            $this->expires_on = $estimate->expires_on?->toDateString() ?? '';
            $this->terms_id = $estimate->terms_id;
            $this->sales_rep_id = $estimate->sales_rep_id;
            $this->customer_po = $estimate->customer_po ?? '';
            $this->contract_contact = $estimate->contract_contact ?? '';
            $this->memo = $estimate->memo ?? '';
            $this->customer_message = $estimate->customer_message ?? '';

            $this->lines = $estimate->lines->map(fn ($l) => [
                'item_id' => $l->item_id,
                'account_id' => $l->account_id,
                'description' => $l->description ?? '',
                'service_date' => $l->service_date?->toDateString() ?? '',
                'quantity' => Quantity::format($l->quantity),
                'unit_price' => Money::fromCents((int) $l->unit_price_cents)->toDecimalString(),
                'discount_pct' => $l->line_discount_pct !== null ? rtrim(rtrim((string) $l->line_discount_pct, '0'), '.') : '',
                'tax_code_id' => $l->tax_code_id,
                'secondary_tax_code_id' => $l->secondary_tax_code_id,
                'tax_code_ids' => array_values(array_filter([$l->tax_code_id, $l->secondary_tax_code_id])),
                'class_id' => $l->class_id,
                'location_id' => $l->location_id,
                'subtotal' => (int) $l->line_subtotal_cents,
                'tax' => (int) $l->line_tax_cents,
                'secondary_tax' => (int) $l->secondary_tax_cents,
                'total' => (int) $l->line_total_cents,
                ...$this->specialLineState($l),
            ])->all();
            $this->fillSalesLineAmounts();
        } else {
            $this->estimate_date = $this->company->currentDateTime()->toDateString();
            $this->expires_on = $this->company->currentDateTime()->addDays(30)->toDateString();
            $this->estimate_no = app(DocumentNumberGenerator::class)->next($company, Estimate::class, 'estimate_no', 'EST');
            $this->lines = [$this->emptyLine()];
        }
    }

    protected function loadFieldVisibility(): void
    {
        $settings = $this->company->invoiceSettingsOrNew();

        foreach (self::VISIBILITY_MAP as $key => $column) {
            $this->fieldVisibility[$key] = (bool) $settings->{$column};
        }
    }

    /**
     * Persist a toggle change immediately so the layout sticks for the company.
     */
    public function updatedFieldVisibility(): void
    {
        $payload = [];

        foreach (self::VISIBILITY_MAP as $key => $column) {
            $payload[$column] = (bool) ($this->fieldVisibility[$key] ?? true);
        }

        InvoiceSetting::updateOrCreate(['company_id' => $this->company->id], $payload);
    }

    /**
     * @return array{item_id: ?int, account_id: ?int, description: string, service_date: string, quantity: string, unit_price: string, discount_pct: string, tax_code_id: ?int, class_id: ?int, location_id: ?int, subtotal: int, tax: int, total: int}
     */
    protected function emptyLine(): array
    {
        return [
            'item_id' => null,
            'account_id' => null,
            'description' => '',
            'service_date' => '',
            'quantity' => '1',
            'unit_price' => '0.00',
            'discount_pct' => '',
            'tax_code_id' => null,
            'secondary_tax_code_id' => null,
            'tax_code_ids' => [],
            'class_id' => null,
            'location_id' => null,
            'subtotal' => 0,
            'tax' => 0,
            'secondary_tax' => 0,
            'total' => 0,
            ...$this->specialLineDefaults(),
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

    /**
     * Triggered when an item is picked — prefill the line.
     */
    public function updatedLines(mixed $value, ?string $key = null): void
    {
        // Livewire passes a null key when the whole `lines` array is updated
        // (a top-level, dot-less path) rather than a single nested field.
        if ($key === null) {
            return;
        }

        if (! str_ends_with($key, '.item_id')) {
            if ($this->handleSalesLineUpdate($key)) {
                return;
            }

            $i = (int) explode('.', $key)[0];

            // The tax picker is a multi-select bound to tax_code_ids; fan the
            // (max two) chosen codes back out to the primary/secondary columns
            // that drive calculation and posting.
            if (str_ends_with($key, '.tax_code_ids')) {
                $ids = array_slice(array_values(array_unique(array_filter(
                    array_map('intval', (array) $this->lines[$i]['tax_code_ids'])
                ))), 0, 2);
                $this->lines[$i]['tax_code_id'] = $ids[0] ?? null;
                $this->lines[$i]['secondary_tax_code_id'] = $ids[1] ?? null;
            }

            // Picking an account fills a blank tax code from the account's
            // defaults (up to two, e.g. GST and QST) — never overwriting one
            // already on the line, so item and contact defaults keep their
            // existing precedence.
            if (str_ends_with($key, '.account_id') && $value && empty($this->lines[$i]['tax_code_id'])) {
                [$this->lines[$i]['tax_code_id'], $this->lines[$i]['secondary_tax_code_id']] = TaxCode::accountDefaultsForSales($value);
            }

            $this->recalcLine($i);

            return;
        }

        $i = (int) explode('.', $key)[0];
        $itemId = $value;

        if ($itemId) {
            $item = Item::find($itemId);

            if ($this->applySpecialSalesItem($i, $item)) {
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

    public function selectContact(int $id): void
    {
        $this->contact_id = $id;
        $this->contact_creating = false;
        $this->new_contact_name = '';
        $this->contact_query = '';
        $this->resetErrorBag(['contact_id', 'new_contact_name']);

        $this->applyContactDefaults();
    }

    public function startNewContact(): void
    {
        $this->new_contact_name = trim($this->contact_query);
        $this->contact_creating = true;
        $this->contact_id = null;
        $this->contact_query = '';
        $this->resetErrorBag(['contact_id', 'new_contact_name']);
    }

    public function clearContact(): void
    {
        $this->contact_id = null;
        $this->contact_creating = false;
        $this->new_contact_name = '';
        $this->contact_query = '';
        $this->resetErrorBag(['contact_id', 'new_contact_name']);
    }

    protected function applyContactDefaults(): void
    {
        if (! $this->contact_id) {
            return;
        }

        $contact = Contact::find($this->contact_id);

        if ($contact?->default_terms_id) {
            $this->terms_id = $contact->default_terms_id;
        }

        $defaultTaxCodeId = TaxCode::defaultForSales($contact?->default_tax_code_id);

        if ($defaultTaxCodeId !== null) {
            foreach ($this->lines as $i => $line) {
                if (! $line['tax_code_id']) {
                    $this->lines[$i]['tax_code_id'] = $defaultTaxCodeId;
                    $this->recalcLine($i);
                }
            }
        }
    }

    public function save(): void
    {
        $this->persist();

        $this->redirectRoute('estimates.show', ['company' => $this->company->slug, 'estimate' => $this->estimate->id], navigate: true);
    }

    /**
     * Save, then open the estimate with its send dialog showing. Nothing is
     * emailed until Send is clicked there.
     */
    #[Requires(null, PermissionAction::Print)]
    public function saveAndSend(): void
    {
        $this->persist();

        session()->flash('send_estimate', $this->estimate->id);

        $this->redirectRoute('estimates.show', ['company' => $this->company->slug, 'estimate' => $this->estimate->id], navigate: true);
    }

    /**
     * With the Account column hidden nobody can pick one, so a line without an
     * account takes the default sales account in invoice settings, or else the
     * first income account, as on an invoice.
     */
    protected function codeLinesWithoutAccount(): void
    {
        if (($this->fieldVisibility['account_column'] ?? true)
            || ! collect($this->lines)->contains(fn (array $line): bool => empty($line['account_id']) && ($line['line_type'] ?? 'standard') !== 'subtotal')) {
            return;
        }

        $default = $this->company->invoiceSettingsOrNew()->activeDefaultSalesAccountId()
            ?? Account::query()
                ->selectableForItemAccount()
                ->where('type', AccountType::Income->value)
                ->where('is_active', true)
                ->orderBy('code')
                ->value('id');

        // A Subtotal has no account, and a Discount's comes from its item.
        foreach ($this->lines as $i => $line) {
            if (empty($line['account_id']) && ($line['line_type'] ?? 'standard') === 'standard') {
                $this->lines[$i]['account_id'] = $default;
            }
        }

        if (collect($this->lines)->contains(fn (array $line): bool => empty($line['account_id']) && ($line['line_type'] ?? 'standard') !== 'subtotal')) {
            throw ValidationException::withMessages([
                'lines' => __('Set a default sales account in invoice settings, or show the Account column to code each line.'),
            ]);
        }
    }

    protected function persist(): void
    {
        $companyId = $this->company->id;

        if ($this->contact_creating) {
            $name = trim($this->new_contact_name);

            $this->validate(
                ['new_contact_name' => ['required', 'string', 'max:255']],
                attributes: ['new_contact_name' => __('customer name')],
            );

            $contact = Contact::create([
                'display_name' => $name,
                'is_customer' => true,
                'is_active' => true,
            ]);

            $this->contact_id = $contact->id;
            $this->contact_creating = false;
            $this->new_contact_name = '';
            $this->applyContactDefaults();
        }

        $this->codeLinesWithoutAccount();

        $validated = $this->validate([
            'contact_id' => ['required', 'integer', Rule::exists('contacts', 'id')->where('company_id', $companyId)->where('is_customer', true)],
            'estimate_no' => [
                'required', 'string', 'max:40',
                Rule::unique('estimates', 'estimate_no')
                    ->where('company_id', $companyId)
                    ->ignore($this->estimate?->id),
            ],
            'estimate_date' => ['required', 'date'],
            'expires_on' => ['nullable', 'date'],
            'terms_id' => ['nullable', 'integer', Rule::exists('payment_terms', 'id')->where('company_id', $companyId)],
            'sales_rep_id' => ['nullable', 'integer', Rule::exists('contacts', 'id')->where('company_id', $companyId)->where('is_employee', true)],
            'customer_po' => ['nullable', 'string', 'max:100'],
            'contract_contact' => ['nullable', 'string', 'max:100'],
            'memo' => ['nullable', 'string'],
            'customer_message' => ['nullable', 'string'],
            'lines' => ['array', 'min:1'],
            'lines.*.item_id' => ['nullable', 'integer', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'lines.*.account_id' => ['required_unless:lines.*.line_type,subtotal', 'nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'lines.*.description' => ['nullable', 'string'],
            'lines.*.service_date' => ['nullable', 'date'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0'],
            'lines.*.unit_price' => ['required', 'string', new MoneyString],
            'lines.*.line_type' => ['nullable', 'string'],
            'lines.*.rate_pct' => ['nullable', 'numeric', 'between:0,100'],
            'lines.*.discount_pct' => ['nullable', 'numeric', 'between:0,100'],
            'lines.*.tax_code_id' => ['nullable', 'integer', Rule::exists('tax_codes', 'id')->where('company_id', $companyId)],
            'lines.*.secondary_tax_code_id' => ['nullable', 'integer', Rule::exists('tax_codes', 'id')->where('company_id', $companyId)],
            'lines.*.class_id' => ['nullable', 'integer', Rule::exists('classifications', 'id')->where('company_id', $companyId)],
            'lines.*.location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('company_id', $companyId)],
        ]);

        $this->estimate = app(SaveEstimate::class)->handle([
            'contact_id' => $validated['contact_id'],
            'sales_rep_id' => $validated['sales_rep_id'] ?: null,
            'estimate_no' => $validated['estimate_no'],
            'estimate_date' => $validated['estimate_date'],
            'expires_on' => $validated['expires_on'] ?: null,
            'customer_po' => $validated['customer_po'] ?: null,
            'contract_contact' => filled($validated['contract_contact']) ? trim($validated['contract_contact']) : null,
            'terms_id' => $validated['terms_id'] ?: null,
            'memo' => $validated['memo'] ?: null,
            'customer_message' => $validated['customer_message'] ?: null,
            'lines' => array_map(fn (array $line): array => [
                'item_id' => $line['item_id'] ?? null,
                'account_id' => $line['account_id'] ?? null,
                'description' => $line['description'] ?? '',
                'service_date' => ($line['service_date'] ?? '') ?: null,
                'quantity' => $line['quantity'],
                ...$this->salesLinePriceFields($line),
                'line_discount_pct' => ($line['discount_pct'] ?? '') !== '' ? $line['discount_pct'] : null,
                'tax_code_id' => $line['tax_code_id'] ?? null,
                'secondary_tax_code_id' => $line['secondary_tax_code_id'] ?? null,
                'class_id' => $line['class_id'] ?? null,
                'location_id' => $line['location_id'] ?? null,
            ], $validated['lines']),
        ], $this->estimate);

        Flux::toast(variant: 'success', text: __('Estimate saved.'));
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
    public function termsOptions()
    {
        return PaymentTerm::query()->where('is_active', true)->orderBy('days')->get();
    }

    #[Computed]
    public function salesRepOptions()
    {
        return Contact::query()
            ->where('is_employee', true)
            ->where('is_active', true)
            ->orderBy('display_name')
            ->get(['id', 'display_name']);
    }

    #[Computed]
    public function itemOptions()
    {
        return Item::query()->allowedOn(SalesDocumentKind::Estimate)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'sku']);
    }

    #[Computed]
    public function accountOptions()
    {
        // Keep any account already coded on a line visible, even if it has
        // since been deactivated, so editing never silently drops a selection.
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
    public function classificationOptions()
    {
        return Classification::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
    }

    #[Computed]
    public function locationOptions()
    {
        return Location::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
    }

    #[Computed]
    public function tracksClasses(): bool
    {
        return (bool) $this->company->features_classes;
    }

    #[Computed]
    public function tracksLocations(): bool
    {
        return (bool) $this->company->features_locations;
    }

    /**
     * Sales reps are drawn from employee contacts, which only exist when the
     * Employees feature is enabled. With it off there is no way to manage reps,
     * so the field is hidden rather than left dangling empty.
     */
    #[Computed]
    public function tracksSalesReps(): bool
    {
        return (bool) $this->company->features_employees;
    }

    /**
     * A dimension column renders only when the company tracks it AND it isn't
     * hidden from the Fields menu.
     */
    #[Computed]
    public function showClassColumn(): bool
    {
        return $this->tracksClasses && ($this->fieldVisibility['class_column'] ?? true);
    }

    #[Computed]
    public function showLocationColumn(): bool
    {
        return $this->tracksLocations && ($this->fieldVisibility['location_column'] ?? true);
    }

    /**
     * Columns spanned by the totals labels in the footer: every line column
     * except Amount and the remove button. Description and Unit price are
     * always shown.
     */
    #[Computed]
    public function lineLeadingColspan(): int
    {
        return 2
            + (int) ($this->fieldVisibility['item_column'] ?? true)
            + (int) ($this->fieldVisibility['service_date_column'] ?? true)
            + (int) ($this->fieldVisibility['account_column'] ?? true)
            + (int) ($this->fieldVisibility['qty_column'] ?? true)
            + (int) ($this->fieldVisibility['discount_column'] ?? true)
            + (int) ($this->fieldVisibility['tax_column'] ?? true)
            + (int) $this->showClassColumn
            + (int) $this->showLocationColumn;
    }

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

    <div class="mb-6 flex items-start justify-between gap-4">
        <flux:heading size="xl" level="1">{{ $estimate?->id ? __('Edit estimate') : __('New estimate') }}</flux:heading>

        <flux:dropdown align="end" data-test="estimate-field-settings">
            <flux:button variant="ghost" size="sm" icon="adjustments-horizontal" icon:trailing="chevron-down">{{ __('Fields') }}</flux:button>

            <flux:menu>
                <flux:menu.group :heading="__('Header fields')">
                    <flux:menu.checkbox wire:model.live="fieldVisibility.terms" keep-open>{{ __('Terms') }}</flux:menu.checkbox>
                    @if ($this->tracksSalesReps)
                        <flux:menu.checkbox wire:model.live="fieldVisibility.sales_rep" keep-open>{{ __('Sales rep') }}</flux:menu.checkbox>
                    @endif
                    <flux:menu.checkbox wire:model.live="fieldVisibility.customer_po" keep-open>{{ __('Customer PO #') }}</flux:menu.checkbox>
                    <flux:menu.checkbox wire:model.live="fieldVisibility.contract_contact" keep-open>{{ __('Contract signed with') }}</flux:menu.checkbox>
                    <flux:menu.checkbox wire:model.live="fieldVisibility.memo" keep-open>{{ __('Memo') }}</flux:menu.checkbox>
                    <flux:menu.checkbox wire:model.live="fieldVisibility.customer_message" keep-open>{{ __('Customer message') }}</flux:menu.checkbox>
                </flux:menu.group>

                <flux:menu.separator />

                <flux:menu.group :heading="__('Line columns')">
                    <flux:menu.checkbox wire:model.live="fieldVisibility.item_column" keep-open>{{ __('Item') }}</flux:menu.checkbox>
                    <flux:menu.checkbox wire:model.live="fieldVisibility.qty_column" keep-open>{{ __('Qty') }}</flux:menu.checkbox>
                    <flux:menu.checkbox wire:model.live="fieldVisibility.service_date_column" keep-open>{{ __('Service date') }}</flux:menu.checkbox>
                    <flux:menu.checkbox wire:model.live="fieldVisibility.discount_column" keep-open>{{ __('Discount') }}</flux:menu.checkbox>
                    <flux:menu.checkbox wire:model.live="fieldVisibility.tax_column" keep-open>{{ __('Tax') }}</flux:menu.checkbox>
                    <flux:menu.checkbox wire:model.live="fieldVisibility.account_column" keep-open>{{ __('Account') }}</flux:menu.checkbox>
                    @if ($this->tracksClasses)
                        <flux:menu.checkbox wire:model.live="fieldVisibility.class_column" keep-open>{{ __('Class') }}</flux:menu.checkbox>
                    @endif
                    @if ($this->tracksLocations)
                        <flux:menu.checkbox wire:model.live="fieldVisibility.location_column" keep-open>{{ __('Location') }}</flux:menu.checkbox>
                    @endif
                </flux:menu.group>
            </flux:menu>
        </flux:dropdown>
    </div>

    <form wire:submit="save" class="space-y-6">
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
            <x-contact-combo
                :label="__('Customer')"
                :placeholder="__('Search or type to add a new customer…')"
                :add-label="__('customer')"
                :options="$this->customers"
                :selected-id="$contact_id"
                :selected-name="$this->selectedContactName"
                :query="$contact_query"
                :creating="$contact_creating"
                :new-name="$new_contact_name"
                data-test="estimate-customer-combo"
            />

            <flux:input wire:model="estimate_no" :label="__('Estimate #')" required data-test="estimate-no-input" />
            <flux:input type="date" wire:model="estimate_date" :label="__('Date')" required data-test="estimate-date-input" />
            <flux:input type="date" wire:model="expires_on" :label="__('Expires on')" data-test="estimate-expires-input" />

            @if ($fieldVisibility['terms'])
                <flux:select wire:model="terms_id" :label="__('Terms')">
                    <flux:select.option value="">{{ __('— None —') }}</flux:select.option>
                    @foreach ($this->termsOptions as $t)
                        <flux:select.option :value="$t->id">{{ $t->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif

            @if ($this->tracksSalesReps && $fieldVisibility['sales_rep'])
                <flux:select wire:model="sales_rep_id" :label="__('Sales rep')" data-test="estimate-sales-rep">
                    <flux:select.option value="">{{ __('— None —') }}</flux:select.option>
                    @foreach ($this->salesRepOptions as $rep)
                        <flux:select.option :value="$rep->id">{{ $rep->display_name }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif

            @if ($fieldVisibility['customer_po'])
                <flux:input wire:model="customer_po" :label="__('Customer PO #')" data-test="estimate-customer-po" />
            @endif
            {{-- Also shown whenever the estimate already has one, so it is never
                 printed without being seen (as on an invoice). --}}
            @if ($fieldVisibility['contract_contact'] || filled($contract_contact))
                <flux:input wire:model="contract_contact" :label="__('Contract signed with')" maxlength="100" data-test="estimate-contract-contact" />
            @endif
        </div>

        @if ($fieldVisibility['memo'])
            <flux:input wire:model="memo" :label="__('Memo')" />
        @endif
        @if ($fieldVisibility['customer_message'])
            <flux:textarea wire:model="customer_message" :label="__('Customer message')" :description="__('Shown to the customer on the printed estimate.')" rows="2" />
        @endif

        <div class="overflow-x-auto rounded-lg border border-border">
            <table
                class="w-full text-sm"
                x-resizable-columns="'estimate-lines'"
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
                        @if ($fieldVisibility['item_column'])
                            <th class="relative px-2 py-2 text-left w-44" data-col="item" data-col-min="120" wire:ignore.self>{{ __('Item') }}<x-col-resize-handle /></th>
                        @endif
                        <th class="px-2 py-2 text-left" data-col-flex>{{ __('Description') }}</th>
                        @if ($fieldVisibility['service_date_column'])
                            <th class="relative px-2 py-2 text-left w-36" data-col="service-date" data-col-min="128" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Service date') }}</th>
                        @endif
                        @if ($fieldVisibility['account_column'])
                            <th class="relative px-2 py-2 text-left w-64" data-col="account" data-col-min="120" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Account') }}</th>
                        @endif
                        @if ($fieldVisibility['qty_column'])
                            <th class="relative px-2 py-2 text-right w-20" data-col="qty" data-col-min="56" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Qty') }}</th>
                        @endif
                        <th class="relative px-2 py-2 text-right w-28" data-col="unit-price" data-col-min="88" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Unit price') }}</th>
                        @if ($fieldVisibility['discount_column'])
                            <th class="relative px-2 py-2 text-right w-20" data-col="discount" data-col-min="56" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Disc %') }}</th>
                        @endif
                        @if ($fieldVisibility['tax_column'])
                            <th class="relative px-2 py-2 text-left w-32" data-col="tax" data-col-min="128" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Tax') }}</th>
                        @endif
                        @if ($this->showClassColumn)
                            <th class="relative px-2 py-2 text-left w-32" data-col="class" data-col-min="80" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Class') }}</th>
                        @endif
                        @if ($this->showLocationColumn)
                            <th class="relative px-2 py-2 text-left w-32" data-col="location" data-col-min="80" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Location') }}</th>
                        @endif
                        <th class="relative px-2 py-2 text-right w-28" data-col="amount" data-col-min="88" wire:ignore.self><x-col-resize-handle edge="start" />{{ __('Amount') }}</th>
                        <th class="px-2 py-2 w-15"></th>
                    </tr>
                </thead>
                <tbody class="lg:divide-y lg:divide-border">
                    @if ($fieldVisibility['account_column'])
                        <x-account-combo.options key="accounts" :options="$this->accountOptions" />
                    @endif
                    @foreach ($lines as $i => $line)
                        @php($lineType = $line['line_type'] ?? 'standard')
                        <tr wire:key="line-{{ $i }}" data-test="estimate-line-row" data-line-type="{{ $lineType }}" @class(['block border-b border-border p-3 lg:table-row lg:border-0 lg:p-0', 'bg-muted/60' => $lineType === 'subtotal'])>
                            @if ($fieldVisibility['item_column'])
                                <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                    <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Item') }}</span>
                                    <x-line-item-combo :index="$i" :items="$this->itemOptions" />
                                </td>
                            @endif
                            <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Description') }}</span>
                                <flux:input wire:model="lines.{{ $i }}.description" />
                            </td>
                            @if ($fieldVisibility['service_date_column'])
                                <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                    <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Service date') }}</span>
                                    <flux:input type="date" wire:model="lines.{{ $i }}.service_date" data-test="line-service-date" />
                                </td>
                            @endif
                            @if ($fieldVisibility['account_column'])
                                <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                    <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Account') }}</span>
                                    @if (in_array($lineType, ['standard', 'discount'], true))
                                        <x-account-combo model="lines.{{ $i }}.account_id" options="accounts" data-test="line-account" />
                                    @endif
                                </td>
                            @endif
                            @if ($fieldVisibility['qty_column'])
                                <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                    <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Qty') }}</span>
                                    @if ($lineType === 'standard')
                                        <flux:input wire:model.live="lines.{{ $i }}.quantity" class="lg:text-right" data-test="line-qty" />
                                    @endif
                                </td>
                            @endif
                            <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Unit price') }}</span>
                                <x-sales-line.rate :index="$i" :line="$line" test="line-unit-price" />
                            </td>
                            @if ($fieldVisibility['discount_column'])
                                <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                    <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Disc %') }}</span>
                                    @if ($lineType === 'standard')
                                        <flux:input wire:model.live="lines.{{ $i }}.discount_pct" class="lg:text-right" placeholder="0" data-test="line-discount-pct" />
                                    @endif
                                </td>
                            @endif
                            @if ($fieldVisibility['tax_column'])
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
                            @endif
                            @if ($this->showClassColumn)
                                <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                    <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Class') }}</span>
                                    <flux:select wire:model="lines.{{ $i }}.class_id" data-test="line-class">
                                        <flux:select.option value="">{{ __('—') }}</flux:select.option>
                                        @foreach ($this->classificationOptions as $opt)
                                            <flux:select.option :value="$opt->id">{{ $opt->name }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                </td>
                            @endif
                            @if ($this->showLocationColumn)
                                <td class="block px-2 py-1 lg:table-cell lg:py-2">
                                    <span class="mb-1 block text-xs font-medium text-muted-foreground lg:hidden">{{ __('Location') }}</span>
                                    <flux:select wire:model="lines.{{ $i }}.location_id" data-test="line-location">
                                        <flux:select.option value="">{{ __('—') }}</flux:select.option>
                                        @foreach ($this->locationOptions as $opt)
                                            <flux:select.option :value="$opt->id">{{ $opt->name }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                </td>
                            @endif
                            <td class="flex items-center justify-between px-2 py-1 font-mono lg:table-cell lg:py-2 lg:text-right" data-test="line-total">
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
                        <td colspan="{{ $this->lineLeadingColspan }}" class="px-2 py-2 text-right font-medium">{{ __('Subtotal') }}</td>
                        <td class="px-2 py-2 text-right font-mono" data-test="estimate-subtotal">{{ number_format($this->totals['subtotal'] / 100, 2) }}</td>
                        <td></td>
                    </tr>
                    @forelse ($this->taxBreakdown as $taxRow)
                        <tr data-test="estimate-tax-row">
                            <td colspan="{{ $this->lineLeadingColspan }}" class="px-2 py-2 text-right font-medium">{{ LineTaxBreakdown::labelWithRate($taxRow['label'], $taxRow['rate']) }}</td>
                            <td class="px-2 py-2 text-right font-mono">{{ number_format($taxRow['tax_cents'] / 100, 2) }}</td>
                            <td></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $this->lineLeadingColspan }}" class="px-2 py-2 text-right font-medium">{{ __('Tax') }}</td>
                            <td class="px-2 py-2 text-right font-mono" data-test="estimate-tax">{{ number_format($this->totals['tax'] / 100, 2) }}</td>
                            <td></td>
                        </tr>
                    @endforelse
                    <tr class="text-base">
                        <td colspan="{{ $this->lineLeadingColspan }}" class="px-2 py-2 text-right font-semibold">{{ __('Total') }}</td>
                        <td class="px-2 py-2 text-right font-mono font-semibold" data-test="estimate-total">{{ number_format($this->totals['total'] / 100, 2) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>

            {{-- Mobile totals (tfoot is desktop-only) --}}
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

        @error('lines') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror

        <div class="flex items-center justify-between">
            <flux:button variant="filled" type="button" icon="plus" wire:click="addLine">{{ __('Add line') }}</flux:button>

            <div class="flex flex-wrap justify-end gap-2">
                @callable($this, 'saveAndSend')
                <flux:button variant="filled" type="button" icon="paper-airplane" wire:click="saveAndSend" data-test="save-and-send-estimate-button">{{ __('Save & send') }}</flux:button>
                @endcallable
                <flux:button variant="primary" type="submit" data-test="save-estimate-button">{{ __('Save estimate') }}</flux:button>
            </div>
        </div>
    </form>
    @endif
</section>
