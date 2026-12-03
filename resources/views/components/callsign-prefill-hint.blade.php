{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{-- Shown under a name field while it holds a callsignPrefill suggestion. --}}
@props(['field'])
<div x-show="isPrefilled(@js($field))" x-cloak {{ $attributes->class('fieldset-label mt-1') }}>{{ $slot }}</div>
