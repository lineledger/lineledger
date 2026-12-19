@props(['name', 'url' => null, 'logo' => null, 'mail' => null])
{{-- The header of an email sent in an organization's name: its logo, embedded in
     the message so no image has to be fetched, or its name. Links to $url when the
     email has a link to offer. --}}
@php($logoSrc = $logo !== null && $mail !== null ? $mail->embedData($logo['data'], $logo['name'], $logo['mime']) : null)
<tr>
<td class="header">
@if ($url)<a href="{{ $url }}" style="display: inline-block;">@endif
@if ($logoSrc)
<img src="{{ $logoSrc }}" width="{{ $logo['width'] }}" height="{{ $logo['height'] }}" alt="{{ $name }}" style="border: 0; display: inline-block; max-width: 100%;">
@else
<span style="color: #18181b; font-size: 19px; font-weight: bold;">{{ $name }}</span>
@endif
@if ($url)</a>@endif
</td>
</tr>
