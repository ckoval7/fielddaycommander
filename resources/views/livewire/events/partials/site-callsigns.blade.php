{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div class="mt-6 space-y-3" data-testid="site-callsigns">
    <div>
        <h3 class="font-semibold">More callsigns at this site</h3>
        <p class="text-sm text-base-content/70">
            Add a callsign for each extra entry your club runs here. Each has its own log and score and shares this event's dates, location, volunteer schedule, and guestbook.
        </p>
    </div>

    @foreach($siteCallsigns as $index => $row)
        @php
            $rowLocked = $this->isRowLocked($row);
            $rowAllowsGota = $this->rowAllowsGota($row);
        @endphp
        <div wire:key="site-callsign-{{ $row['key'] }}" class="border-y border-base-300 py-3 sm:rounded-box sm:border sm:p-4 space-y-3" data-testid="site-callsign-row">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-3">
                <x-input
                    label="Callsign"
                    wire:model="siteCallsigns.{{ $index }}.callsign"
                    class="callsign-caps"
                    autocomplete="off"
                    autocapitalize="characters"
                    autocorrect="off"
                    spellcheck="false"
                    required
                    icon="phosphor-radio"
                    placeholder="K1ABC"
                    :disabled="$rowLocked"
                />

                <x-select
                    label="Operating Class"
                    wire:model.live="siteCallsigns.{{ $index }}.operating_class_id"
                    :options="$this->operatingClasses"
                    option-label="name"
                    option-value="id"
                    required
                    icon="phosphor-flag"
                    placeholder="Select operating class"
                    :disabled="!$event_type_id || $rowLocked"
                />

                <x-input
                    label="Number of Transmitters"
                    wire:model="siteCallsigns.{{ $index }}.transmitter_count"
                    type="number"
                    inputmode="numeric"
                    min="1"
                    max="99"
                    required
                    icon="phosphor-cell-signal-high"
                    :disabled="$rowLocked"
                />

                @if($rowAllowsGota)
                    <x-input
                        label="GOTA Callsign"
                        wire:model="siteCallsigns.{{ $index }}.gota_callsign"
                        class="callsign-caps"
                        autocomplete="off"
                        autocapitalize="characters"
                        autocorrect="off"
                        spellcheck="false"
                        icon="phosphor-student"
                        placeholder="Optional"
                        hint="Leave empty for no GOTA station"
                        :disabled="$rowLocked"
                    />
                @endif
            </div>

            <div class="flex flex-wrap items-center gap-2">
                @if($rowLocked)
                    <span class="flex items-center gap-1 text-sm text-base-content/70 mr-auto">
                        <x-icon name="phosphor-lock" class="w-4 h-4" />
                        Editing is locked once this callsign logs a contact or its event starts.
                    </span>
                @else
                    <span class="mr-auto"></span>
                @endif

                @if($row['event_id'])
                    <x-button
                        label="Power and Stations"
                        icon="phosphor-gear"
                        class="btn-ghost btn-sm"
                        link="{{ route('events.edit', $row['event_id']) }}"
                        wire:navigate
                    />
                @else
                    <x-button
                        label="Power and Stations"
                        icon="phosphor-gear"
                        class="btn-ghost btn-sm"
                        wire:click="configureSiteCallsign('{{ $row['key'] }}')"
                        spinner="configureSiteCallsign('{{ $row['key'] }}')"
                        title="Saves the event before opening callsign settings"
                    />
                @endif
                <x-button
                    label="Remove"
                    icon="phosphor-trash"
                    class="btn-ghost btn-sm text-error"
                    wire:click="removeSiteCallsign('{{ $row['key'] }}')"
                    spinner="removeSiteCallsign('{{ $row['key'] }}')"
                    aria-label="Remove {{ $row['callsign'] ?: 'this callsign' }}"
                />
            </div>
        </div>
    @endforeach

    <x-button
        label="Add Callsign"
        icon="phosphor-plus"
        class="btn-outline btn-sm"
        wire:click="addSiteCallsign"
        spinner="addSiteCallsign"
        data-testid="add-site-callsign"
    />
</div>
