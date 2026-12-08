{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div class="space-y-6">
    @php($club = $this->club)
    <x-slot:title>Members operating from home - {{ $club->name }}</x-slot:title>

    <x-header use-h1 title="Members operating from home" :subtitle="$club->name.' · '.($club->eventConfiguration?->callsign ?? '')" separator>
        <x-slot:actions class="flex-wrap max-sm:w-full">
            <x-button label="Back to event" icon="phosphor-arrow-left" class="btn-ghost btn-sm" :link="route('events.show', $club)" />
        </x-slot:actions>
    </x-header>

    <x-card title="Club aggregate scoring">
        <div class="space-y-4">
            <p>
                Members can log under their own calls from home or another location. Your club and its members submit their own entries to ARRL using the same club name.
            </p>

            @if($this->blocker)
                <x-alert icon="phosphor-info" class="alert-info">{{ $this->blocker }}</x-alert>
            @else
                <p class="text-sm">
                    Enter <strong class="break-words">{{ $club->eventConfiguration->club_name }}</strong> exactly as shown on every ARRL entry.
                    To change it for all home entries, edit the club name on the event form.
                </p>
            @endif

            <form wire:submit="saveSettings" class="space-y-3">
                <x-toggle label="Let members score for the club from home" wire:model="enabled" :disabled="(bool) $this->blocker && ! $enabled" />
                @error('enabled') <p class="text-error text-sm">{{ $message }}</p> @enderror
                <x-toggle label="Approve each member before their score counts" wire:model="requiresApproval" hint="Members can log, export files, and connect Relay while waiting. Approval controls the club total in Field Day Commander." />
                <x-button type="submit" label="Save" icon="phosphor-check" class="btn-primary max-sm:w-full" spinner="saveSettings" />
            </form>
        </div>
    </x-card>

    @if($club->aggregate_enabled && $this->joinUrl())
        <x-card title="Join link">
            <div class="flex flex-col sm:flex-row gap-4 items-start">
                <div class="bg-white p-2 rounded-box shrink-0 [&_svg]:w-40 [&_svg]:h-40" aria-hidden="true">
                    {!! $this->joinQrSvg() !!}
                </div>
                <div class="space-y-3 min-w-0 w-full" x-data="{ copied: false }">
                    <p>Share the link or QR code privately with members. Anyone who has it can use it to join.</p>
                    <label for="join-link" class="sr-only">Join link</label>
                    <div class="flex gap-2">
                        <input id="join-link" x-ref="link" type="text" readonly value="{{ $this->joinUrl() }}" class="input input-bordered w-full min-w-0" />
                        <button type="button" class="btn btn-outline min-w-11 touch-manipulation" aria-label="Copy the join link"
                            x-on:click="(navigator.clipboard ? navigator.clipboard.writeText($refs.link.value) : Promise.reject()).then(() => { copied = true; setTimeout(() => copied = false, 2000) }).catch(() => $refs.link.select())">
                            <x-icon name="phosphor-copy" class="w-5 h-5" />
                            <span x-text="copied ? 'Copied' : 'Copy'">Copy</span>
                        </button>
                    </div>
                    <p class="text-sm text-base-content/70">Use a server address members can reach from outside your club's network. Relay also requires HTTPS.</p>
                    <x-button label="Make a new link" icon="phosphor-arrows-clockwise" class="btn-ghost btn-sm" wire:click="newLink" wire:confirm="Replace the join link? The current link and QR code will stop working." />
                </div>
            </div>
        </x-card>
    @endif

    <x-card title="Members">
        @if($this->members->isEmpty())
            <p class="text-base-content/70">No one has joined from home yet.</p>
        @else
            <ul class="divide-y divide-base-200">
                @foreach($this->members as $member)
                    @php($config = $member->eventConfiguration)
                    <li class="py-3 flex flex-wrap items-center gap-x-4 gap-y-2" wire:key="member-{{ $member->id }}">
                        <div class="min-w-0 grow">
                            <p class="font-medium">
                                {{ $config->callsign }}
                                <span class="text-sm text-base-content/70 font-normal">{{ $config->transmitter_count }}{{ $config->operatingClass?->code }} {{ $config->section?->code }}</span>
                            </p>
                            <p class="text-sm text-base-content/70 break-words">
                                {{ trim(($config->owner?->first_name ?? '').' '.($config->owner?->last_name ?? '')) }}
                                · {{ number_format($member->qso_count) }} QSOs
                                @if($member->trashed()) · Archived @endif
                            </p>
                        </div>
                        <x-badge :value="$config->club_status?->label()" :class="'badge-'.$config->club_status?->badgeColor()" />
                        <div class="flex flex-wrap gap-2 max-sm:w-full">
                            @if($config->club_status !== \App\Enums\ClubMemberStatus::Approved)
                                <x-button label="Approve" icon="phosphor-check" class="btn-sm btn-primary max-sm:grow" wire:click="setStatus({{ $member->id }}, 'approved')" spinner />
                            @endif
                            @if($config->club_status !== \App\Enums\ClubMemberStatus::Removed)
                                <x-button label="Remove from total" icon="phosphor-minus-circle" class="btn-sm btn-ghost max-sm:grow" wire:click="setStatus({{ $member->id }}, 'removed')" wire:confirm="Remove {{ $config->callsign }} from the club total? They can still log and export." />
                            @endif
                            <x-button label="Open" icon="phosphor-arrow-square-out" class="btn-sm btn-ghost max-sm:grow" :link="route('home-entry.show', $member)" />
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-card>

    <x-club-aggregate :aggregate="$this->aggregate" />
</div>
