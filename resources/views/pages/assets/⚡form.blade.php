<?php

use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\AssetStatus;
use App\Livewire\Concerns\GuardsEditLockedForm;
use App\Livewire\NumberedDocumentForm;
use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\Bill;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Rules\MoneyString;
use App\Services\Assets\AssetSourcePrefiller;
use App\Services\Assets\DepreciationGenerator;
use App\Services\Posting\DocumentNumberGenerator;
use App\Support\Money;
use App\Support\Text\RecordLabel;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;

new #[Title('Asset')] class extends NumberedDocumentForm {
    use GuardsEditLockedForm;

    public Company $company;

    public ?Asset $asset = null;

    public string $asset_no = '';

    public string $name = '';

    public string $description = '';

    public ?int $asset_category_id = null;

    public ?int $asset_account_id = null;

    public ?int $accumulated_depreciation_account_id = null;

    public ?int $depreciation_expense_account_id = null;

    public string $serial_number = '';

    public string $location = '';

    public string $acquired_date = '';

    public string $in_service_date = '';

    public string $cost = '0.00';

    public string $salvage_value = '0.00';

    /** Depreciation already in the books before the asset was registered. */
    public string $prior_depreciation = '0.00';

    public ?int $useful_life_months = null;

    public bool $auto_depreciate = false;

    public string $status = 'in-service';

    public string $disposed_at = '';

    public string $disposal_notes = '';

    public string $notes = '';

    public bool $is_active = true;

    /** The transaction the asset was created from; set server-side only. */
    #[Locked]
    public ?string $source_type = null;

    #[Locked]
    public ?int $source_id = null;

    /** "Bill BILL-000012": the document this asset was bought on. */
    protected function sourceLabel(): string
    {
        $source = match ($this->source_type) {
            Bill::class => Bill::query()->find($this->source_id),
            Cheque::class => Cheque::query()->find($this->source_id),
            JournalEntry::class => JournalEntry::query()->find($this->source_id),
            default => null,
        };

        return RecordLabel::for((string) $this->source_type, $source, $this->company);
    }

    protected function editLockRecord(): ?Model
    {
        return $this->asset;
    }

    protected function numberedDocument(): array
    {
        return ['asset_no', Asset::class, $this->asset];
    }

    public function mount(Company $company, ?Asset $asset = null): void
    {
        $this->company = $company;

        if ($asset && $asset->exists) {
            $this->asset = $asset;
            $this->asset_no = $asset->asset_no;
            $this->name = $asset->name;
            $this->description = $asset->description ?? '';
            $this->asset_category_id = $asset->asset_category_id;
            $this->asset_account_id = $asset->asset_account_id;
            $this->accumulated_depreciation_account_id = $asset->accumulated_depreciation_account_id;
            $this->depreciation_expense_account_id = $asset->depreciation_expense_account_id;
            $this->serial_number = $asset->serial_number ?? '';
            $this->location = $asset->location ?? '';
            $this->acquired_date = $asset->acquired_date->toDateString();
            $this->in_service_date = $asset->in_service_date?->toDateString() ?? '';
            $this->cost = Money::fromCents((int) $asset->cost_cents)->toDecimalString();
            $this->salvage_value = Money::fromCents((int) $asset->salvage_value_cents)->toDecimalString();
            $this->prior_depreciation = Money::fromCents((int) $asset->prior_depreciation_cents)->toDecimalString();
            $this->useful_life_months = $asset->useful_life_months;
            $this->auto_depreciate = (bool) $asset->auto_depreciate;
            $this->status = $asset->status->value;
            $this->disposed_at = $asset->disposed_at?->toDateString() ?? '';
            $this->disposal_notes = $asset->disposal_notes ?? '';
            $this->notes = $asset->notes ?? '';
            $this->is_active = (bool) $asset->is_active;
            $this->source_type = $asset->source_type;
            $this->source_id = $asset->source_id;

            return;
        }

        $this->suggestNumber(app(DocumentNumberGenerator::class)->next($company, Asset::class, 'asset_no', 'AST'));
        $this->acquired_date = $this->company->currentDateTime()->toDateString();

        $sourceType = request()->query('source_type');
        $sourceId = (int) request()->query('source_id');

        if ($sourceType && $sourceId) {
            $prefilled = app(AssetSourcePrefiller::class)->resolve($company, $sourceType, $sourceId);

            if ($prefilled) {
                $this->name = $prefilled['name'] ?? '';
                $this->description = $prefilled['description'] ?? '';
                $this->asset_account_id = $prefilled['asset_account_id'] ?? null;
                $this->acquired_date = $prefilled['acquired_date'] ?? $this->acquired_date;
                $this->cost = Money::fromCents((int) ($prefilled['cost_cents'] ?? 0))->toDecimalString();
                $this->source_type = $prefilled['source_type'];
                $this->source_id = $prefilled['source_id'];
            }
        }
    }

    public function updatedAssetCategoryId(?int $value): void
    {
        if (! $value) {
            return;
        }

        $category = AssetCategory::find($value);

        if (! $category) {
            return;
        }

        if ($category->default_asset_account_id && ! $this->asset_account_id) {
            $this->asset_account_id = $category->default_asset_account_id;
        }

        if ($category->default_accumulated_depreciation_account_id && ! $this->accumulated_depreciation_account_id) {
            $this->accumulated_depreciation_account_id = $category->default_accumulated_depreciation_account_id;
        }

        if ($category->default_depreciation_expense_account_id && ! $this->depreciation_expense_account_id) {
            $this->depreciation_expense_account_id = $category->default_depreciation_expense_account_id;
        }

        if ($category->default_useful_life_months && ! $this->useful_life_months) {
            $this->useful_life_months = $category->default_useful_life_months;
        }
    }

    public function save(): void
    {
        $companyId = $this->company->id;

        $validated = $this->validate([
            'asset_no' => $this->numberRules(),
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'asset_category_id' => ['nullable', 'integer', Rule::exists('asset_categories', 'id')->where('company_id', $companyId)],
            'asset_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('subtype', AccountSubtype::FixedAsset->value)],
            'accumulated_depreciation_account_id' => ['nullable', Rule::requiredIf(fn () => $this->auto_depreciate), 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'depreciation_expense_account_id' => ['nullable', Rule::requiredIf(fn () => $this->auto_depreciate), 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'acquired_date' => ['required', 'date'],
            'in_service_date' => ['nullable', Rule::requiredIf(fn () => $this->auto_depreciate), 'date'],
            'cost' => ['required', 'string', new MoneyString],
            'salvage_value' => ['required', 'string', new MoneyString],
            'prior_depreciation' => ['required', 'string', new MoneyString, function (string $attribute, mixed $value, \Closure $fail): void {
                try {
                    $prior = Money::fromString((string) $value)->cents;
                    $base = Money::fromString($this->cost)->cents - Money::fromString($this->salvage_value)->cents;
                } catch (\Throwable) {
                    return;
                }

                if ($prior < 0 || $prior > max(0, $base)) {
                    $fail(__('Depreciation already recorded cannot be more than the cost less the salvage value.'));
                }
            }],
            'useful_life_months' => ['nullable', Rule::requiredIf(fn () => $this->auto_depreciate), 'integer', 'min:1', 'max:1200'],
            'auto_depreciate' => ['boolean'],
            'status' => ['required', 'string', Rule::in(array_column(AssetStatus::cases(), 'value'))],
            'disposed_at' => ['nullable', 'date', Rule::requiredIf(fn () => in_array($this->status, ['disposed', 'sold', 'lost'], true))],
            'disposal_notes' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'is_active' => ['boolean'],
        ], [
            'in_service_date.required' => __('Automatic depreciation needs an in-service date.'),
            'useful_life_months.required' => __('Automatic depreciation needs a useful life in months.'),
            'accumulated_depreciation_account_id.required' => __('Automatic depreciation needs an accumulated depreciation account.'),
            'depreciation_expense_account_id.required' => __('Automatic depreciation needs a depreciation expense account.'),
        ]);

        $this->asset = app(\App\Actions\Assets\SaveAsset::class)->handle([
            'asset_no' => $this->numberToSave(),
            'name' => $validated['name'],
            'description' => $validated['description'] ?: null,
            'asset_category_id' => $validated['asset_category_id'] ?: null,
            'asset_account_id' => $validated['asset_account_id'],
            'accumulated_depreciation_account_id' => $validated['accumulated_depreciation_account_id'] ?: null,
            'depreciation_expense_account_id' => $validated['depreciation_expense_account_id'] ?: null,
            'serial_number' => $validated['serial_number'] ?: null,
            'location' => $validated['location'] ?: null,
            'acquired_date' => $validated['acquired_date'],
            'in_service_date' => $validated['in_service_date'] ?: null,
            'cost_cents' => Money::fromString($validated['cost'])->cents,
            'salvage_value_cents' => Money::fromString($validated['salvage_value'])->cents,
            'prior_depreciation_cents' => Money::fromString($validated['prior_depreciation'])->cents,
            'useful_life_months' => $validated['useful_life_months'],
            'auto_depreciate' => $validated['auto_depreciate'],
            'status' => $validated['status'],
            'disposed_at' => $validated['disposed_at'] ?: null,
            'disposal_notes' => $validated['disposal_notes'] ?: null,
            'notes' => $validated['notes'] ?: null,
            'is_active' => $validated['is_active'],
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
        ], $this->asset);

        Flux::toast(variant: 'success', text: __('Asset saved.'));
        $this->redirectRoute('assets.show', ['company' => $this->company->slug, 'asset' => $this->asset->id], navigate: true);
    }

    /**
     * The catch-up months automatic depreciation would draft for the asset as
     * the form stands — non-null only when a backdated in-service date means
     * past months would be drafted, so the form can warn before they are.
     *
     * @return array{count: int, from: string}|null
     */
    #[Computed]
    public function catchUpDepreciation(): ?array
    {
        if (! $this->auto_depreciate || $this->in_service_date === '') {
            return null;
        }

        try {
            $inService = CarbonImmutable::parse($this->in_service_date);
            $cost = Money::fromString($this->cost)->cents;
            $salvage = Money::fromString($this->salvage_value)->cents;
            $prior = Money::fromString($this->prior_depreciation)->cents;
            $disposedAt = $this->disposed_at !== '' && in_array($this->status, ['disposed', 'sold', 'lost'], true)
                ? CarbonImmutable::parse($this->disposed_at)->toDateString()
                : null;
        } catch (\Throwable) {
            return null;
        }

        // A clone keeps a saved asset's id, so months it already has entries
        // for are left out; nothing here is saved.
        $draft = $this->asset ? clone $this->asset : new Asset;
        $draft->forceFill([
            'in_service_date' => $inService->toDateString(),
            'useful_life_months' => $this->useful_life_months,
            'cost_cents' => $cost,
            'salvage_value_cents' => $salvage,
            'prior_depreciation_cents' => $prior,
            'auto_depreciate' => true,
            'accumulated_depreciation_account_id' => $this->accumulated_depreciation_account_id,
            'depreciation_expense_account_id' => $this->depreciation_expense_account_id,
            'disposed_at' => $disposedAt,
        ]);

        $months = app(DepreciationGenerator::class)->pendingMonths(
            $draft,
            $this->company,
            $this->company->currentDateTime(),
        );

        if ($months === []) {
            return null;
        }

        return [
            'count' => count($months),
            'from' => $months[0]['period']->locale(app()->getLocale())->translatedFormat('F Y'),
        ];
    }

    #[Computed]
    public function categoryOptions()
    {
        return AssetCategory::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
    }

    #[Computed]
    public function fixedAssetAccountOptions()
    {
        return Account::query()
            ->where('subtype', AccountSubtype::FixedAsset->value)
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

    #[Computed]
    public function expenseAccountOptions()
    {
        return Account::query()
            ->where('type', AccountType::Expense->value)
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

}; ?>

<section class="w-full">
    @if ($editLockBlocked) <x-edit-lock.blocked :lock="$this->editLockView" /> @else
    <x-edit-lock.status :lock="$this->editLockView" />

    <flux:heading size="xl" level="1" class="mb-6">{{ $asset?->id ? __('Edit asset') : __('New asset') }}</flux:heading>

    <form wire:submit="save" class="space-y-6">
        <div class="rounded-lg border border-border p-4" data-test="asset-section-identification">
            <flux:heading size="sm" class="mb-3">{{ __('Identification') }}</flux:heading>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <flux:input wire:model="asset_no" :label="__('Asset #')" required data-test="asset-no-input" />
                <flux:input wire:model="name" :label="__('Name')" required data-test="asset-name-input" />
                <flux:select wire:model.live="asset_category_id" :label="__('Category')" data-test="asset-category-select">
                    <flux:select.option value="">{{ __('— None —') }}</flux:select.option>
                    @foreach ($this->categoryOptions as $cat)
                        <flux:select.option :value="$cat->id">{{ $cat->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="description" :label="__('Description')" />
            </div>
        </div>

        <div class="rounded-lg border border-border p-4" data-test="asset-section-acquisition">
            <flux:heading size="sm" class="mb-3">{{ __('Acquisition') }}</flux:heading>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                <flux:input type="date" wire:model="acquired_date" :label="__('Acquired date')" required data-test="asset-acquired-date" />
                <flux:input type="date" wire:model.live="in_service_date" :label="__('In-service date')" />
                <flux:input wire:model="cost" :label="__('Cost')" data-test="asset-cost-input" />
            </div>
            @if ($source_type && $source_id)
                <flux:text class="mt-3 text-muted-foreground">
                    {{ __('Created from') }}:
                    @if ($source_type === \App\Models\Bill::class)
                        <a href="{{ route('bills.show', ['company' => $company->slug, 'bill' => $source_id]) }}" wire:navigate class="underline">{{ $this->sourceLabel() }}</a>
                    @elseif ($source_type === \App\Models\Cheque::class)
                        <a href="{{ route('cheques.show', ['company' => $company->slug, 'cheque' => $source_id]) }}" wire:navigate class="underline">{{ $this->sourceLabel() }}</a>
                    @elseif ($source_type === \App\Models\JournalEntry::class)
                        <a href="{{ route('journal.show', ['company' => $company->slug, 'entry' => $source_id]) }}" wire:navigate class="underline">{{ $this->sourceLabel() }}</a>
                    @else
                        <span class="font-mono text-xs">{{ $source_type }}#{{ $source_id }}</span>
                    @endif
                </flux:text>
            @endif
        </div>

        <div class="rounded-lg border border-border p-4" data-test="asset-section-gl">
            <flux:heading size="sm" class="mb-3">{{ __('GL accounts') }}</flux:heading>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                <flux:select wire:model="asset_account_id" :label="__('Asset account')" required data-test="asset-account-select">
                    <flux:select.option value="">{{ __('—') }}</flux:select.option>
                    @foreach ($this->fixedAssetAccountOptions as $opt)
                        <flux:select.option :value="$opt->id">{{ $opt->code }} — {{ $opt->displayName() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model.live="accumulated_depreciation_account_id" :label="__('Accumulated depreciation account')" data-test="asset-accum-dep-select">
                    <flux:select.option value="">{{ __('—') }}</flux:select.option>
                    @foreach ($this->fixedAssetAccountOptions as $opt)
                        <flux:select.option :value="$opt->id">{{ $opt->code }} — {{ $opt->displayName() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model.live="depreciation_expense_account_id" :label="__('Depreciation expense account')" data-test="asset-dep-exp-select">
                    <flux:select.option value="">{{ __('—') }}</flux:select.option>
                    @foreach ($this->expenseAccountOptions as $opt)
                        <flux:select.option :value="$opt->id">{{ $opt->code }} — {{ $opt->displayName() }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        </div>

        <div class="rounded-lg border border-border p-4" data-test="asset-section-details">
            <flux:heading size="sm" class="mb-3">{{ __('Details') }}</flux:heading>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <flux:input wire:model="serial_number" :label="__('Serial number')" data-test="asset-serial-input" />
                <flux:input wire:model="location" :label="__('Location')" data-test="asset-location-input" />
            </div>
        </div>

        <div class="rounded-lg border border-border p-4" data-test="asset-section-depreciation">
            <flux:heading size="sm" class="mb-3">{{ __('Depreciation') }}</flux:heading>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <flux:input type="number" min="1" wire:model.live="useful_life_months" :label="__('Useful life (months)')" data-test="asset-useful-life-input" />
                <flux:input wire:model="salvage_value" :label="__('Salvage value')" data-test="asset-salvage-input" />
                <div class="md:col-span-2">
                    <flux:input
                        wire:model.live.blur="prior_depreciation"
                        :label="__('Depreciation already recorded')"
                        :description:trailing="__('Depreciation already in your books before you added the asset here: carried over from another system, or the full cost if you expensed it when you bought it. It covers the earliest months, so automatic depreciation never books it again. Nothing is posted.')"
                        data-test="asset-prior-depreciation-input"
                    />
                </div>
            </div>
            @php
                $autoDepreciationReady = $in_service_date !== ''
                    && $useful_life_months !== null
                    && $accumulated_depreciation_account_id
                    && $depreciation_expense_account_id;
            @endphp
            <div class="mt-4 space-y-2">
                <flux:switch wire:model.live="auto_depreciate" :label="__('Auto-generate monthly depreciation')" :disabled="! $autoDepreciationReady" data-test="asset-auto-depreciate-switch" />
                <flux:text class="text-sm text-muted-foreground">
                    {{ __('Monthly straight-line draft journal entries are generated after each month ends — full-month convention, starting the month the asset is placed in service.') }}
                    @unless ($autoDepreciationReady)
                        {{ __('To enable, set an in-service date, a useful life, and both depreciation accounts.') }}
                    @endunless
                </flux:text>
                @if ($catchUp = $this->catchUpDepreciation)
                    <flux:callout icon="exclamation-triangle" color="amber" data-test="asset-catch-up-warning">
                        <flux:callout.text>
                            {{ $catchUp['count'] === 1
                                ? __('Once saved, LineLedger will draft a depreciation entry for :month, a month that has already ended.', ['month' => $catchUp['from']])
                                : __('Once saved, LineLedger will draft :count monthly depreciation entries for months that have already ended, starting with :month.', ['count' => $catchUp['count'], 'month' => $catchUp['from']]) }}
                            {{ __('If that depreciation is already in your books, for example in balances carried over from another system, it would be recorded twice. Set a closing date first (months ending on or before it are skipped), or bring the asset in from Opening balances with its accumulated depreciation to date.') }}
                            @reaches('opening-balances.index')
                                <a href="{{ route('opening-balances.index', ['company' => $company->slug]) }}" wire:navigate class="underline">{{ __('Open Opening balances') }}</a>
                            @endreaches
                        </flux:callout.text>
                    </flux:callout>
                @endif
            </div>
        </div>

        <div class="rounded-lg border border-border p-4" data-test="asset-section-status">
            <flux:heading size="sm" class="mb-3">{{ __('Status') }}</flux:heading>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                <flux:select wire:model.live="status" :label="__('Status')" required data-test="asset-status-select">
                    @foreach (\App\Enums\AssetStatus::cases() as $s)
                        <flux:select.option :value="$s->value">{{ $s->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                @if (in_array($status, ['disposed', 'sold', 'lost'], true))
                    <flux:input type="date" wire:model="disposed_at" :label="__('Disposal date')" required data-test="asset-disposed-at" />
                    <flux:input wire:model="disposal_notes" :label="__('Disposal notes')" data-test="asset-disposal-notes" />
                @endif
                <flux:switch wire:model="is_active" :label="__('Active')" />
            </div>
        </div>

        <flux:textarea wire:model="notes" :label="__('Notes')" rows="3" />

        <div class="flex justify-end gap-2">
            <flux:button variant="filled" :href="route('assets.index', ['company' => $company->slug])" wire:navigate type="button">{{ __('Cancel') }}</flux:button>
            <flux:button variant="primary" type="submit" data-test="asset-save-button">{{ __('Save asset') }}</flux:button>
        </div>
    </form>
    @endif
</section>
