<?php

use App\Actions\MasterData\SaveMembershipLevel;
use App\Enums\AccountType;
use App\Enums\RecurrenceFrequency;
use App\Livewire\Attributes\RequiresSave;
use App\Livewire\Concerns\HoldsEditLock;
use App\Models\Account;
use App\Models\Company;
use App\Models\MembershipLevel;
use App\Models\PaymentTerm;
use App\Models\TaxCode;
use App\Rules\MoneyString;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Membership levels')] class extends Component {
    use HoldsEditLock;

    public Company $company;

    public ?int $editingId = null;

    public string $f_name = '';

    public string $f_dues = '';

    public string $f_billing_frequency = 'annual';

    public ?int $f_revenue_account_id = null;

    public ?int $f_default_terms_id = null;

    /** @var array<int, int|string> Up to two default taxes, first = primary */
    public array $f_default_tax_code_ids = [];

    public bool $f_is_active = true;

    public function mount(Company $company): void
    {
        $this->company = $company;

        abort_unless($company->tracksMembership(), 403);
    }

    public function openCreate(): void
    {
        $this->releaseEditLock();
        $this->reset(['editingId', 'f_name', 'f_dues', 'f_billing_frequency', 'f_revenue_account_id', 'f_default_terms_id', 'f_default_tax_code_ids', 'f_is_active']);
        $this->f_billing_frequency = RecurrenceFrequency::Annual->value;
        $this->f_is_active = true;
        Flux::modal('membership-level-form')->show();
    }

    public function openEdit(int $id): void
    {
        $level = MembershipLevel::findOrFail($id);

        if (! $this->acquireEditLock($level, reopen: 'openEdit', reopenArgs: [$id])) {
            return;
        }

        $this->editingId = $level->id;
        $this->f_name = $level->name;
        $this->f_dues = $level->default_dues_cents ? Money::fromCents($level->default_dues_cents)->toDecimalString() : '';
        $this->f_billing_frequency = $level->billing_frequency->value;
        $this->f_revenue_account_id = $level->revenue_account_id;
        $this->f_default_terms_id = $level->default_terms_id;
        $this->f_default_tax_code_ids = array_values(array_filter([$level->default_tax_code_id, $level->default_secondary_tax_code_id]));
        $this->f_is_active = $level->is_active;
        Flux::modal('membership-level-form')->show();
    }

    #[RequiresSave('editingId')]
    public function save(): void
    {
        if ($this->editingId !== null && ! $this->ensureEditLockForSave(MembershipLevel::class, $this->editingId)) {
            return;
        }

        $validated = $this->validate([
            'f_name' => ['required', 'string', 'max:255'],
            'f_dues' => ['nullable', 'string', MoneyString::notNegative()],
            'f_billing_frequency' => ['required', Rule::enum(RecurrenceFrequency::class)],
            'f_revenue_account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $this->company->id)],
            'f_default_terms_id' => ['nullable', 'integer', Rule::exists('payment_terms', 'id')->where('company_id', $this->company->id)],
            'f_default_tax_code_ids' => ['array', 'max:2'],
            'f_default_tax_code_ids.*' => ['integer', 'distinct', Rule::exists('tax_codes', 'id')->where('company_id', $this->company->id)],
            'f_is_active' => ['boolean'],
        ]);

        $editing = $this->editingId ? MembershipLevel::findOrFail($this->editingId) : null;
        abort_if($editing !== null && $editing->company_id !== $this->company->id, 403);

        app(SaveMembershipLevel::class)->handle([
            'name' => $validated['f_name'],
            'default_dues_cents' => trim($this->f_dues) !== '' ? Money::fromString($this->f_dues)->cents : 0,
            'billing_frequency' => $validated['f_billing_frequency'],
            'revenue_account_id' => $validated['f_revenue_account_id'] ?: null,
            'default_terms_id' => $validated['f_default_terms_id'] ?: null,
            'default_tax_code_id' => $validated['f_default_tax_code_ids'][0] ?? null,
            'default_secondary_tax_code_id' => $validated['f_default_tax_code_ids'][1] ?? null,
            'is_active' => $validated['f_is_active'],
        ], $editing);

        $this->completeEditLockSave();
        Flux::modal('membership-level-form')->close();
        Flux::toast(variant: 'success', text: __('Membership level saved.'));
    }

    #[Computed]
    public function levels()
    {
        return MembershipLevel::query()->with('revenueAccount')->orderBy('name')->get();
    }

    #[Computed]
    public function incomeAccounts()
    {
        return Account::query()->where('type', AccountType::Income->value)->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']);
    }

    #[Computed]
    public function paymentTerms()
    {
        return PaymentTerm::query()->orderBy('name')->get(['id', 'name']);
    }

    #[Computed]
    public function taxCodes()
    {
        return TaxCode::query()->offeredForSales($this->f_default_tax_code_ids)->orderBy('code')->get(['id', 'code', 'name']);
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :heading="__('Membership levels')" :subheading="__('Define membership tiers and their default dues. Dues are billed to members as invoices.')">
        <div class="mb-4 flex justify-end">
            <flux:button variant="primary" icon="plus" wire:click="openCreate" data-test="new-membership-level-button">{{ __('New level') }}</flux:button>
        </div>

        <div class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-sm">
                <thead class="bg-muted">
                    <tr>
                        <th class="px-4 py-2 text-left">{{ __('Name') }}</th>
                        <th class="px-4 py-2 text-right">{{ __('Default dues') }}</th>
                        <th class="px-4 py-2 text-left">{{ __('Billing') }}</th>
                        <th class="px-4 py-2 text-left">{{ __('Revenue account') }}</th>
                        <th class="px-4 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($this->levels as $level)
                        <tr data-test="membership-level-row" class="@if (! $level->is_active) opacity-50 @endif">
                            <td class="px-4 py-2">{{ $level->name }}</td>
                            <td class="px-4 py-2 text-right font-mono">{{ Money::fromCents($level->default_dues_cents, $company->currency_code) }}</td>
                            <td class="px-4 py-2">{{ $level->billing_frequency->label() }}</td>
                            <td class="px-4 py-2 text-muted-foreground">{{ $level->revenueAccount ? $level->revenueAccount->code.' — '.$level->revenueAccount->displayName() : __('—') }}</td>
                            <td class="px-4 py-2 text-right">
                                <flux:button variant="ghost" size="sm" icon="pencil" wire:click="openEdit({{ $level->id }})" />
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 py-6 text-center text-muted-foreground">{{ __('No membership levels yet.') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-pages::settings.layout>

    <flux:modal name="membership-level-form" class="max-w-lg" wire:close="releaseEditLock">
        <form wire:submit="save" class="space-y-6">
            @if ($editLockToken)
                <x-edit-lock.keeper :config="$this->editLockKeeper" :token="$editLockToken" />
            @endif
            <flux:heading size="lg">{{ $editingId ? __('Edit level') : __('New level') }}</flux:heading>
            <flux:input wire:model="f_name" :label="__('Name')" required data-test="membership-level-name" />
            <div class="grid grid-cols-2 gap-4">
                <flux:input wire:model="f_dues" :label="__('Default dues')" placeholder="0.00" data-test="membership-level-dues" />
                <flux:select wire:model="f_billing_frequency" :label="__('Billing frequency')" data-test="membership-level-frequency">
                    @foreach (RecurrenceFrequency::options() as $option)
                        <flux:select.option value="{{ $option['value'] }}">{{ $option['label'] }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <flux:select wire:model="f_revenue_account_id" :label="__('Revenue account')" data-test="membership-level-revenue-account">
                <flux:select.option value="">{{ __('Select an account') }}</flux:select.option>
                @foreach ($this->incomeAccounts as $account)
                    <flux:select.option value="{{ $account->id }}">{{ $account->code }} — {{ $account->displayName() }}</flux:select.option>
                @endforeach
            </flux:select>
            <div class="grid grid-cols-2 gap-4">
                <flux:select wire:model="f_default_terms_id" :label="__('Default terms')">
                    <flux:select.option value="">{{ __('None') }}</flux:select.option>
                    @foreach ($this->paymentTerms as $term)
                        <flux:select.option value="{{ $term->id }}">{{ \App\Support\Locales::name($term->name) }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:field>
                    <flux:label>{{ __('Default tax codes') }}</flux:label>
                    <x-tax-picker model="f_default_tax_code_ids" :options="$this->taxCodes" :selected="$f_default_tax_code_ids" :empty="__('— None —')" named test="membership-level-default-tax" />
                    <flux:error name="f_default_tax_code_ids" />
                </flux:field>
            </div>
            <flux:switch wire:model="f_is_active" :label="__('Active')" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="filled">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button variant="primary" type="submit" data-test="membership-level-save-button">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <x-edit-lock.takeover-modal :pending="$editLockPendingTakeover" />
</section>
