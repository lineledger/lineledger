@props(['url', 'action'])
{{-- Under an email's button: its address as a link, for mail apps where the button
     doesn't work. For the subcopy slot of an email built on x-mail::layout, which
     prints that slot as it is, so this is HTML and not Markdown. --}}
<table class="subcopy" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td>
<p>{{ __('If you’re having trouble clicking the ":actionText" button, copy and paste the URL below into your web browser:', ['actionText' => $action]) }}</p>
<p><span class="break-all"><a href="{{ $url }}">{{ $url }}</a></span></p>
</td>
</tr>
</table>
