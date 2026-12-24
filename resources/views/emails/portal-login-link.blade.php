<x-mail::layout>
{{-- Header: the employing company, not the platform. --}}
<x-slot:header>
<x-mail::header :url="$actionUrl">
{{ $companyName }}
</x-mail::header>
</x-slot:header>

{{-- Body --}}
# {{ __('Sign in to your pay portal') }}

{{ __('Click the button below to securely view your pay statements and tax slips from :company.', ['company' => $companyName]) }}

@if (filled($contactName ?? null))
{{ __('This link signs in :name.', ['name' => $contactName]) }}

@endif
<x-mail::button :url="$actionUrl">
{{ __('View my pay') }}
</x-mail::button>

{{ __('This link expires in :minutes minutes and can only be used once.', ['minutes' => $ttlMinutes]) }}

{{ __('If you did not request this, you can safely ignore this email.') }}

{{-- The button's address, for mail apps where the button doesn't work. --}}
<x-slot:subcopy>
<x-mail::button-fallback :url="$actionUrl" :action="__('View my pay')" />
</x-slot:subcopy>

{{-- Footer: company name only — no platform branding. --}}
<x-slot:footer>
<x-mail::footer>
{{ $companyName }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
