{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div>
    @if($isViewingPast && $contextEvent)
        <div class="alert {{ $gracePeriodStatus === 'grace' ? 'alert-warning' : 'alert-info' }} mb-4">
            <div class="flex items-center justify-between w-full">
                <div class="flex items-center gap-2">
                    <x-icon name="phosphor-info" class="w-5 h-5" />
                    <span>
                        <strong>Viewing:</strong> {{ $contextEvent->pickerName() }}
                        @if($gracePeriodStatus === 'grace')
                            <x-badge value="Grace Period" class="badge-warning badge-sm ml-1" />
                            <span class="text-sm opacity-75">({{ $graceDaysRemaining }} {{ str('day')->plural($graceDaysRemaining) }} remaining)</span>
                        @elseif($gracePeriodStatus === 'archived')
                            <x-badge value="Read Only" class="badge-ghost badge-sm ml-1" />
                        @endif
                    </span>
                </div>

                @if($activeEvent)
                    <button wire:click="returnToActive" class="btn btn-sm btn-ghost">
                        Return to Active Event
                    </button>
                @endif
            </div>
        </div>
    @endif

    {{-- Home mode or site mode, for a member who also operates from home --}}
    @if($homeAndSite)
        @php
            $isHome = $homeAndSite['mode'] === 'home';
            $homeCallsign = $homeAndSite['home']->eventConfiguration?->callsign;
            $workingCallsign = $contextEvent?->eventConfiguration?->callsign;
        @endphp
        <div @class([
                'mb-4 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-box border px-3 py-2',
                'border-primary/40 bg-primary/10' => $isHome,
                'border-warning/50 bg-warning/10' => ! $isHome,
            ])
            data-testid="home-site-mode"
            data-mode="{{ $homeAndSite['mode'] }}">
            <x-icon :name="$isHome ? 'phosphor-house' : 'phosphor-buildings'" class="w-5 h-5 shrink-0" />
            <span class="min-w-0 flex-1">
                @if($isHome)
                    <strong>Home mode:</strong> Logging as <span class="font-mono font-semibold">{{ $homeCallsign }}</span>.
                @else
                    <strong>Site mode:</strong> Logging as <span class="font-mono font-semibold">{{ $workingCallsign }}</span> for the club site.
                @endif
            </span>
            @if($isHome)
                <x-button
                    label="Switch to club site"
                    icon="phosphor-buildings"
                    wire:click="switchToSite"
                    spinner="switchToSite"
                    class="btn-sm btn-ghost max-sm:w-full"
                />
            @else
                <x-button
                    label="Switch to {{ $homeCallsign }} (home)"
                    icon="phosphor-house"
                    wire:click="switchToHome"
                    spinner="switchToHome"
                    class="btn-sm btn-primary max-sm:w-full"
                />
            @endif
        </div>
    @endif
</div>
