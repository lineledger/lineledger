<x-mail::layout>
{{-- Header: the employing company, not the platform. --}}
<x-slot:header>
<x-mail::company-header :name="$companyName" :url="$actionUrl" :logo="$companyLogo ?? null" :mail="$message ?? null" />
</x-slot:header>

{{-- Body --}}
# {{ __('Hello!') }}

@if ($attached)
{{ __('Your pay statement for :date is attached.', ['date' => $payDate]) }}
@else
{{ __('Your pay statement for :date is ready.', ['date' => $payDate]) }}
@endif

@if ($actionUrl)
{{ __('Sign in to the employee portal to see all your pay statements.') }}

<x-mail::button :url="$actionUrl">
{{ __('View my pay') }}
</x-mail::button>
@endif

{{-- The button's address, for mail apps where the button doesn't work. --}}
@if ($actionUrl)
<x-slot:subcopy>
<x-mail::button-fallback :url="$actionUrl" :action="__('View my pay')" />
</x-slot:subcopy>
@endif

{{-- Footer: company name only — no platform branding. --}}
<x-slot:footer>
<x-mail::footer>
{{ $companyName }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
