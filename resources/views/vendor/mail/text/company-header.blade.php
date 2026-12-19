@props(['name', 'url' => null, 'logo' => null, 'mail' => null])
{{ $name }}@if ($url): {{ $url }}@endif
