{{-- The way in through the identity provider, above the email form on the log-in
     and sign-up pages. A plain link: wire:navigate can't follow it off the site. --}}
@props(['separator' => __('Or')])

@if (\App\Support\Sso\SsoSettings::active())
    <div>
        <flux:button :href="route('sso.redirect')" variant="outline" icon="identification" class="w-full" data-test="sso-login">
            {{ __('Continue with :provider', ['provider' => \App\Support\Sso\SsoSettings::label()]) }}
        </flux:button>

        @unless (\App\Support\Sso\SsoSettings::only())
            <div class="relative mt-6">
                <div class="absolute inset-0 flex items-center">
                    <div class="w-full border-t border-zinc-200 dark:border-zinc-700"></div>
                </div>
                <div class="relative flex justify-center text-xs uppercase">
                    <span class="px-2 text-zinc-500 dark:text-zinc-400 bg-white dark:bg-zinc-900">{{ $separator }}</span>
                </div>
            </div>
        @endunless
    </div>
@endif
