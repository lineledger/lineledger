<x-layouts::auth :title="__('Log in')">
    @php($ssoOnly = \App\Support\Sso\SsoSettings::only())
    <div class="flex flex-col gap-6">
        <x-auth-header
            :title="__('Log in to your account')"
            :description="$ssoOnly
                ? __('Use your :provider account to log in', ['provider' => \App\Support\Sso\SsoSettings::label()])
                : __('Enter your email and password below to log in')"
        />

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        <x-sso-error />

        @php($invitation = \App\Support\Invitations\InvitationEntry::fromQuery())
        @if ($invitation)
            <flux:callout icon="envelope" data-test="invitation-callout">
                <flux:callout.heading>{{ $invitation->headline() }}</flux:callout.heading>
                <flux:callout.text>{{ __('Log in as :email to accept the invitation.', ['email' => $invitation->email]) }}</flux:callout.text>
            </flux:callout>
        @endif

        <x-sso-button />

        @unless ($ssoOnly)
        @if (\Laravel\Fortify\Features::canManagePasskeys())
            <x-passkey-verify />
        @endif

        <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-6">
            @csrf

            <!-- Email Address -->
            <flux:input
                name="email"
                :label="__('Email address')"
                :value="old('email', $invitation?->email)"
                type="email"
                required
                autofocus
                autocomplete="email"
                placeholder="email@example.com"
            />

            <!-- Password -->
            <div class="relative">
                <flux:input
                    name="password"
                    :label="__('Password')"
                    type="password"
                    required
                    autocomplete="current-password"
                    :placeholder="__('Password')"
                    viewable
                />

                @if (Route::has('password.request'))
                    <flux:link class="absolute top-0 text-sm end-0" :href="route('password.request')" wire:navigate>
                        {{ __('Forgot your password?') }}
                    </flux:link>
                @endif
            </div>

            <!-- Remember Me -->
            @unless (\App\Support\Desktop\Desktop::enabled())
                <flux:checkbox name="remember" :label="__('Remember me')" :checked="old('remember')" />
            @endunless

            <x-turnstile action="login" />

            <div class="flex items-center justify-end">
                <flux:button variant="primary" type="submit" class="w-full" data-test="login-button">
                    {{ __('Log in') }}
                </flux:button>
            </div>
        </form>

        @endunless

        @error('email')
            @if ($ssoOnly)
                <flux:callout variant="danger" icon="exclamation-triangle">
                    <flux:callout.text>{{ $message }}</flux:callout.text>
                </flux:callout>
            @endif
        @enderror

        @if (\App\Support\SiteSettings::registrationsEnabled() && ! $ssoOnly)
            <div class="space-x-1 text-sm text-center rtl:space-x-reverse text-muted-foreground">
                <span>{{ __('Don\'t have an account?') }}</span>
                <flux:link :href="route('register', array_filter(['invitation' => $invitation?->code]))" wire:navigate>{{ __('Sign up') }}</flux:link>
            </div>
        @endif
    </div>
</x-layouts::auth>
