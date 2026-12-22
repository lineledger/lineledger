<?php

use App\Actions\Connect\ApproveConnectRequest;
use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Enums\SensitiveFeature;
use App\Livewire\Attributes\PermissionExempt;
use App\Livewire\Attributes\Requires;
use App\Models\Company;
use App\Support\Connect\ConnectRequest;
use App\Support\Connect\ConnectScopes;
use App\Support\Connect\PendingConnectRequests;
use App\Support\Security\IdentityConfirmation;
use App\Support\Security\SensitiveFeatureGate;
use App\Support\Security\StepUp;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The consent screen of the connect link. An app sent the person to
 * /connect/authorize; what it asked for was validated there and put away in
 * their session. This page shows it, the whole redirect address included,
 * and takes the answer.
 *
 * The browser holds one thing: the id of that stored request, locked. The
 * redirect address, the scopes and the PKCE challenge are read from the
 * session every time, so no edited Livewire payload can widen the scopes or
 * send the code somewhere else.
 *
 * Approving passes the gates that creating a key by hand does: Create on API
 * keys (the route, replayed on every update, and the method), the
 * installation's two-factor rule for API access, a fresh two-factor code for
 * people who use two-factor (as Settings → Security asks before its API keys
 * section) and the person's password or its single sign-on equivalent.
 */
new #[Layout('layouts.onboarding'), Title('Connect an app')] class extends Component {
    public Company $company;

    #[Locked]
    public string $requestId = '';

    public string $password = '';

    public function mount(Company $company): void
    {
        $this->company = $company;

        $id = request()->query('request');
        $this->requestId = is_string($id) ? $id : '';

        $this->twoFactorStepUpLapsed();
    }

    /**
     * What the app asked for, or null once it has been answered or has waited
     * too long.
     */
    #[Computed]
    public function pending(): ?ConnectRequest
    {
        return PendingConnectRequests::find(session()->driver(), $this->requestId);
    }

    /**
     * @return list<array{scope: string, name: string, write: bool, covers: list<string>, limits: list<array{name: string, reads: bool}>}>
     */
    #[Computed]
    public function scopes(): array
    {
        return $this->pending === null
            ? []
            : ConnectScopes::describe($this->pending->scopes, Auth::user()->permissions($this->company));
    }

    #[Requires(Activity::ApiKeys, PermissionAction::Create)]
    public function approve(ApproveConnectRequest $approve, SensitiveFeatureGate $gate): void
    {
        $pending = $this->pending;

        if ($pending === null || $this->twoFactorStepUpLapsed()) {
            return;
        }

        $user = Auth::user();

        $gate->ensure(SensitiveFeature::Api, $this->company, $user);

        if (! IdentityConfirmation::passes($user, $this->password)) {
            throw ValidationException::withMessages(['password' => IdentityConfirmation::refusal($user)]);
        }

        $code = $approve->handle($this->company, $user, $pending);

        // Answered: the same request can't be approved twice.
        PendingConnectRequests::forget(session()->driver(), $this->requestId);
        $this->password = '';

        $this->redirect($pending->redirectWith(['code' => $code, 'state' => $pending->state]));
    }

    #[PermissionExempt('Declining writes nothing in the organization: it forgets the request and sends the browser back to the app that asked.')]
    public function cancel(): void
    {
        $pending = $this->pending;

        if ($pending === null) {
            $this->redirectRoute('dashboard', ['company' => $this->company->slug]);

            return;
        }

        PendingConnectRequests::forget(session()->driver(), $this->requestId);

        $this->redirect($pending->redirectWith(['error' => 'access_denied', 'state' => $pending->state]));
    }

    /**
     * Someone who uses two-factor authentication gives a fresh code before
     * this page, as before the API keys section of Settings → Security. The
     * page's actions ask again, because a Livewire update doesn't pass the
     * page load. Everyone else is asked for their password on the form.
     */
    private function twoFactorStepUpLapsed(): bool
    {
        $user = Auth::user();

        if (! $user->hasEnabledTwoFactorAuthentication() || StepUp::isFresh($user)) {
            return false;
        }

        redirect()->setIntendedUrl(route('settings.api-keys.connect', ['company' => $this->company->slug, 'request' => $this->requestId]));

        $this->redirectRoute('two-factor.reconfirm');

        return true;
    }
}; ?>

<section class="mx-auto w-full max-w-xl" data-test="connect-consent">
    @if ($this->pending === null)
        <div class="rounded-lg border border-border bg-card p-6 space-y-4" data-test="connect-expired">
            <flux:heading size="xl" level="1">{{ __('This connect request has expired') }}</flux:heading>
            <flux:text>{{ __('It was answered already, or it waited longer than 30 minutes. Nothing was connected. Go back to the app and start the connection again.') }}</flux:text>
            <flux:button :href="route('dashboard', ['company' => $company->slug])" variant="filled">{{ __('Back to LineLedger') }}</flux:button>
        </div>
    @else
        @php
            $connect = $this->pending;
            $host = $connect->redirectHost();
            $address = $connect->redirectParts();
            $apiLocked = ! app(\App\Support\Security\SensitiveFeatureGate::class)->allows(\App\Enums\SensitiveFeature::Api, $company, auth()->user());
            $limited = collect($this->scopes)->contains(fn (array $row): bool => $row['limits'] !== []);
        @endphp

        <form wire:submit="approve" class="rounded-lg border border-border bg-card p-6 space-y-6">
            <div class="space-y-2">
                <flux:heading size="xl" level="1">{{ __('Connect an app to :company?', ['company' => $company->name]) }}</flux:heading>
                <flux:subheading>{{ __('An app is asking for an API key to this organization. Approve only if you started this yourself, from the app.') }}</flux:subheading>
            </div>

            @if ($connect->redirectsToThisComputer())
                <flux:callout variant="danger" icon="exclamation-triangle" data-test="connect-this-computer">
                    <flux:callout.text>
                        <p class="font-medium">{{ __('This would send the key to a program on this computer') }}</p>
                        <p>{{ __('That is for developers testing an app they are building. If that isn\'t you, select Cancel.') }}</p>
                        <p class="mt-2">{{ __('Never copy the address of the page that opens afterwards, and never send it to anyone, even if the page shows an error. It can be enough to get the key.') }}</p>
                    </flux:callout.text>
                </flux:callout>
            @endif

            <dl class="divide-y divide-border rounded-lg border border-border text-sm">
                <div class="p-4 space-y-1">
                    <dt class="text-muted-foreground">{{ __('The app calls itself') }}</dt>
                    <dd class="flex flex-wrap items-center gap-2">
                        <span class="font-medium break-all" data-test="connect-app-name">{{ $connect->appName }}</span>
                        <flux:badge size="sm" color="amber">{{ __('Not verified') }}</flux:badge>
                    </dd>
                    <dd class="text-muted-foreground">{{ __('That is only what the app says. LineLedger can\'t check who is behind it.') }}</dd>
                </div>

                <div class="p-4 space-y-1">
                    <dt class="text-muted-foreground">{{ __('The API key will be sent to') }}</dt>
                    {{-- The whole address, on one line of markup so nothing is inserted into it. --}}
                    <dd class="font-mono break-all" data-test="connect-redirect-uri"><span class="text-muted-foreground">{{ $address['scheme'] }}</span><strong class="font-semibold text-foreground" data-test="connect-host">{{ $address['host'] }}</strong><span class="text-muted-foreground">{{ $address['rest'] }}</span></dd>
                    <dd class="text-muted-foreground">{{ __('Whoever controls this address gets the key. Read all of it, not only the name in bold: on a shared service, what follows the name decides whose it is.') }}</dd>
                </div>

                <div class="p-4 space-y-1">
                    <dt class="text-muted-foreground">{{ __('Organization') }}</dt>
                    <dd class="font-medium" data-test="connect-organization">{{ $company->name }}</dd>
                </div>

                <div class="p-4 space-y-2">
                    <dt class="text-muted-foreground">{{ __('What the key could do') }}</dt>
                    @foreach ($this->scopes as $row)
                        <dd class="space-y-0.5" data-test="connect-scope">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-medium">{{ $row['name'] }}: {{ $row['write'] ? __('read and write') : __('read') }}</span>
                                <flux:badge size="sm" color="zinc">{{ $row['scope'] }}</flux:badge>
                            </div>
                            @if ($row['covers'] !== [])
                                <p class="text-muted-foreground">{{ implode(', ', $row['covers']) }}</p>
                            @endif
                        </dd>
                    @endforeach
                </div>
            </dl>

            @if ($limited)
                <flux:callout variant="warning" icon="exclamation-triangle" data-test="connect-role-limits">
                    <flux:callout.text>
                        <p class="font-medium">{{ __('Your role allows less than the app asks for') }}</p>
                        <p>{{ __('A key never does more than the person who approved it. With your role, this key would be refused on:') }}</p>
                        <ul class="mt-2 list-disc space-y-1 ps-5">
                            @foreach ($this->scopes as $row)
                                @foreach ($row['limits'] as $limit)
                                    <li data-test="connect-role-limit">
                                        @if ($row['write'] && $limit['reads'])
                                            {{ __(':resource: changes (it could still read them)', ['resource' => $limit['name']]) }}
                                        @else
                                            {{ __(':resource: everything', ['resource' => $limit['name']]) }}
                                        @endif
                                    </li>
                                @endforeach
                            @endforeach
                        </ul>
                    </flux:callout.text>
                </flux:callout>
            @endif

            <flux:text class="text-sm">
                {{ \App\Support\Text\Sentence::naming($company->name, __('The key acts with your own permissions in :company. It stops working if you leave the organization or can no longer create API keys, and you can revoke it at any time under Settings → Security → API keys.', ['company' => $company->name])) }}
            </flux:text>

            <x-two-factor-required :feature="\App\Enums\SensitiveFeature::Api" :company="$company" />

            @unless ($apiLocked)
                <x-identity-confirmation model="password" :label="__('Your password, to approve')" test-id="connect-password" viewable />
            @endunless

            <div class="flex flex-wrap justify-end gap-3">
                <flux:button variant="outline" type="button" wire:click="cancel" data-test="connect-cancel">{{ __('Cancel') }}</flux:button>
                <flux:button variant="primary" type="submit" :disabled="$apiLocked" data-test="connect-approve">{{ __('Approve and connect') }}</flux:button>
            </div>

            <flux:text variant="subtle" class="text-xs">
                {{ __('Either answer takes you back to :host. Approving sends a one-time code with you; the key itself never passes through your browser.', ['host' => $host]) }}
            </flux:text>
        </form>
    @endif
</section>
