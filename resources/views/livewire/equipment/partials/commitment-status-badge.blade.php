{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
@php
    $statusClasses = match($commitment->status) {
        'committed' => 'badge-info',
        'delivered' => 'badge-success',
        'returned' => 'badge-neutral',
        'cancelled', 'lost', 'damaged' => 'badge-error',
        default => 'badge-ghost',
    };
    $statusIcon = match($commitment->status) {
        'committed' => 'phosphor-clipboard-text',
        'delivered' => 'phosphor-truck',
        'returned' => 'phosphor-check-circle',
        'cancelled' => 'phosphor-x-circle',
        'lost', 'damaged' => 'phosphor-warning',
        default => 'phosphor-question',
    };
@endphp
<div class="flex items-center gap-2">
    <x-icon :name="$statusIcon" class="w-4 h-4 shrink-0" />
    <x-badge
        value="{{ ucfirst(str_replace('_', ' ', $commitment->status)) }}"
        class="{{ $statusClasses }} {{ $size ?? '' }} whitespace-nowrap"
    />
</div>
