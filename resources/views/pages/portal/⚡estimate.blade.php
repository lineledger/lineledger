<?php

use App\Actions\Portal\RespondToEstimate;
use App\Enums\EstimateResponse;
use App\Models\Company;
use App\Models\EstimateEmail;
use App\Services\EditLocks\EditLockManager;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The page an estimate email links to. Nobody signs in: the link's token opens
 * this one estimate. Loading it changes nothing, because mail scanners follow links.
 */
new #[Layout('layouts.portal')] #[Title('Estimate')] class extends Component
{
    public Company $company;

    #[Locked]
    public string $token = '';

    /** What the customer saw when the page loaded; an answer is refused if it changed since. */
    #[Locked]
    public ?string $seenVersion = null;

    #[Locked]
    public int $seenAtMs = 0;

    #[Locked]
    public int $seenTotalCents = 0;

    public string $name = '';

    public string $note = '';

    public function mount(Company $company, string $token): void
    {
        $this->company = $company;
        $this->token = $token;

        // Before the estimate is read for display: a change in between then
        // counts as after.
        $locks = app(EditLockManager::class);
        $this->seenAtMs = $locks->nowMs();
        $this->seenVersion = $locks->currentVersion($this->email->estimate);

        $estimate = $this->email->estimate->refresh();
        $this->seenTotalCents = (int) $estimate->total_cents;
    }

    /**
     * Looked up from the token on every request, so a link that was revoked or
     * whose estimate was deleted stops working in a page already open.
     */
    #[Computed]
    public function email(): EstimateEmail
    {
        $email = EstimateEmail::findByToken($this->company, $this->token);

        abort_if($email?->estimate === null, 404);

        return $email;
    }

    #[Computed]
    public function canRespond(): bool
    {
        return app(RespondToEstimate::class)->accepts($this->company, $this->email);
    }

    public function accept(RespondToEstimate $action): void
    {
        $this->respond($action, EstimateResponse::Accepted);
    }

    public function reject(RespondToEstimate $action): void
    {
        $this->respond($action, EstimateResponse::Rejected);
    }

    private function respond(RespondToEstimate $action, EstimateResponse $response): void
    {
        $this->name = trim($this->name);

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], attributes: ['name' => __('your name'), 'note' => __('note')]);

        $action->handle($this->company, $this->email, $response, $this->name, $this->note, $this->seenVersion, $this->seenAtMs, $this->seenTotalCents);

        unset($this->email, $this->canRespond);
    }
}; ?>

<div class="flex flex-col gap-6">
    @if ($this->email->linkExpired())
        <flux:callout icon="clock" data-test="portal-estimate-expired">
            <flux:callout.heading>{{ __('This link has expired') }}</flux:callout.heading>
            <flux:callout.text>{{ __('Please contact :company for an up-to-date estimate.', ['company' => $company->brandDisplayName()]) }}</flux:callout.text>
        </flux:callout>
    @else
        @php
            $estimate = $this->email->estimate->loadMissing('lines.taxCode', 'lines.secondaryTaxCode', 'contact');
            $number = fn (int $cents): string => \App\Support\DocumentNumbers::using($company, fn (): string => \App\Support\DocumentNumbers::number($cents / 100, 2));
        @endphp

        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <flux:heading size="xl" level="1">{{ __('Estimate :no', ['no' => $estimate->estimate_no]) }}</flux:heading>
                <flux:subheading>
                    {{ $estimate->contact?->display_name }} · {{ $estimate->estimate_date->toDateString() }}
                    @if ($estimate->expires_on)
                        · {{ __('Valid until :date', ['date' => $estimate->expires_on->toDateString()]) }}
                    @endif
                </flux:subheading>
            </div>

            <flux:button size="sm" variant="filled" icon="arrow-down-tray" :href="route('portal.estimates.pdf', ['company' => $company->slug, 'token' => $token])" target="_blank" data-test="portal-estimate-pdf">
                {{ __('PDF') }}
            </flux:button>
        </div>

        @switch($estimate->effectiveStatus())
            @case(\App\Enums\EstimateStatus::Accepted)
            @case(\App\Enums\EstimateStatus::Converted)
                <flux:callout variant="success" icon="check-circle" data-test="portal-estimate-accepted">
                    <flux:callout.heading>{{ __('This estimate has been accepted.') }}</flux:callout.heading>
                </flux:callout>
                @break
            @case(\App\Enums\EstimateStatus::Rejected)
                <flux:callout icon="x-circle" data-test="portal-estimate-rejected">
                    <flux:callout.heading>{{ __('This estimate has been rejected.') }}</flux:callout.heading>
                    <flux:callout.text>{{ __('If you change your mind, please contact :company.', ['company' => $company->brandDisplayName()]) }}</flux:callout.text>
                </flux:callout>
                @break
        @endswitch

        <div class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-sm">
                <thead class="bg-muted">
                    <tr>
                        <th class="px-4 py-2 text-left">{{ __('Description') }}</th>
                        <th class="px-4 py-2 text-right">{{ __('Qty') }}</th>
                        <th class="px-4 py-2 text-right">{{ __('Unit price') }}</th>
                        <th class="px-4 py-2 text-right">{{ __('Amount') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @php($lineAmounts = \App\Support\Sales\DocumentLineSequence::amounts($estimate->lines))
                    @foreach ($estimate->lines as $line)
                        <tr @class(['font-semibold' => \App\Support\Sales\LineDisplay::isSubtotal($line)])>
                            <td class="px-4 py-2">{!! \App\Support\Text\LineDescription::toHtml($line->description) !!}</td>
                            <td class="px-4 py-2 text-right font-mono">{{ \App\Support\Sales\LineDisplay::quantity($line, fn ($q) => \App\Support\DocumentNumbers::quantity($q)) }}</td>
                            <td class="px-4 py-2 text-right font-mono">
                                {{ \App\Support\Sales\LineDisplay::rate($line, fn ($c) => $number((int) $c)) }}
                                @if ($line->line_discount_cents)
                                    <div class="text-xs text-muted-foreground">{{ __('less :amt disc', ['amt' => $number((int) $line->line_discount_cents)]) }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-2 text-right font-mono">{{ $number($lineAmounts[$loop->index]) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="bg-muted">
                    <tr>
                        <td colspan="3" class="px-4 py-2 text-right text-muted-foreground">{{ __('Subtotal') }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ $number($estimate->subtotal_cents) }}</td>
                    </tr>
                    @foreach (\App\Support\Tax\LineTaxBreakdown::forLines($estimate->lines) as $tax)
                        <tr>
                            <td colspan="3" class="px-4 py-2 text-right text-muted-foreground">{{ \App\Support\Tax\LineTaxBreakdown::labelWithRate($tax['label'], $tax['rate']) }}</td>
                            <td class="px-4 py-2 text-right font-mono">{{ $number($tax['tax_cents']) }}</td>
                        </tr>
                    @endforeach
                    <tr>
                        <td colspan="3" class="px-4 py-2 text-right font-semibold">{{ __('Total') }}</td>
                        <td class="px-4 py-2 text-right font-mono font-semibold" data-test="portal-estimate-total">{{ $number($estimate->total_cents) }} {{ $estimate->currencyCode() }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>

        @if (filled($estimate->customer_message))
            <flux:text class="whitespace-pre-line">{{ $estimate->customer_message }}</flux:text>
        @endif

        @if ($this->canRespond)
            <form wire:submit="accept" class="space-y-4 rounded-lg border border-border p-4" data-test="portal-estimate-respond">
                <flux:heading size="lg">{{ __('Your answer') }}</flux:heading>

                <flux:input wire:model="name" :label="__('Your name')" maxlength="255" required autocomplete="name" data-test="portal-estimate-name" />
                <flux:textarea wire:model="note" :label="__('Note (optional)')" rows="3" data-test="portal-estimate-note" />

                @error('response')
                    <flux:callout variant="danger" icon="exclamation-triangle" data-test="portal-estimate-refused">
                        <flux:callout.text>{{ $message }}</flux:callout.text>
                        <x-slot name="actions">
                            <flux:button size="sm" :href="route('portal.estimates.show', ['company' => $company->slug, 'token' => $token])">{{ __('Reload') }}</flux:button>
                        </x-slot>
                    </flux:callout>
                @enderror

                <div class="flex flex-wrap gap-2">
                    <flux:button type="submit" variant="primary" icon="check" data-test="portal-estimate-accept">{{ __('Accept estimate') }}</flux:button>
                    <flux:button type="button" variant="ghost" icon="x-mark" wire:click="reject" wire:confirm="{{ __('Reject this estimate?') }}" data-test="portal-estimate-reject">{{ __('Reject estimate') }}</flux:button>
                </div>
            </form>
        @else
            @error('response')
                <flux:callout variant="danger" icon="exclamation-triangle" data-test="portal-estimate-refused">
                    <flux:callout.text>{{ $message }}</flux:callout.text>
                </flux:callout>
            @enderror
        @endif
    @endif
</div>
