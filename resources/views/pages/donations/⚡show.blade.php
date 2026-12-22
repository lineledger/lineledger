<?php

use App\Enums\PermissionAction;
use App\Exceptions\EditLocks\RecordEditLockedException;
use App\Livewire\Attributes\GuardsEditLock;
use App\Livewire\Attributes\Requires;
use App\Livewire\Concerns\DeletesTransaction;
use App\Livewire\Concerns\ShowsEditLock;
use App\Models\Company;
use App\Models\Donation;
use App\Models\User;
use App\Services\EditLocks\EditLockManager;
use App\Services\Fundraising\DonationPoster;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Donation')] class extends Component {
    use DeletesTransaction;
    use ShowsEditLock;

    public Company $company;

    public Donation $donation;

    protected function editLockRecord(): ?Model
    {
        return $this->donation;
    }

    public function mount(Company $company, Donation $donation): void
    {
        $this->company = $company;

        abort_unless($company->tracksFundraising(), 403);
        abort_unless($donation->company_id === $company->id, 404);

        $this->donation = $donation->load('contact', 'fund', 'journalEntry', 'depositToAccount', 'donationReceipt');
    }

    #[Requires(null, PermissionAction::Modify)]
    #[GuardsEditLock]
    public function post(): void
    {
        try {
            app(DonationPoster::class)->post($this->donation);
        } catch (\Throwable $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        $this->donation->refresh()->load('journalEntry');
        Flux::toast(variant: 'success', text: __('Donation posted.'));
    }

    #[Requires(null, PermissionAction::Delete)]
    #[GuardsEditLock]
    public function void(): void
    {
        // Voiding also voids the donation's official receipt, so it waits while
        // someone else has that receipt open, and an editor who opened it
        // earlier can't save over it afterwards.
        $receipt = $this->donation->donationReceipt;
        $voidsReceipt = $receipt !== null && ! $receipt->isVoid();
        $locks = app(EditLockManager::class);

        if ($voidsReceipt) {
            try {
                $locks->assertWritable($receipt, Auth::user() instanceof User ? Auth::user() : null);
            } catch (RecordEditLockedException $e) {
                Flux::toast(variant: 'danger', text: $e->getMessage());

                return;
            }
        }

        try {
            app(DonationPoster::class)->void($this->donation);
        } catch (\Throwable $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        } finally {
            if ($voidsReceipt) {
                $locks->touch($receipt);
            }
        }

        $this->donation->refresh()->load('donationReceipt');

        Flux::toast(variant: 'success', text: $voidsReceipt
            ? __('Donation voided, and its receipt :number with it.', ['number' => $receipt->receipt_no])
            : __('Donation voided.'));
    }
}; ?>

<section class="mx-auto w-full max-w-2xl">
    <x-edit-lock.banner :lock="$this->editLockBanner" />

    <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div>
            <div class="flex items-center gap-3">
                <flux:heading size="xl" level="1" data-test="page-title">{{ $donation->donation_no }}</flux:heading>
                <flux:badge :color="$donation->status->color()" data-test="donation-status">{{ $donation->status->label() }}</flux:badge>
                @if ($donation->is_restricted)
                    <flux:badge color="amber">{{ __('Restricted') }}</flux:badge>
                @endif
            </div>
            <flux:subheading>{{ $donation->contact?->display_name ?? __('Anonymous') }}</flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($donation->isDraft())
                @reaches('donations.edit')
                <flux:button variant="ghost" icon="pencil" :href="route('donations.edit', ['company' => $company, 'donation' => $donation])" wire:navigate data-test="donation-edit-button">{{ __('Edit') }}</flux:button>
                @endreaches
                @callable($this, 'post')
                <flux:button variant="primary" icon="check" wire:click="post" data-test="donation-post-button">{{ __('Post') }}</flux:button>
                @endcallable
            @elseif ($donation->isPosted())
                @callable($this, 'void')
                <flux:button variant="danger" icon="x-mark" wire:click="void" wire:confirm="{{ $donation->donationReceipt && ! $donation->donationReceipt->isVoid() ? __('Void this donation? Its journal entry will be reversed and its official receipt :number voided.', ['number' => $donation->donationReceipt->receipt_no]) : __('Void this donation? Its journal entry will be reversed.') }}" data-test="donation-void-button">{{ __('Void') }}</flux:button>
                @endcallable
            @endif
            @if ($this->canOfferDelete)
                @callable($this, 'prepareDelete')
                <flux:button variant="ghost" icon="trash" wire:click="prepareDelete" data-test="delete-transaction-button">{{ __('Delete') }}</flux:button>
                @endcallable
            @endif
        </div>
    </div>

    <div class="space-y-4 rounded-lg border border-border p-6 text-sm">
        <div class="grid grid-cols-2 gap-4">
            <div>
                <div class="text-muted-foreground">{{ __('Gift type') }}</div>
                <div>{{ $donation->gift_type->label() }}</div>
            </div>
            <div>
                <div class="text-muted-foreground">{{ __('Date') }}</div>
                <div>{{ $donation->donation_date?->isoFormat('ll') }}</div>
            </div>
            <div>
                <div class="text-muted-foreground">{{ __('Amount') }}</div>
                <div class="font-mono font-semibold" data-test="donation-amount">{{ Money::fromCents($donation->amount_cents, $donation->currency_code ?? $company->currency_code) }}</div>
            </div>
            <div>
                <div class="text-muted-foreground">{{ __('Deposited to') }}</div>
                <div>{{ $donation->depositToAccount ? $donation->depositToAccount->code.' — '.$donation->depositToAccount->displayName() : '—' }}</div>
            </div>
            @if ($donation->fund)
                <div>
                    <div class="text-muted-foreground">{{ __('Fund') }}</div>
                    <div>{{ $donation->fund->name }}</div>
                </div>
            @endif
        </div>

        @if ($donation->is_restricted && $donation->restriction_note)
            <flux:separator />
            <div>
                <div class="text-muted-foreground">{{ __('Restriction') }}</div>
                <div>{{ $donation->restriction_note }}</div>
            </div>
        @endif

        @if ($donation->journalEntry)
            <flux:separator />
            <a href="{{ route('journal.show', ['company' => $company, 'entry' => $donation->journalEntry]) }}" wire:navigate class="text-primary hover:underline">{{ __('View journal entry') }} {{ $donation->journalEntry->entry_no }}</a>
        @endif

        @if ($donation->donationReceipt)
            <flux:separator />
            <a href="{{ route('donation-receipts.show', ['company' => $company, 'donationReceipt' => $donation->donationReceipt]) }}" wire:navigate class="text-primary hover:underline">{{ __('View linked donation receipt') }} {{ $donation->donationReceipt->receipt_no }}</a>
        @endif
    </div>
    <x-transaction-delete-dialog :preview="$deletionPreview" :document="$donation" />
    <x-period-lock-override :company="$company" :message="$periodLockMessage" />
</section>
