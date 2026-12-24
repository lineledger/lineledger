<?php

use App\Concerns\PasswordValidationRules;
use App\Actions\Sso\DisconnectSsoIdentity;
use App\Enums\SecurityEvent;
use App\Exceptions\Sso\SsoException;
use App\Services\Audit\SecurityLogRecorder;
use App\Services\Security\TrustedDeviceManager;
use App\Services\Sso\OidcClient;
use App\Services\Sso\SsoSessions;
use App\Support\Http\CanonicalUrl;
use App\Support\Security\IdentityConfirmation;
use App\Support\Security\StepUp;
use App\Support\Sso\SsoAttempt;
use App\Support\Sso\SsoPurpose;
use App\Support\Sso\SsoSettings;
use App\Support\UserAgentSummary;
use Flux\Flux;
use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Livewire\Attributes\Title;
use Livewire\Component;
/* @chisel-passkeys */
use Laravel\Passkeys\Actions\DeletePasskey;
use Livewire\Attributes\Locked;
/* @end-chisel-passkeys */
/* @chisel-2fa */
use Livewire\Attributes\On;
/* @end-chisel-2fa */

new #[Title('Security settings')] class extends Component {
    use PasswordValidationRules;

    public string $current_password = '';
    public string $password = '';
    public string $password_confirmation = '';

    /* @chisel-2fa */
    public bool $canManageTwoFactor;

    public bool $twoFactorEnabled;

    public bool $requiresConfirmation;

    /** Why 2FA is needed, for someone sent here to turn it on. */
    public ?string $twoFactorRequiredNotice = null;

    /** @var array<int, array<string, mixed>> */
    public array $trustedDevices = [];
    /* @end-chisel-2fa */

    /** @var array<int, array<string, mixed>> */
    public array $sessions = [];

    public bool $showLogoutOthersModal = false;

    public string $logoutPassword = '';

    /* @chisel-passkeys */
    #[Locked]
    public bool $canManagePasskeys;

    #[Locked]
    public array $passkeys = [];

    public bool $showDeleteModal = false;

    #[Locked]
    public ?int $deletingPasskeyId = null;

    #[Locked]
    public string $deletingPasskeyName = '';
    /* @end-chisel-passkeys */

    /**
     * Mount the component.
     */
    public function mount(DisableTwoFactorAuthentication $disableTwoFactorAuthentication): void
    {
        /* @chisel-2fa */
        $this->canManageTwoFactor = Features::canManageTwoFactorAuthentication();

        if ($this->canManageTwoFactor) {
            if (Fortify::confirmsTwoFactorAuthentication() && is_null(auth()->user()->two_factor_confirmed_at)) {
                $disableTwoFactorAuthentication(auth()->user());
            }

            $this->twoFactorEnabled = auth()->user()->hasEnabledTwoFactorAuthentication();
            $this->requiresConfirmation = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');

            if ($this->twoFactorEnabled) {
                $this->loadTrustedDevices();
            } else {
                // EnsureSiteAdmin and EnforceTwoFactor send people here with the
                // reason. A site admin is told even when that message was used up
                // on the way through password confirmation.
                $reason = session('two_factor_required');
                $this->twoFactorRequiredNotice = is_string($reason) ? $reason
                    : (auth()->user()->site_admin ? __('Enable two-factor authentication to access the site admin area.') : null);
            }
        }
        /* @end-chisel-2fa */

        /* @chisel-passkeys */
        $this->canManagePasskeys = Features::canManagePasskeys();

        if ($this->canManagePasskeys) {
            $this->loadPasskeys();
        }
        /* @end-chisel-passkeys */

        $this->loadSessions();

        if (session('sso_connected')) {
            Flux::toast(variant: 'success', text: __('Single sign-on connected. You can log in with :provider from now on.', ['provider' => SsoSettings::label()]));
        }
    }

    /**
     * List this user's active database sessions, newest activity first.
     */
    public function loadSessions(): void
    {
        $currentId = session()->getId();

        $this->sessions = DB::table('sessions')
            ->where('user_id', auth()->id())
            ->orderByDesc('last_activity')
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'ip_address' => $row->ip_address,
                'agent' => UserAgentSummary::label($row->user_agent),
                'last_active_diff' => \Carbon\CarbonImmutable::createFromTimestamp((int) $row->last_activity)->diffForHumans(),
                'is_current' => $row->id === $currentId,
            ])
            ->toArray();
    }

    /**
     * Revoke a single other session (never the current one).
     */
    public function revokeSession(string $id, SecurityLogRecorder $recorder): void
    {
        if ($id === session()->getId()) {
            return;
        }

        $deleted = DB::table('sessions')
            ->where('id', $id)
            ->where('user_id', auth()->id())
            ->delete();

        if ($deleted > 0) {
            $recorder->record(SecurityEvent::SessionRevoked, auth()->user());
        }

        $this->loadSessions();

        Flux::toast(variant: 'success', text: __('Session signed out.'));
    }

    public function confirmLogoutOthers(): void
    {
        $this->logoutPassword = '';
        $this->showLogoutOthersModal = true;
    }

    /**
     * Sign out every other session after a password re-challenge. Auth::logoutOtherDevices
     * rotates the session password hash (invalidating the others) and dispatches
     * OtherDeviceLogout, which SecurityLogListener already records; we then drop the
     * other rows so they disappear from this list immediately.
     */
    public function logoutOtherSessions(): void
    {
        $user = auth()->user();

        if (! IdentityConfirmation::passes($user, $this->logoutPassword)) {
            throw ValidationException::withMessages([
                'logoutPassword' => IdentityConfirmation::refusal($user),
            ]);
        }

        $this->resetErrorBag('logoutPassword');

        if (IdentityConfirmation::usesProvider($user)) {
            // No password to rotate: a new remember-me token and dropping the
            // rows below are what end the other sessions.
            $user->forceFill(['remember_token' => Str::random(60)])->save();
            event(new OtherDeviceLogout('web', $user));
        } else {
            Auth::logoutOtherDevices($this->logoutPassword);
        }

        DB::table('sessions')
            ->where('user_id', auth()->id())
            ->where('id', '!=', session()->getId())
            ->delete();

        // On any session driver, the other logins through the identity provider end too.
        app(SsoSessions::class)->endOthers(session()->driver(), $user);

        $this->showLogoutOthersModal = false;
        $this->logoutPassword = '';
        $this->loadSessions();

        Flux::toast(variant: 'success', text: __('All other sessions signed out.'));
    }

    /**
     * Update the password for the currently authenticated user.
     */
    public function updatePassword(): void
    {
        try {
            $validated = $this->validate([
                'current_password' => $this->currentPasswordRules(),
                'password' => $this->passwordRules(),
            ]);
        } catch (ValidationException $e) {
            $this->reset('current_password', 'password', 'password_confirmation');

            throw $e;
        }

        Auth::user()->update([
            'password' => $validated['password'],
        ]);

        $this->reset('current_password', 'password', 'password_confirmation');

        Flux::toast(variant: 'success', text: __('Password updated.'));
    }

    /**
     * Go to the identity provider to connect this account to whoever signs in
     * there. A Livewire action rather than a link: a link could be sent to
     * someone to connect their account to the wrong identity.
     */
    public function connectSso(OidcClient $client): void
    {
        $provider = SsoSettings::provider();

        abort_if($provider === null, 404);

        if (! SsoSettings::onCanonicalHost(request())) {
            // The provider returns to APP_URL, where this session doesn't exist.
            $this->redirect(CanonicalUrl::route('security.edit'));

            return;
        }

        if ($this->stepUpLapsed()) {
            return;
        }

        $attempt = SsoAttempt::start(session()->driver(), SsoPurpose::Link, auth()->id());

        try {
            $this->redirect($client->authorizationUrl($provider, $attempt));
        } catch (SsoException $e) {
            Log::warning('Single sign-on failed', ['purpose' => 'link', 'detail' => $e->detail, 'user_id' => auth()->id()]);

            Flux::toast(variant: 'danger', text: $e->getMessage());
        }
    }

    /**
     * Forget the identity, unless that would leave no way to sign in.
     */
    public function disconnectSso(DisconnectSsoIdentity $disconnect): void
    {
        abort_unless(SsoSettings::enabled(), 404);

        if ($this->stepUpLapsed()) {
            return;
        }

        if (! $this->canDisconnectSso()) {
            Flux::toast(variant: 'warning', text: __('This is the only way you can log in. Set a password first.'));

            return;
        }

        $disconnect->handle(auth()->user());

        Flux::toast(variant: 'success', text: __('Single sign-on disconnected.'));
    }

    public function canDisconnectSso(): bool
    {
        return auth()->user()->hasPassword() && ! SsoSettings::only();
    }

    /**
     * The page asked for a fresh confirmation when it loaded; its actions don't
     * pass that gate again, so send the person back through it once it lapses.
     */
    private function stepUpLapsed(): bool
    {
        if (StepUp::isFresh(auth()->user())) {
            return false;
        }

        $this->redirectRoute('security.edit');

        return true;
    }

    /* @chisel-passkeys */
    /**
     * Load the user's passkeys.
     */
    public function loadPasskeys(): void
    {
        $this->passkeys = auth()->user()->passkeys()
            ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
            ->latest()
            ->get()
            ->map(fn ($passkey) => [
                'id' => $passkey->id,
                'name' => $passkey->name,
                'authenticator' => $passkey->authenticator,
                'created_at_diff' => $passkey->created_at->diffForHumans(),
                'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
            ])
            ->toArray();
    }

    /**
     * Show the delete confirmation modal.
     */
    public function confirmDelete(int $passkeyId): void
    {
        $passkey = auth()->user()->passkeys()->findOrFail($passkeyId);

        $this->deletingPasskeyId = $passkey->id;
        $this->deletingPasskeyName = $passkey->name;
        $this->showDeleteModal = true;
    }

    /**
     * Delete the passkey.
     */
    public function deletePasskey(DeletePasskey $deletePasskey): void
    {
        if (! $this->deletingPasskeyId) {
            return;
        }

        $passkey = auth()->user()->passkeys()->findOrFail($this->deletingPasskeyId);

        $deletePasskey(auth()->user(), $passkey);

        $this->closeDeleteModal();
        $this->loadPasskeys();
    }

    /**
     * Close the delete confirmation modal.
     */
    public function closeDeleteModal(): void
    {
        $this->showDeleteModal = false;
        $this->deletingPasskeyId = null;
        $this->deletingPasskeyName = '';
    }
    /* @end-chisel-passkeys */

    /* @chisel-2fa */
    /**
     * Handle the two-factor authentication enabled event.
     */
    #[On('two-factor-enabled')]
    public function onTwoFactorEnabled(): void
    {
        $this->twoFactorEnabled = true;
    }

    /**
     * Disable two-factor authentication for the user.
     */
    public function disable(DisableTwoFactorAuthentication $disableTwoFactorAuthentication): void
    {
        $disableTwoFactorAuthentication(auth()->user());

        // Disabling 2FA invalidates every "remember this device" trust.
        app(TrustedDeviceManager::class)->forgetAllDevices(auth()->user());

        $this->twoFactorEnabled = false;
        $this->trustedDevices = [];
    }

    /**
     * Load the user's active "remember this device" trusts for display.
     */
    public function loadTrustedDevices(): void
    {
        $this->trustedDevices = auth()->user()->twoFactorRememberedDevices()
            ->where('expires_at', '>', now())
            ->latest('last_used_at')
            ->get()
            ->map(fn ($device) => [
                'id' => $device->id,
                'ip_address' => $device->ip_address,
                'last_used_at_diff' => $device->last_used_at?->diffForHumans(),
                'created_at_diff' => $device->created_at->diffForHumans(),
                'expires_at_diff' => $device->expires_at->diffForHumans(),
            ])
            ->toArray();
    }

    /**
     * Revoke every trusted device, forcing 2FA at the next login everywhere.
     */
    public function forgetTrustedDevices(): void
    {
        app(TrustedDeviceManager::class)->forgetAllDevices(auth()->user());

        $this->loadTrustedDevices();

        Flux::toast(variant: 'success', text: __('Trusted devices forgotten.'));
    }
    /* @end-chisel-2fa */
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading class="sr-only">{{ __('Security settings') }}</flux:heading>

    @php($hasPassword = auth()->user()->hasPassword())
    <x-pages::settings.layout
        :heading="$hasPassword ? __('Update password') : __('Password')"
        :subheading="$hasPassword ? __('Ensure your account is using a long, random password to stay secure') : __('Your account has no LineLedger password')"
    >
        <x-sso-error />

        {{-- @chisel-2fa --}}
        @if ($canManageTwoFactor && ! $twoFactorEnabled && $twoFactorRequiredNotice)
            <flux:callout variant="warning" icon="shield-exclamation" class="mt-6" data-test="two-factor-required-notice">
                <flux:callout.text>
                    {{ $twoFactorRequiredNotice }}
                    <flux:callout.link href="#two-factor">{{ __('Enable two-factor authentication') }}</flux:callout.link>
                </flux:callout.text>
            </flux:callout>
        @endif
        {{-- @end-chisel-2fa --}}

        @unless ($hasPassword)
            <flux:text class="mt-6" data-test="no-password">
                {{ \App\Support\Sso\SsoSettings::only()
                    ? __('You log in with :provider.', ['provider' => \App\Support\Sso\SsoSettings::label()])
                    : __('To add one, log out and choose "Forgot your password?" on the log-in page.') }}
            </flux:text>
        @else
        <form method="POST" wire:submit="updatePassword" class="mt-6 space-y-6">
            <flux:input
                wire:model="current_password"
                :label="__('Current password')"
                type="password"
                required
                autocomplete="current-password"
                viewable
            />
            <flux:input
                wire:model="password"
                :label="__('New password')"
                type="password"
                required
                autocomplete="new-password"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />
            <flux:input
                wire:model="password_confirmation"
                :label="__('Confirm password')"
                type="password"
                required
                autocomplete="new-password"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <div class="flex items-center gap-4">
                <flux:button variant="primary" type="submit" data-test="update-password-button">
                    {{ __('Save') }}
                </flux:button>
            </div>
        </form>
        @endunless

        @if (\App\Support\Sso\SsoSettings::active())
            @php($ssoIdentity = \App\Support\Sso\SsoSettings::identityOf(auth()->user()))
            <section class="mt-12" data-test="sso-section">
                <flux:heading>{{ __('Single sign-on') }}</flux:heading>
                <flux:subheading>
                    {{ $ssoIdentity
                        ? __('You can log in to this account with :provider.', ['provider' => \App\Support\Sso\SsoSettings::label()])
                        : __('Connect this account to :provider and log in with it.', ['provider' => \App\Support\Sso\SsoSettings::label()]) }}
                </flux:subheading>

                <div class="mt-4">
                    @if (! $ssoIdentity)
                        <flux:button variant="primary" wire:click="connectSso" data-test="sso-connect">{{ __('Connect :provider', ['provider' => \App\Support\Sso\SsoSettings::label()]) }}</flux:button>
                    @elseif ($this->canDisconnectSso())
                        <flux:button
                            variant="danger"
                            wire:click="disconnectSso"
                            wire:confirm="{{ __('Disconnect single sign-on? You\'ll log in with your password.') }}"
                            data-test="sso-disconnect"
                        >{{ __('Disconnect') }}</flux:button>
                    @else
                        <flux:text variant="subtle">{{ __('This is the only way you can log in, so it can\'t be disconnected.') }}</flux:text>
                    @endif
                </div>
            </section>
        @endif

        @if (\App\Support\Desktop\Desktop::enabled())
            <section class="mt-12" data-test="recovery-code-section">
                <flux:heading>{{ __('Recovery code') }}</flux:heading>
                <flux:subheading>{{ __('Resets your password if you forget it. If you have lost the code, make a new one now, while you can still log in.') }}</flux:subheading>
                <flux:button class="mt-4" :href="route('desktop.recovery-code')">{{ __('Make a new recovery code') }}</flux:button>
            </section>
        @endif

        {{-- @chisel-2fa --}}
        @if ($canManageTwoFactor)
            <section id="two-factor" class="mt-12 scroll-mt-6">
                <flux:heading>{{ __('Two-factor authentication') }}</flux:heading>
                <flux:subheading>{{ __('Manage your two-factor authentication settings') }}</flux:subheading>

                <div class="flex flex-col w-full mx-auto space-y-6 text-sm" wire:cloak>
                    @if ($twoFactorEnabled)
                        <div class="space-y-4">
                            <flux:text>
                                {{ __('You will be prompted for a secure, random pin during login, which you can retrieve from the TOTP-supported application on your phone.') }}
                            </flux:text>

                            <div class="flex justify-start">
                                <flux:button
                                    variant="danger"
                                    wire:click="disable"
                                >
                                    {{ __('Disable 2FA') }}
                                </flux:button>
                            </div>

                            <livewire:pages::settings.two-factor.recovery-codes :$requiresConfirmation />

                            <div class="py-6 space-y-6 border shadow-sm rounded-xl border-border" wire:cloak>
                                <div class="px-6 space-y-2">
                                    <div class="flex items-center gap-2">
                                        <flux:icon.computer-desktop variant="outline" class="size-4" />
                                        <flux:heading size="lg" level="3">{{ __('Trusted devices') }}</flux:heading>
                                    </div>
                                    <flux:text variant="subtle">
                                        {{ __('Devices where you chose to skip the two-factor prompt at login. They never bypass the extra prompt on this page or in organization settings.') }}
                                    </flux:text>
                                </div>

                                <div class="px-6 space-y-4">
                                    @forelse ($trustedDevices as $device)
                                        <div class="flex items-center gap-4 {{ ! $loop->last ? 'pb-4 border-b border-border' : '' }}">
                                            <div class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-muted">
                                                <flux:icon.computer-desktop class="size-5 text-muted-foreground" />
                                            </div>
                                            <div class="space-y-1">
                                                <p class="font-medium tracking-tight">{{ $device['ip_address'] ?? __('Unknown IP') }}</p>
                                                <p class="text-muted-foreground text-xs">
                                                    @if ($device['last_used_at_diff'])
                                                        {{ __('Last used :time', ['time' => $device['last_used_at_diff']]) }}
                                                    @else
                                                        {{ __('Added :time', ['time' => $device['created_at_diff']]) }}
                                                    @endif
                                                    <span class="opacity-50 mx-1">/</span>
                                                    {{ __('Expires :time', ['time' => $device['expires_at_diff']]) }}
                                                </p>
                                            </div>
                                        </div>
                                    @empty
                                        <flux:text variant="subtle" class="text-sm">
                                            {{ __('No trusted devices.') }}
                                        </flux:text>
                                    @endforelse

                                    @if (filled($trustedDevices))
                                        <flux:button
                                            variant="danger"
                                            icon="trash"
                                            wire:click="forgetTrustedDevices"
                                            wire:confirm="{{ __('Forget all trusted devices? Each will require two-factor at the next login.') }}"
                                        >
                                            {{ __('Forget all trusted devices') }}
                                        </flux:button>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @else
                        <div class="space-y-4">
                            <flux:text variant="subtle">
                                {{ __('When you enable two-factor authentication, you will be prompted for a secure pin during login. This pin can be retrieved from a TOTP-supported application on your phone.') }}
                            </flux:text>

                            <flux:modal.trigger name="two-factor-setup-modal">
                                <flux:button
                                    variant="primary"
                                    wire:click="$dispatch('start-two-factor-setup')"
                                >
                                    {{ __('Enable 2FA') }}
                                </flux:button>
                            </flux:modal.trigger>

                            <livewire:pages::settings.two-factor-setup-modal :requires-confirmation="$requiresConfirmation" />
                        </div>
                    @endif
                </div>
            </section>
        @endif
        {{-- @end-chisel-2fa --}}

        {{-- @chisel-passkeys --}}
        @if ($canManagePasskeys)
            <section class="mt-12">
                <flux:heading>{{ __('Passkeys') }}</flux:heading>
                <flux:subheading>{{ __('Manage your passkeys for passwordless sign-in') }}</flux:subheading>

                <div class="mt-6 flex flex-col w-full mx-auto space-y-6 text-sm" wire:cloak>
                    <div class="border rounded-lg border-border overflow-hidden">
                        @forelse ($passkeys as $passkey)
                            <div class="flex items-center justify-between p-4 {{ ! $loop->last ? 'border-b border-border' : '' }}">
                                <div class="flex items-center gap-4">
                                    <div class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-muted">
                                        <flux:icon.key class="size-5 text-muted-foreground" />
                                    </div>
                                    <div class="space-y-1">
                                        <div class="flex items-center gap-2.5">
                                            <p class="font-medium tracking-tight">{{ $passkey['name'] }}</p>
                                            @if ($passkey['authenticator'])
                                                <flux:badge size="sm">{{ $passkey['authenticator'] }}</flux:badge>
                                            @endif
                                        </div>
                                        <p class="text-muted-foreground text-xs">
                                            {{ __('Added :time', ['time' => $passkey['created_at_diff']]) }}
                                            @if ($passkey['last_used_at_diff'])
                                                <span class="opacity-50 mx-1">/</span>
                                                {{ __('Last used :time', ['time' => $passkey['last_used_at_diff']]) }}
                                            @endif
                                        </p>
                                    </div>
                                </div>

                                <flux:button
                                    variant="ghost"
                                    size="sm"
                                    icon="trash"
                                    icon:variant="outline"
                                    wire:click="confirmDelete({{ $passkey['id'] }})"
                                    class="text-red-500 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-950/50"
                                />
                            </div>
                        @empty
                            <div class="p-8 text-center">
                                <div class="mx-auto mb-4 flex size-14 items-center justify-center rounded-2xl bg-muted">
                                    <flux:icon.key class="size-7 text-muted-foreground" />
                                </div>
                                <p class="font-medium">{{ __('No passkeys yet') }}</p>
                                <flux:text class="mt-1">{{ __('Add a passkey to sign in without a password') }}</flux:text>
                            </div>
                        @endforelse
                    </div>

                    <x-passkey-registration />
                </div>
            </section>
        @endif
        {{-- @end-chisel-passkeys --}}

        <section class="mt-10">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <flux:heading size="lg" level="3">{{ __('Browser sessions') }}</flux:heading>
                    <flux:text variant="subtle">{{ __('Devices where you are signed in. Sign out any you do not recognise.') }}</flux:text>
                </div>
                <flux:button variant="outline" wire:click="confirmLogoutOthers">
                    {{ __('Sign out other sessions') }}
                </flux:button>
            </div>

            <div class="mt-4 border rounded-lg border-border overflow-hidden">
                @forelse ($sessions as $session)
                    <div class="flex items-center justify-between p-4 {{ ! $loop->last ? 'border-b border-border' : '' }}">
                        <div class="space-y-1">
                            <div class="flex items-center gap-2">
                                <p class="font-medium">{{ $session['agent'] }}</p>
                                @if ($session['is_current'])
                                    <flux:badge size="sm" color="emerald">{{ __('This device') }}</flux:badge>
                                @endif
                            </div>
                            <p class="text-muted-foreground text-xs">
                                {{ $session['ip_address'] ?? __('unknown IP') }}
                                <span class="opacity-50 mx-1">/</span>
                                {{ __('Active :time', ['time' => $session['last_active_diff']]) }}
                            </p>
                        </div>

                        @unless ($session['is_current'])
                            <flux:button variant="ghost" size="sm" wire:click="revokeSession('{{ $session['id'] }}')">
                                {{ __('Sign out') }}
                            </flux:button>
                        @endunless
                    </div>
                @empty
                    <div class="p-4 text-muted-foreground text-sm">{{ __('No active sessions.') }}</div>
                @endforelse
            </div>
        </section>

        <livewire:pages::settings.api-keys />

        <livewire:pages::settings.authorized-apps />
    </x-pages::settings.layout>

    {{-- @chisel-passkeys --}}
    <flux:modal
        name="delete-passkey-modal"
        class="max-w-md md:min-w-md"
        @close="closeDeleteModal"
        wire:model="showDeleteModal"
    >
        <div class="space-y-6">
            <div class="space-y-2">
                <flux:heading size="lg">{{ __('Remove passkey') }}</flux:heading>
                <flux:text>
                    {{ __('Are you sure you want to remove the passkey ":name"? You will no longer be able to use it to sign in.', ['name' => $deletingPasskeyName]) }}
                </flux:text>
            </div>

            <div class="flex gap-3 justify-end">
                <flux:button
                    variant="outline"
                    wire:click="closeDeleteModal"
                >
                    {{ __('Cancel') }}
                </flux:button>
                <flux:button
                    variant="danger"
                    wire:click="deletePasskey"
                >
                    {{ __('Remove passkey') }}
                </flux:button>
            </div>
        </div>
    </flux:modal>
    {{-- @end-chisel-passkeys --}}

    <flux:modal name="logout-others-modal" class="max-w-md md:min-w-md" wire:model="showLogoutOthersModal">
        <form wire:submit="logoutOtherSessions" class="space-y-6">
            <div class="space-y-2">
                <flux:heading size="lg">{{ __('Sign out other sessions') }}</flux:heading>
                <flux:text>{{ __('Confirm it\'s you to sign out of all sessions on your other devices.') }}</flux:text>
            </div>

            <x-identity-confirmation model="logoutPassword" />

            <div class="flex gap-3 justify-end">
                <flux:button variant="outline" type="button" x-on:click="$wire.showLogoutOthersModal = false">
                    {{ __('Cancel') }}
                </flux:button>
                <flux:button variant="danger" type="submit">
                    {{ __('Sign out others') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>
</section>
