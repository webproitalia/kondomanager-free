@props(['url' => null])
<tr>
<td align="center" style="padding: 30px 0 0 0; background-color: #edf2f7;">
<table width="570" cellpadding="0" cellspacing="0" role="presentation" style="width: 570px;">
<tr>
<td class="header" style="border-radius: 8px 8px 0 0; text-align: center;">
@if (! empty($url))
<a href="{{ $url }}" style="display: inline-block; text-align: center;">
{{ $slot }}
</a>
@else
{{-- Senza indirizzo: solo il nome di chi scrive. L'email a un fornitore non porta al gestionale. --}}
<span style="display: block; text-align: center; color: #ffffff; font-size: 18px; font-weight: bold; letter-spacing: 0.3px;">
{{ $slot }}
</span>
@endif
</td>
</tr>
</table>
</td>
</tr>
