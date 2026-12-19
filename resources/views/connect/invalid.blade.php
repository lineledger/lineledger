{{-- A connect link that failed validation (App\Support\Connect\ConnectRequestValidator).
     Nothing was stored and the browser goes nowhere: there is no link back to the
     address the app supplied, because that address may be the part that is wrong. --}}
<x-layouts::auth :title="__('Connect an app')">
    <div class="flex flex-col gap-6" data-test="connect-invalid">
        <x-auth-header
            :title="__('This connect link can\'t be used')"
            :description="__('The app that sent you here built its link incorrectly. Nothing was connected and no API key was created.')"
        />

        <flux:callout variant="warning" icon="exclamation-triangle">
            <flux:callout.text>
                <p class="font-medium">{{ __('What to tell the app\'s developer:') }}</p>
                <ul class="mt-2 list-disc space-y-1 ps-5">
                    @foreach ($problems as $problem)
                        <li>{{ $problem }}</li>
                    @endforeach
                </ul>
            </flux:callout.text>
        </flux:callout>

        <flux:button :href="route('home')" variant="filled" class="w-full">{{ __('Back to LineLedger') }}</flux:button>
    </div>
</x-layouts::auth>
