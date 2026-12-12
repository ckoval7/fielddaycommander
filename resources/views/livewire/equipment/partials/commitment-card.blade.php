{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later

    One commitment as a card, for the dashboard lists on phones where the
    tables would hide the status and the status button off to the side.
    Pass $showOwner and $showStation to choose the detail line.
--}}
@php
    $equipment = $commitment->equipment;
    $stationName = $commitment->station?->name
        ?? $this->primaryRadioStations->get($commitment->equipment_id)?->name;
    $details = array_filter([
        ucfirst(str_replace('_', ' ', $equipment->type)),
        ($showOwner ?? false) ? $equipment->owner_name : null,
        ($showStation ?? false) ? ($stationName ?? 'Not assigned') : null,
    ]);
@endphp
<div class="flex items-center gap-3 py-3">
    <div class="flex-1 min-w-0">
        <div class="font-medium break-words">{{ $equipment->make }} {{ $equipment->model }}</div>
        <div class="text-sm text-base-content/70 break-words">{{ implode(' · ', $details) }}</div>
        <div class="mt-1.5">
            @include('livewire.equipment.partials.commitment-status-badge', ['commitment' => $commitment, 'size' => 'badge-sm'])
        </div>
    </div>
    @if($this->canManage)
        <x-button
            icon="phosphor-arrow-clockwise"
            class="btn-ghost btn-square shrink-0 min-h-11 min-w-11"
            wire:click="openStatusModal({{ $commitment->id }})"
            title="Change Status" aria-label="Change status for {{ $equipment->make }} {{ $equipment->model }}"
        />
    @endif
</div>
