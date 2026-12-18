<x-mail::layout>
{{-- Header: the sending company, not the platform. --}}
<x-slot:header>
<x-mail::company-header :name="$companyName" :url="$actionUrl" :logo="$companyLogo ?? null" :mail="$message ?? null" />
</x-slot:header>

{{-- Body --}}
# {{ __('Hello!') }}

{{ $introMessage }}

{{ $detailLine }}

<x-mail::button :url="$actionUrl">
{{ __('View statement online') }}
</x-mail::button>

{{-- The button's address, for mail apps where the button doesn't work. --}}
<x-slot:subcopy>
<x-mail::button-fallback :url="$actionUrl" :action="__('View statement online')" />
</x-slot:subcopy>

{{-- Footer: company name only — no platform branding. --}}
<x-slot:footer>
<x-mail::footer>
{{ $companyName }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
