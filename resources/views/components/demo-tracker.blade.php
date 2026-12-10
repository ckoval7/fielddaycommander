{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div x-data="{
    startTime: null,
    visibleSeconds: 0,
    isVisible: true,
    timer: null,
    heartbeatTimer: null,
    lastHeartbeat: 0,
    page: '',
    route: '',
    listeners: null,

    init() {
        this.startTime = Date.now();
        // Remember which page this is now: by the time a back-button
        // navigation fires, the address bar already shows the next page.
        this.page = window.location.pathname;
        this.route = document.head.querySelector('meta[name=route-name]')?.content || '';
        // Listeners on document and window outlive this element when
        // wire:navigate swaps the page, so they are removed in destroy().
        // Left behind, they sent a second, 1-second reading for each page.
        this.listeners = new AbortController();
        const signal = this.listeners.signal;
        this.timer = setInterval(() => {
            if (this.isVisible) {
                this.visibleSeconds++;
            }
        }, 1000);

        document.addEventListener('visibilitychange', () => {
            this.isVisible = !document.hidden;
            if (this.isVisible) this.heartbeat();
        }, { signal });

        // Tell the server the sandbox is in use while this tab is on screen,
        // so reading without clicking doesn't count as idle. Hidden tabs
        // skip it, and frozen or closed ones can't send it at all.
        this.heartbeat();
        this.heartbeatTimer = setInterval(() => this.heartbeat(), 120000);

        window.addEventListener('beforeunload', () => { this.sendBeacon(); }, { signal });

        document.addEventListener('livewire:navigate', () => { this.sendBeacon(); this.reset(); }, { signal });
    },

    heartbeat() {
        if (document.hidden || Date.now() - this.lastHeartbeat < 60000) return;

        this.lastHeartbeat = Date.now();
        navigator.sendBeacon('{{ route("demo.heartbeat") }}', new URLSearchParams({
            _token: '{{ csrf_token() }}'
        }));
    },

    reset() {
        this.visibleSeconds = 0;
        this.startTime = Date.now();
    },

    sendBeacon() {
        if (this.visibleSeconds < 1) return;

        navigator.sendBeacon('{{ route("demo.analytics.beacon") }}', new URLSearchParams({
            _token: '{{ csrf_token() }}',
            page: this.page,
            seconds: this.visibleSeconds,
            route: this.route
        }));
        this.visibleSeconds = 0;
    },

    destroy() {
        clearInterval(this.timer);
        clearInterval(this.heartbeatTimer);
        this.listeners?.abort();
    }
}" x-on:remove.window="sendBeacon()" class="hidden"></div>
