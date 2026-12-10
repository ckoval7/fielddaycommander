{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div class="space-y-6">
    <x-header use-h1 title="Saved Locations" subtitle="Sites you can pick in the event form" separator progress-indicator>
        <x-slot:actions class="flex-wrap max-sm:w-full">
            <x-button label="Events" icon="phosphor-arrow-left" class="btn-ghost" link="{{ route('events.index') }}" wire:navigate />
            <x-button label="Add Location" icon="phosphor-plus" class="btn-primary" wire:click="create" spinner="create" />
        </x-slot:actions>
    </x-header>

    <p class="text-sm text-base-content/70">
        Picking a saved location in the event form copies its details into the event. Changing or deleting a location here doesn't change events that already used it.
    </p>

    {{-- Phone card list --}}
    <div class="md:hidden space-y-3">
        @forelse($this->locations as $location)
            <x-card wire:key="location-card-{{ $location->id }}" shadow class="!p-4">
                <div class="font-semibold break-words">{{ $location->name }}</div>
                @if($location->summary())
                    <div class="text-sm text-base-content/70 mt-0.5 break-words">{{ $location->summary() }}</div>
                @endif
                <div class="text-sm text-base-content/70 mt-0.5">
                    Used by {{ $location->event_configurations_count }} {{ str('event')->plural($location->event_configurations_count) }}
                </div>
                <div class="flex flex-wrap gap-2 mt-3 pt-3 border-t border-base-200">
                    <x-button label="Edit" icon="phosphor-pencil-simple" class="btn-sm" wire:click="edit({{ $location->id }})" spinner="edit({{ $location->id }})" />
                    <x-button
                        label="Delete"
                        icon="phosphor-trash"
                        class="btn-sm btn-ghost text-error ml-auto"
                        wire:click="delete({{ $location->id }})"
                        wire:confirm="Delete '{{ $location->name }}'? Events that used it keep their location."
                    />
                </div>
            </x-card>
        @empty
            @include('livewire.saved-locations.partials.empty')
        @endforelse
    </div>

    {{-- Table from md up --}}
    <x-card shadow class="hidden md:block">
        @if($this->locations->isEmpty())
            @include('livewire.saved-locations.partials.empty')
        @else
            <table class="table table-zebra">
                <thead>
                    <tr>
                        <th scope="col">Name</th>
                        <th scope="col">Location</th>
                        <th scope="col" class="hidden lg:table-cell">Section</th>
                        <th scope="col">Used by</th>
                        <th scope="col"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($this->locations as $location)
                        <tr wire:key="location-row-{{ $location->id }}">
                            <td class="font-semibold [overflow-wrap:anywhere]">{{ $location->name }}</td>
                            <td class="[overflow-wrap:anywhere]">{{ $location->summary() ?: 'Not set' }}</td>
                            <td class="hidden lg:table-cell">{{ $location->section?->code ?? 'Not set' }}</td>
                            <td>{{ $location->event_configurations_count }} {{ str('event')->plural($location->event_configurations_count) }}</td>
                            <td>
                                <div class="flex justify-end gap-2">
                                    <x-button label="Edit" icon="phosphor-pencil-simple" class="btn-sm" wire:click="edit({{ $location->id }})" spinner="edit({{ $location->id }})" />
                                    <x-button
                                        icon="phosphor-trash"
                                        class="btn-sm btn-ghost btn-square text-error"
                                        aria-label="Delete {{ $location->name }}"
                                        wire:click="delete({{ $location->id }})"
                                        wire:confirm="Delete '{{ $location->name }}'? Events that used it keep their location."
                                    />
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-card>

    <x-modal wire:model="showEditModal" title="{{ $editingId ? 'Edit Location' : 'Add Location' }}" box-class="max-h-[90dvh] overflow-y-auto overscroll-contain">
        <form wire:submit="save" novalidate>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4" x-data="locationSuggestions" x-on:focusin="focused($event.target)" x-on:paste="pasted($event)" x-on:location-suggested.window="fill($event.detail.values)">
                <div class="sm:col-span-2">
                    <x-input label="Name" wire:model="name" autocapitalize="words" required placeholder="Riverside Park" />
                </div>
                <x-input
                    label="Latitude"
                    wire:model.blur.live="latitude"
                    wire:key="location-latitude"
                    type="number"
                    inputmode="decimal"
                    step="0.0000001"
                    min="-90" max="90"
                    placeholder="39.7392"
                    :hint="$this->isLocationSuggestion('latitude') ? 'Grid square center. Enter your exact spot for guestbook check-in.' : null"
                />
                <x-input
                    label="Longitude"
                    wire:model.blur.live="longitude"
                    wire:key="location-longitude"
                    type="number"
                    inputmode="decimal"
                    step="0.0000001"
                    min="-180" max="180"
                    placeholder="-104.9903"
                    :hint="$this->isLocationSuggestion('longitude') ? 'Grid square center. Enter your exact spot for guestbook check-in.' : null"
                />
                <x-input
                    label="Grid Square"
                    wire:model.blur.live="grid_square"
                    wire:key="location-grid_square"
                    autocomplete="off"
                    autocapitalize="none"
                    autocorrect="off"
                    spellcheck="false"
                    placeholder="DM79"
                    maxlength="6"
                    :hint="$this->isLocationSuggestion('grid_square') ? 'Filled in from your latitude and longitude.' : null"
                />
                <x-select
                    label="ARRL/RAC Section"
                    wire:model="section_id"
                    :options="$this->sections"
                    option-label="name"
                    option-value="id"
                    placeholder="None"
                />
                <x-input label="City / Town" wire:model="city" autocapitalize="words" placeholder="Denver" />
                <x-input label="State / Province" wire:model="state" autocapitalize="characters" placeholder="CO" maxlength="2" />
                <div class="sm:col-span-2">
                    <x-input label="Talk-in Frequency" wire:model="talk_in_frequency" placeholder="146.52 MHz FM" maxlength="50" />
                </div>
                <div class="sm:col-span-2">
                    <x-textarea label="Directions / how to find us" wire:model="public_directions" rows="3" maxlength="1000" />
                </div>
                <x-input
                    label="Guestbook Detection Radius (meters)"
                    wire:model="guestbook_detection_radius"
                    type="number"
                    inputmode="numeric"
                    min="100"
                    max="2000"
                    step="50"
                />
                <div class="sm:col-span-2">
                    <x-textarea
                        label="Guestbook Local Subnets"
                        wire:model="guestbook_local_subnets"
                        rows="3"
                        :placeholder="'192.168.1.0/24'.PHP_EOL.'10.0.0.0/8'"
                        hint="Enter one network per line, such as 192.168.1.0/24. Visitors on these networks start on In Person when they sign the guestbook."
                    />
                </div>
            </div>

            <div class="flex flex-wrap justify-end gap-2 mt-6">
                <x-button label="Cancel" @click="$wire.showEditModal = false" />
                <x-button type="submit" label="Save Location" icon="phosphor-check" class="btn-primary" spinner="save" />
            </div>
        </form>
    </x-modal>
</div>
