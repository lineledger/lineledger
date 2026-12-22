<?php

use Illuminate\Database\Eloquent\Builder;
use App\Enums\Activity;
use App\Livewire\Concerns\DeletesListRecords;
use App\Livewire\Attributes\RequiresSave;
use App\Livewire\Concerns\HoldsEditLock;
use App\Models\Company;
use App\Models\Contact;
use App\Support\Access\ContactSignIn;
use App\Support\Access\CurrentViewer;
use App\Support\Accounting\ControlAccountBalances;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Employees')] class extends Component {
    use DeletesListRecords;

    protected function listRecordQuery(): Builder
    {
        return Contact::query()->where('is_employee', true);
    }

    use HoldsEditLock;
    use WithPagination;
    public Company $company;

    #[Url(as: 'q')]
    public string $search = '';

    /** One-shot deep link (?edit={id}) that opens the edit form on load. */
    #[Url(as: 'edit')]
    public ?int $editRequest = null;

    /** One-shot deep link (?new=<name>) from the payee picker: opens the create form prefilled. */
    #[Url(as: 'new')]
    public ?string $newRequest = null;

    public bool $showInactive = false;

    public ?int $editingId = null;

    public string $f_display_name = '';

    public string $f_first_name = '';

    public string $f_last_name = '';

    public string $f_email = '';

    public string $f_phone = '';

    public string $f_job_title = '';

    public string $f_employee_id = '';

    public string $f_billing_line1 = '';

    public string $f_billing_city = '';

    public string $f_billing_region = '';

    public string $f_billing_postal_code = '';

    public string $f_notes = '';

    public bool $f_is_active = true;

    public function mount(Company $company): void
    {
        $this->company = $company;

        // Deep link from a contact link (ContactLinkResolver) or global search.
        // Nulling the request makes Livewire drop ?edit= on first render, so
        // reload/back doesn't reopen the form. Role-scoped: a vendor or
        // customer id is ignored here, and foreign ids are hidden by CompanyScope.
        if ($this->editRequest !== null) {
            if (Contact::where('is_employee', true)->whereKey($this->editRequest)->exists()) {
                $this->openEdit($this->editRequest);
            }

            $this->editRequest = null;
        }

        // Deep link from the cheque/expense payee picker ("Create … as a new
        // employee"). openCreate() resets the form, so the prefill comes after
        // it; nulled for the same reason as ?edit= above.
        if ($this->newRequest !== null) {
            $this->openCreate();
            $this->f_display_name = mb_substr(trim($this->newRequest), 0, 255);
            $this->newRequest = null;
        }
    }

    public function openCreate(): void
    {
        $this->releaseEditLock();
        $this->resetForm();
        Flux::modal('employee-form')->show();
    }

    public function openEdit(int $id): void
    {
        $c = Contact::where('is_employee', true)->findOrFail($id);

        if (! $this->acquireEditLock($c, reopen: 'openEdit', reopenArgs: [$id])) {
            return;
        }

        $this->editingId = $c->id;
        $this->f_display_name = $c->display_name;
        $this->f_first_name = $c->first_name ?? '';
        $this->f_last_name = $c->last_name ?? '';
        $this->f_email = $c->email ?? '';
        $this->f_phone = $c->phone ?? '';
        $this->f_job_title = $c->job_title ?? '';
        $this->f_employee_id = $c->employee_id ?? '';
        $this->f_billing_line1 = $c->billing_line1 ?? '';
        $this->f_billing_city = $c->billing_city ?? '';
        $this->f_billing_region = $c->billing_region ?? '';
        $this->f_billing_postal_code = $c->billing_postal_code ?? '';
        $this->f_notes = $c->notes ?? '';
        $this->f_is_active = $c->is_active;

        Flux::modal('employee-form')->show();
    }

    #[RequiresSave('editingId')]
    public function save(): void
    {
        if ($this->editingId !== null && ! $this->ensureEditLockForSave(Contact::class, $this->editingId)) {
            return;
        }

        $validated = $this->validate([
            'f_display_name' => ['required', 'string', 'max:255'],
            'f_first_name' => ['nullable', 'string', 'max:100'],
            'f_last_name' => ['nullable', 'string', 'max:100'],
            'f_email' => ['nullable', 'email', 'max:255'],
            'f_phone' => ['nullable', 'string', 'max:50'],
            'f_job_title' => ['nullable', 'string', 'max:255'],
            'f_employee_id' => ['nullable', 'string', 'max:50'],
            'f_billing_line1' => ['nullable', 'string', 'max:255'],
            'f_billing_city' => ['nullable', 'string', 'max:120'],
            'f_billing_region' => ['nullable', 'string', 'max:120'],
            'f_billing_postal_code' => ['nullable', 'string', 'max:20'],
            'f_notes' => ['nullable', 'string'],
            'f_is_active' => ['boolean'],
        ]);

        $payload = [
            'display_name' => $validated['f_display_name'],
            'first_name' => $validated['f_first_name'] ?: null,
            'last_name' => $validated['f_last_name'] ?: null,
            'email' => $validated['f_email'] ?: null,
            'phone' => $validated['f_phone'] ?: null,
            'job_title' => $validated['f_job_title'] ?: null,
            'employee_id' => $validated['f_employee_id'] ?: null,
            'billing_line1' => $validated['f_billing_line1'] ?: null,
            'billing_city' => $validated['f_billing_city'] ?: null,
            'billing_region' => $validated['f_billing_region'] ?: null,
            'billing_postal_code' => $validated['f_billing_postal_code'] ?: null,
            'notes' => $validated['f_notes'] ?: null,
            'is_active' => $validated['f_is_active'],
        ];

        if ($this->editingId) {
            $contact = Contact::where('is_employee', true)->findOrFail($this->editingId);
            abort_unless($contact->company_id === $this->company->id, 403);
            ContactSignIn::ensureMayChangeEmail($contact, $payload['email'], 'f_email');
            $contact->update([...$payload, 'is_employee' => true]);
        } else {
            Contact::create([...$payload, 'is_employee' => true]);
        }

        $this->completeEditLockSave();
        Flux::modal('employee-form')->close();
        $this->resetForm();

        Flux::toast(variant: 'success', text: __('Employee saved.'));
    }

    #[Computed]
    public function employees()
    {
        return Contact::query()
            ->where('is_employee', true)
            ->when(! $this->showInactive, fn ($q) => $q->where('is_active', true))
            ->when($this->search !== '', fn ($q) => $q->where(function ($q) {
                $q->where('display_name', 'like', '%'.$this->search.'%')
                    ->orWhere('email', 'like', '%'.$this->search.'%');
            }))
            ->orderBy('display_name')
            ->paginate(25);
    }

    /**
     * What each employee on this page is owed: their reimbursements, plus any
     * ordinary bills when they are a vendor too. Never pay, which has accounts
     * of its own.
     *
     * @return array<int, int> contact id => cents
     */
    #[Computed]
    public function owedCents(): array
    {
        if (! $this->showsBalances()) {
            return [];
        }

        $employees = $this->employees->getCollection();
        $reimbursements = ControlAccountBalances::reimbursements($this->company->id, $employees->modelKeys());

        return $employees
            ->mapWithKeys(fn (Contact $employee): array => [
                $employee->id => (int) $employee->ap_balance_cents + ($reimbursements[$employee->id] ?? 0),
            ])
            ->all();
    }

    /** Whether the signed-in member may see what employees are owed. */
    #[Computed]
    public function showsBalances(): bool
    {
        return CurrentViewer::canViewBalances(Activity::Employees);
    }

    private function resetForm(): void
    {
        $this->reset([
            'editingId', 'f_display_name', 'f_first_name', 'f_last_name', 'f_email', 'f_phone',
            'f_job_title', 'f_employee_id', 'f_billing_line1', 'f_billing_city', 'f_billing_region',
            'f_billing_postal_code', 'f_notes',
        ]);
        $this->f_is_active = true;
    }
}; ?>

<section class="w-full">
    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Employees') }}</flux:heading>
            <flux:subheading>{{ __('Employees who submit expense reimbursements.') }}</flux:subheading>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="openCreate" data-test="new-employee-button">
            {{ __('New employee') }}
        </flux:button>
    </div>

    <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:gap-4">
        <flux:input wire:model.live.debounce.300ms="search" placeholder="{{ __('Search name or email…') }}" icon="magnifying-glass" class="sm:max-w-md" />
        <flux:switch wire:model.live="showInactive" :label="__('Show inactive')" />
    </div>

    {{-- Mobile: stacked cards --}}
    <div class="space-y-3 lg:hidden">
        @forelse ($this->employees as $employee)
            <div wire:click="openEdit({{ $employee->id }})" class="block cursor-pointer rounded-lg border border-border p-4 @if(! $employee->is_active) opacity-50 @endif" data-test="employee-card">
                <div class="flex items-center justify-between gap-2">
                    <span class="font-medium">{{ $employee->display_name }}</span>
                    @if ($this->showsBalances)
                        <div class="text-right"><div class="font-mono font-semibold">{{ number_format($this->owedCents[$employee->id] / 100, 2) }}</div></div>
                    @endif
                </div>
                <div class="mt-1 text-sm text-muted-foreground">{{ $employee->email }}</div>
            </div>
        @empty
            <flux:text class="block py-8 text-center text-muted-foreground">{{ __('No employees yet.') }}</flux:text>
        @endforelse
    </div>

    <div class="hidden overflow-x-auto rounded-lg border border-border lg:block">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('Name') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Email') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Phone') }}</th>
                    @if ($this->showsBalances)
                        <th class="px-4 py-2 text-right">{{ __('Owed to employee') }}</th>
                    @endif
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($this->employees as $employee)
                    <tr data-test="employee-row" class="@if(! $employee->is_active) opacity-50 @endif">
                        <td class="px-4 py-2">{{ $employee->display_name }}</td>
                        <td class="px-4 py-2 text-muted-foreground">{{ $employee->email }}</td>
                        <td class="px-4 py-2 text-muted-foreground">{{ $employee->phone }}</td>
                        @if ($this->showsBalances)
                            <td class="px-4 py-2 text-right font-mono">{{ number_format($this->owedCents[$employee->id] / 100, 2) }}</td>
                        @endif
                        <td class="px-4 py-2 text-right">
                            <flux:button variant="ghost" size="sm" icon="pencil" wire:click="openEdit({{ $employee->id }})" />
                            @if (! $employee->is_active)
                                @callable($this, 'deleteListRecord')
                                <flux:button variant="ghost" size="sm" icon="trash" wire:click="deleteListRecord({{ $employee->id }})" wire:confirm="{{ __('Delete :name for good? Only a record nothing uses can be deleted, and the audit log keeps a copy.', ['name' => $employee->display_name]) }}" data-test="delete-list-record" />
                                @endcallable
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $this->showsBalances ? 5 : 4 }}" class="px-4 py-8 text-center text-muted-foreground">{{ __('No employees yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $this->employees->links() }}</div>

    <flux:modal name="employee-form" class="max-w-xl" wire:close="releaseEditLock">
        <form wire:submit="save" class="space-y-6">
            @if ($editLockToken)
                <x-edit-lock.keeper :config="$this->editLockKeeper" :token="$editLockToken" />
            @endif
            <flux:heading size="lg">{{ $editingId ? __('Edit employee') : __('New employee') }}</flux:heading>

            <flux:input wire:model="f_display_name" :label="__('Display name')" required data-test="employee-display-name" />

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <flux:input wire:model="f_first_name" :label="__('First name')" />
                <flux:input wire:model="f_last_name" :label="__('Last name')" />
                <flux:input wire:model="f_email" type="email" :label="__('Email')" />
                <flux:input wire:model="f_phone" :label="__('Phone')" />
                <flux:input wire:model="f_job_title" :label="__('Job title')" />
                <flux:input wire:model="f_employee_id" :label="__('Employee ID')" :placeholder="__('e.g. EMP-014')" />
            </div>

            {{-- The API's id for this person, shown only once they exist. Distinct
                 from the Employee ID above, which is whatever payroll code the
                 company types in. Same idea as Account ID (API) on the Accounts
                 page: the one thing an integrator cannot work out from the UI. --}}
            @if ($editingId)
                <div>
                    <flux:label>{{ __('Contact ID (API)') }}</flux:label>
                    <div class="mt-1 font-mono text-sm text-muted-foreground" data-test="employee-api-id">{{ $editingId }}</div>
                    <flux:text size="sm" class="mt-1 text-muted-foreground">
                        {{ __('Pass this as sales_rep_id to credit this employee with a sale, or as contact_id on their expense records.') }}
                    </flux:text>
                </div>
            @endif

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <flux:input wire:model="f_billing_line1" :label="__('Address')" class="md:col-span-2" />
                <flux:input wire:model="f_billing_city" :label="__('City')" />
                <flux:input wire:model="f_billing_region" :label="__('Province')" />
                <flux:input wire:model="f_billing_postal_code" :label="__('Postal code')" />
            </div>

            <flux:textarea wire:model="f_notes" :label="__('Notes')" rows="2" />

            <flux:switch wire:model="f_is_active" :label="__('Active')" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" type="submit" data-test="employee-save-button">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <x-edit-lock.takeover-modal :pending="$editLockPendingTakeover" />
</section>
