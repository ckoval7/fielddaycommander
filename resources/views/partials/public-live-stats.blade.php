{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{-- The public page's live stats; $forEventId picks a callsign at the site, null follows the visitor's event. --}}
@php $keySuffix = $forEventId ?? 'context'; @endphp
<div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-6">
    <livewire:dashboard.widgets.stat-card lazy.bundle
        :config="['metric' => 'qso_count', 'show_trend' => false]"
        widget-id="public-qso-count"
        size="normal"
        :for-event-id="$forEventId"
        wire:key="public-qso-count-{{ $keySuffix }}"
    />

    <livewire:dashboard.widgets.stat-card lazy.bundle
        :config="['metric' => 'total_score', 'show_trend' => false]"
        widget-id="public-total-score"
        size="normal"
        :for-event-id="$forEventId"
        wire:key="public-total-score-{{ $keySuffix }}"
    />
</div>

<div class="mb-6">
    <livewire:dashboard.widgets.band-mode-grid lazy.bundle :for-event-id="$forEventId" wire:key="public-band-mode-{{ $keySuffix }}" />
</div>

<div>
    <livewire:dashboard.widgets.sections-worked lazy.bundle
        :config="[]"
        widget-id="public-sections-worked"
        size="normal"
        :for-event-id="$forEventId"
        wire:key="public-sections-worked-{{ $keySuffix }}"
    />
</div>
