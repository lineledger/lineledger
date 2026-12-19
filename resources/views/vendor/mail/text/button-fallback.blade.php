@props(['url', 'action'])
{{ __('If you’re having trouble clicking the ":actionText" button, copy and paste the URL below into your web browser:', ['actionText' => $action]) }}

{{ $url }}
