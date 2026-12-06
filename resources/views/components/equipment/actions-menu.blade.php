{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{--
    Per-item actions menu for the equipment lists: edit, the active commitments' actions, commit, and delete.

    One commitment shows its actions inline. Gear committed to more than one event at a site (linked events)
    gets a "View" entry per event instead, since the details modal holds the status and notes actions.
    Commit stays available so gear can also go to a sibling event; the server refuses unrelated overlaps.
--}}
@props(['item', 'commitments' => null, 'commitment' => null])

@php
    $commitments = \Illuminate\Database\Eloquent\Collection::make($commitments ?? ($commitment ? [$commitment] : []));
    $commitment = $commitments->count() === 1 ? $commitments->first() : null;
    if ($commitments->count() > 1) {
        $commitments->loadMissing('event.eventConfiguration');
    }
@endphp

<x-dropdown>
    <x-slot:trigger class="btn btn-sm btn-ghost" aria-label="Actions for {{ $item->make }} {{ $item->model }}">
        <x-icon name="phosphor-dots-three-vertical" class="w-5 h-5" aria-hidden="true" />
    </x-slot:trigger>

    <x-menu-item title="Edit" icon="phosphor-pencil-simple" link="{{ route('equipment.edit', $item) }}" wire:navigate />

    @if($commitment)
        <x-menu-separator />
        <x-menu-item title="View Commitment" icon="phosphor-eye" wire:click="openDetailsModal({{ $commitment->id }})" />
        <x-menu-item title="Update Delivery Notes" icon="phosphor-note-pencil" wire:click="openNotesModal({{ $commitment->id }})" />
        <x-menu-separator />
        @foreach(\App\Models\EquipmentEvent::STATUSES as $status)
            @if($status !== $commitment->status)
                <x-menu-item
                    title="Mark as {{ ucfirst(str_replace('_', ' ', $status)) }}"
                    wire:click="changeStatus({{ $commitment->id }}, '{{ $status }}')"
                />
            @endif
        @endforeach
    @elseif($commitments->isNotEmpty())
        <x-menu-separator />
        @foreach($commitments as $each)
            <x-menu-item
                title="View {{ $each->event?->eventConfiguration?->callsign ?: $each->event?->name }} Commitment"
                icon="phosphor-eye"
                wire:click="openDetailsModal({{ $each->id }})"
            />
        @endforeach
    @endif

    @if($commitments->isNotEmpty())
        <x-menu-separator />
        <x-menu-item title="Commit to Another Event" icon="phosphor-calendar-plus" wire:click="openCommitModal({{ $item->id }})" />
    @else
        <x-menu-item title="Commit to Event" icon="phosphor-calendar" wire:click="openCommitModal({{ $item->id }})" />
    @endif

    <x-menu-separator />
    <x-menu-item title="Delete" icon="phosphor-trash" class="text-error" wire:click="deleteEquipment({{ $item->id }})" wire:confirm="Delete '{{ $item->make }} {{ $item->model }}'?" />
</x-dropdown>
