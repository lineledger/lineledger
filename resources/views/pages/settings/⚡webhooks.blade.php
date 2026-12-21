<?php

use App\Actions\Webhooks\DeleteWebhookEndpoint;
use App\Actions\Webhooks\RedeliverWebhook;
use App\Actions\Webhooks\RotateWebhookEndpointSecret;
use App\Actions\Webhooks\SaveWebhookEndpoint;
use App\Actions\Webhooks\SendWebhookPing;
use App\Enums\ApiResource;
use App\Enums\PermissionAction;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Exceptions\EditLocks\EditLockLostException;
use App\Exceptions\Webhooks\WebhookSendRefused;
use App\Livewire\Attributes\Requires;
use App\Livewire\Attributes\RequiresSave;
use App\Models\Company;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\Access\ApiReadableResources;
use App\Support\Locales;
use App\Support\Webhooks\WebhookEvents;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Webhooks: the addresses this organization asks LineLedger to call when a
 * record changes. The page is under the organization's settings, so the route
 * decides who may open it (View on API keys) and every action below says what
 * it needs. Every write goes through the same Actions as
 * /api/v1/webhook-endpoints.
 *
 * The delivery log names records (an invoice's number, a customer's id), so
 * it shows each member only the rows about resources they may view, as the
 * API shows a key only the rows it could read.
 */
new #[Title('Webhooks')] class extends Component {
    public Company $company;

    public string $url = '';

    public string $description = '';

    /** 'all' for every event, 'selected' for the ones ticked below. */
    public string $scope = 'all';

    /** @var list<string> */
    public array $events = [];

    public bool $showEndpointModal = false;

    #[Locked]
    public ?int $editingId = null;

    /** The version of it the dialog was filled from: a save is refused once it has moved on. */
    #[Locked]
    public ?int $editingVersion = null;

    /** The signing secret of the endpoint just created or rotated: shown once. */
    #[Locked]
    public ?string $secret = null;

    #[Locked]
    public bool $secretRotated = false;

    public bool $showDeliveriesModal = false;

    #[Locked]
    public ?int $deliveriesFor = null;

    public function mount(Company $company): void
    {
        $this->company = $company;
    }

    /**
     * @return Collection<int, WebhookEndpoint>
     */
    #[Computed]
    public function endpoints(): Collection
    {
        return WebhookEndpoint::query()->with(['createdByUser:id,name', 'updatedByUser:id,name'])->orderBy('id')->get();
    }

    /**
     * The endpoint whose delivery log is open, and its latest deliveries.
     *
     * @return Collection<int, WebhookDelivery>
     */
    #[Computed]
    public function deliveries(): Collection
    {
        if ($this->deliveriesFor === null) {
            return collect();
        }

        return $this->visibleDeliveries()
            ->with('endpoint')
            ->where('webhook_endpoint_id', $this->deliveriesFor)
            ->orderByDesc('id')
            ->limit(50)
            ->get();
    }

    /**
     * The deliveries the signed-in member may see: test events, and events
     * about resources they may view.
     *
     * @return Builder<WebhookDelivery>
     */
    protected function visibleDeliveries(): Builder
    {
        $readable = ApiReadableResources::forUser(auth()->user(), $this->company);

        return WebhookDelivery::query()
            ->where(fn (Builder $visible) => $visible->whereNull('resource')->orWhereIn('resource', $readable));
    }

    /**
     * Every resource that sends events, with its label, for the event picker.
     *
     * @return array<string, string> resource => label
     */
    #[Computed]
    public function resources(): array
    {
        $resources = [];

        foreach (WebhookEvents::resources() as $resource) {
            $resources[$resource] = ApiResource::tryFrom($resource)?->label() ?? ucfirst(str_replace('-', ' ', $resource));
        }

        return $resources;
    }

    public function maxEndpoints(): int
    {
        return max(1, (int) config('webhooks.max_endpoints', 10));
    }

    public function openCreate(): void
    {
        $this->resetForm();
        $this->showEndpointModal = true;
    }

    public function openEdit(int $endpointId): void
    {
        $endpoint = WebhookEndpoint::query()->findOrFail($endpointId);

        $this->resetForm();
        $this->editingId = $endpoint->id;
        $this->editingVersion = (int) $endpoint->row_version;
        $this->url = $endpoint->url;
        $this->description = (string) $endpoint->description;
        $this->scope = in_array(WebhookEvents::ALL, $endpoint->events, true) ? 'all' : 'selected';
        $this->events = $this->scope === 'all' ? [] : $this->expand($endpoint->events);
        $this->showEndpointModal = true;
    }

    public function closeEndpointModal(): void
    {
        $this->showEndpointModal = false;
        $this->resetForm();
    }

    #[RequiresSave('editingId')]
    public function save(SaveWebhookEndpoint $save): void
    {
        $this->validate([
            'url' => ['required', 'string', 'max:2048'],
            'description' => ['nullable', 'string', 'max:255'],
            'scope' => ['required', 'in:all,selected'],
            'events' => ['array'],
            'events.*' => ['string', 'max:80'],
        ]);

        if ($this->scope === 'selected' && $this->events === []) {
            $this->addError('events', __('Tick at least one event, or choose All events.'));

            return;
        }

        $endpoint = $this->editingId === null ? null : WebhookEndpoint::query()->findOrFail($this->editingId);

        try {
            ['secret' => $secret] = $save->handle($this->company, [
                'url' => $this->url,
                'description' => $this->description,
                'events' => $this->scope === 'all' ? [WebhookEvents::ALL] : array_values($this->events),
            ], $endpoint, auth()->user(), seenVersion: $this->editingVersion);
        } catch (EditLockLostException $e) {
            $this->sayItChanged($e);

            return;
        }

        unset($this->endpoints);

        if ($secret !== null) {
            // A new endpoint: keep the dialog open to show its secret, once.
            $this->resetForm();
            $this->secret = $secret;
            Flux::toast(variant: 'success', text: __('Webhook endpoint created.'));

            return;
        }

        $this->closeEndpointModal();
        Flux::toast(variant: 'success', text: __('Webhook endpoint updated.'));
    }

    #[Requires(null, PermissionAction::Modify)]
    public function pause(int $endpointId, SaveWebhookEndpoint $save): void
    {
        $save->handle($this->company, ['status' => WebhookEndpointStatus::Paused->value], WebhookEndpoint::query()->findOrFail($endpointId), auth()->user());

        unset($this->endpoints);
        Flux::toast(variant: 'success', text: __('Webhook endpoint paused. Nothing is sent to it until you resume it.'));
    }

    /**
     * Someone else has changed (or deleted) the endpoint since this page showed
     * it: say so, and show the list as it is now.
     */
    protected function sayItChanged(EditLockLostException $e): void
    {
        unset($this->endpoints);
        $this->closeEndpointModal();
        Flux::toast(variant: 'danger', text: $e->getMessage());
    }

    /**
     * Resume a paused endpoint, or turn a disabled one back on (which starts
     * its count of failures again). Whoever does it answers for the endpoint from
     * then on, so the button names the version they were looking at: not an
     * address or a list of events somebody has since changed.
     */
    #[Requires(null, PermissionAction::Modify)]
    public function resume(int $endpointId, SaveWebhookEndpoint $save, ?int $seenVersion = null): void
    {
        try {
            $save->handle($this->company, ['status' => WebhookEndpointStatus::Active->value], WebhookEndpoint::query()->findOrFail($endpointId), auth()->user(), seenVersion: $seenVersion);
        } catch (EditLockLostException $e) {
            $this->sayItChanged($e);

            return;
        }

        unset($this->endpoints);
        Flux::toast(variant: 'success', text: __('Webhook endpoint turned on.'));
    }

    #[Requires(null, PermissionAction::Modify)]
    public function rotate(int $endpointId, RotateWebhookEndpointSecret $rotate): void
    {
        $secret = $rotate->handle(WebhookEndpoint::query()->findOrFail($endpointId), auth()->user());

        unset($this->endpoints);
        $this->resetForm();
        $this->secret = $secret;
        $this->secretRotated = true;
        $this->showEndpointModal = true;

        Flux::toast(variant: 'success', text: __('Signing secret rotated.'));
    }

    #[Requires(null, PermissionAction::Modify)]
    public function sendTest(int $endpointId, SendWebhookPing $ping): void
    {
        try {
            $delivery = $ping->handle(WebhookEndpoint::query()->findOrFail($endpointId));
        } catch (WebhookSendRefused|ThrottleRequestsException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        unset($this->endpoints, $this->deliveries);
        $this->toastDelivery($delivery, __('Test event queued. Its result will appear under Deliveries.'));
    }

    #[Requires(null, PermissionAction::Delete)]
    public function delete(int $endpointId, DeleteWebhookEndpoint $delete): void
    {
        $delete->handle(WebhookEndpoint::query()->findOrFail($endpointId), auth()->user());

        if ($this->deliveriesFor === $endpointId) {
            $this->closeDeliveries();
        }

        unset($this->endpoints);
        Flux::toast(variant: 'success', text: __('Webhook endpoint deleted.'));
    }

    public function showDeliveries(int $endpointId): void
    {
        $this->deliveriesFor = WebhookEndpoint::query()->findOrFail($endpointId)->id;
        $this->showDeliveriesModal = true;

        unset($this->deliveries);
    }

    public function closeDeliveries(): void
    {
        $this->showDeliveriesModal = false;
        $this->deliveriesFor = null;

        unset($this->deliveries);
    }

    #[Requires(null, PermissionAction::Modify)]
    public function sendAgain(int $deliveryId, RedeliverWebhook $redeliver): void
    {
        try {
            $delivery = $redeliver->handle($this->visibleDeliveries()->findOrFail($deliveryId));
        } catch (WebhookSendRefused|ThrottleRequestsException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        unset($this->endpoints, $this->deliveries);
        $this->toastDelivery($delivery, __('Queued to send again.'));
    }

    /**
     * Say how a delivery went if it has already been tried (it has, where the
     * queue runs in step with the page), or that it is on its way.
     */
    protected function toastDelivery(WebhookDelivery $delivery, string $queued): void
    {
        $delivery->refresh();

        match (true) {
            $delivery->status === WebhookDeliveryStatus::Succeeded => Flux::toast(variant: 'success', text: __('Delivered: the address answered :status.', ['status' => $delivery->response_status])),
            $delivery->attempts > 0 => Flux::toast(variant: 'danger', text: __('Not delivered. :error', ['error' => Locales::name($delivery->error)])),
            default => Flux::toast(variant: 'success', text: $queued),
        };
    }

    /**
     * A stored subscription as ticked boxes: `invoices.*` ticks all three of
     * that resource's events.
     *
     * @param  list<string>  $events
     * @return list<string>
     */
    protected function expand(array $events): array
    {
        $ticked = [];

        foreach ($events as $event) {
            [$resource, $kind] = array_pad(explode('.', $event, 2), 2, '');

            foreach ($kind === WebhookEvents::ALL ? WebhookEvents::KINDS : [$kind] as $one) {
                $ticked[] = $resource.'.'.$one;
            }
        }

        return array_values(array_unique($ticked));
    }

    protected function resetForm(): void
    {
        $this->resetValidation();
        $this->editingId = null;
        $this->editingVersion = null;
        $this->secret = null;
        $this->secretRotated = false;
        $this->url = '';
        $this->description = '';
        $this->scope = 'all';
        $this->events = [];
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    @php
        $permissions = auth()->user()->permissions($company);
        $canCreate = $permissions->allows(\App\Enums\Activity::ApiKeys, PermissionAction::Create);
        $canModify = $permissions->allows(\App\Enums\Activity::ApiKeys, PermissionAction::Modify);
        $canDelete = $permissions->allows(\App\Enums\Activity::ApiKeys, PermissionAction::Delete);
        $locked = ! app(\App\Support\Security\SensitiveFeatureGate::class)->allows(\App\Enums\SensitiveFeature::Api, $company, auth()->user());
        $atLimit = $this->endpoints->count() >= $this->maxEndpoints();
        $kindLabels = [WebhookEvents::CREATED => __('Created'), WebhookEvents::UPDATED => __('Updated'), WebhookEvents::DELETED => __('Deleted')];
    @endphp

    <x-pages::settings.layout
        :heading="__('Webhooks')"
        :subheading="__('Addresses :company calls when an invoice, payment, customer or any other record changes, so another system doesn\'t have to keep asking.', ['company' => $company->name])"
        contentClass="max-w-3xl"
    >
        <div class="space-y-6 text-sm">
            <flux:text>
                {{ __('Each call is a small signed message that says which record changed. The receiving system then reads the record through the API with its own key.') }}
                <a href="{{ route('docs.api') }}" class="underline" wire:navigate>{{ __('Read the API docs') }}</a>.
            </flux:text>

            @if ($canCreate)
                <div class="flex items-center gap-3">
                    <flux:button
                        variant="primary"
                        size="sm"
                        wire:click="openCreate"
                        :disabled="$locked || $atLimit"
                        data-test="webhook-create"
                    >
                        {{ __('Add endpoint') }}
                    </flux:button>
                    @if ($atLimit)
                        <flux:text variant="subtle">{{ __('This organization has :count endpoints, the most it can have.', ['count' => $this->maxEndpoints()]) }}</flux:text>
                    @endif
                </div>
                <x-two-factor-required :feature="\App\Enums\SensitiveFeature::Api" :company="$company" />
            @endif

            <div class="border rounded-lg border-border overflow-hidden" data-test="webhook-list">
                @forelse ($this->endpoints as $endpoint)
                    <div class="p-4 {{ ! $loop->last ? 'border-b border-border' : '' }}" wire:key="endpoint-{{ $endpoint->id }}" data-test="webhook-endpoint">
                        <div class="flex items-start justify-between gap-4">
                            <div class="min-w-0 space-y-1">
                                <div class="flex flex-wrap items-center gap-2.5">
                                    <p class="font-medium tracking-tight break-all">{{ $endpoint->description ?: parse_url($endpoint->url, PHP_URL_HOST) }}</p>
                                    <flux:badge size="sm" :color="match ($endpoint->status) { WebhookEndpointStatus::Active => 'emerald', WebhookEndpointStatus::Paused => 'zinc', WebhookEndpointStatus::Disabled => 'red' }" data-test="webhook-status">
                                        {{ $endpoint->status->label() }}
                                    </flux:badge>
                                </div>
                                <p class="text-muted-foreground text-xs font-mono break-all">{{ $endpoint->url }}</p>
                                <div class="flex flex-wrap items-center gap-1">
                                    @if (in_array(WebhookEvents::ALL, $endpoint->events, true))
                                        <flux:badge size="sm" color="amber">{{ __('All events') }}</flux:badge>
                                    @else
                                        @foreach (array_slice($endpoint->events, 0, 6) as $event)
                                            <flux:badge size="sm" color="zinc">{{ $event }}</flux:badge>
                                        @endforeach
                                        @if (count($endpoint->events) > 6)
                                            <flux:badge size="sm" color="zinc">{{ __('+:count more', ['count' => count($endpoint->events) - 6]) }}</flux:badge>
                                        @endif
                                    @endif
                                </div>
                                <p class="text-muted-foreground text-xs">
                                    @if ($endpoint->createdByUser)
                                        {{ __('Set up by :name', ['name' => $endpoint->createdByUser->name]) }}
                                        <span class="opacity-50 mx-1">/</span>
                                    @endif
                                    @if ($endpoint->updatedByUser && $endpoint->updated_by_user_id !== $endpoint->created_by_user_id)
                                        {{ __('Last changed by :name', ['name' => $endpoint->updatedByUser->name]) }}
                                        <span class="opacity-50 mx-1">/</span>
                                    @endif
                                    @if ($endpoint->last_success_at)
                                        {{ __('Last delivered :time', ['time' => $endpoint->last_success_at->diffForHumans()]) }}
                                    @else
                                        {{ __('Nothing delivered yet') }}
                                    @endif
                                    @if ($endpoint->consecutive_failures > 0 && $endpoint->failing_since)
                                        <span class="opacity-50 mx-1">/</span>
                                        {{ trans_choice(':count failed attempt in a row, failing since :time|:count failed attempts in a row, failing since :time', $endpoint->consecutive_failures, ['count' => $endpoint->consecutive_failures, 'time' => $endpoint->failing_since->diffForHumans()]) }}
                                    @endif
                                </p>
                                @if ($endpoint->status === WebhookEndpointStatus::Paused && $endpoint->paused_reason)
                                    <p class="text-xs text-amber-700 dark:text-amber-400" data-test="webhook-paused-reason">{{ __('Paused by LineLedger: :reason Turn it back on if it should keep running; it is then yours to answer for.', ['reason' => \App\Support\Locales::name($endpoint->paused_reason)]) }}</p>
                                @endif
                                @if ($endpoint->consecutive_failures > 0 && $endpoint->last_failure_reason)
                                    <p class="text-xs text-red-600 dark:text-red-400" data-test="webhook-last-error">{{ \App\Support\Locales::name($endpoint->last_failure_reason) }}</p>
                                @endif
                                @if ($endpoint->status === WebhookEndpointStatus::Disabled)
                                    <p class="text-xs text-muted-foreground">{{ __('Switched off after failing for too long. Turn it back on once the receiving system is working; changes made in the meantime are not sent later.') }}</p>
                                @endif
                            </div>

                            <div class="flex shrink-0 flex-wrap items-center justify-end gap-1">
                                <flux:button variant="ghost" size="sm" wire:click="showDeliveries({{ $endpoint->id }})" data-test="webhook-deliveries">{{ __('Deliveries') }}</flux:button>
                                @if ($canModify)
                                    @if ($endpoint->status === WebhookEndpointStatus::Active)
                                        <flux:button variant="ghost" size="sm" wire:click="sendTest({{ $endpoint->id }})" data-test="webhook-test">{{ __('Send test event') }}</flux:button>
                                        <flux:button variant="ghost" size="sm" wire:click="pause({{ $endpoint->id }})" data-test="webhook-pause">{{ __('Pause') }}</flux:button>
                                    @elseif ($endpoint->status === WebhookEndpointStatus::Paused)
                                        <flux:button variant="ghost" size="sm" wire:click="resume({{ $endpoint->id }}, {{ $endpoint->row_version }})" :disabled="$locked" data-test="webhook-resume">{{ __('Resume') }}</flux:button>
                                    @else
                                        <flux:button variant="ghost" size="sm" wire:click="resume({{ $endpoint->id }}, {{ $endpoint->row_version }})" :disabled="$locked" data-test="webhook-enable">{{ __('Turn back on') }}</flux:button>
                                    @endif
                                    <flux:button variant="ghost" size="sm" wire:click="openEdit({{ $endpoint->id }})" data-test="webhook-edit">{{ __('Edit') }}</flux:button>
                                    <flux:button
                                        variant="ghost"
                                        size="sm"
                                        wire:click="rotate({{ $endpoint->id }})"
                                        wire:confirm="{{ __('Rotate this signing secret? The current one stops working immediately, so the receiving system must be given the new one.') }}"
                                        :disabled="$locked"
                                        data-test="webhook-rotate"
                                    >{{ __('Rotate secret') }}</flux:button>
                                @endif
                                @if ($canDelete)
                                    <flux:button
                                        variant="ghost"
                                        size="sm"
                                        icon="trash"
                                        icon:variant="outline"
                                        wire:click="delete({{ $endpoint->id }})"
                                        wire:confirm="{{ __('Delete this webhook endpoint and its delivery log? Nothing more will be sent to it.') }}"
                                        :aria-label="__('Delete endpoint')"
                                        class="text-red-500 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-950/50"
                                        data-test="webhook-delete"
                                    />
                                @endif
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="p-8 text-center">
                        <div class="mx-auto mb-4 flex size-14 items-center justify-center rounded-2xl bg-muted">
                            <flux:icon.bolt class="size-7 text-muted-foreground" />
                        </div>
                        <p class="font-medium">{{ __('No webhook endpoints yet') }}</p>
                        <flux:text class="mt-1">{{ __('Add the address of a system that should hear about changes as they happen.') }}</flux:text>
                    </div>
                @endforelse
            </div>

            <flux:text variant="subtle" size="sm">
                {{ __('A failed delivery is tried again for about a day. An endpoint that has failed :count times in a row and has been failing for :hours hours is switched off, and whoever set it up and the organization\'s owners are emailed. An endpoint is sent only events about records that whoever set it up may view.', ['count' => (int) config('webhooks.disable_after_failures', 20), 'hours' => (int) config('webhooks.disable_after_hours', 24)]) }}
            </flux:text>
        </div>
    </x-pages::settings.layout>

    <flux:modal name="webhook-endpoint-modal" class="max-w-xl md:min-w-xl" @close="closeEndpointModal" wire:model="showEndpointModal">
        @if ($secret)
            <div class="space-y-6">
                <div class="space-y-2">
                    <flux:heading size="lg">{{ $secretRotated ? __('Signing secret rotated') : __('Copy the signing secret') }}</flux:heading>
                    <flux:text>
                        {{ __('The receiving system uses this secret to check that a message really came from here. This is the only time it is shown, so store it somewhere safe.') }}
                    </flux:text>
                </div>

                <div class="p-3 rounded-md bg-muted border border-border font-mono text-xs break-all select-all" data-test="webhook-secret">
                    {{ $secret }}
                </div>

                <div class="flex justify-end">
                    <flux:button variant="primary" wire:click="closeEndpointModal">{{ __('Done') }}</flux:button>
                </div>
            </div>
        @else
            <form wire:submit="save" class="space-y-6">
                <div class="space-y-2">
                    <flux:heading size="lg">{{ $editingId ? __('Edit webhook endpoint') : __('Add webhook endpoint') }}</flux:heading>
                    <flux:text>{{ __('The address must start with https:// and be reachable from the internet.') }}</flux:text>
                </div>

                <flux:input
                    wire:model="url"
                    :label="__('Address')"
                    type="url"
                    placeholder="https://example.com/webhooks/lineledger"
                    required
                    autofocus
                    data-test="webhook-url"
                />

                @if ($editingId)
                    <flux:text size="sm" variant="subtle" data-test="webhook-takeover-note">{{ __('If you change the address or add events, the endpoint becomes yours: it is sent only what you may view, and anything still waiting to be sent to it is dropped if it was someone else\'s.') }}</flux:text>
                @endif

                <flux:input wire:model="description" :label="__('Description')" :placeholder="__('Online store')" data-test="webhook-description" />

                <div class="space-y-2">
                    <flux:radio.group wire:model.live="scope" :label="__('Events')" data-test="webhook-scope">
                        <flux:radio value="all" :label="__('All events')" :description="__('Everything, including resources added in later versions.')" />
                        <flux:radio value="selected" :label="__('Selected events')" />
                    </flux:radio.group>
                    <flux:error name="events" />

                    @if ($scope === 'selected')
                        <div class="max-h-72 overflow-y-auto rounded-md border border-border p-3" data-test="webhook-events">
                            <div class="grid grid-cols-[1fr_auto_auto_auto] items-center gap-x-4 gap-y-1.5">
                                @foreach ($this->resources as $resource => $label)
                                    <span class="text-sm" wire:key="resource-{{ $resource }}">{{ $label }}</span>
                                    @foreach (WebhookEvents::KINDS as $kind)
                                        <flux:checkbox wire:model="events" value="{{ $resource }}.{{ $kind }}" :label="$kindLabels[$kind]" wire:key="event-{{ $resource }}-{{ $kind }}" />
                                    @endforeach
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>

                <div class="flex gap-3 justify-end">
                    <flux:button variant="outline" type="button" wire:click="closeEndpointModal">{{ __('Cancel') }}</flux:button>
                    <flux:button variant="primary" type="submit" data-test="webhook-submit">{{ $editingId ? __('Save changes') : __('Add endpoint') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    <flux:modal name="webhook-deliveries-modal" class="max-w-3xl md:min-w-3xl" @close="closeDeliveries" wire:model="showDeliveriesModal">
        <div class="space-y-4">
            <div class="space-y-1">
                <flux:heading size="lg">{{ __('Deliveries') }}</flux:heading>
                <flux:text>{{ __('The latest messages sent to this endpoint, newest first, for the records you may view. They are kept for :days days.', ['days' => (int) config('webhooks.retention_days', 30)]) }}</flux:text>
            </div>

            @if ($this->deliveries->isEmpty())
                <flux:text variant="subtle" data-test="webhook-no-deliveries">{{ __('Nothing has been sent to this endpoint yet.') }}</flux:text>
            @else
                <flux:table data-test="webhook-delivery-list">
                    <flux:table.columns>
                        <flux:table.column>{{ __('Event') }}</flux:table.column>
                        <flux:table.column>{{ __('Result') }}</flux:table.column>
                        <flux:table.column>{{ __('Sent') }}</flux:table.column>
                        <flux:table.column></flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($this->deliveries as $delivery)
                            <flux:table.row :key="'delivery-'.$delivery->id">
                                <flux:table.cell>
                                    <div class="font-mono text-xs">{{ $delivery->event_type }}</div>
                                    <div class="text-xs text-muted-foreground">
                                        @php($data = $delivery->payloadData()['data'] ?? [])
                                        @if (isset($data['resource'], $data['id']))
                                            {{ $data['document_number'] ?? '#'.$data['id'] }}
                                        @endif
                                    </div>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge size="sm" :color="match ($delivery->status) { WebhookDeliveryStatus::Succeeded => 'emerald', WebhookDeliveryStatus::Pending => 'amber', WebhookDeliveryStatus::Failed => 'red' }">
                                        {{ $delivery->status->label() }}@if ($delivery->response_status) · {{ $delivery->response_status }}@endif
                                    </flux:badge>
                                    @if ($delivery->error)
                                        <div class="mt-1 text-xs text-muted-foreground whitespace-normal">{{ \App\Support\Locales::name($delivery->error) }}</div>
                                    @endif
                                    @if ($delivery->status === WebhookDeliveryStatus::Pending && $delivery->expectedAt()?->isFuture())
                                        <div class="mt-1 text-xs text-muted-foreground">{{ __('Next attempt :time', ['time' => $delivery->expectedAt()->diffForHumans()]) }}</div>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell>
                                    <div class="text-xs">{{ $delivery->created_at?->diffForHumans() }}</div>
                                    <div class="text-xs text-muted-foreground">{{ trans_choice(':count attempt|:count attempts', $delivery->attempts, ['count' => $delivery->attempts]) }}</div>
                                </flux:table.cell>
                                <flux:table.cell class="text-end">
                                    @if ($canModify && $delivery->status !== WebhookDeliveryStatus::Pending)
                                        <flux:button size="sm" variant="ghost" wire:click="sendAgain({{ $delivery->id }})" data-test="webhook-send-again">{{ __('Send again') }}</flux:button>
                                    @endif
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            @endif

            <div class="flex justify-end">
                <flux:button variant="outline" wire:click="closeDeliveries">{{ __('Close') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</section>
