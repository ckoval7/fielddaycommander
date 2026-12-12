// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Location Suggestions - shows a filled-in grid square or coordinate in the
 * field that has focus.
 *
 * Livewire never writes a server value into the focused input, so tabbing
 * from Grid Square into Latitude left Latitude blank while Longitude filled,
 * and leaving Latitude then sent the blank back. The SuggestsGridOrCoordinates
 * trait dispatches `location-suggested` with the values it filled, and this
 * puts the one for the focused field in place, unless the person has typed in
 * that field since moving into it.
 *
 * It also splits coordinates pasted as "41.714775, -72.727260" (how map apps
 * copy a point) into Latitude and Longitude, and keeps 5 decimal places
 * (about a metre) of any coordinate pasted into either field.
 *
 * Usage in Blade, on an element wrapping the location inputs:
 *   x-data="locationSuggestions"
 *   x-on:focusin="focused($event.target)"
 *   x-on:paste="pasted($event)"
 *   x-on:location-suggested.window="fill($event.detail.values)"
 */

const DECIMALS = 5;
const NUMBER = String.raw`[-+]?\d+(?:\.\d+)?`;
const PAIR = new RegExp(String.raw`^\s*\(?\s*(${NUMBER})\s*[,;\s]\s*(${NUMBER})\s*\)?\s*$`);
const SINGLE = new RegExp(String.raw`^\s*(${NUMBER})\s*$`);

function trimDecimals(text) {
    return String(Number(Number.parseFloat(text).toFixed(DECIMALS)));
}

function modelName(field) {
    const attribute = field.getAttributeNames().find((name) => name.startsWith('wire:model'));

    return attribute ? field.getAttribute(attribute) : null;
}

export default function locationSuggestions() {
    return {
        focusedField: null,
        valueOnFocus: '',

        focused(field) {
            this.focusedField = field;
            this.valueOnFocus = field.value;
        },

        pasted(event) {
            const field = event.target;
            const property = field instanceof HTMLInputElement ? modelName(field) : null;

            if (property !== 'latitude' && property !== 'longitude') {
                return;
            }

            const text = event.clipboardData?.getData('text') ?? '';
            const pair = text.match(PAIR);
            const single = pair ? null : text.match(SINGLE);

            if (!pair && !single) {
                return;
            }

            event.preventDefault();

            const values = pair
                ? { latitude: trimDecimals(pair[1]), longitude: trimDecimals(pair[2]) }
                : { [property]: trimDecimals(single[1]) };
            const names = Object.keys(values);

            names.forEach((name, index) => {
                const input = this.$el.querySelector(String.raw`[wire\:model\.blur\.live="${name}"]`);

                if (input) {
                    input.value = values[name];
                }

                // Send them together, so the grid square is worked out once.
                this.$wire.set(name, Number(values[name]), index === names.length - 1);
            });

            this.valueOnFocus = field.value;
        },

        fill(values) {
            const field = document.activeElement;

            if (!(field instanceof HTMLInputElement) || field !== this.focusedField || field.value !== this.valueOnFocus) {
                return;
            }

            const property = modelName(field);
            const value = property ? values?.[property] : undefined;

            if (value !== undefined && value !== null) {
                field.value = value;
                this.valueOnFocus = field.value;
            }
        },
    };
}
