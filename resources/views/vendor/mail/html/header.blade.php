@props(['url'])
<tr>
<td class="header">
<table class="brand" align="center" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="brand-mark">
<a href="{{ $url }}"><img src="{{ asset('images/email/logo.png') }}" class="logo" width="32" height="32" alt=""></a>
</td>
<td class="brand-name">
<a href="{{ $url }}">{{ \Illuminate\Support\Str::lower(trim($slot)) }}<span class="brand-dot">.</span></a>
</td>
</tr>
</table>
</td>
</tr>
