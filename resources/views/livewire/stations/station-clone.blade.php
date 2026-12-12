{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div>
    {{-- Clone Modal --}}
    <x-modal wire:model="showModal" title="Clone Stations from Event" subtitle="Copy station configurations to another event" class="backdrop-blur" persistent>
        <form wire:submit.prevent>
            {{-- General Errors --}}
            @error('general')
                <div class="mb-4">
                    <x-alert icon="phosphor-warning" class="alert-error">
                        {{ $message }}
                    </x-alert>
                </div>
            @enderror

            @unless($showConflicts)
            {{-- Step 1: Event Selection --}}
            <div class="mb-6">
                <x-header heading-level="2" title="Step 1: Select Source Event" subtitle="Choose the event to clone stations from" size="text-lg" separator />

                <div class="mt-4">
                    <x-select
                        label="Source Event"
                        wire:model.live="sourceEventId"
                        :options="$sourceEvents"
                        option-value="id"
                        option-label="name"
                        placeholder="Select an event to clone from..."
                        icon="phosphor-calendar"
                        hint="Only events with stations are shown"
                        required
                    />

                    @if($sourceEventId && $sourceEvents->firstWhere('id', $sourceEventId))
                        <div class="mt-2">
                            <x-alert icon="phosphor-info" class="alert-info">
                                <span class="font-semibold">
                                    {{ $sourceEvents->firstWhere('id', $sourceEventId)['station_count'] }}
                                </span>
                                {{ str('station')->plural($sourceEvents->firstWhere('id', $sourceEventId)['station_count']) }} available
                            </x-alert>
                        </div>
                    @endif
                </div>
            </div>

            {{-- Step 2: Station Selection (shown after event selected) --}}
            @if($sourceEventId && $availableStations->isNotEmpty())
                <div class="mb-6">
                    <x-header heading-level="2" title="Step 2: Select Stations" subtitle="Choose which stations to clone" size="text-lg" separator />

                    <div class="mt-4 space-y-3">
                        {{-- Select All / None Buttons --}}
                        <div class="flex gap-2">
                            <x-button
                                label="Select All"
                                icon="phosphor-check"
                                class="btn-sm btn-outline"
                                wire:click="selectStations(true)"
                                type="button"
                            />
                            <x-button
                                label="Select None"
                                icon="phosphor-x"
                                class="btn-sm btn-outline"
                                wire:click="selectStations(false)"
                                type="button"
                            />
                        </div>

                        {{-- Station Checkbox List --}}
                        <div class="border border-base-300 rounded-lg divide-y divide-base-300">
                            @foreach($availableStations as $station)
                                <label class="flex items-start gap-3 p-3 hover:bg-base-200 cursor-pointer transition-colors" wire:key="station-{{ $station->id }}">
                                    {{-- Checkbox --}}
                                    <input
                                        type="checkbox"
                                        wire:model.live="selectedStationIds"
                                        value="{{ $station->id }}"
                                        class="checkbox checkbox-primary mt-1"
                                    />

                                    {{-- Station Info --}}
                                    <div class="flex-1 min-w-0">
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <span class="font-semibold">{{ $station->name }}</span>

                                            {{-- Badges --}}
                                            @if($station->is_gota)
                                                <x-badge value="GOTA" class="badge-primary badge-sm" icon="phosphor-graduation-cap" />
                                            @endif

                                            @if($station->is_vhf_only)
                                                <x-badge value="VHF/UHF Only" class="badge-info badge-sm" icon="phosphor-cell-signal-high" />
                                            @endif

                                            @if($station->is_satellite)
                                                <x-badge value="Satellite" class="badge-accent badge-sm" icon="phosphor-globe" />
                                            @endif
                                        </div>

                                        {{-- Primary Radio --}}
                                        @if($station->primaryRadio)
                                            <div class="text-sm text-base-content/70 mt-1">
                                                <x-icon name="phosphor-radio" class="w-4 h-4 inline" />
                                                {{ $station->primaryRadio->make }} {{ $station->primaryRadio->model }}
                                            </div>
                                        @endif

                                        {{-- Other gear the clone can bring along --}}
                                        @if($station->gear_count > 0)
                                            <div class="text-sm text-base-content/60 mt-1">
                                                <x-icon name="phosphor-wrench" class="w-4 h-4 inline" />
                                                {{ $station->gear_count }} other {{ str('item')->plural($station->gear_count) }}
                                            </div>
                                        @endif
                                    </div>
                                </label>
                            @endforeach
                        </div>

                        @error('selectedStationIds')
                            <div class="text-error text-sm mt-1">{{ $message }}</div>
                        @enderror
                    </div>
                </div>

                {{-- Step 3: Clone Options --}}
                <div class="mb-6">
                    <x-header heading-level="2" title="Step 3: Clone Options" subtitle="Choose the destination and what to copy" size="text-lg" separator />

                    <div class="mt-4 space-y-4">
                        {{-- Target Event --}}
                        <x-select
                            label="Target Event"
                            wire:model.live="targetEventId"
                            :options="$targetEvents"
                            option-value="id"
                            option-label="name"
                            placeholder="Select target event..."
                            icon="phosphor-calendar"
                            hint="Only future or active events are shown"
                            required
                        />

                        @error('targetEventId')
                            <div class="text-error text-sm mt-1">{{ $message }}</div>
                        @enderror

                        {{-- Copy Equipment Assignments Toggle --}}
                        <x-toggle
                            label="Copy Equipment Assignments"
                            wire:model="copyEquipmentAssignments"
                            hint="Commits each station's gear to the target event, including returned gear. You'll see which items can't come before any stations are copied."
                            right
                        />

                        {{-- Name Suffix --}}
                        <x-input
                            label="Name Suffix (Optional)"
                            wire:model.live.debounce.300ms="nameSuffix"
                            placeholder="e.g., 2027"
                            hint="Add a suffix to station names. Leave blank to keep original names."
                            icon="phosphor-tag"
                            maxlength="50"
                        />

                        @php
                            $exampleName = $availableStations->firstWhere('id', $selectedStationIds[0] ?? null)?->name ?? $availableStations->first()->name;
                        @endphp
                        <div class="text-sm text-base-content/70 bg-base-200 rounded-lg p-3">
                            <div class="font-medium mb-1">Example:</div>
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <span class="text-base-content/60 break-all">"{{ $exampleName }}"</span>
                                <x-icon name="phosphor-arrow-right" class="w-4 h-4 shrink-0" />
                                <span class="font-medium break-all">"{{ trim($exampleName.' '.trim((string) $nameSuffix)) }}"</span>
                            </div>
                        </div>
                    </div>
                </div>
            @elseif($sourceEventId && $availableStations->isEmpty())
                <div class="mb-6">
                    <x-alert icon="phosphor-info" class="alert-warning">
                        No stations found for the selected event.
                    </x-alert>
                </div>
            @endif
            @endunless

            {{-- Conflict Preview --}}
            @if($showConflicts && $conflictPreview)
                <div class="mb-6 scroll-mt-4" x-init="$el.scrollIntoView({ block: 'start' })">
                    <x-header heading-level="2" title="Unavailable Gear" subtitle="See why each item will be skipped" size="text-lg" separator />

                    <div class="mt-4 space-y-4">
                        {{-- Conflict Summary Alert --}}
                        <x-alert icon="phosphor-warning" class="alert-warning">
                            <div class="font-medium">
                                {{ count($conflictPreview['conflicts']) }} {{ str('item')->plural(count($conflictPreview['conflicts'])) }} to skip
                            </div>
                            <div class="text-sm mt-1">
                                You can still copy the stations with their available gear.
                            </div>
                        </x-alert>

                        {{-- Group conflicts by station --}}
                        @php
                            $conflictsByStation = collect($conflictPreview['conflicts'])->groupBy('station_name');
                        @endphp

                        <div class="border border-base-300 rounded-lg divide-y divide-base-300">
                            @foreach($conflictsByStation as $stationName => $conflicts)
                                <div class="p-4">
                                    <div class="font-semibold text-base mb-3">{{ $stationName }}</div>

                                    <div class="space-y-2">
                                        @foreach($conflicts as $conflict)
                                            <div class="flex items-start gap-3 text-sm">
                                                {{-- Equipment Icon --}}
                                                @php
                                                    $iconName = isset($conflict['equipment_type'])
                                                        ? \App\Models\Equipment::typeIcon($conflict['equipment_type'])
                                                        : 'phosphor-cube';
                                                @endphp
                                                <x-icon :name="$iconName" class="w-5 h-5 text-warning mt-0.5 flex-shrink-0" />

                                                <div class="flex-1 min-w-0">
                                                    <div class="font-medium">{{ $conflict['make_model'] }}</div>
                                                    <div class="text-base-content/70">{{ $conflict['reason'] }}</div>
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach
                        </div>

                    </div>
                </div>
            @endif
        </form>

        {{-- Modal Actions --}}
        <x-slot:actions class="flex-wrap max-sm:w-full">
            @if($showConflicts)
                <x-button
                    label="Back to Clone Options"
                    icon="phosphor-arrow-left"
                    class="btn-ghost max-sm:w-full"
                    wire:click="cancelConflictPreview"
                    type="button"
                />
                <x-button
                    label="Clone, Skip Gear"
                    icon="phosphor-arrow-clockwise"
                    class="btn-warning max-sm:w-full"
                    wire:click="continueWithSkip"
                    spinner="continueWithSkip"
                    type="button"
                />
            @else
                <x-button
                    label="Cancel"
                    icon="phosphor-x"
                    class="btn-ghost"
                    @click="$wire.closeModal()"
                />
                <x-button
                    label="Clone Stations"
                    icon="phosphor-arrow-clockwise"
                    class="btn-primary"
                    wire:click="checkForConflicts"
                    :disabled="!$sourceEventId || empty($selectedStationIds) || !$targetEventId"
                    spinner="checkForConflicts"
                />
            @endif
        </x-slot:actions>
    </x-modal>

    {{-- Loading States --}}
    <div wire:loading.flex wire:target="checkForConflicts" class="fixed inset-0 bg-base-100/80 z-50 items-center justify-center">
        <div class="text-center">
            <x-loading class="loading-spinner loading-lg" />
            <div class="mt-4 text-lg font-medium">Checking for conflicts...</div>
        </div>
    </div>

    <div wire:loading.flex wire:target="proceedWithClone,continueWithSkip" class="fixed inset-0 bg-base-100/80 z-50 items-center justify-center">
        <div class="text-center">
            <x-loading class="loading-spinner loading-lg" />
            <div class="mt-4 text-lg font-medium">Cloning {{ count($selectedStationIds) }} {{ str('station')->plural(count($selectedStationIds)) }}...</div>
            <div class="text-sm text-base-content/70 mt-1">Saving station configurations...</div>
        </div>
    </div>
</div>
