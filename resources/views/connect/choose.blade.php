{{-- Which organization the app is to be connected to: only those where the
     person may create API keys. Each row leads to that organization's consent
     screen, which shows what the app asks for; nothing is approved here. --}}
<x-layouts::auth :title="__('Connect an app')">
    <div class="flex flex-col gap-6" data-test="connect-choose">
        <x-auth-header
            :title="__('Choose an organization')"
            :description="__('An app that calls itself “:app” is asking for an API key. Choose the organization to connect it to. You\'ll see what it asks for before anything is connected.', ['app' => $connect->appName])"
        />

        <div class="space-y-2">
            @foreach ($companies as $company)
                <a
                    href="{{ route('settings.api-keys.connect', ['company' => $company->slug, 'request' => $requestId]) }}"
                    class="flex items-center justify-between rounded-lg border border-border bg-card p-4 hover:bg-muted"
                    data-test="connect-company"
                >
                    <span class="font-medium">{{ $company->name }}</span>
                    <flux:icon name="chevron-right" class="size-5 text-muted-foreground" />
                </a>
            @endforeach
        </div>

        <flux:text variant="subtle" class="text-sm">
            {{ __('Not expecting this? Close this page: nothing is connected until you approve.') }}
        </flux:text>
    </div>
</x-layouts::auth>
