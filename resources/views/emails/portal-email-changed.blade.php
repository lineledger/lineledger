<x-mail::layout>
{{-- Header: the employing company, not the platform. --}}
<x-slot:header>
<x-mail::header url="">
{{ $companyName }}
</x-mail::header>
</x-slot:header>

{{-- Body --}}
# {{ __('Your pay portal email address was changed') }}

{{ __(':company changed the email address you sign in to its pay portal with. This address can no longer sign in.', ['company' => $companyName]) }}

{{ __('If you did not expect this, contact :company.', ['company' => $companyName]) }}

{{-- Footer: company name only — no platform branding. --}}
<x-slot:footer>
<x-mail::footer>
{{ $companyName }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
