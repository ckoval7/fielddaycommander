{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{-- Basic Information Card --}}
<x-card class="mb-6">
    <x-slot:title>Basic Information</x-slot:title>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        {{-- Station Name --}}
        <x-input
            label="Station Name"
            wire:model.blur="name"
            autocapitalize="words"
            icon="phosphor-cell-signal-high"
            placeholder="e.g., Station 1, Digital Station, Phone Tent"
            autocomplete="off"
            required
            hint="Must be unique within the event"
        />

        {{-- Hostname (for external logger matching) --}}
        <x-input
            label="Hostname (NetBIOS Name)"
            wire:model.blur="hostname"
            autocapitalize="characters"
            autocorrect="off"
            spellcheck="false"
            icon="phosphor-desktop"
            placeholder="e.g., CONTEST-PC"
            autocomplete="off"
            maxlength="50"
            hint="Matches external logger contacts to this station. N1MM+ matches on the PC's computer name. WSJT-X, JTDX, and ADIF loggers match on the station callsign."
        />

        {{-- Event Selection --}}
        <x-select
            label="Event"
            wire:model.live="event_configuration_id"
            :options="$this->events"
            option-value="id"
            option-label="name"
            placeholder="Select event"
            icon="phosphor-calendar"
            required
            :disabled="$stationId ? true : false"
            :hint="$stationId ? 'Event cannot be changed when editing' : 'Select an event'"
        />
    </div>
</x-card>

{{-- Communications Card --}}
<x-card class="mb-6">
    <x-slot:title>Communications</x-slot:title>

    <p class="text-sm text-base-content/70 mb-4">Optional. Used on the net log and the ICS-205 radio plan.</p>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <x-input
            label="Tactical Callsign"
            wire:model.blur="tactical_callsign"
            autocapitalize="words"
            autocorrect="off"
            spellcheck="false"
            autocomplete="off"
            icon="phosphor-identification-badge"
            placeholder="e.g., Aid 7, Net Control"
            maxlength="50"
            hint="The name this position answers to on the net"
        />

        <div class="md:col-span-2">
            <x-input
                label="Location"
                wire:model.blur="location"
                autocomplete="off"
                icon="phosphor-map-pin"
                placeholder="Mile 12, Elm St and 3rd"
                maxlength="150"
                hint="Where to find this station or post"
            />
        </div>

        <x-input
            label="Mode"
            wire:model.blur="comms_mode"
            autocapitalize="characters"
            autocorrect="off"
            spellcheck="false"
            autocomplete="off"
            icon="phosphor-wave-sine"
            placeholder="e.g., FM, DMR, SSB"
            maxlength="20"
        />

        <x-input
            label="RX Frequency (MHz)"
            wire:model.blur="rx_frequency"
            inputmode="decimal"
            autocomplete="off"
            icon="phosphor-radio"
            placeholder="146.520"
            maxlength="20"
        />

        <x-input
            label="TX Frequency (MHz)"
            wire:model.blur="tx_frequency"
            inputmode="decimal"
            autocomplete="off"
            icon="phosphor-radio"
            placeholder="146.520"
            maxlength="20"
            hint="Leave blank for simplex"
        />

        <x-input
            label="Tone"
            wire:model.blur="tone"
            autocorrect="off"
            spellcheck="false"
            autocomplete="off"
            icon="phosphor-music-note"
            placeholder="e.g., 100.0"
            maxlength="20"
            hint="CTCSS, DCS or NAC, if the channel uses one"
        />
    </div>
</x-card>

{{-- Station Type Flags Card (contest scoring only) --}}
@if($this->isScoredEvent)
<x-card class="mb-6">
    <x-slot:title>Station Type</x-slot:title>

    <div class="space-y-3">
        <p class="text-sm text-base-content/70">Select at most one station type, or leave all unchecked for a standard HF station.</p>

        {{-- GOTA Station --}}
        <x-checkbox
            label="GOTA Station (Get On The Air)"
            wire:model.live="is_gota"
            hint="Get On The Air station. Only one is allowed per eligible event."
            :disabled="!$this->allowsGota"
        />

        @if(!$this->allowsGota && $event_configuration_id)
            <x-alert icon="phosphor-info" class="alert-warning">
                GOTA is not available for the selected event and operating class.
            </x-alert>
        @endif

        {{-- VHF/UHF Only --}}
        <x-checkbox
            label="VHF/UHF Only"
            wire:model.live="is_vhf_only"
            hint="Station operates exclusively on VHF/UHF bands"
        />

        {{-- Satellite Station --}}
        <x-checkbox
            label="Satellite Station"
            wire:model.live="is_satellite"
            hint="Station configured for satellite communications"
        />
    </div>
</x-card>
@endif

{{-- Primary Radio Card --}}
<x-card class="mb-6">
    <x-slot:title>Primary Radio</x-slot:title>

    {{-- Searchable Radio Select --}}
    <x-choices
        label="Primary Radio"
        wire:model.live="radio_equipment_id"
        :options="$availableRadios"
        option-value="id"
        option-label="name"
        placeholder="Search by make or model..."
        hint="Select the main transceiver for this station"
        icon="phosphor-radio"
        search-function="searchRadios"
        single
        searchable
        required
    >
        {{-- Wrap long labels so the "[Primary radio at ...]" flag at the end stays visible on a phone --}}
        @scope('item', $radio)
            <div class="px-3 py-3 hover:bg-base-200 font-semibold break-words">{{ $radio['name'] }}</div>
        @endscope
    </x-choices>

    @unless($this->hasUnassignedRadio)
        <x-alert icon="phosphor-info" class="alert-info mt-3">
            @if($this->hasAnyRadio)
                Every radio is already the primary radio at another station.
            @else
                No radios have been added yet.
            @endif
            <a href="{{ $this->addRadioUrl }}" class="link" wire:navigate>Add a radio</a> to use here.
        </x-alert>
    @endunless

    @if($this->radioSiblingWarning)
        <x-alert icon="phosphor-warning" class="alert-warning mt-3">
            {{ $this->radioSiblingWarning }}
        </x-alert>
    @endif

    @if($radio_equipment_id)
        @php
            $selectedRadio = $availableRadios->firstWhere('id', $radio_equipment_id);
        @endphp
        @if($selectedRadio && isset($selectedRadio['power_output_watts']))
            <div class="mt-2">
                <x-alert icon="phosphor-info" class="alert-info">
                    Radio capability: {{ spokenWatts($selectedRadio['power_output_watts']) }}
                </x-alert>
            </div>
        @endif
    @endif
</x-card>

{{-- Power Configuration Card --}}
<x-card class="mb-6">
    <x-slot:title>Power Configuration</x-slot:title>

    <div class="space-y-4">
        {{-- Max Power Output --}}
        <x-input
            label="Max Power Output (Watts)"
            wire:model.live.blur="max_power_watts"
            type="number"
            min="1"
            max="5000"
            icon="phosphor-lightning"
            placeholder="Optional"
            hint="Default operating power for this station (operators can override)"
        />

        @if($this->maxPowerLimit && $max_power_watts)
            @if($max_power_watts > $this->maxPowerLimit && ! $this->selectedEvent?->usesPowerMultiplier())
                <x-alert icon="phosphor-warning" class="alert-warning">
                    <span class="font-semibold">Power over limit:</span> This station's power ({{ spokenWatts($max_power_watts) }}) exceeds the event's {{ spokenWatts($this->maxPowerLimit) }} limit.
                    @if($max_power_watts > 100)
                        Winter Field Day caps every station at 100 W PEP.
                    @endif
                </x-alert>
            @elseif($max_power_watts > $this->maxPowerLimit)
                <x-alert icon="phosphor-warning" class="alert-warning">
                    <span class="font-semibold">Scoring impact:</span> This station's power ({{ spokenWatts($max_power_watts) }}) exceeds the event's {{ spokenWatts($this->maxPowerLimit) }} setting.
                    For ARRL Field Day, the highest station power sets the power multiplier for the <span class="font-semibold">entire entry</span>.
                    @if($max_power_watts > 100)
                        This will reduce it to 1&times;.
                    @elseif($this->maxPowerLimit <= 5)
                        This will reduce it from 5&times; to 2&times;.
                    @else
                        This may reduce your power multiplier.
                    @endif
                </x-alert>
            @else
                <x-alert icon="phosphor-check-circle" class="alert-success">
                    Power level is within the event's {{ spokenWatts($this->maxPowerLimit) }} limit.
                </x-alert>
            @endif
        @endif

        {{-- Power Source Selector --}}
        <x-select
            label="Power Source"
            wire:model.live="power_source"
            :options="collect(\App\Enums\PowerSource::cases())->map(fn($ps) => ['id' => $ps->value, 'name' => $ps->label()])"
            option-value="id"
            option-label="name"
            placeholder="Select power source..."
            icon="phosphor-battery-full"
            hint="Primary power source for this station"
        />

        @if($power_source && $this->isScoredEvent && $this->selectedEvent)
            @php
                $ps = \App\Enums\PowerSource::tryFrom($power_source);
                $usesPowerMultiplier = $this->selectedEvent->usesPowerMultiplier();
            @endphp
            @if($ps && $usesPowerMultiplier)
                <x-alert
                    icon="{{ $ps->isNaturalPower() ? 'phosphor-sun' : ($ps->isEmergencyPower() ? 'phosphor-lightning' : 'phosphor-buildings') }}"
                    class="{{ $ps->isNaturalPower() ? 'alert-success' : ($ps->isEmergencyPower() ? 'alert-info' : 'alert-warning') }}"
                >
                    @if($ps->isNaturalPower())
                        Counts toward the 100% emergency power bonus and the 5&times; natural power multiplier (5W or less, every station on natural power).
                        @if($ps === \App\Enums\PowerSource::Other)
                            Use Other for wind, water, or another source without an engine. Methane counts as alternate power, but choose <strong>Generator</strong> for any fuel-burning generator. Engine-driven generators don't qualify for ARRL's 5&times; multiplier.
                        @endif
                    @elseif($ps->isEmergencyPower())
                        Counts toward the 100% emergency power bonus. Rules out the 5&times; natural power multiplier for the whole entry.
                    @else
                        Rules out the 100% emergency power bonus and the 5&times; natural power multiplier for the whole entry.
                    @endif
                </x-alert>
            @elseif($ps)
                <x-alert
                    icon="{{ $ps->isEmergencyPower() ? 'phosphor-lightning' : 'phosphor-buildings' }}"
                    class="{{ $ps->isEmergencyPower() ? 'alert-info' : 'alert-warning' }}"
                >
                    @if($ps->isEmergencyPower())
                        Counts as alternative power. Any source not connected to the commercial power grid qualifies, including generators.
                    @else
                        Rules out alternative power credit for the whole entry.
                    @endif
                </x-alert>
            @endif
        @endif

        {{-- Power Source Notes --}}
        <x-textarea
            label="Power Source Notes"
            wire:model.live.debounce.500ms="power_source_description"
            placeholder="e.g., 200Ah LiFePO4 bank, Honda EU2200i, rooftop solar array details"
            hint="Optional details about the power setup"
            rows="2"
        />
    </div>
</x-card>
