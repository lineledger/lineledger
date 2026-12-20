<?php

use Illuminate\Database\Eloquent\Builder;
use App\Livewire\Concerns\DeletesListRecords;
use App\Actions\MasterData\AddNovaScotiaHstCode;
use App\Actions\MasterData\SaveTaxAgency;
use App\Actions\MasterData\SaveTaxCode;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\JurisdictionCapability;
use App\Enums\PermissionAction;
use App\Enums\TaxAppliesTo;
use App\Livewire\Attributes\Requires;
use App\Livewire\Attributes\RequiresSave;
use App\Livewire\Concerns\HoldsEditLock;
use App\Models\Account;
use App\Models\Company;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Support\Tax\FlatRateScheme;
use App\Support\Tax\TaxAuthorityCatalog;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Tax codes')] class extends Component {
    use DeletesListRecords;

    protected function listRecordQuery(): Builder
    {
        return TaxCode::query();
    }

    use HoldsEditLock;

    public Company $company;

    public ?int $editingId = null;

    public function mount(Company $company): void
    {
        $this->company = $company;
    }

    public string $f_code = '';

    public string $f_name = '';

    public string $f_rate = '';

    public ?int $f_agency_id = null;

    public string $f_applies_to = 'both';

    public bool $f_is_recoverable = true;

    public bool $f_is_active = true;

    public ?int $editingAgencyId = null;

    public string $a_name = '';

    public string $a_registration_number = '';

    public ?int $a_payable_account_id = null;

    // Which catalog authority the user picked, or '' for a custom one. Drives the
    // name/account-name prefill in updatedACatalogKey().
    public string $a_catalog_key = '';

    // Suggested name for the auto-created payable account, set from the catalog.
    public string $a_account_name = '';

    // HMRC's Flat Rate Scheme, for an organization that files a UK VAT return
    // (VAT Notice 733: https://www.gov.uk/guidance/flat-rate-scheme-for-small-businesses-vat-notice-733--2).
    // The rules for what may be saved live in SaveTaxAgency.
    public bool $a_flat_rate_on = false;

    /**
     * The flat rate from each date, as typed: the rate is a percentage
     * ("16.5"), stored as basis points.
     *
     * @var array<int, array{from: string, percent: string}>
     */
    public array $a_flat_rates = [];

    // The first day back under the normal VAT rules; blank while on the scheme.
    public string $a_flat_rate_left_on = '';

    public ?int $a_flat_rate_income_account_id = null;

    public ?int $a_flat_rate_expense_account_id = null;

    public function openCreate(): void
    {
        $this->releaseEditLock();
        $this->resetForm();
        Flux::modal('tax-code-form')->show();
    }

    public function openEdit(int $id): void
    {
        $t = TaxCode::findOrFail($id);

        if (! $this->acquireEditLock($t, reopen: 'openEdit', reopenArgs: [$id])) {
            return;
        }

        $this->editingId = $t->id;
        $this->f_code = $t->code;
        $this->f_name = $t->name;
        // Show the rate as a percentage, keeping up to 3 decimals (e.g. QST 9.975)
        // but trimming trailing zeros so 13% reads "13", not "13.000".
        $this->f_rate = rtrim(rtrim(number_format($t->rate_basis_points / 100, 3), '0'), '.');
        $this->f_agency_id = $t->agency_id;
        $this->f_applies_to = $t->applies_to->value;
        $this->f_is_recoverable = $t->is_recoverable;
        $this->f_is_active = $t->is_active;

        Flux::modal('tax-code-form')->show();
    }

    #[RequiresSave('editingId')]
    public function save(): void
    {
        if ($this->editingId !== null && ! $this->ensureEditLockForSave(TaxCode::class, $this->editingId)) {
            return;
        }

        $companyId = $this->company->id;

        $validated = $this->validate([
            'f_code' => [
                'required', 'string', 'max:20',
                Rule::unique('tax_codes', 'code')->where('company_id', $companyId)->ignore($this->editingId),
            ],
            'f_name' => ['required', 'string', 'max:255'],
            'f_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'f_agency_id' => ['nullable', 'integer', Rule::exists('tax_agencies', 'id')->where('company_id', $companyId)],
            'f_applies_to' => ['required', Rule::enum(TaxAppliesTo::class)],
            'f_is_recoverable' => ['boolean'],
            'f_is_active' => ['boolean'],
        ]);

        $editing = $this->editingId ? TaxCode::findOrFail($this->editingId) : null;
        abort_if($editing !== null && $editing->company_id !== $this->company->id, 403);

        try {
            app(SaveTaxCode::class)->handle([
                'code' => $validated['f_code'],
                'name' => $validated['f_name'],
                'rate_basis_points' => round(((float) $validated['f_rate']) * 100, 3),
                'agency_id' => $validated['f_agency_id'] ?: null,
                'applies_to' => $validated['f_applies_to'],
                'is_recoverable' => $validated['f_is_recoverable'],
                'is_active' => $validated['f_is_active'],
            ], $editing);
        } catch (ValidationException $e) {
            // The action names the API's field; show it under the form's.
            throw ValidationException::withMessages(['f_agency_id' => $e->validator->errors()->first('agency_id')]);
        }

        $this->completeEditLockSave();
        Flux::modal('tax-code-form')->close();
        $this->resetForm();
        Flux::toast(variant: 'success', text: __('Tax code saved.'));
    }

    /**
     * Add a 14% Nova Scotia code beside the old 15% one, which keeps its rate
     * and its documents.
     */
    #[Requires(null, PermissionAction::Create)]
    public function addNovaScotiaHstCode(AddNovaScotiaHstCode $add): void
    {
        $code = $add->handle($this->company);
        unset($this->taxCodes, $this->outdatedNovaScotiaCode);

        if ($code !== null) {
            Flux::toast(variant: 'success', text: __('Tax code :code added.', ['code' => $code->label()]));
        }
    }

    public function openAgencyCreate(): void
    {
        $this->releaseAgencyEditLock();
        $this->resetAgencyForm();
        Flux::modal('tax-agency-form')->show();
    }

    public function openAgencyEdit(int $id): void
    {
        $a = TaxAgency::findOrFail($id);

        if (! $this->acquireEditLock($a, reopen: 'openAgencyEdit', reopenArgs: [$id])) {
            return;
        }

        $this->editingAgencyId = $a->id;
        $this->a_name = $a->name;
        $this->a_registration_number = (string) ($a->registration_number ?? '');
        $this->a_payable_account_id = $a->payable_account_id;
        $this->a_catalog_key = '';
        $this->a_account_name = '';

        $scheme = $a->flatRateScheme();
        $this->a_flat_rate_on = $scheme !== null;
        $this->a_flat_rates = array_map(fn (array $rate) => [
            'from' => $rate['from'],
            'percent' => FlatRateScheme::percent($rate['basis_points']),
        ], $scheme?->rates ?? []);
        $this->a_flat_rate_left_on = (string) ($scheme?->leftOn ?? '');
        $this->a_flat_rate_income_account_id = $a->flat_rate_income_account_id ? (int) $a->flat_rate_income_account_id : null;
        $this->a_flat_rate_expense_account_id = $a->flat_rate_expense_account_id ? (int) $a->flat_rate_expense_account_id : null;

        Flux::modal('tax-agency-form')->show();
    }

    /**
     * The page holds one lock at a time, but the agency dialog can open on top
     * of the tax-code dialog (its inline "New authority" button). Closing or
     * opening the agency dialog therefore lets go only of an agency's lock,
     * never the tax code still being edited underneath.
     */
    public function releaseAgencyEditLock(): void
    {
        if ($this->editLockType === TaxAgency::class) {
            $this->releaseEditLock();
        }
    }

    /**
     * Prefill the agency name (and the suggested payable-account name) when the
     * user picks a known authority from the catalog; leave them blank for a
     * custom authority so the name field is theirs to fill.
     */
    public function updatedACatalogKey(): void
    {
        $entry = collect($this->authorityCatalog)->firstWhere('key', $this->a_catalog_key);

        $this->a_name = $entry['name'] ?? '';
        $this->a_account_name = $entry['account_name'] ?? '';
    }

    /**
     * Turning the scheme on starts it with one rate row at 16.5%, the limited
     * cost business rate; the business replaces it with its own.
     */
    public function updatedAFlatRateOn(): void
    {
        if ($this->a_flat_rate_on && $this->a_flat_rates === []) {
            $this->a_flat_rates = [[
                'from' => '',
                'percent' => FlatRateScheme::percent(FlatRateScheme::DEFAULT_BASIS_POINTS),
            ]];
        }
    }

    /**
     * Another row for a change of flat rate — the end of the first-year
     * reduction, or a rate HMRC has changed.
     */
    public function addFlatRate(): void
    {
        $this->a_flat_rates[] = ['from' => '', 'percent' => ''];
    }

    public function removeFlatRate(int $i): void
    {
        unset($this->a_flat_rates[$i]);
        $this->a_flat_rates = array_values($this->a_flat_rates);
    }

    #[RequiresSave('editingAgencyId')]
    public function saveAgency(): void
    {
        if ($this->editingAgencyId !== null && ! $this->ensureEditLockForSave(TaxAgency::class, $this->editingAgencyId)) {
            return;
        }

        $companyId = $this->company->id;

        $validated = $this->validate([
            'a_name' => ['required', 'string', 'max:255'],
            'a_registration_number' => ['nullable', 'string', 'max:50'],
            // Optional: a blank payable account auto-creates one (see SaveTaxAgency).
            'a_payable_account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'a_account_name' => ['nullable', 'string', 'max:255'],
            'a_catalog_key' => ['nullable', 'string', 'max:50'],
            // Optional too: a blank one keeps the agency's account or creates the standard one.
            'a_flat_rate_income_account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'a_flat_rate_expense_account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
        ]);

        $editing = $this->editingAgencyId ? TaxAgency::findOrFail($this->editingAgencyId) : null;
        abort_if($editing !== null && $editing->company_id !== $this->company->id, 403);

        $data = [
            'name' => $validated['a_name'],
            'registration_number' => $validated['a_registration_number'],
            'payable_account_id' => $validated['a_payable_account_id'] ?: null,
            'payable_account_name' => $validated['a_account_name'] ?: null,
            'is_active' => true,
        ];

        // Only an organization that files a UK VAT return is offered the
        // scheme; for any other the keys stay out and nothing changes.
        if ($this->offersFlatRateScheme) {
            $data += $this->flatRateSchemeData();
        }

        try {
            app(SaveTaxAgency::class)->handle($data, $editing);
        } catch (ValidationException $e) {
            // The action names the API's fields; show each under the form's.
            throw ValidationException::withMessages($this->agencyFormErrors($e->errors()));
        }

        if ($editing !== null) {
            $this->completeEditLockSave();
        }

        Flux::modal('tax-agency-form')->close();
        $this->resetAgencyForm();
        Flux::toast(variant: 'success', text: __('Agency saved.'));
    }

    #[Computed]
    public function taxCodes()
    {
        return TaxCode::query()->with('agency')->orderBy('code')->get();
    }

    /**
     * The organization's Nova Scotia code still charging the 15% that ended on
     * April 1, 2025, while it has no 14% code.
     */
    #[Computed]
    public function outdatedNovaScotiaCode(): ?TaxCode
    {
        return app(AddNovaScotiaHstCode::class)->outdatedCode($this->company);
    }

    #[Computed]
    public function agencies()
    {
        return TaxAgency::query()->with('payableAccount')->orderBy('name')->get();
    }

    /**
     * Known tax authorities for this jurisdiction not already set up, offered in
     * the New agency picker. Filtering by name keeps the seeded authorities (CRA,
     * the home province) from showing as duplicates you can't re-add.
     *
     * @return list<array{key: string, name: string, account_name: string}>
     */
    #[Computed]
    public function authorityCatalog(): array
    {
        $existing = $this->agencies->map(fn (TaxAgency $a) => mb_strtolower(trim($a->name)))->all();

        return array_values(array_filter(
            TaxAuthorityCatalog::forCompany($this->company),
            fn (array $entry): bool => ! in_array(mb_strtolower($entry['name']), $existing, true),
        ));
    }

    /**
     * The saved agency the dialog is editing, from the page's own (scoped)
     * list — what a blank account choice falls back to.
     */
    #[Computed]
    public function editingAgency(): ?TaxAgency
    {
        return $this->editingAgencyId ? $this->agencies->firstWhere('id', $this->editingAgencyId) : null;
    }

    /**
     * Whether the agency dialog offers HMRC's Flat Rate Scheme: only for an
     * organization that files a UK VAT return.
     */
    #[Computed]
    public function offersFlatRateScheme(): bool
    {
        return $this->company->supports(JurisdictionCapability::VatReturn);
    }

    /**
     * Where filing can post the flat rate VAT less the VAT charged on sales.
     */
    #[Computed]
    public function flatRateIncomeAccountOptions()
    {
        return $this->flatRateAccountOptions(AccountType::Income, $this->a_flat_rate_income_account_id);
    }

    /**
     * Where filing can post the input VAT the scheme does not let the
     * business reclaim.
     */
    #[Computed]
    public function flatRateExpenseAccountOptions()
    {
        return $this->flatRateAccountOptions(AccountType::Expense, $this->a_flat_rate_expense_account_id);
    }

    /**
     * Active accounts of one type, plus the one already chosen so a
     * since-deactivated or differently typed account is never dropped.
     */
    private function flatRateAccountOptions(AccountType $type, ?int $current)
    {
        return Account::query()
            ->where(function ($q) use ($type, $current) {
                $q->where(fn ($inner) => $inner->where('type', $type->value)->where('is_active', true));

                if ($current) {
                    $q->orWhere('id', $current);
                }
            })
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

    /**
     * The Flat Rate Scheme keys for SaveTaxAgency, from the dialog. Off sends
     * the scheme and both accounts as blank, so nothing is left pointing at
     * an account the agency no longer posts to.
     *
     * @return array<string, mixed>
     */
    private function flatRateSchemeData(): array
    {
        if (! $this->a_flat_rate_on) {
            return [
                'flat_rate_scheme' => null,
                'flat_rate_income_account_id' => null,
                'flat_rate_expense_account_id' => null,
            ];
        }

        $rates = [];
        $errors = [];

        foreach (array_values($this->a_flat_rates) as $i => $row) {
            $basisPoints = $this->flatRateBasisPoints((string) ($row['percent'] ?? ''));

            if ($basisPoints === null) {
                $errors["a_flat_rates.{$i}.percent"] = __('Enter the flat rate as a percentage with up to two decimals, such as 16.5.');
            }

            $rates[] = [
                'from' => trim((string) ($row['from'] ?? '')),
                'basis_points' => $basisPoints ?? 0,
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'flat_rate_scheme' => [
                'rates' => $rates,
                'left_on' => trim($this->a_flat_rate_left_on) !== '' ? trim($this->a_flat_rate_left_on) : null,
            ],
            'flat_rate_income_account_id' => $this->a_flat_rate_income_account_id ?: null,
            'flat_rate_expense_account_id' => $this->a_flat_rate_expense_account_id ?: null,
        ];
    }

    /**
     * A typed percentage as whole basis points — "16.5" is 1650 — worked out
     * on the digits, never through a float. Null when it is not a number with
     * at most two decimals; a comma for the decimal point and a trailing %
     * are both taken as meant.
     */
    private function flatRateBasisPoints(string $percent): ?int
    {
        $percent = str_replace(',', '.', trim(rtrim(trim($percent), '%')));

        if (preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', $percent, $parts) !== 1) {
            return null;
        }

        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    /**
     * SaveTaxAgency's error keys, renamed to the dialog's fields.
     *
     * @param  array<string, mixed>  $errors
     * @return array<string, mixed>
     */
    private function agencyFormErrors(array $errors): array
    {
        $fields = [
            'payable_account_id' => 'a_payable_account_id',
            'flat_rate_scheme' => 'a_flat_rate_on',
            'flat_rate_scheme.rates' => 'a_flat_rates',
            'flat_rate_scheme.left_on' => 'a_flat_rate_left_on',
            'flat_rate_income_account_id' => 'a_flat_rate_income_account_id',
            'flat_rate_expense_account_id' => 'a_flat_rate_expense_account_id',
        ];

        $mapped = [];

        foreach ($errors as $key => $messages) {
            if (preg_match('/^flat_rate_scheme\.rates\.(\d+)\.(from|basis_points)$/', (string) $key, $parts) === 1) {
                $key = "a_flat_rates.{$parts[1]}.".($parts[2] === 'from' ? 'from' : 'percent');
            }

            $mapped[$fields[$key] ?? $key] = $messages;
        }

        return $mapped;
    }

    #[Computed]
    public function payableAccountOptions()
    {
        // Active tax-payable accounts, plus the one already assigned to the agency
        // being edited so a since-deactivated account is never dropped.
        return Account::query()
            ->where(function ($q) {
                $q->where(fn ($inner) => $inner->where('subtype', AccountSubtype::TaxPayable->value)->where('is_active', true));

                if ($this->a_payable_account_id) {
                    $q->orWhere('id', $this->a_payable_account_id);
                }
            })
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'f_code', 'f_name', 'f_rate', 'f_agency_id']);
        $this->f_applies_to = 'both';
        $this->f_is_recoverable = true;
        $this->f_is_active = true;
    }

    private function resetAgencyForm(): void
    {
        $this->reset([
            'editingAgencyId', 'a_name', 'a_registration_number', 'a_payable_account_id', 'a_catalog_key', 'a_account_name',
            'a_flat_rate_on', 'a_flat_rates', 'a_flat_rate_left_on', 'a_flat_rate_income_account_id', 'a_flat_rate_expense_account_id',
        ]);
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :heading="__('Tax codes')" :subheading="__('Sales tax codes applied to invoice and bill lines.')">
        <div class="space-y-8">
            @if ($this->outdatedNovaScotiaCode)
                <flux:callout icon="information-circle" data-test="nova-scotia-hst-notice">
                    <flux:callout.heading>{{ __('Nova Scotia HST has been 14% since April 1, 2025') }}</flux:callout.heading>
                    <flux:callout.text>
                        {{ __('Your code :code still charges 15%. Add a 14% code for Nova Scotia: the old code, and the documents that use it, stay as they are. Items, contacts, accounts and recurring documents that fill in the old code keep it until you change them.', ['code' => $this->outdatedNovaScotiaCode->label()]) }}
                        {{ __('HST is still 15% in New Brunswick, Newfoundland and Labrador, and Prince Edward Island, so keep the old code if you use it there. If you use it nowhere, make it inactive instead.') }}
                    </flux:callout.text>
                    <flux:error name="agency_id" />
                    @callable($this, 'addNovaScotiaHstCode')
                        <x-slot name="actions">
                            <flux:button size="sm" wire:click="addNovaScotiaHstCode" data-test="add-nova-scotia-hst-code">{{ __('Add a 14% code') }}</flux:button>
                        </x-slot>
                    @endcallable
                </flux:callout>
            @endif

            <div>
                <div class="mb-4 flex items-center justify-between">
                    <flux:heading>{{ __('Tax codes') }}</flux:heading>
                    <flux:button variant="primary" icon="plus" size="sm" wire:click="openCreate" data-test="new-tax-code-button">{{ __('New code') }}</flux:button>
                </div>

                <div class="overflow-x-auto rounded-lg border border-border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted">
                            <tr>
                                <th class="px-4 py-2 text-left">{{ __('Code') }}</th>
                                <th class="px-4 py-2 text-left">{{ __('Name') }}</th>
                                <th class="px-4 py-2 text-right">{{ __('Rate') }}</th>
                                <th class="px-4 py-2 text-left">{{ __('Agency') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($this->taxCodes as $t)
                                <tr data-test="tax-code-row" class="@if(! $t->is_active) opacity-50 @endif">
                                    <td class="px-4 py-2 font-mono">{{ $t->label() }}</td>
                                    <td class="px-4 py-2">{{ $t->displayName() }}</td>
                                    <td class="px-4 py-2 text-right font-mono">{{ rtrim(rtrim(number_format($t->rate_basis_points / 100, 3), '0'), '.') }}%</td>
                                    <td class="px-4 py-2 text-muted-foreground">
                                        {{ optional($t->agency)->name }}
                                        @if ($t->lacksAgency())
                                            <flux:badge size="sm" color="amber" data-test="tax-code-needs-agency">{{ __('Needs an agency') }}</flux:badge>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        <flux:button variant="ghost" size="sm" icon="pencil" wire:click="openEdit({{ $t->id }})" />
                                        @if (! $t->is_active)
                                            @callable($this, 'deleteListRecord')
                                            <flux:button variant="ghost" size="sm" icon="trash" wire:click="deleteListRecord({{ $t->id }})" wire:confirm="{{ __('Delete :name for good? Only a record nothing uses can be deleted, and the audit log keeps a copy.', ['name' => $t->code]) }}" data-test="delete-list-record" />
                                            @endcallable
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div>
                <div class="mb-4 flex items-center justify-between">
                    <flux:heading>{{ __('Tax agencies') }}</flux:heading>
                    <flux:button variant="filled" icon="plus" size="sm" wire:click="openAgencyCreate" data-test="new-agency-button">{{ __('New agency') }}</flux:button>
                </div>

                <div class="overflow-x-auto rounded-lg border border-border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted">
                            <tr>
                                <th class="px-4 py-2 text-left">{{ __('Name') }}</th>
                                <th class="px-4 py-2 text-left">{{ __('Registration #') }}</th>
                                <th class="px-4 py-2 text-left">{{ __('Payable account') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($this->agencies as $a)
                                @php
                                    // The flat rate in force today, when the agency is on HMRC's Flat Rate Scheme.
                                    $flatRateToday = $a->flatRateScheme()?->rateOn($company->currentDateTime()->toDateString());
                                @endphp
                                <tr data-test="agency-row">
                                    <td class="px-4 py-2">
                                        {{ \App\Support\Locales::name($a->name) }}
                                        @if ($flatRateToday !== null)
                                            <flux:badge size="sm" color="blue" class="ml-1" data-test="agency-flat-rate-badge">{{ __('Flat Rate Scheme :rate%', ['rate' => FlatRateScheme::percent($flatRateToday)]) }}</flux:badge>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2 font-mono text-muted-foreground">{{ $a->registration_number ?: '—' }}</td>
                                    <td class="px-4 py-2 text-muted-foreground">{{ optional($a->payableAccount)->code }} — {{ optional($a->payableAccount)->displayName() }}</td>
                                    <td class="px-4 py-2 text-right">
                                        <flux:button variant="ghost" size="sm" icon="pencil" wire:click="openAgencyEdit({{ $a->id }})" />
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </x-pages::settings.layout>

    <flux:modal name="tax-code-form" class="max-w-lg" wire:close="releaseEditLock">
        <form wire:submit="save" class="space-y-6">
            @if ($editLockToken && $editLockType === TaxCode::class)
                <x-edit-lock.keeper :config="$this->editLockKeeper" :token="$editLockToken" />
            @endif
            <flux:heading size="lg">{{ $editingId ? __('Edit tax code') : __('New tax code') }}</flux:heading>
            <x-api-id-hint :id="$editingId" field="tax_code_id" />

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <flux:input wire:model="f_code" :label="__('Code')" required maxlength="20" data-test="tax-code-code" />
                <flux:input wire:model="f_rate" :label="__('Rate (%)')" required data-test="tax-code-rate" />
            </div>

            <flux:input wire:model="f_name" :label="__('Name')" required data-test="tax-code-name" />

            <div>
                <flux:select wire:model="f_agency_id" :label="__('Agency')">
                    <flux:select.option value="">{{ __('— None —') }}</flux:select.option>
                    @foreach ($this->agencies as $a)
                        <flux:select.option :value="$a->id">{{ \App\Support\Locales::name($a->name) }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:button variant="ghost" size="xs" icon="plus" class="mt-1.5" wire:click="openAgencyCreate" data-test="new-authority-inline">{{ __('New authority') }}</flux:button>
            </div>

            <flux:select wire:model="f_applies_to" :label="__('Applies to')">
                <flux:select.option value="both">{{ __('Sales & purchases') }}</flux:select.option>
                <flux:select.option value="sale_only">{{ __('Sales only') }}</flux:select.option>
                <flux:select.option value="purchase_only">{{ __('Purchases only') }}</flux:select.option>
            </flux:select>

            <flux:callout icon="information-circle" variant="secondary">
                <flux:callout.text>
                    @if ($company->jurisdiction === \App\Enums\Country::UnitedStates)
                        {{ __(':label is usually destination-based and not recoverable — leave "Recoverable (input tax credit)" off unless you know otherwise.', ['label' => $company->jurisdiction->taxLabel()]) }}
                    @elseif ($company->jurisdiction === \App\Enums\Country::UnitedKingdom)
                        {{ __('Enter the VAT rate (20% standard, 5% reduced, 0% zero-rated). Mark it recoverable if you reclaim the input VAT on purchases — leave it off for exempt supplies.') }}
                    @else
                        {{ __('For :label, enter the combined rate and mark it recoverable if you claim input tax credits.', ['label' => $company->jurisdiction->taxLabel()]) }}
                    @endif
                </flux:callout.text>
            </flux:callout>

            <flux:switch wire:model="f_is_recoverable" :label="$company->jurisdiction === \App\Enums\Country::UnitedKingdom ? __('Recoverable (input VAT)') : __('Recoverable (input tax credit)')" />
            <flux:switch wire:model="f_is_active" :label="__('Active')" />

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="filled">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button variant="primary" type="submit" data-test="tax-code-save-button">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="tax-agency-form" class="max-w-lg" wire:close="releaseAgencyEditLock">
        <form wire:submit="saveAgency" class="space-y-6">
            @if ($editLockToken && $editLockType === TaxAgency::class)
                <x-edit-lock.keeper :config="$this->editLockKeeper" :token="$editLockToken" />
            @endif
            <flux:heading size="lg">{{ $editingAgencyId ? __('Edit agency') : __('New agency') }}</flux:heading>
            {{-- Agencies are their own API resource (/api/v1/tax-agencies), so the
                 id a tax code references as `agency_id` belongs here too. --}}
            <x-api-id-hint :id="$editingAgencyId" field="agency_id" />

            @unless ($editingAgencyId)
                <flux:select
                    wire:model.live="a_catalog_key"
                    :label="__('Tax authority')"
                    :description="__('Pick a known authority to fill in the details, or choose Custom to enter your own.')"
                    data-test="agency-catalog"
                >
                    <flux:select.option value="">{{ __('Custom authority…') }}</flux:select.option>
                    @foreach ($this->authorityCatalog as $entry)
                        <flux:select.option :value="$entry['key']">{{ \App\Support\Locales::name($entry['name']) }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endunless

            <flux:input wire:model="a_name" :label="__('Name')" required data-test="agency-name" />

            <flux:input
                wire:model="a_registration_number"
                :label="__('Registration number')"
                :description="__('Tax registration number. Shown on invoices.')"
                maxlength="50"
                data-test="agency-registration-number"
            />

            <flux:select wire:model.live="a_payable_account_id" :label="__('Payable account')" data-test="agency-payable-account">
                <flux:select.option value="">{{ $editingAgencyId ? __('— Keep current account —') : __('Create a new account automatically') }}</flux:select.option>
                @foreach ($this->payableAccountOptions as $opt)
                    <flux:select.option :value="$opt->id">{{ $opt->code }} — {{ $opt->displayName() }}</flux:select.option>
                @endforeach
            </flux:select>

            @if (! $editingAgencyId && ! $a_payable_account_id)
                <flux:text class="-mt-4 text-sm text-muted-foreground" data-test="agency-account-hint">
                    {{ __('A Tax Payable account will be created automatically to hold tax collected for this authority.') }}
                </flux:text>
            @endif

            @if ($this->offersFlatRateScheme)
                <div class="space-y-4 rounded-lg border border-border p-4" data-test="agency-flat-rate">
                    <flux:switch
                        wire:model.live="a_flat_rate_on"
                        :label="__('Flat Rate Scheme')"
                        :description="__('Turn on if this VAT registration is on HMRC’s Flat Rate Scheme. The VAT return then works out what you owe as a flat percentage of your turnover including VAT, and input VAT is not reclaimed.')"
                        data-test="agency-flat-rate-switch"
                    />

                    @if ($a_flat_rate_on)
                        <div>
                            <div class="mb-1 grid grid-cols-[1fr_7rem_2rem] gap-2 text-sm font-medium">
                                <span>{{ __('From') }}</span>
                                <span>{{ __('Flat rate (%)') }}</span>
                                <span></span>
                            </div>
                            @foreach ($a_flat_rates as $i => $rate)
                                <div class="mb-2 grid grid-cols-[1fr_7rem_2rem] items-start gap-2" wire:key="agency-flat-rate-{{ $i }}">
                                    <div>
                                        <flux:input type="date" wire:model="a_flat_rates.{{ $i }}.from" :aria-label="__('From')" data-test="agency-flat-rate-from-{{ $i }}" />
                                        <flux:error name="a_flat_rates.{{ $i }}.from" />
                                    </div>
                                    <div>
                                        <flux:input wire:model="a_flat_rates.{{ $i }}.percent" inputmode="decimal" :aria-label="__('Flat rate (%)')" data-test="agency-flat-rate-percent-{{ $i }}" />
                                        <flux:error name="a_flat_rates.{{ $i }}.percent" />
                                    </div>
                                    <div>
                                        @if (count($a_flat_rates) > 1)
                                            <flux:button variant="ghost" size="sm" icon="trash" wire:click="removeFlatRate({{ $i }})" :aria-label="__('Remove flat rate')" data-test="agency-flat-rate-remove-{{ $i }}" />
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                            <flux:error name="a_flat_rates" />
                            <flux:button variant="ghost" size="xs" icon="plus" wire:click="addFlatRate" data-test="agency-flat-rate-add">{{ __('Add a rate change') }}</flux:button>
                            <flux:text class="mt-2 text-xs text-muted-foreground">
                                {{ __('Enter your flat rate from the day you joined the scheme. Add a row when the rate changes, for example when the first-year reduction of one percentage point ends.') }}
                            </flux:text>
                        </div>

                        <flux:input
                            type="date"
                            wire:model="a_flat_rate_left_on"
                            :label="__('Left the scheme on (optional)')"
                            :description="__('The first day back under the normal VAT rules. Leave blank while you are on the scheme.')"
                            data-test="agency-flat-rate-left-on"
                        />

                        <flux:select
                            wire:model="a_flat_rate_income_account_id"
                            :label="__('Flat rate income account')"
                            :description="__('Filing a return posts the difference between the flat rate VAT and the VAT you charged on sales here.')"
                            data-test="agency-flat-rate-income-account"
                        >
                            <flux:select.option value="">{{ $this->editingAgency?->flat_rate_income_account_id ? __('— Keep current account —') : __('Create a new account automatically') }}</flux:select.option>
                            @foreach ($this->flatRateIncomeAccountOptions as $opt)
                                <flux:select.option :value="$opt->id">{{ $opt->code }} — {{ $opt->displayName() }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:select
                            wire:model="a_flat_rate_expense_account_id"
                            :label="__('Irrecoverable VAT account')"
                            :description="__('Filing a return posts the input VAT the scheme does not let you reclaim here.')"
                            data-test="agency-flat-rate-expense-account"
                        >
                            <flux:select.option value="">{{ $this->editingAgency?->flat_rate_expense_account_id ? __('— Keep current account —') : __('Create a new account automatically') }}</flux:select.option>
                            @foreach ($this->flatRateExpenseAccountOptions as $opt)
                                <flux:select.option :value="$opt->id">{{ $opt->code }} — {{ $opt->displayName() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                </div>
            @endif

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="filled">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button variant="primary" type="submit" data-test="agency-save-button">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <x-edit-lock.takeover-modal :pending="$editLockPendingTakeover" />
</section>
