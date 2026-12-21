<x-mail::layout>
{{-- Header: the sending company, not the platform. --}}
<x-slot:header>
<x-mail::company-header :name="$companyName" :url="$actionUrl" :logo="$companyLogo ?? null" :mail="$message ?? null" />
</x-slot:header>

{{-- Body --}}
# {{ __('Hello!') }}

{{ $introMessage }}

{{ $detailLine }}

@if ($actionUrl)
<x-mail::button :url="$actionUrl">
{{ $actionLabel ?? __('View & pay invoice') }}
</x-mail::button>
@endif

{{-- The button's address, for mail apps where the button doesn't work. --}}
@if ($actionUrl)
<x-slot:subcopy>
<x-mail::button-fallback :url="$actionUrl" :action="$actionLabel ?? __('View & pay invoice')" />
</x-slot:subcopy>
@endif

{{-- Footer: company name only — no platform branding. --}}
<x-slot:footer>
<x-mail::footer>
{{ $companyName }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
