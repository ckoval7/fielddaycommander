{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{--
Timer Widget View

Displays a countdown timer to the event end time.
Uses Alpine.js for client-side countdown updates every second.

Props from component:
- $data: Array with 'end_time', 'now', 'is_ended', 'label'
- $size: 'normal' or 'tv'
--}}

{{-- Polls so phase changes (setup → running → ended) reach the page even
     if the client-side refresh at zero is missed. --}}
<div class="h-full" wire:poll.visible.60s>
    <x-card body-class="flex flex-col min-h-0" class="h-full flex flex-col p-6 sm:p-8" shadow>
        <div class="@container flex-1 flex flex-col items-center justify-center">
            @if ($data['is_ended'])
                {{-- Event has ended --}}
                <div class="text-center">
                    <div class="{{ $size === 'tv' ? 'text-xl' : 'text-sm' }} text-base-content/60 mb-2">
                        {{ $data['label'] }}
                    </div>
                    <div class="font-mono font-black whitespace-nowrap {{ $size === 'tv' ? 'text-[clamp(1.75rem,2.4vw,3.75rem)]' : 'text-[clamp(1.5rem,16cqi,3rem)]' }} text-base-content/70">
                        00:00:00
                    </div>
                </div>
            @else
                {{-- Active countdown timer --}}
                {{-- Keyed by target + label so a phase change replaces this element
                     and re-runs x-data; a plain morph would keep the old target. --}}
                <div
                    wire:key="countdown-{{ $data['end_time'] }}-{{ $data['label'] }}"
                    x-data="countdown(@js($data['end_time']), @js($data['now']))"
                    class="text-center w-full"
                >
                    {{-- Small label --}}
                    <div class="{{ $size === 'tv' ? 'text-xl' : 'text-sm' }} text-base-content/60 mb-2">
                        {{ $data['label'] }}
                    </div>

                    <div>
                        <div
                            class="font-mono font-black whitespace-nowrap {{ $size === 'tv' ? 'text-[clamp(1.75rem,2.4vw,3.75rem)]' : '' }}"
                            {{-- Sized to the tile's width so the clock never runs off a narrow tile;
                                 the longer DD:HH:MM:SS form gets a smaller size. --}}
                            :class="[
                                isCritical ? 'text-error' : (isWarning ? 'text-warning' : 'text-primary'),
                                @js($size === 'tv') ? '' : (formattedTime.length > 8 ? 'text-[clamp(1.25rem,11cqi,2.25rem)]' : 'text-[clamp(1.5rem,16cqi,3rem)]'),
                            ]"
                            x-text="formattedTime"
                        >
                            --:--:--
                        </div>
                    </div>
                </div>
            @endif
        </div>
    </x-card>
</div>

@script
<script>
Alpine.data('countdown', (endTimeIso, nowIso) => ({
    endTime: null,
    unsubscribe: null,
    stopped: false,
    formattedTime: '--:--:--',
    isWarning: false,
    isCritical: false,

    init() {
        this.endTime = new Date(endTimeIso);
        // The page-wide server clock, shared with the header countdown so both
        // read and change the same second. It also catches up when a hidden tab
        // comes back.
        window.fdcServerClock.sync(nowIso);
        this.unsubscribe = window.fdcServerClock.onSecond((nowMs) => this.updateCountdown(nowMs));
    },

    destroy() {
        if (this.unsubscribe) this.unsubscribe();
    },

    updateCountdown(nowMs) {
        const diff = this.endTime.getTime() - nowMs;

        if (diff <= 0) {
            // The target was either the event start (setup phase) or its end;
            // the server decides which phase comes next, so ask it to re-render.
            this.formattedTime = '00:00:00';
            if (!this.stopped) {
                this.stopped = true;
                if (this.unsubscribe) this.unsubscribe();
                this.$wire.$refresh();
            }
            return;
        }

        // Calculate time components
        const totalSeconds = Math.floor(diff / 1000);
        const days = Math.floor(totalSeconds / 86400);
        const hours = Math.floor((totalSeconds % 86400) / 3600);
        const minutes = Math.floor((totalSeconds % 3600) / 60);
        const seconds = totalSeconds % 60;

        // Format time string
        if (days > 0) {
            // DD:HH:MM:SS format
            this.formattedTime = `${String(days).padStart(2, '0')}:${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
        } else {
            // HH:MM:SS format
            this.formattedTime = `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
        }

        // Set warning states
        const oneHour = 3600000; // 1 hour in milliseconds
        const thirtyMinutes = 1800000; // 30 minutes in milliseconds

        this.isCritical = diff < thirtyMinutes;
        this.isWarning = !this.isCritical && diff < oneHour;
    }
}));
</script>
@endscript
