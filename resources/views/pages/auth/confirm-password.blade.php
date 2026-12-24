<x-layouts::auth :title="__('Confirm password')">
    @php($usesProvider = \App\Support\Security\IdentityConfirmation::usesProvider(auth()->user()))
    @php($provider = \App\Support\Sso\SsoSettings::identityOf(auth()->user()) !== null ? \App\Support\Sso\SsoSettings::label() : null)
    <div class="flex flex-col gap-6">
        <x-auth-header
            :title="$usesProvider ? __('Confirm it\'s you') : __('Confirm password')"
            :description="$usesProvider
                ? __('This is a secure area of the application. Please confirm it\'s you before continuing.')
                : __('This is a secure area of the application. Please confirm your password before continuing.')"
        />

        <x-auth-session-status class="text-center" :status="session('status')" />

        <x-sso-error />

        @if ($provider !== null)
            <flux:button :href="route('sso.confirm')" variant="outline" icon="identification" class="w-full" data-test="sso-confirm">
                {{ __('Confirm with :provider', ['provider' => $provider]) }}
            </flux:button>
        @elseif ($usesProvider && \App\Support\Sso\SsoSettings::active())
            <flux:text data-test="sso-changed-hint">{{ __('Single sign-on has changed since you last logged in. Log out, log in again with :provider, then try again.', ['provider' => \App\Support\Sso\SsoSettings::label()]) }}</flux:text>
        @elseif ($usesProvider)
            <flux:text data-test="no-password-hint">{{ __('Your account has no password. Log out and use "Forgot your password?" to set one, then try again.') }}</flux:text>
        @endif

        @if (\Laravel\Fortify\Features::canManagePasskeys())
            <x-passkey-verify
                options-route="passkey.confirm-options"
                submit-route="passkey.confirm"
                :label="__('Confirm with passkey')"
                :loading-label="__('Confirming...')"
                :separator="$usesProvider ? __('Or') : __('Or confirm with password')"
            />
        @endif

        @unless ($usesProvider)
        <form method="POST" action="{{ route('password.confirm.store') }}" class="flex flex-col gap-6">
            @csrf

            <flux:input
                name="password"
                :label="__('Password')"
                type="password"
                required
                autocomplete="current-password"
                :placeholder="__('Password')"
                viewable
            />

            <flux:button variant="primary" type="submit" class="w-full" data-test="confirm-password-button">
                {{ __('Confirm') }}
            </flux:button>
        </form>
        @endunless
    </div>
</x-layouts::auth>
