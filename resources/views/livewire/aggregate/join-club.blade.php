{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div class="space-y-6 max-w-2xl mx-auto">
    @php($club = $this->club)
    <x-slot:title>Operate from home{{ $club ? ' - '.$club->eventConfiguration?->club_name : '' }}</x-slot:title>

    <x-header use-h1 title="Operate from home" subtitle="Add your ARRL Field Day entry to the club score" separator />

    @if(! $club)
        <x-alert icon="phosphor-info" class="alert-info">
            <strong class="block">This link isn't taking new members</strong>
            Ask your club manager for the current join link. Joining closes when the event ends.
        </x-alert>
    @else
        <x-card>
            <div class="flex items-start gap-3">
                <x-icon name="phosphor-users-three" class="w-8 h-8 text-primary shrink-0" />
                <div class="min-w-0">
                    <p class="text-sm text-base-content/70">Club to name on your ARRL entry</p>
                    <p class="text-lg font-semibold break-words">{{ $club->eventConfiguration->club_name }}</p>
                    <p class="text-sm text-base-content/70">
                        {{ $club->name }} · {{ toLocalTime($club->start_time)->format('M j, Y') }}
                        @if($club->eventConfiguration->callsign) · Club call {{ $club->eventConfiguration->callsign }} @endif
                    </p>
                </div>
            </div>
            <p class="mt-3 text-sm">
                You'll get your own log, score, and Cabrillo file. Submit your own entry to ARRL and enter the club name exactly as shown above.
                @if($club->aggregate_requires_approval)
                    You can log, export files, and connect Relay while you wait for approval. Approval only affects the club total in Field Day Commander.
                @endif
            </p>
        </x-card>

        <form wire:submit="join" class="space-y-6">
            <div class="hidden" aria-hidden="true">
                <label for="join-website">Website</label>
                <input type="text" id="join-website" wire:model="honeypot" tabindex="-1" autocomplete="off" />
            </div>

            @error('form')
                <x-alert icon="phosphor-warning" class="alert-error">{{ $message }}</x-alert>
            @enderror

            <x-card>
                <x-slot:title>Your details</x-slot:title>

                <div class="space-y-4" x-data="callsignPrefill({ enabled: @js(! auth()->check() && \App\Services\CallsignLookupService::isEnabled()) })">
                    <x-input
                        label="Your call sign"
                        wire:model="entryCallsign"
                        class="callsign-caps"
                        x-on:blur="lookup($event.target.value)"
                        autocomplete="off"
                        autocapitalize="characters"
                        autocorrect="off"
                        spellcheck="false"
                        icon="phosphor-megaphone"
                        placeholder="e.g., K1ABC"
                        hint="Use your own call. The club call and variants such as W1AW/2 are reserved for the site."
                    />

                    @guest
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <x-input label="First name" wire:model="firstName" autocomplete="given-name" />
                            <x-input label="Last name" wire:model="lastName" autocomplete="family-name" />
                        </div>
                        <x-input label="Email" type="email" wire:model="email" autocomplete="email" hint="Use an address you can access" />
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <x-input label="Password" type="password" wire:model="password" autocomplete="new-password" />
                            <x-input label="Confirm password" type="password" wire:model="password_confirmation" autocomplete="new-password" />
                        </div>
                        <p class="text-sm text-base-content/70">
                            Already have a Field Day Commander account on this server?
                            <a href="{{ route('login') }}" class="link link-primary">Sign in</a>, then open this link again.
                        </p>
                    @endguest
                </div>
            </x-card>

            <x-card>
                <x-slot:title>Your station</x-slot:title>
                <div class="space-y-5">
                    @include('livewire.aggregate.partials.entry-fields')
                </div>
            </x-card>

            <x-button
                type="submit"
                label="Join the club score"
                icon="phosphor-check"
                class="btn-primary w-full"
                spinner="join"
            />
        </form>
    @endif
</div>
