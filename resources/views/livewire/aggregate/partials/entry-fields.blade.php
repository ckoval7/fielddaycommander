{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{-- Where, section, power and extras for a member's home entry (EditsHomeEntry). --}}
@php
    $mainChoices = $this->locationChoices->where('other', false);
    $otherChoices = $this->locationChoices->where('other', true);
    $limit = $this->powerLimit;
    $classLocked = $classLocked ?? false;
@endphp

<fieldset class="space-y-2" @disabled($classLocked)>
    <legend class="font-medium mb-2">Where are you operating from?</legend>

    @foreach([$mainChoices, $otherChoices] as $group)
        @if($loop->last && $group->isNotEmpty())
            <details class="rounded-box" @if($group->contains('code', $classCode)) open @endif>
                <summary class="cursor-pointer py-2 text-sm text-base-content/70 min-h-11 flex items-center">Other kinds of entries</summary>
                <div class="space-y-2 mt-2">
        @endif

        @foreach($group as $choice)
            <label class="flex items-start gap-3 rounded-box border border-base-300 p-3 cursor-pointer min-h-11 has-[:checked]:border-primary has-[:checked]:bg-primary/5 active:bg-base-200 touch-manipulation">
                <input type="radio" class="radio radio-primary mt-0.5" wire:model.live="classCode" value="{{ $choice['code'] }}" name="classCode" />
                <x-icon :name="$choice['icon']" class="w-6 h-6 shrink-0 text-primary" />
                <span class="min-w-0">
                    <span class="block font-medium">{{ $choice['label'] }} <span class="text-base-content/60 font-normal text-sm">· Class {{ $choice['code'] }}</span></span>
                    <span class="block text-sm text-base-content/70">{{ $choice['hint'] }}</span>
                </span>
            </label>
        @endforeach

        @if($loop->last && $group->isNotEmpty())
                </div>
            </details>
        @endif
    @endforeach

    @if($classLocked)
        <p class="text-sm text-base-content/70">Your class is locked after your first contact.</p>
    @endif
    @error('classCode') <p class="text-error text-sm">{{ $message }}</p> @enderror
</fieldset>

<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
    <x-select
        label="ARRL section"
        wire:model="sectionId"
        :options="$this->sections->map(fn ($section) => ['id' => $section->id, 'name' => $section->code.' · '.$section->name])"
        placeholder="Pick your section"
        hint="Choose the section for your station's location"
    />

    @if($this->asksPowerSource())
        <x-select
            label="Main power source"
            wire:model="powerSource"
            :options="$this->powerSourceOptions"
        />
    @endif
</div>

<fieldset>
    <legend class="font-medium mb-2">Most power you'll run</legend>
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
        @foreach(['qrp' => ['5 W or less', 'QRP'], 'low' => ['Up to 100 W', 'Over 5 W through 100 W'], 'high' => ['More than 100 W', $limit ? 'Up to '.$limit.' W for this class' : 'Up to your license limit']] as $value => [$label, $hint])
            @continue($value === 'high' && $limit !== null && $limit <= 100)
            <label class="flex items-start gap-3 rounded-box border border-base-300 p-3 cursor-pointer min-h-11 has-[:checked]:border-primary has-[:checked]:bg-primary/5 active:bg-base-200 touch-manipulation">
                <input type="radio" class="radio radio-primary mt-0.5" wire:model="power" value="{{ $value }}" name="power" />
                <span>
                    <span class="block font-medium">{{ $label }}</span>
                    <span class="block text-sm text-base-content/70">{{ $hint }}</span>
                </span>
            </label>
        @endforeach
    </div>
    @error('power') <p class="text-error text-sm mt-1">{{ $message }}</p> @enderror
</fieldset>

<details class="rounded-box border border-base-300 px-3" @if($transmitters > 1 || $participants > 1 || $gotaCallsign !== '' || $errors->hasAny(['transmitters', 'participants', 'gotaCallsign'])) open @endif>
    <summary class="cursor-pointer min-h-11 flex items-center font-medium">More options</summary>
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 pb-3">
        <x-input
            label="Transmitters"
            type="number"
            wire:model="transmitters"
            min="1"
            inputmode="numeric"
            pattern="[0-9]*"
            hint="Count the most transmitters you'll have on the air at once."
            :disabled="$classLocked"
        />
        <x-input
            label="People taking part"
            type="number"
            wire:model="participants"
            min="1"
            inputmode="numeric"
            pattern="[0-9]*"
            hint="Count yourself and anyone operating or logging with you."
        />
        @if($this->selectedClass?->allows_gota)
            <x-input
                label="GOTA call sign"
                wire:model="gotaCallsign"
                class="callsign-caps"
                autocapitalize="characters"
                autocorrect="off"
                spellcheck="false"
                autocomplete="off"
                hint="Enter a call if you run a Get On The Air station"
            />
        @endif
    </div>
</details>
