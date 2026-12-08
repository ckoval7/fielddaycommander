{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<x-layouts.app>
    <x-slot:title>Logbook Browser</x-slot:title>

    <div class="p-6 max-sm:px-0">
        <!-- Breadcrumb Navigation -->
        <div class="breadcrumbs text-sm mb-6">
            <ul>
                <li><a href="{{ route('dashboard') }}">Home</a></li>
                <li>Logbook</li>
            </ul>
        </div>

        <!-- Page Title -->
        <div class="flex flex-wrap items-center gap-x-4 gap-y-3 mb-6">
            <h1 class="text-3xl font-bold">Logbook Browser{{ $activeEvent?->headerCallsign() ? ' · '.$activeEvent->headerCallsign() : '' }}</h1>
            <x-station-picker :event="$activeEvent" route="logbook.index" />
        </div>

        <!-- LogbookBrowser Livewire Component -->
        @livewire('logbook.logbook-browser')
    </div>
</x-layouts.app>
