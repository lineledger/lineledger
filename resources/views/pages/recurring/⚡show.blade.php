<?php

use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Enums\ScheduledWork;
use App\Livewire\Attributes\GuardsEditLock;
use App\Livewire\Attributes\Requires;
use App\Livewire\Concerns\ShowsEditLock;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\RecurringDocument;
use App\Services\Recurring\RecurringDocumentGenerator;
use App\Services\Recurring\ScheduleRefusal;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use App\Support\Access\RecordRedirect;

new #[Title('Recurring schedule')] class extends Component {
    use ShowsEditLock;

    public Company $company;

    public RecurringDocument $recurring;

    protected function editLockRecord(): ?Model
    {
        return $this->recurring;
    }

    public function mount(Company $company, RecurringDocument $recurring): void
    {
        $this->company = $company;
        $this->recurring = $recurring->load(['lines.account', 'lines.taxCode', 'contact', 'terms']);
    }

    #[Requires(null, PermissionAction::Modify)]
    #[GuardsEditLock]
    public function pauseSchedule(): void
    {
        $this->recurring->update(['is_active' => false]);
        $this->recurring->refresh();
        Flux::toast(variant: 'success', text: __('Schedule paused.'));
    }

    #[Requires(null, PermissionAction::Modify)]
    #[GuardsEditLock]
    public function resumeSchedule(): void
    {
        $this->recurring->update(['is_active' => true, 'paused_reason' => null]);
        $this->recurring->refresh();
        Flux::toast(variant: 'success', text: __('Schedule resumed.'));
    }

    #[Requires(null, PermissionAction::Modify)]
    #[Requires([Activity::Invoices, Activity::Bills], PermissionAction::Create)]
    #[GuardsEditLock]
    public function generateNow(RecurringDocumentGenerator $generator): void
    {
        try {
            $document = $generator->generateOne($this->recurring);
        } catch (Throwable $e) {
            Flux::toast(variant: 'danger', text: ScheduleRefusal::reasonOrThrow($e));

            return;
        }

        $this->recurring->refresh();

        if ($document instanceof Invoice) {
            if ($document->journal_entry_id === null && $this->autoPostProblem !== null) {
                Flux::toast(variant: 'warning', text: $this->autoPostProblem);
            }

            $this->redirectRoute(RecordRedirect::route('invoices.edit'), ['company' => $this->company->slug, 'invoice' => $document->id], navigate: true);

            return;
        }

        $this->redirectRoute(RecordRedirect::route('bills.edit'), ['company' => $this->company->slug, 'bill' => $document->id], navigate: true);
    }

    #[Requires(null, PermissionAction::Delete)]
    #[GuardsEditLock]
    public function deleteSchedule(): void
    {
        $this->recurring->delete();
        Flux::toast(variant: 'success', text: __('Schedule deleted.'));
        $this->redirectRoute('recurring.index', ['company' => $this->company->slug], navigate: true);
    }

    #[Computed]
    public function generated()
    {
        $query = $this->recurring->isInvoice()
            ? Invoice::query()->where('recurring_document_id', $this->recurring->id)
            : Bill::query()->where('recurring_document_id', $this->recurring->id);

        return $query->with('contact')->orderByDesc('id')->limit(50)->get();
    }

    /**
     * Why invoices of this schedule are left as drafts although it is set to
     * post them, or null. Stays until the last of them is posted or deleted.
     */
    #[Computed]
    public function autoPostProblem(): ?string
    {
        $refused = $this->recurring->waitingPostProblem();
        $code = $this->recurring->is_active || $refused !== null ? $this->recurring->taxCodeBlockingAutoPost() : null;

        return match (true) {
            $code !== null => __('Tax code :code has no tax agency, so this schedule\'s invoices are left as drafts instead of being posted. Choose its agency in Settings → Lists → Tax codes, then post those drafts.', ['code' => $code->code]),
            $refused !== null => trans_choice('An invoice could not be posted, so it was left as a draft. Fix the cause, then post the draft below. Reason: :reason|:count invoices could not be posted, so they were left as drafts. Fix the cause, then post the drafts below. Latest reason: :reason', $this->recurring->refusedDrafts()->count(), ['reason' => \App\Support\Locales::name($refused)]),
            default => null,
        };
    }

    #[Computed]
    public function resumable(): bool
    {
        return ! $this->recurring->is_active && $this->recurring->next_run_date !== null;
    }
}; ?>

<section class="w-full">
    <x-edit-lock.banner :lock="$this->editLockBanner" />

    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ $recurring->name ?: __('Untitled schedule') }}</flux:heading>
            <flux:subheading>
                @if ($recurring->isInvoice())
                    {{ __('Recurring invoice') }}
                @else
                    {{ __('Recurring bill') }}
                @endif
                — {{ optional($recurring->contact)->display_name }}
            </flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($recurring->is_active)
                @callable($this, 'generateNow')
                <flux:button variant="primary" class="!hidden lg:!inline-flex" icon="bolt" wire:click="generateNow" data-test="generate-now-button">{{ __('Generate now') }}</flux:button>
                @endcallable
            @endif

            <flux:dropdown align="end">
                <flux:button icon:trailing="chevron-down" data-test="recurring-actions-menu">{{ __('Actions') }}</flux:button>
                <flux:menu>
                    @if ($recurring->is_active)
                        @callable($this, 'generateNow')
                        <flux:menu.item class="lg:hidden" icon="bolt" wire:click="generateNow" data-test="generate-now-menu-item">{{ __('Generate now') }}</flux:menu.item>
                        @endcallable
                    @endif
                    @reaches('recurring.edit')
                    <flux:menu.item icon="pencil-square" :href="route('recurring.edit', ['company' => $company->slug, 'recurring' => $recurring->id])" wire:navigate data-test="edit-recurring-button">
                        {{ __('Edit') }}
                    </flux:menu.item>
                    @endreaches
                    @if ($recurring->is_active)
                        @callable($this, 'pauseSchedule')
                        <flux:menu.item icon="pause" wire:click="pauseSchedule" data-test="pause-button">{{ __('Pause') }}</flux:menu.item>
                        @endcallable
                    @elseif ($this->resumable)
                        @callable($this, 'resumeSchedule')
                        <flux:menu.item icon="play" wire:click="resumeSchedule" data-test="resume-button">{{ __('Resume') }}</flux:menu.item>
                        @endcallable
                    @endif
                    <flux:menu.separator />
                    @callable($this, 'deleteSchedule')
                    <flux:menu.item icon="trash" variant="danger" wire:click="deleteSchedule" wire:confirm="{{ __('Delete this recurring schedule?') }}" data-test="delete-button">{{ __('Delete') }}</flux:menu.item>
                    @endcallable
                </flux:menu>
            </flux:dropdown>
        </div>
    </div>

    @if ($recurring->is_active)
    <x-paused-scheduled-work :company="$company" :work="ScheduledWork::RecurringDocuments">
        <flux:link :href="route('recurring.index', ['company' => $company->slug])" wire:navigate>{{ __('Turn them on from the list of schedules') }}</flux:link>
    </x-paused-scheduled-work>
    @endif

    @if ($recurring->paused_reason)
        <flux:callout variant="warning" icon="exclamation-triangle" class="mb-6" :heading="__('Paused — needs attention')">
            {{ \App\Support\Locales::name($recurring->paused_reason) }}
        </flux:callout>
    @endif
    @if ($this->autoPostProblem)
        <flux:callout variant="warning" icon="exclamation-triangle" class="mb-6" :heading="__('Needs attention')" data-test="auto-post-problem">
            {{ $this->autoPostProblem }}
        </flux:callout>
    @endif

    <div class="mb-6 grid grid-cols-2 gap-4 md:grid-cols-4">
        <div>
            <flux:text size="sm" class="text-muted-foreground">{{ __('Frequency') }}</flux:text>
            <flux:heading>{{ $recurring->frequency->label() }}@if ($recurring->frequency->usesDayOfMonth() && ! $recurring->scheduleDayAnchor()->usesDayOfMonth()) · {{ $recurring->scheduleDayAnchor()->shortLabel() }}@endif</flux:heading>
        </div>
        <div>
            <flux:text size="sm" class="text-muted-foreground">{{ __('Next run') }}</flux:text>
            <flux:heading>{{ $recurring->next_run_date?->toDateString() ?? '—' }}</flux:heading>
        </div>
        <div>
            <flux:text size="sm" class="text-muted-foreground">{{ __('Generated') }}</flux:text>
            <flux:heading>{{ $recurring->occurrences_generated }}</flux:heading>
        </div>
        <div>
            <flux:text size="sm" class="text-muted-foreground">{{ __('Status') }}</flux:text>
            <flux:heading>
                @if ($recurring->paused_reason || $this->autoPostProblem)
                    {{ __('Needs attention') }}
                @elseif ($recurring->hasEnded())
                    {{ __('Ended') }}
                @elseif (! $recurring->is_active || $company->pausesScheduledWork(ScheduledWork::RecurringDocuments))
                    {{ __('Paused') }}
                @else
                    {{ __('Active') }}
                @endif
            </flux:heading>
        </div>
    </div>

    <flux:separator :text="__('Template line items')" class="mb-4" />

    <div class="mb-8 overflow-x-auto rounded-lg border border-border">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('Description') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Account') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Qty') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Unit price') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Tax') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @foreach ($recurring->lines as $line)
                    <tr>
                        <td class="px-4 py-2">{{ $line->description }}</td>
                        <td class="px-4 py-2">{{ optional($line->account)->code }} — {{ optional($line->account)->displayName() }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ rtrim(rtrim((string) $line->quantity, '0'), '.') ?: '0' }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($line->unit_price_cents / 100, 2) }}</td>
                        <td class="px-4 py-2">{{ optional($line->taxCode)->label() ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <flux:separator :text="__('Generated documents')" class="mb-4" />

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('Date') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Number') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Total') }}</th>
                    <th class="px-4 py-2">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($this->generated as $doc)
                    <tr class="hover:bg-muted">
                        <td class="px-4 py-2 whitespace-nowrap">{{ ($recurring->isInvoice() ? $doc->invoice_date : $doc->bill_date)->toDateString() }}</td>
                        <td class="px-4 py-2 font-mono">
                            <a href="{{ $recurring->isInvoice()
                                ? route('invoices.show', ['company' => $company->slug, 'invoice' => $doc->id])
                                : route('bills.show', ['company' => $company->slug, 'bill' => $doc->id]) }}" wire:navigate class="underline">
                                {{ $recurring->isInvoice() ? $doc->invoice_no : $doc->bill_no }}
                            </a>
                        </td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($doc->total_cents / 100, 2) }}</td>
                        <td class="px-4 py-2"><flux:badge size="sm">{{ $doc->status->label() }}</flux:badge></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-4 py-8 text-center text-muted-foreground">{{ __('Nothing generated yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
