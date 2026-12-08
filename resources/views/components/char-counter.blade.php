{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later

    Wraps one input or textarea and shows a live "n / max" count under it, with
    the hint on the left. Give the field aria-describedby="{id}-hint {id}-count"
    (or just "{id}-count" without a hint). Counts code points, like Laravel's
    max rule, so an emoji counts once.
--}}
@props(['id', 'max', 'value' => '', 'hint' => null])

<div
    x-data="{ count: 0, max: {{ (int) $max }} }"
    x-init="count = [...($el.querySelector('input, textarea')?.value ?? '')].length"
    @input="count = [...$event.target.value].length"
    {{ $attributes }}
>
    {{ $slot }}
    <div @class(['flex gap-3 mt-1 text-xs text-base-content/60', 'justify-between' => $hint, 'justify-end' => ! $hint])>
        @if($hint)
            <span id="{{ $id }}-hint">{{ $hint }}</span>
        @endif
        <span
            id="{{ $id }}-count"
            class="shrink-0 tabular-nums"
            :class="count > max && 'text-error font-medium'"
        >
            <span x-text="count">{{ mb_strlen($value ?? '') }}</span> / {{ number_format($max) }}
            <span class="sr-only">characters</span>
        </span>
    </div>
</div>
