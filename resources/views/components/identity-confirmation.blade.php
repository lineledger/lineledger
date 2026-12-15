{{-- Where a form asks "enter your password to do this": a password field, or,
     for someone who signs in through the identity provider, a way to confirm
     there. It opens in a tab of its own, so nothing typed on this page is lost.
     Check it with App\Support\Security\IdentityConfirmation.
     <x-identity-confirmation model="lockPassword" :label="__('Your account password')" /> --}}
@props(['model', 'label' => __('Password'), 'testId' => null])

@if (\App\Support\Security\IdentityConfirmation::usesProvider(auth()->user()))
    <div class="space-y-2" data-test="identity-confirmation">
        @if (\App\Support\Sso\SsoSettings::identityOf(auth()->user()) !== null)
            <flux:text>{{ __('Confirm it\'s you with :provider. It opens in a new tab; come back here when it\'s done.', ['provider' => \App\Support\Sso\SsoSettings::label()]) }}</flux:text>
            <flux:button :href="route('sso.confirm', ['tab' => 1])" target="_blank" icon="arrow-top-right-on-square" size="sm" data-test="identity-confirmation-link">
                {{ __('Confirm with :provider', ['provider' => \App\Support\Sso\SsoSettings::label()]) }}
            </flux:button>
        @elseif (\App\Support\Sso\SsoSettings::active())
            <flux:text>{{ __('Single sign-on has changed since you last logged in. Log out, log in again with :provider, then try again.', ['provider' => \App\Support\Sso\SsoSettings::label()]) }}</flux:text>
        @else
            <flux:text>{{ __('Your account has no password. Log out and use "Forgot your password?" to set one, then try again.') }}</flux:text>
        @endif
        <flux:error :name="$model" />
    </div>
@else
    <flux:input
        type="password"
        wire:model="{{ $model }}"
        :label="$label"
        autocomplete="current-password"
        :data-test="$testId"
        {{ $attributes }}
    />
@endif
