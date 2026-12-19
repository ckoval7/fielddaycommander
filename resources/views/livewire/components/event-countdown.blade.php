{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div
    wire:poll.visible.30s="updateComponent"
    x-data="{
        localTime: '',
        utcTime: '',
        countdown: '',
        targetTs: null,
        tz: 'UTC',
        state: '',
        _unsubscribe: null,

        init() {
            this.targetTs = $wire.targetTimestamp;
            this.tz = $wire.timezone;
            this.state = $wire.state;

            // Shared with the dashboard timer, so both read the same second.
            window.fdcServerClock.sync($wire.serverTimeMs);
            this._unsubscribe = window.fdcServerClock.onSecond((nowMs) => this.tick(nowMs));
        },

        destroy() {
            if (this._unsubscribe) this._unsubscribe();
        },

        // Pulled from $wire each tick rather than via $wire.$watch: this lazy
        // component is initialised while Livewire clones its DOM, where Alpine
        // hands watchers a stub whose cleanup throws on destroy, silently
        // aborting wire:navigate away from every page.
        syncFromServer() {
            if ($wire.targetTimestamp !== this.targetTs) {
                this.targetTs = $wire.targetTimestamp;
                window.fdcServerClock.sync($wire.serverTimeMs);
            }
            this.state = $wire.state;
            this.tz = $wire.timezone;
        },

        tick(nowMs) {
            this.syncFromServer();
            const now = new Date(nowMs);
            try {
                this.localTime = now.toLocaleTimeString('en-US', {
                    timeZone: this.tz, hour12: false,
                    hour: '2-digit', minute: '2-digit', second: '2-digit'
                });
            } catch(e) {
                this.localTime = now.toLocaleTimeString('en-US', { hour12: false });
            }
            this.utcTime = now.toLocaleTimeString('en-US', {
                timeZone: 'UTC', hour12: false,
                hour: '2-digit', minute: '2-digit', second: '2-digit'
            });

            if (!this.targetTs) return;

            // Whole seconds, rounded down the same way as the dashboard timer.
            const targetMs = this.targetTs * 1000;
            const diff = Math.floor((this.state === 'ended' ? nowMs - targetMs : targetMs - nowMs) / 1000);
            if (diff <= 0) return;

            const days = Math.floor(diff / 86400);
            const hours = Math.floor((diff % 86400) / 3600);
            const minutes = Math.floor((diff % 3600) / 60);
            const seconds = diff % 60;

            let formatted;
            if (days > 0) {
                formatted = days + 'd ' + hours + 'h ' + minutes + 'm';
            } else if (hours > 0) {
                formatted = hours + 'h ' + minutes + 'm';
            } else {
                formatted = minutes + 'm ' + seconds + 's';
            }

            this.countdown = this.state === 'ended' ? formatted + ' ago' : formatted;
        }
    }"
    class="w-full"
>
    @include('livewire.components.partials.event-countdown-display', ['formattedCountdown' => $this->formattedCountdown])
</div>
