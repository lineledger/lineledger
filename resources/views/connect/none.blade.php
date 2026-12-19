{{-- The person may not create API keys in any organization they belong to, so
     there is nothing for them to approve. Nothing was stored. --}}
<x-layouts::auth :title="__('Connect an app')">
    <div class="flex flex-col gap-6" data-test="connect-none">
        <x-auth-header
            :title="__('You can\'t connect an app')"
            :description="__('Connecting an app creates an API key, and you can\'t create API keys in any of your organizations.')"
        />

        <flux:text>
            {{ __('Only the owner and people whose role includes API keys can connect an app. Ask an owner to open the app\'s connect link themselves, or to add API keys to your role under Settings → Users and roles.') }}
        </flux:text>

        <flux:text variant="subtle" class="text-sm">
            {{ __('Nothing was connected, and “:app” was not told anything.', ['app' => $connect->appName]) }}
        </flux:text>

        <flux:button :href="route('home')" variant="filled" class="w-full">{{ __('Back to LineLedger') }}</flux:button>
    </div>
</x-layouts::auth>
