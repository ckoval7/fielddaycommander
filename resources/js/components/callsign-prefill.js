// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Callsign Prefill - Alpine.js component that suggests a name (and license
 * class) when someone leaves the call sign field.
 *
 * The lookup can take a few seconds, and people tab on and start typing
 * their name before it answers. So the decision is made when the answer
 * arrives, against what is in the field right then: a field is filled only
 * if it is still empty or still holds this component's last suggestion.
 * Anything the person typed is kept.
 *
 * Livewire forms (inside a component, so $wire exists) ask the component's
 * lookupCallsign() action, which returns { property: value } and changes
 * nothing on the server. Plain forms pass a lookup URL and get
 * { first_name, last_name } back, filling the inputs with those names.
 *
 * Usage (enabled: false when lookups are off in System Preferences):
 *   <div x-data="callsignPrefill({ enabled: true })">            (Livewire)
 *   <form x-data="callsignPrefill({ url: '/callsign-lookup', enabled: true })">
 *   <input ... x-on:blur="lookup($event.target.value)">
 *   <p x-show="isPrefilled('name')">...</p>
 */
const LOOKUPABLE = /^(?=.*\d)[A-Z0-9]{3,7}$/;

export default function callsignPrefill({ url = null, enabled = true } = {}) {
    return {
        prefilled: {},
        // Bumped on input so isPrefilled() re-checks plain inputs, which Alpine can't watch.
        edits: 0,

        init() {
            this.$el.addEventListener('input', () => this.edits++);
        },

        async lookup(callsign) {
            callsign = (callsign ?? '').trim().toUpperCase();

            if (!enabled || !LOOKUPABLE.test(callsign)) {
                return;
            }

            let values;

            try {
                values = await this.fetchSuggestions(callsign);
            } catch {
                // Offline or blocked: people type their name as usual.
                return;
            }

            for (const [field, value] of Object.entries(values ?? {})) {
                if (!value) {
                    continue;
                }

                const current = this.read(field);

                if (current === '' || current === this.prefilled[field]) {
                    this.write(field, value);
                    this.prefilled[field] = value;
                }
            }
        },

        /**
         * Whether a field still holds the value a lookup put there.
         */
        isPrefilled(field) {
            // Reading edits makes Alpine re-run this after every keystroke.
            return this.edits >= 0
                && this.prefilled[field] !== undefined
                && this.read(field) === this.prefilled[field];
        },

        reset() {
            this.prefilled = {};
        },

        async fetchSuggestions(callsign) {
            if (!url) {
                return await this.$wire.lookupCallsign(callsign);
            }

            const response = await fetch(`${url}?callsign=${encodeURIComponent(callsign)}`, {
                headers: { Accept: 'application/json' },
            });

            if (!response.ok) {
                return null;
            }

            const data = await response.json();

            return data.found ? { first_name: data.first_name, last_name: data.last_name } : null;
        },

        read(field) {
            if (!url) {
                return String(this.$wire.get(field) ?? '');
            }

            return this.$root.querySelector(`[name="${field}"]`)?.value ?? '';
        },

        write(field, value) {
            if (!url) {
                // false: update the field in the browser only; it's sent with the form.
                this.$wire.set(field, value, false);

                return;
            }

            const input = this.$root.querySelector(`[name="${field}"]`);

            if (input) {
                input.value = value;
                this.edits++;
            }
        },
    };
}
