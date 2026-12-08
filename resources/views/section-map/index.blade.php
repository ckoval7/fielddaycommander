{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<x-layouts.app>
    <x-slot:title>Section Map</x-slot:title>
    @php $mapEvent = \App\Livewire\SectionMap::resolveEvent(request()->integer('event') ?: null); @endphp
    <div class="flex flex-wrap items-center gap-x-4 gap-y-3 mb-6">
        <h1 class="text-3xl font-bold">Section Map{{ $mapEvent?->headerCallsign() ? ' · '.$mapEvent->headerCallsign() : '' }}</h1>
        <x-station-picker :event="$mapEvent" route="section-map" />
    </div>
    @livewire('section-map')
</x-layouts.app>
