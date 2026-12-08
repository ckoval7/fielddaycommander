{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{-- Quick "add a radio" modal: just enough to make it this station's primary radio --}}
<x-modal
    wire:model="showQuickRadioModal"
    title="Add a Radio"
    subtitle="Enter the make and model. Power, serial number, and bands are optional."
    box-class="max-h-[90dvh] overflow-y-auto overscroll-contain"
    separator
>
    <form wire:submit="saveQuickRadio" class="space-y-4" id="quick-radio-form">
        @if($this->canChooseQuickRadioOwner)
            <x-select
                label="Owner"
                wire:model="quickRadioOwner"
                :options="$this->quickRadioOwners"
                option-value="id"
                option-label="name"
                icon="phosphor-user"
                required
            />
        @else
            <p class="text-sm text-base-content/70">You'll be listed as the owner.</p>
        @endif

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <x-input
                label="Make"
                wire:model="quickRadioMake"
                icon="phosphor-tag"
                placeholder="e.g., Yaesu"
                autocomplete="off"
                autocapitalize="words"
                required
            />

            <x-input
                label="Model"
                wire:model="quickRadioModel"
                icon="phosphor-cube"
                placeholder="e.g., FT-891"
                autocomplete="off"
                autocapitalize="characters"
                autocorrect="off"
                spellcheck="false"
                required
            />

            <x-input
                label="Power Output (Watts)"
                wire:model="quickRadioPowerWatts"
                type="number"
                min="1"
                max="10000"
                inputmode="numeric"
                pattern="[0-9]*"
                icon="phosphor-lightning"
                placeholder="Optional"
            />

            <x-input
                label="Serial Number"
                wire:model="quickRadioSerialNumber"
                icon="phosphor-hash"
                placeholder="Optional"
                autocomplete="off"
                autocapitalize="characters"
                autocorrect="off"
                spellcheck="false"
            />
        </div>

        <details class="collapse collapse-arrow border border-base-300 bg-base-100" @if($quickRadioBands) open @endif>
            <summary class="collapse-title min-h-11 font-medium">
                Supported Bands <span class="text-sm font-normal text-base-content/70">(optional{{ $quickRadioBands ? ', '.count($quickRadioBands).' selected' : '' }})</span>
            </summary>
            <div class="collapse-content">
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                    @foreach($this->quickRadioBandOptions as $band)
                        <x-checkbox
                            label="{{ $band->name }}"
                            wire:model="quickRadioBands"
                            value="{{ $band->id }}"
                        />
                    @endforeach
                </div>
            </div>
        </details>
    </form>

    <x-slot:actions>
        <x-button label="Cancel" class="btn-ghost" wire:click="closeQuickRadioModal" />
        <x-button
            label="Add Radio"
            type="submit"
            form="quick-radio-form"
            class="btn-primary"
            icon="phosphor-check"
            spinner="saveQuickRadio"
        />
    </x-slot:actions>
</x-modal>
