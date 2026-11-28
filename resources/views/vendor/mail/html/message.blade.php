{{--
    SPDX-FileCopyrightText: Taylor Otwell
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later AND MIT
--}}
<x-mail::layout>
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="url('/')">
Field Day Commander
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
@php
    $mailFooter = config('branding.mail_footer');
    $footerLinks = array_filter([
        '['.e($mailFooter['text']).']('.url('/').')',
        $mailFooter['privacy_url'] ? '[Privacy]('.e($mailFooter['privacy_url']).')' : null,
        $mailFooter['terms_url'] ? '[Terms]('.e($mailFooter['terms_url']).')' : null,
    ]);
@endphp
<x-mail::footer>
{!! implode(' · ', $footerLinks) !!}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
