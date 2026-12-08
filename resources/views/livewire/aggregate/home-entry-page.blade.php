{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div class="space-y-6 max-w-3xl mx-auto">
@php
    $entry = $this->entry;
    $config = $entry?->eventConfiguration;
    $club = $entry?->clubEvent;
    $summary = $this->summary;
    $status = $config?->club_status;
    $ended = $entry?->end_time?->lt(appNow());
    $notStarted = $entry?->start_time?->gt(appNow());
@endphp
    <x-slot:title>My Field Day</x-slot:title>

    <x-header use-h1 title="My Field Day" :subtitle="$config ? $config->callsign.' · '.$entry->name : 'Score for your club from home'" separator>
        @if($this->myEntries->count() > 1)
            <x-slot:actions class="flex-wrap max-sm:w-full">
                <x-dropdown label="Other years" icon="phosphor-calendar" class="btn-sm" right>
                    @foreach($this->myEntries as $other)
                        <x-menu-item :title="$other->eventConfiguration?->callsign.' · '.$other->name" :link="route('home-entry.show', $other)" />
                    @endforeach
                </x-dropdown>
            </x-slot:actions>
        @endif
    </x-header>

    @if(! $entry)
        <x-card>
            <div class="py-2 space-y-3">
                <p>Join your club's ARRL Field Day score from home or another location. You'll log and submit under your own call.</p>
                @forelse($this->joinableClubs as $joinable)
                    <div class="flex flex-wrap items-center gap-3 justify-between rounded-box border border-base-300 p-3">
                        <div class="min-w-0">
                            <p class="font-medium break-words">{{ $joinable->eventConfiguration->club_name }}</p>
                            <p class="text-sm text-base-content/70">{{ $joinable->name }} · {{ toLocalTime($joinable->start_time)->format('M j, Y') }}</p>
                        </div>
                        <x-button label="Join from home" icon="phosphor-house-line" class="btn-primary max-sm:w-full" :link="route('home-entry.join', $joinable->aggregate_join_token)" />
                    </div>
                @empty
                    <p class="text-base-content/70">Ask your club manager for a join link.</p>
                @endforelse
            </div>
        </x-card>
    @else
        {{-- Another club event this member hasn't joined, such as this year's --}}
        <x-home-entry-invite :clubs="$this->joinableClubs" />

        {{-- Where the entry stands with the club --}}
        @if($status === \App\Enums\ClubMemberStatus::Pending)
            <x-alert icon="phosphor-hourglass" class="alert-warning">
                <strong class="block">Waiting for club approval</strong>
                You can log, export files, and connect Relay now. Your score counts in the app's club total after approval.
            </x-alert>
        @elseif($status === \App\Enums\ClubMemberStatus::Removed)
            <x-alert icon="phosphor-info" class="alert-info">
                <strong class="block">Not counted in the club total</strong>
                You can still log and download your files.
            </x-alert>
        @endif

        <x-card>
            <div class="flex items-start gap-3">
                <x-icon name="phosphor-house-line" class="w-8 h-8 text-primary shrink-0" />
                <div class="min-w-0 space-y-1">
                    <p class="text-lg font-semibold">{{ $config->callsign }} · {{ $config->transmitter_count }}{{ $config->operatingClass?->code }} · {{ $config->section?->code }}</p>
                    <p class="text-sm text-base-content/70 break-words">Club name for ARRL · {{ $config->club_name }}</p>
                    <p class="text-sm text-base-content/70">
                        @if($notStarted)
                            Starts {{ toLocalTime($entry->start_time)->format('D M j, g:i A') }}
                        @elseif($ended)
                            Ended {{ toLocalTime($entry->end_time)->format('D M j, g:i A') }}
                        @else
                            Operating window ends {{ toLocalTime($entry->operatingEndsAt())->format('D M j, g:i A') }}
                        @endif
                    </p>
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-3 gap-3 mt-4">
                <div class="rounded-box bg-base-200 p-3">
                    <p class="text-sm text-base-content/70">Contacts</p>
                    <p class="text-2xl font-bold tabular-nums">{{ number_format($this->qsoCount) }}</p>
                </div>
                <div class="rounded-box bg-base-200 p-3">
                    <p class="text-sm text-base-content/70">Score</p>
                    <p class="text-2xl font-bold tabular-nums">{{ number_format($summary['final_score'] ?? 0) }}</p>
                </div>
                <div class="rounded-box bg-base-200 p-3 col-span-2 sm:col-span-1">
                    <p class="text-sm text-base-content/70">Power multiplier</p>
                    <p class="text-2xl font-bold tabular-nums">×{{ $summary['power_multiplier'] ?? 1 }}</p>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 mt-4">
                <x-button label="Start logging" icon="phosphor-radio" class="btn-primary" wire:click="open('logging')" spinner="open('logging')" :disabled="$ended" />
                <x-button label="See full score" icon="phosphor-trophy" class="btn-outline" wire:click="open('scoring')" />
                <x-button label="Connect Relay" icon="phosphor-plugs-connected" class="btn-outline" wire:click="open('relay')" />
                <x-button label="Upload an ADIF log" icon="phosphor-upload-simple" class="btn-outline" wire:click="open('import')" />
            </div>
            <p class="text-sm text-base-content/70 mt-3">
                Log here in the browser, send contacts from your logging program with Relay, or log offline and upload the ADIF file afterward.
            </p>
        </x-card>

        <x-club-aggregate :aggregate="app(\App\Services\ClubAggregateService::class)->forClub($entry)" :highlight="$entry->id" />

        {{-- Bonuses this class can claim --}}
        <livewire:events.manual-bonus-claims :event="$entry" :key="'bonuses-'.$entry->id" />

        {{-- Files and the ARRL entry form --}}
        <x-card title="Sending your entry to ARRL">
            <div class="space-y-4">
                <p>
                    Submit your own entry under your call on ARRL's Field Day entry form. Copy the club name below into the form exactly as shown so ARRL can add your score to the club total.
                </p>

                <div x-data="{ copied: false, copy(text) { (navigator.clipboard ? navigator.clipboard.writeText(text) : Promise.reject()).then(() => { this.copied = true; setTimeout(() => this.copied = false, 2000) }).catch(() => { this.$refs.club.select() }) } }">
                    <label for="arrl-club-name" class="block text-sm font-medium mb-1">Club or group name</label>
                    <div class="flex gap-2">
                        <input id="arrl-club-name" x-ref="club" type="text" readonly value="{{ $config->club_name }}" class="input input-bordered w-full min-w-0" />
                        <button type="button" class="btn btn-outline min-w-11 touch-manipulation" x-on:click="copy(@js($config->club_name))" aria-label="Copy the club name">
                            <x-icon name="phosphor-copy" class="w-5 h-5" x-show="!copied" />
                            <x-icon name="phosphor-check" class="w-5 h-5 text-success" x-show="copied" x-cloak />
                            <span x-text="copied ? 'Copied' : 'Copy'">Copy</span>
                        </button>
                    </div>
                </div>

                <dl class="grid grid-cols-2 sm:grid-cols-3 gap-x-4 gap-y-2 text-sm">
                    <div><dt class="text-base-content/70">Call sign</dt><dd class="font-medium">{{ $config->callsign }}</dd></div>
                    <div><dt class="text-base-content/70">Entry class</dt><dd class="font-medium">{{ $summary['entry_class'] ?? '' }}</dd></div>
                    <div><dt class="text-base-content/70">Section</dt><dd class="font-medium">{{ $summary['section'] ?? '' }}</dd></div>
                    <div><dt class="text-base-content/70">Participants</dt><dd class="font-medium">{{ $summary['participant_count'] ?? 1 }}</dd></div>
                    <div><dt class="text-base-content/70">Transmitters</dt><dd class="font-medium">{{ $config->transmitter_count }}</dd></div>
                    @if($config->gota_callsign)
                        <div><dt class="text-base-content/70">GOTA call</dt><dd class="font-medium">{{ $config->gota_callsign }}</dd></div>
                    @endif
                </dl>

                <p class="text-sm text-base-content/70">Use the submission sheet to fill in the ARRL form. Upload the Cabrillo file in place of a dupe sheet.</p>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                    <x-button label="Submission sheet" icon="phosphor-file-pdf" class="btn-outline" :link="route('home-entry.submission-sheet', $entry)" external />
                    <x-button label="Cabrillo file" icon="phosphor-download-simple" class="btn-outline" :link="route('home-entry.cabrillo', $entry)" no-wire-navigate />
                    <x-button label="ADIF file" icon="phosphor-download-simple" class="btn-outline" :link="route('home-entry.adif', $entry)" no-wire-navigate />
                </div>
            </div>
        </x-card>

        {{-- The member's own entry details --}}
        <x-card title="Your entry details">
            @if(! $editing)
                <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-2 text-sm">
                    <div><dt class="text-base-content/70">Operating from</dt><dd class="font-medium">{{ \App\Livewire\Aggregate\HomeEntryPage::LOCATION_CHOICES[$config->operatingClass?->code]['label'] ?? $config->operatingClass?->name }} (Class {{ $config->operatingClass?->code }})</dd></div>
                    <div><dt class="text-base-content/70">Power</dt><dd class="font-medium">{{ $config->max_power_watts }} W</dd></div>
                </dl>
                <div class="flex flex-wrap gap-2 mt-4">
                    <x-button label="Change details" icon="phosphor-pencil-simple" class="btn-outline max-sm:w-full" wire:click="startEditing" />
                    <x-button
                        :label="$config->hasContacts() ? 'Leave the club score' : 'Delete this entry'"
                        icon="phosphor-sign-out"
                        class="btn-ghost text-error max-sm:w-full"
                        wire:click="leave"
                        wire:confirm="{{ $config->hasContacts() ? 'Leave the club score? This will archive your entry and keep its log.' : 'Delete this entry? You can join again with the club\'s link.' }}"
                    />
                </div>
            @else
                <form wire:submit="save" class="space-y-5">
                    <x-input
                        label="Your call sign"
                        wire:model="entryCallsign"
                        class="callsign-caps"
                        autocomplete="off"
                        autocapitalize="characters"
                        autocorrect="off"
                        spellcheck="false"
                        :disabled="$this->classLocked"
                        :hint="$this->classLocked ? 'Your call sign is locked after your first contact' : 'Use your own call sign'"
                    />
                    @include('livewire.aggregate.partials.entry-fields', ['classLocked' => $this->classLocked])
                    <div class="flex flex-wrap gap-2">
                        <x-button type="submit" label="Save" icon="phosphor-check" class="btn-primary max-sm:w-full" spinner="save" />
                        <x-button label="Cancel" class="btn-ghost max-sm:w-full" wire:click="cancelEditing" />
                    </div>
                </form>
            @endif
        </x-card>
    @endif
</div>
