@props(['url'])
{{--
    SPDX-FileCopyrightText: Taylor Otwell
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later AND MIT
--}}
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<table class="brand" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td><img src="{{ asset('images/logo.png') }}" class="logo" width="84" height="48" alt=""></td>
<td class="brand-name">{!! $slot !!}</td>
</tr>
</table>
</a>
</td>
</tr>
