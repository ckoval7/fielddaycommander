{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div wire:poll.60s.visible>
    @if($callsigns !== [])
        {{-- Tabs that join the details panel below them; picking one swaps the panel in place. --}}
        <div class="relative z-10 -mb-px flex gap-1 overflow-x-auto max-sm:-mx-3 max-sm:px-3" role="tablist" data-testid="site-callsign-stats" aria-label="Callsigns at this site">
            @foreach($callsigns as $row)
                @php
                    $selected = $row['event_id'] === $selectedEventId;
                    $tabClasses = [
                        'block flex-1 min-w-36 rounded-t-box border px-4 py-3 text-left touch-manipulation',
                        'border-base-300 border-b-base-100 bg-base-100' => $selected,
                        'border-transparent border-b-base-300 bg-base-300/40 text-base-content/80' => ! $selected,
                        'cursor-pointer hover:bg-base-300/70 active:bg-base-300' => ! $selected && $canSwitch,
                    ];
                @endphp
                <button
                    type="button"
                    role="tab"
                    id="site-callsign-tab-{{ $row['event_id'] }}"
                    wire:key="site-callsign-{{ $row['event_id'] }}"
                    aria-selected="{{ $selected ? 'true' : 'false' }}"
                    aria-controls="site-callsign-details"
                    @if($canSwitch && ! $selected)
                        wire:click="selectCallsign(@js($row['callsign']))"
                    @else
                        aria-disabled="{{ $canSwitch ? 'false' : 'true' }}"
                    @endif
                    data-testid="site-callsign-card"
                    @class($tabClasses)
                >
                    @include('livewire.components.partials.site-callsign-card-body', ['row' => $row, 'selected' => $selected])
                </button>
            @endforeach
        </div>
    @endif

    <div
        id="site-callsign-details"
        role="tabpanel"
        @if($selectedCallsign) aria-labelledby="site-callsign-tab-{{ $selectedEventId }}" @endif
        @class(['border-y border-base-300 bg-base-100 py-3 max-sm:-mx-3 max-sm:px-3 sm:rounded-b-box sm:border sm:p-4 transition-opacity' => $callsigns !== []])
        wire:loading.class="opacity-60"
        wire:target="selectCallsign"
        data-testid="site-callsign-details"
        data-event-id="{{ $selectedEventId }}"
    >
        @if($selectedCallsign)
            <h3 class="sr-only">{{ $selectedCallsign }} details</h3>
        @endif
        @include('partials.public-live-stats', ['forEventId' => $selectedEventId])
    </div>
</div>
