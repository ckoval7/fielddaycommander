{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{--
    Pick whose log a page shows: every call at the club site and every
    member operating from home. Picking one reloads the page for that call.
    With a single call there is nothing to pick, so it shows nothing.
--}}
@props(['event' => null, 'route'])

@php
    $family = $event?->clubFamily() ?? collect();
    $siteCalls = $family->reject(fn ($entry) => $entry->isHomeEntry());
    $homeCalls = $family->filter(fn ($entry) => $entry->isHomeEntry());
@endphp

@if($family->count() > 1)
    <label {{ $attributes->class(['flex flex-wrap items-center gap-2']) }} data-testid="station-picker">
        <span class="inline-flex items-center gap-1.5 text-sm font-medium text-base-content/70">
            <x-icon :name="$event->isHomeEntry() ? 'phosphor-house' : 'phosphor-radio'" class="w-4 h-4" />
            Station
        </span>
        <select
            class="select select-sm w-auto min-w-36 font-mono font-semibold"
            aria-label="Choose a station callsign"
            x-data
            x-on:change="Livewire.navigate($event.target.value)"
        >
            <optgroup label="Club site">
                @foreach($siteCalls as $entry)
                    <option value="{{ route($route, ['event' => $entry->id]) }}" @selected($entry->id === $event->id)>{{ $entry->eventConfiguration->callsign }}</option>
                @endforeach
            </optgroup>
            @if($homeCalls->isNotEmpty())
                <optgroup label="Operating from home">
                    @foreach($homeCalls as $entry)
                        <option value="{{ route($route, ['event' => $entry->id]) }}" @selected($entry->id === $event->id)>{{ $entry->eventConfiguration->callsign }}</option>
                    @endforeach
                </optgroup>
            @endif
        </select>
    </label>
@endif
