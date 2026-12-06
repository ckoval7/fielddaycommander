{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div class="space-y-6">
    @php
        $timezones = collect(timezone_identifiers_list())->map(fn($tz) => ['id' => $tz, 'name' => str_replace('_', ' ', $tz)])->all();
    @endphp

    <x-card>
        <x-slot:title>Organization Information</x-slot:title>

        <div class="space-y-4">
            <x-input
                label="Organization Name"
                wire:model="organization_name"
                autocapitalize="words"
                icon="phosphor-buildings"
                placeholder="e.g., Springfield Amateur Radio Club"
                required
            />

            <x-input
                label="Organization Callsign"
                wire:model="organization_callsign"
                autocomplete="off"
                autocapitalize="characters"
                autocorrect="off"
                spellcheck="false"
                icon="phosphor-cell-signal-high"
                placeholder="e.g., W1ABC"
                hint="Club station callsign (3–10 letters and numbers)"
            />

            <x-input
                label="Organization Email"
                type="email"
                wire:model="organization_email"
                icon="phosphor-envelope"
                placeholder="e.g., info@example.org"
                hint="Club contact email"
            />

            <x-input
                label="Organization Phone"
                type="tel"
                wire:model="organization_phone"
                icon="phosphor-phone"
                placeholder="e.g., (555) 123-4567"
                hint="Club contact phone number"
            />
        </div>
    </x-card>

    <x-card>
        <x-slot:title>Regional Settings</x-slot:title>

        <div class="space-y-4">
            <x-choices-offline
                label="Timezone"
                wire:model.live="timezone"
                :options="$timezones"
                placeholder="Search timezone..."
                single
                searchable
                required
            />

            <x-select
                label="Date Format"
                wire:model.live="date_format"
                :options="$this->dateFormats"
                required
            />

            <x-select
                label="Time Format"
                wire:model.live="time_format"
                :options="$this->timeFormats"
                required
            />

            <x-alert icon="phosphor-eye" class="alert-info">
                <strong>Preview:</strong> {{ $this->preview }}
            </x-alert>
        </div>
    </x-card>

    <x-card>
        <x-slot:title>Event Settings</x-slot:title>

        <div class="space-y-4">
            <x-input
                label="Post-Event Grace Period (days)"
                type="number"
                wire:model="post_event_grace_period_days"
                icon="phosphor-clock"
                hint="Days after an event ends when operators can transcribe late contacts from paper logs. Set to 0 for no grace period."
                min="0"
                max="365"
            />

            <x-toggle
                label="Enable ICS-213 Message Format"
                wire:model="enable_ics213"
                hint="Show the ICS-213 format option when logging message traffic, alongside radiograms."
            />
        </div>
    </x-card>

    <x-card>
        <x-slot:title>Call Sign Lookup</x-slot:title>

        <x-toggle
            label="Suggest names from call signs"
            wire:model="callsign_lookup"
            hint="Suggests names and license classes from HamDB.org or your own server."
        />
    </x-card>

    @if(\App\Services\UpdateCheckService::isAllowed())
        <x-card>
            <x-slot:title>Updates</x-slot:title>

            <x-toggle
                label="Check for new versions"
                wire:model="update_check"
                hint="Field Day Commander checks fieldday.tools daily for the latest release. The check shares your app version and sends no club or personal details. It doesn't download or install updates."
            />
        </x-card>
    @endif

    <x-card>
        <x-slot:title>Contact Information</x-slot:title>

        <x-input
            label="Weather Contact Email"
            type="email"
            wire:model="contact_email"
            icon="phosphor-envelope"
            hint="Contact email sent to the National Weather Service with weather requests"
        />
    </x-card>

    <x-card>
        <x-slot:title>Volunteer Hours</x-slot:title>

        <div class="space-y-3">
            <p class="text-sm text-base-content/70">
                How the reports page totals volunteer hours when a person has overlapping shifts
                (for example, an event manager who is also a safety officer and an operator).
            </p>

            <label class="flex items-start gap-3 cursor-pointer">
                <input
                    type="radio"
                    class="radio radio-sm mt-0.5"
                    value="sum"
                    wire:model="volunteer_hours_mode"
                />
                <div>
                    <div class="font-medium">Count all hours (sum)</div>
                    <div class="text-sm text-base-content/70">Each shift's hours count separately, including overlapping time.</div>
                </div>
            </label>

            <label class="flex items-start gap-3 cursor-pointer">
                <input
                    type="radio"
                    class="radio radio-sm mt-0.5"
                    value="wall_clock"
                    wire:model="volunteer_hours_mode"
                />
                <div>
                    <div class="font-medium">Wall-clock hours (merge overlaps)</div>
                    <div class="text-sm text-base-content/70">Count overlapping time once for both scheduled hours and hours worked.</div>
                </div>
            </label>
        </div>
    </x-card>

    <div class="flex justify-end">
        <x-button
            wire:click="save"
            class="btn-primary"
            icon="phosphor-check"
            spinner="save"
        >
            <span wire:loading.remove wire:target="save">Save Preferences</span>
            <span wire:loading wire:target="save">Saving...</span>
        </x-button>
    </div>
</div>
