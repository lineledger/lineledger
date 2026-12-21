<?php

use Illuminate\Database\Eloquent\Builder;
use App\Livewire\Concerns\DeletesListRecords;
use App\Actions\MasterData\SavePaymentTerm;
use App\Livewire\Attributes\RequiresSave;
use App\Livewire\Concerns\HoldsEditLock;
use App\Models\Company;
use App\Models\PaymentTerm;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Payment terms')] class extends Component {
    use DeletesListRecords;

    protected function listRecordQuery(): Builder
    {
        return PaymentTerm::query();
    }

    use HoldsEditLock;

    public Company $company;

    public ?int $editingId = null;

    public function mount(Company $company): void
    {
        $this->company = $company;
    }

    public string $f_name = '';

    public int $f_days = 30;

    public bool $f_is_active = true;

    public function openCreate(): void
    {
        $this->releaseEditLock();
        $this->reset(['editingId', 'f_name', 'f_days']);
        $this->f_days = 30;
        $this->f_is_active = true;
        Flux::modal('terms-form')->show();
    }

    public function openEdit(int $id): void
    {
        $t = PaymentTerm::findOrFail($id);

        if (! $this->acquireEditLock($t, reopen: 'openEdit', reopenArgs: [$id])) {
            return;
        }

        $this->editingId = $t->id;
        $this->f_name = $t->name;
        $this->f_days = (int) $t->days;
        $this->f_is_active = $t->is_active;
        Flux::modal('terms-form')->show();
    }

    #[RequiresSave('editingId')]
    public function save(): void
    {
        if ($this->editingId !== null && ! $this->ensureEditLockForSave(PaymentTerm::class, $this->editingId)) {
            return;
        }

        $validated = $this->validate([
            'f_name' => ['required', 'string', 'max:255'],
            'f_days' => ['required', 'integer', 'min:0', 'max:365'],
            'f_is_active' => ['boolean'],
        ]);

        $editing = $this->editingId ? PaymentTerm::findOrFail($this->editingId) : null;
        abort_if($editing !== null && $editing->company_id !== $this->company->id, 403);

        app(SavePaymentTerm::class)->handle([
            'name' => $validated['f_name'],
            'days' => $validated['f_days'],
            'is_active' => $validated['f_is_active'],
        ], $editing);

        $this->completeEditLockSave();
        Flux::modal('terms-form')->close();
        Flux::toast(variant: 'success', text: __('Term saved.'));
    }

    #[Computed]
    public function terms()
    {
        return PaymentTerm::query()->orderBy('days')->get();
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :heading="__('Payment terms')" :subheading="__('Used to compute invoice and bill due dates.')">
        <div class="mb-4 flex justify-end">
            <flux:button variant="primary" icon="plus" wire:click="openCreate" data-test="new-term-button">{{ __('New term') }}</flux:button>
        </div>

        <div class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-sm">
                <thead class="bg-muted">
                    <tr>
                        <th class="px-4 py-2 text-left">{{ __('Name') }}</th>
                        <th class="px-4 py-2 text-right">{{ __('Days') }}</th>
                        <th class="px-4 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach ($this->terms as $t)
                        <tr data-test="term-row" class="@if(! $t->is_active) opacity-50 @endif">
                            <td class="px-4 py-2">{{ \App\Support\Locales::name($t->name) }}</td>
                            <td class="px-4 py-2 text-right">{{ $t->days }}</td>
                            <td class="px-4 py-2 text-right">
                                <flux:button variant="ghost" size="sm" icon="pencil" wire:click="openEdit({{ $t->id }})" />
                                @if (! $t->is_active)
                                    @callable($this, 'deleteListRecord')
                                    <flux:button variant="ghost" size="sm" icon="trash" wire:click="deleteListRecord({{ $t->id }})" wire:confirm="{{ __('Delete :name for good? Only a record nothing uses can be deleted, and the audit log keeps a copy.', ['name' => $t->name]) }}" data-test="delete-list-record" />
                                    @endcallable
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-pages::settings.layout>

    <flux:modal name="terms-form" class="max-w-lg" wire:close="releaseEditLock">
        <form wire:submit="save" class="space-y-6">
            @if ($editLockToken)
                <x-edit-lock.keeper :config="$this->editLockKeeper" :token="$editLockToken" />
            @endif
            <flux:heading size="lg">{{ $editingId ? __('Edit term') : __('New term') }}</flux:heading>
            <x-api-id-hint :id="$editingId" field="terms_id" />
            <flux:input wire:model="f_name" :label="__('Name')" required data-test="term-name" />
            <flux:input type="number" wire:model="f_days" :label="__('Days')" min="0" max="365" required data-test="term-days" />
            <flux:switch wire:model="f_is_active" :label="__('Active')" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="filled">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button variant="primary" type="submit" data-test="term-save-button">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <x-edit-lock.takeover-modal :pending="$editLockPendingTakeover" />
</section>
