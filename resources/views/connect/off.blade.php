{{-- The connect link is switched off on this installation (CONNECT_LINK_ENABLED,
     App\Http\Middleware\EnsureConnectLinkEnabled). Shown to anyone, signed in or
     not, for the link itself and for a consent page that was already open. --}}
<x-layouts::auth :title="__('Connect an app')">
    <div class="flex flex-col gap-6" data-test="connect-off">
        <x-auth-header
            :title="__('Connecting an app by link is turned off')"
            :description="__('The people who run this LineLedger installation have turned this off. Nothing was connected, and the app that sent you here was not told anything.')"
        />

        <flux:text>
            {{ __('If the app also accepts an API key, you can create one instead: log in to LineLedger, open Settings → Security → API keys, and paste the key into the app.') }}
        </flux:text>

        <flux:button :href="route('home')" variant="filled" class="w-full">{{ __('Back to LineLedger') }}</flux:button>
    </div>
</x-layouts::auth>
