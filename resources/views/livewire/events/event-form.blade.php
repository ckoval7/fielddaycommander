{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div class="space-y-6">
    <x-slot:title>{{ $mode === 'create' ? 'Create Event' : ($mode === 'clone' ? 'Clone Event' : 'Edit Event') }}</x-slot:title>
    <!-- Header -->
    <x-header use-h1
        title="{{ $mode === 'create' ? 'Create Event' : ($mode === 'clone' ? 'Clone Event' : 'Edit Event') }}"
        subtitle="{{ $mode === 'create' ? 'Set up a Field Day or Winter Field Day event' : ($mode === 'clone' ? 'Create a copy of this event with updated details' : 'Update event details and configuration') }}"
        separator
        progress-indicator="save"
    >
        <x-slot:actions class="flex-wrap max-sm:w-full">
            <x-button
                label="Cancel"
                icon="phosphor-x"
                class="btn-ghost"
                link="{{ route('events.index') }}"
                wire:navigate
            />
        </x-slot:actions>
    </x-header>

    @if($isLocked)
        <x-alert icon="phosphor-lock" class="alert-warning">
            <strong>Some fields are locked</strong> because this event has contacts or has already started.
            You can still update the event name, club name, section, end date, and guestbook settings.
        </x-alert>
    @endif

    @php
        $stepKeys = array_keys($this->setupSteps);
        $nextStepLabel = $this->setupSteps[$stepKeys[$this->stepIndex + 1] ?? ''] ?? null;
    @endphp
    <nav aria-label="Setup steps">
        <ul class="steps w-full" data-testid="setup-steps">
            @foreach($this->setupSteps as $key => $label)
                <li
                    wire:key="setup-step-{{ $key }}"
                    @class(['step relative max-sm:min-w-0', 'step-primary' => $loop->index <= $this->stepIndex])
                    data-content="{{ $loop->index < $this->stepIndex ? '✓' : $loop->iteration }}"
                    @if($key === $step) aria-current="step" @endif
                >
                    @if($key !== $step && $loop->index <= $furthestStep)
                        {{-- On phones the labels are hidden and the button covers the whole step, circle included. --}}
                        <button type="button" wire:click="goToStep('{{ $key }}')" class="link link-hover text-sm px-1 pointer-coarse:min-h-11 max-sm:absolute max-sm:inset-0 max-sm:z-10">
                            <span class="max-sm:sr-only">{{ $label }}</span>
                        </button>
                    @else
                        <span @class(['text-sm px-1 max-sm:sr-only', 'font-semibold' => $key === $step, 'text-base-content/70' => $key !== $step])>{{ $label }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    </nav>

    <div>
        <h2 id="setup-step-heading" tabindex="-1" class="text-xl font-bold focus:outline-none">
            Step {{ $this->stepIndex + 1 }} of {{ count($stepKeys) }}: {{ $this->setupSteps[$step] }}
        </h2>
        <p class="text-base-content/70 mt-1">
            @switch($step)
                @case('event')
                    Choose an event type, then check the dates and scoring rules.
                    @break
                @case('station')
                    Set up your entry and check your exchange.
                    @break
                @case('power')
                    {{ $this->isWinterFieldDay ? 'Your power choices can count toward objectives. Winter Field Day doesn\'t use a power multiplier.' : 'Your power level and sources affect your multiplier and power bonuses.' }}
                    @break
                @case('location')
                    Optional. Add coordinates for guestbook location checks. Weather alerts also need a state.
                    @break
                @case('visitors')
                    Optional. Set your public event details and guestbook options.
                    @break
                @default
                    Check your setup before saving.
            @endswitch
        </p>
    </div>

    <form wire:submit="submitStep" novalidate>
        @if($this->isSiteEntry && $this->siteMainEvent)
            <x-alert icon="phosphor-link" class="alert-info mb-6" data-testid="site-entry-note">
                <div class="text-sm">
                    <strong class="block">{{ $callsign }} runs at the same site as {{ $this->siteMainEvent->eventConfiguration?->callsign ?? $this->siteMainEvent->name }}</strong>
                    Edit shared settings such as dates, location, and guestbook settings on
                    <a href="{{ route('events.edit', $this->siteMainEvent) }}" wire:navigate class="link">{{ $this->siteMainEvent->eventConfiguration?->callsign ?? $this->siteMainEvent->name }}'s main event</a>.
                </div>
            </x-alert>
        @endif

        @unless($this->isSiteEntry)
        <div @class(['hidden' => $step !== 'event']) data-step="event">
        <fieldset class="mb-6" data-testid="event-type-choices">
            <legend class="text-sm font-semibold mb-2">Event type <span class="text-error">*</span></legend>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                @foreach($this->eventTypeChoices as $type)
                    <label wire:key="event-type-{{ $type['id'] }}" @class([
                        'flex items-start gap-3 rounded-box border border-base-300 bg-base-100 p-4 has-[:checked]:border-primary has-[:checked]:bg-primary/5',
                        'cursor-pointer' => ! $isLocked,
                        'opacity-60 cursor-not-allowed' => $isLocked,
                    ])>
                        <input type="radio" class="radio radio-primary mt-0.5" wire:model.live="event_type_id" value="{{ $type['id'] }}" @disabled($isLocked) />
                        <span class="min-w-0">
                            <span class="block font-semibold">{{ $type['name'] }}</span>
                            @if($type['hint'])
                                <span class="block text-sm text-base-content/70 mt-1">{{ $type['hint'] }}</span>
                            @endif
                        </span>
                    </label>
                @endforeach
            </div>
            @error('event_type_id')
                <p class="text-error text-sm mt-2">{{ $message }}</p>
            @enderror
        </fieldset>

        <x-card class="mb-6">
            <x-slot:title>Event Information</x-slot:title>

            <div class="grid grid-cols-1 md:grid-cols-6 gap-4">
                <div class="md:col-span-6">
                    <x-input
                        label="Event Name"
                        wire:model.live.debounce.500ms="name"
                        autocapitalize="words"
                        required
                        icon="phosphor-calendar"
                        hint="e.g., Field Day {{ now()->year }}"
                        placeholder="Field Day {{ now()->year }}"
                    />
                </div>


                <div class="md:col-span-2">
                    <x-select
                        label="Scoring Rules"
                        wire:model.live="rules_version"
                        :options="$this->rulesVersionOptions"
                        option-label="name"
                        option-value="id"
                        icon="phosphor-scales"
                        placeholder="Default ({{ $year }})"
                        hint="{{ $rulesVersionLocked ? 'Locked because the event has started.' : 'Rules version used for scoring. Editable until the event starts.' }}"
                        :disabled="$rulesVersionLocked || empty($this->rulesVersionOptions)"
                    />
                </div>

                <div class="md:col-span-2">
                    <x-input
                        label="Year"
                        wire:model.live.blur="year"
                        type="number"
                        inputmode="numeric"
                        min="2020"
                        max="2099"
                        icon="phosphor-calendar-dots"
                        hint="From the name or start date. You can edit it."
                    />
                </div>

                <div class="md:col-span-3">
                    <x-flatpickr
                        label="Start Date & Time (UTC)"
                        wire:model.live="start_time"
                        required
                        icon="phosphor-play"
                        hint="When the event begins, in UTC"
                        :disabled="$isLocked"
                    />
                </div>

                <div class="md:col-span-3">
                    <x-flatpickr
                        label="End Date & Time (UTC)"
                        wire:model="end_time"
                        required
                        icon="phosphor-stop"
                        hint="When the event ends, in UTC"
                    />
                </div>

                @if($this->setupAllowedFrom)
                    <div class="col-span-full">
                        <div class="flex items-center gap-2 text-sm text-warning">
                            <x-icon name="phosphor-wrench" class="w-4 h-4" />
                            <span>Setup window opens: <strong>{{ $this->setupAllowedFrom }}</strong></span>
                        </div>
                    </div>
                @endif


            </div>
        </x-card>
        </div>
        @endunless

        <div @class(['hidden' => $step !== 'station']) data-step="station">
        <x-card class="mb-6">
            <x-slot:title>Station Configuration</x-slot:title>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <x-callsign-input
                    label="Station Callsign"
                    wire:model="callsign"
                    required
                    icon="phosphor-radio"
                    placeholder="W1AW"
                    hint="Primary station callsign"
                    :disabled="$isLocked"
                />

                <x-input
                    label="Club Name"
                    wire:model="club_name"
                    autocapitalize="words"
                    icon="phosphor-buildings"
                    placeholder="Amateur Radio Club"
                    hint="Optional club or organization name"
                />

                @unless($this->isSiteEntry)
                <x-select
                    label="ARRL/RAC Section"
                    wire:model.live="section_id"
                    :options="$this->sections"
                    option-label="name"
                    option-value="id"
                    required
                    icon="phosphor-map-trifold"
                    placeholder="Select section"
                    hint="Your ARRL or RAC section"
                />
                @endunless



            </div>

            <fieldset class="mt-6" data-testid="operating-class-choices">
                <legend class="text-sm font-semibold mb-1">Operating class <span class="text-error">*</span></legend>
                @if($event_type_id)
                    <p class="text-sm text-base-content/70 mb-3">Pick the class that fits where and how you set up.</p>
                    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-3">
                        @foreach($this->operatingClassChoices as $class)
                            <label wire:key="operating-class-{{ $class['id'] }}" @class([
                                'flex items-start gap-3 rounded-box border border-base-300 bg-base-100 p-4 has-[:checked]:border-primary has-[:checked]:bg-primary/5',
                                'cursor-pointer' => ! $isLocked,
                                'opacity-60 cursor-not-allowed' => $isLocked,
                            ])>
                                <input type="radio" class="radio radio-primary mt-0.5" wire:model.live="operating_class_id" value="{{ $class['id'] }}" @disabled($isLocked) />
                                <span class="min-w-0">
                                    <span class="block font-semibold"><span class="font-mono">{{ $class['code'] }}</span>: {{ $class['title'] }}</span>
                                    @if($class['hint'])
                                        <span class="block text-sm text-base-content/70 mt-1">{{ $class['hint'] }}</span>
                                    @endif
                                    @if($class['allows_gota'])
                                        <span class="block text-sm text-base-content/70 mt-1">GOTA station allowed.</span>
                                    @endif
                                </span>
                            </label>
                        @endforeach
                    </div>
                @else
                    <p class="text-sm text-base-content/70">Go to Event and choose an event type.</p>
                @endif
                @error('operating_class_id')
                    <p class="text-error text-sm mt-2">{{ $message }}</p>
                @enderror
            </fieldset>

            <div class="mt-6 grid grid-cols-1 sm:grid-cols-2 gap-4 items-start">
                <x-input
                    label="Simultaneous transmitters"
                    wire:model.live.debounce.300ms="transmitter_count"
                    type="number"
                    inputmode="numeric"
                    min="1"
                    max="99"
                    required
                    icon="phosphor-cell-signal-high"
                    :hint="$this->isWinterFieldDay
                        ? 'Count the rigs you can staff and transmit on at the same time.'
                        : 'Count rigs that can transmit at the same time. In Class A, three rigs make 3A. GOTA and free VHF don\'t count.'"
                    :disabled="$isLocked"
                />

                @if($this->entryExchange)
                    <div class="rounded-box border border-dashed border-base-300 p-3" data-testid="entry-exchange">
                        <div class="text-sm text-base-content/70">Exchange preview</div>
                        <div class="font-mono text-2xl font-bold break-all">{{ $this->entryExchange }}</div>
                        <div class="text-sm text-base-content/70">Send this in each contact.</div>
                    </div>
                @endif
            </div>

            @unless($this->isSiteEntry)
                @if($this->offersEarlySetupChoice)
                    <div class="mt-4">
                        <x-toggle
                            label="Setup began before 1800 UTC Saturday"
                            wire:model="setup_started_early"
                            hint="Turn on for a 24-hour operating limit from the event's first contact, including GOTA. The event end may shorten this."
                        />
                    </div>
                @elseif($this->hasFixedTwentyFourHourLimit)
                    <div class="mt-4 flex items-start gap-2 text-sm text-base-content/70">
                        <x-icon name="phosphor-clock" class="w-4 h-4 mt-0.5 shrink-0" />
                        <span>Class {{ $this->selectedOperatingClass->code }} stations have 24 consecutive hours from the event's first contact, including GOTA. The event end may shorten this.</span>
                    </div>
                @endif
            @endunless

            @if($this->isWinterFieldDay)
                <div class="collapse collapse-arrow bg-base-200 mt-4" data-testid="wfd-rules-guidance">
                    <input type="checkbox" aria-label="Toggle W F D rules guidance" />
                    <div class="collapse-title text-sm font-medium">
                        <x-icon name="phosphor-info" class="w-4 h-4 inline" />
                        WFD rules: class, category, and location
                    </div>
                    <div class="collapse-content text-sm space-y-3">
                        <p>
                            <strong>Class</strong> is the number of transmitters that can transmit at the same time
                            and that you have operators for. Do not count a station left unattended while you operate another.
                        </p>
                        <div>
                            <p><strong>Category</strong>: pick the one that applies to the majority of stations at your site.</p>
                            <ul class="list-disc ml-5 mt-1 space-y-0.5">
                                <li><strong>H, Home:</strong> inside a permanent livable residence.</li>
                                <li><strong>I, Indoor:</strong> away from home, inside an insulated building on a permanent foundation (club shack, EOC, church, cabin).</li>
                                <li><strong>O, Outdoor:</strong> tents, pavilions, canopies, or other shelter without plumbing or HVAC.</li>
                                <li><strong>M, Mobile:</strong> an RV, car, van, trailer, or anything able to become mobile.</li>
                            </ul>
                        </div>
                        <p>
                            Class, category, and location identifier stay the same for the whole event, even if you move.
                            A moving station uses the section of its first contact: ARRL/RAC section for the US and Canada,
                            MX for Mexico, DX for everyone else.
                        </p>
                        <p>
                            All operators, antennas, and feed lines must fit within a 300 m diameter circle.
                            No remote operation, and 100 W PEP maximum.
                        </p>
                    </div>
                </div>
            @endif

            @unless($this->isSiteEntry)
                @include('livewire.events.partials.site-callsigns')
            @endunless
        </x-card>

        @if($this->offersHomeEntries)
        <!-- Members operating from home (ARRL Field Day aggregate club scoring) -->
        <x-card class="mb-6" data-testid="home-entries-section">
            <x-slot:title>Members Operating From Home</x-slot:title>

            <div class="space-y-4">
                <x-toggle
                    label="Let members score for the club from home"
                    wire:model.live="aggregate_enabled"
                    hint="Members log under their own calls from home, a park, or a vehicle, and their scores add to the club aggregate. Uses the Club Name above."
                />

                @if($aggregate_enabled)
                    <x-toggle
                        label="Approve each member before their score counts"
                        wire:model="aggregate_requires_approval"
                        hint="Members can log, export files, and connect Relay while waiting. Approval controls the club total in Field Day Commander."
                    />

                    @if($mode === 'edit' && $eventId)
                        <p class="text-sm">
                            After saving, share the join link and approve members on
                            <a href="{{ route('events.home-members', $eventId) }}" target="_blank" rel="noopener" class="link">Members at home<span class="sr-only"> (opens in a new tab)</span></a>.
                        </p>
                    @else
                        <p class="text-sm">
                            After saving, open the event and tap <strong>Members at home</strong> to share the join link.
                        </p>
                    @endif
                @endif
            </div>
        </x-card>
        @endif
        </div>

        <div @class(['hidden' => $step !== 'power']) data-step="power">
        <x-card class="mb-6">
            <x-slot:title>
                <div class="flex items-center justify-between">
                    <span>Power Configuration</span>
                    @if($this->usesPowerMultiplier)
                        <span class="badge badge-{{ $this->powerMultiplierColor }} badge-lg">
                            {{ $this->powerMultiplier }}× Multiplier
                        </span>
                    @endif
                </div>
            </x-slot:title>

            <div class="space-y-4">
                {{-- Use blur with live to update multiplier after typing, without interference during typing --}}
                <x-input
                    label="Maximum Power (Watts)"
                    wire:model.blur.live="max_power_watts"
                    type="number"
                    min="1"
                    max="{{ $this->maxPowerLimit ?? 1500 }}"
                    required
                    icon="phosphor-lightning"
                    hint="{{ $this->maxPowerLimit ? 'Class limit: ' . $this->maxPowerLimit . 'W' : 'Enter maximum transmitter power' }}"
                    :disabled="$isLocked"
                />

                <div>
                    <fieldset>
                    <legend class="block text-sm font-medium mb-3">Power Sources</legend>
                    <div @class([
                        'rounded-box border p-3 -mx-3 transition-colors',
                        'border-error bg-error/5' => $errors->has('uses_commercial_power'),
                        'border-transparent' => ! $errors->has('uses_commercial_power'),
                    ])>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div class="flex flex-col">
                            <label class="flex items-center gap-3 cursor-pointer py-2">
                                <input
                                    type="checkbox"
                                    wire:model.live="uses_commercial_power"
                                    @class(['checkbox checkbox-sm', 'checkbox-error' => $errors->has('uses_commercial_power')])
                                    @if($isLocked) disabled @endif
                                />
                                <span class="text-sm">Commercial Power (Grid)</span>
                            </label>
                        </div>

                        <div class="flex flex-col">
                            <label class="flex items-center gap-3 cursor-pointer py-2">
                                <input
                                    type="checkbox"
                                    wire:model.live="uses_generator"
                                    @class(['checkbox checkbox-sm', 'checkbox-error' => $errors->has('uses_commercial_power')])
                                    @if($isLocked) disabled @endif
                                />
                                <span class="text-sm">Generator</span>
                            </label>
                        </div>

                        <div class="flex flex-col">
                            <label class="flex items-center gap-3 cursor-pointer py-2">
                                <input
                                    type="checkbox"
                                    wire:model.live="uses_battery"
                                    @class(['checkbox checkbox-sm', 'checkbox-error' => $errors->has('uses_commercial_power')])
                                    @if($isLocked) disabled @endif
                                />
                                <span class="text-sm">Battery</span>
                            </label>
                        </div>

                        <div class="flex flex-col">
                            <label class="flex items-center gap-3 cursor-pointer py-2">
                                <input
                                    type="checkbox"
                                    wire:model.live="uses_alternate_power"
                                    @class(['checkbox checkbox-sm', 'checkbox-error' => $errors->has('uses_commercial_power')])
                                    @if($isLocked) disabled @endif
                                />
                                <span class="text-sm">Alternate Power</span>
                            </label>
                            <p class="text-xs text-base-content/60 ml-9 -mt-2">
                                Examples: solar, wind, and water (hydro). A methane generator counts as alternate power. Also tick <strong>Generator</strong>, since engine-driven generators don't qualify for ARRL's 5&times; multiplier.
                            </p>
                        </div>
                    </div>
                    @error('uses_commercial_power')
                        <div class="text-error text-sm mt-2">{{ $message }}</div>
                    @enderror
                    </div>
                    </fieldset>
                </div>

                <x-input
                    label="Other Power Source"
                    wire:model="uses_other_power"
                    autocapitalize="sentences"
                    icon="phosphor-lightbulb"
                    placeholder="Describe any other power source"
                    hint="Optional. Describe any other power source."
                    :disabled="$isLocked"
                />

                @if($this->usesPowerMultiplier)
                    <x-alert icon="phosphor-info" class="alert-info">
                        <div class="text-sm">
                            <strong>Power multipliers</strong>
                            <p class="mt-1">The highest multiplier your entry qualifies for applies.</p>
                            <ul class="list-disc list-inside mt-1 space-y-1">
                                @foreach($this->powerMultiplierTiers as $tier)
                                    @php
                                        $wattage = match (true) {
                                            $tier['maxWatts'] === null => 'over '.($tier['minWatts'] - 1).' W',
                                            $tier['minWatts'] === 1 => $tier['maxWatts'].' W or less',
                                            default => $tier['minWatts'].' W to '.$tier['maxWatts'].' W',
                                        };
                                    @endphp
                                    <li>
                                        <strong>{{ $tier['multiplier'] }}×:</strong>
                                        {{ $wattage }}{{ $tier['naturalPowerOnly'] ? ', using only battery, solar, wind, or water power. No commercial power or generators.' : '' }}
                                    </li>
                                @endforeach
                            </ul>
                            <p class="mt-2">Station settings count too. Higher station power, commercial power, or generator power can lower the multiplier.</p>
                        </div>
                    </x-alert>
                @endif
            </div>
        </x-card>

        @if($this->allowsGota || $has_gota_station)
            <div id="gota-station" class="scroll-mt-20">
            <x-card class="mb-6">
                <x-slot:title>GOTA Station (Get On The Air)</x-slot:title>

                <div class="space-y-4">
                    <div class="flex flex-col">
                        <label class="flex items-center gap-3 cursor-pointer py-2">
                            <input
                                type="checkbox"
                                wire:model.live="has_gota_station"
                                class="checkbox"
                                @if($isLocked) disabled @endif
                            />
                            <span class="text-sm">Enable GOTA Station</span>
                        </label>
                        <p class="text-sm text-base-content/60 mt-1 ml-9">
                            Allow novice operators to make contacts under supervision
                        </p>
                    </div>

                    @if($has_gota_station)
                        <x-callsign-input
                            label="GOTA Callsign"
                            wire:model="gota_callsign"
                            required
                            icon="phosphor-graduation-cap"
                            placeholder="W1GOTA"
                            hint="Callsign for GOTA station (usually different from main)"
                            :disabled="$isLocked"
                        />

                        <x-alert icon="phosphor-info" class="alert-info">
                            GOTA stations must use 100W or less output power and are intended for new or inexperienced operators.
                        </x-alert>
                    @endif
                </div>
            </x-card>
            </div>
        @elseif($operating_class_id && !$this->allowsGota)
            <x-alert icon="phosphor-warning" class="alert-warning mb-6">
                The selected operating class does not permit a GOTA station.
            </x-alert>
        @endif
        </div>

        @unless($this->isSiteEntry)
        <div @class(['hidden' => $step !== 'location']) data-step="location">
        <x-card class="mb-6">
            <x-slot:title>Event Location</x-slot:title>

            <div class="space-y-4">
                <p class="text-sm text-base-content/60">Location details are optional. Add the details that apply to your site.</p>

                @can('viewAny', \App\Models\SavedLocation::class)
                    {{-- Saved locations open in a new tab so the setup isn't lost; the list refreshes on return. --}}
                    <div data-testid="saved-location-picker" x-data x-on:visibilitychange.document="if (! document.hidden) $wire.$refresh()">
                        <x-select
                            label="Saved location"
                            wire:model.live="saved_location_id"
                            :options="$this->savedLocations"
                            option-label="name"
                            option-value="id"
                            icon="phosphor-map-pin"
                            placeholder="None, type it in below"
                            hint="Fills in the fields below. You can still change them for this event."
                        />
                        <a href="{{ route('saved-locations.index') }}" target="_blank" rel="noopener" class="link text-sm inline-flex items-center gap-1 min-h-11">Manage saved locations <x-icon name="phosphor-arrow-square-out" class="w-4 h-4" /><span class="sr-only">(opens in a new tab)</span></a>
                    </div>
                @endcan

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4" x-data="locationSuggestions" x-on:focusin="focused($event.target)" x-on:paste="pasted($event)" x-on:location-suggested.window="fill($event.detail.values)">
                    <x-input
                        label="Latitude"
                        wire:model.blur.live="latitude"
                        wire:key="location-latitude"
                        type="number"
                        step="0.0000001"
                        min="-90"
                        max="90"
                        icon="phosphor-map-pin"
                        placeholder="39.7392"
                        :hint="$this->isLocationSuggestion('latitude')
                            ? 'Grid square center. Enter your exact spot for guestbook check-in.'
                            : 'Decimal degrees (e.g. 39.7392). Used for weather forecasts, NWS alerts, and guestbook proximity check-in.'"
                    />

                    <x-input
                        label="Longitude"
                        wire:model.blur.live="longitude"
                        wire:key="location-longitude"
                        type="number"
                        step="0.0000001"
                        min="-180"
                        max="180"
                        icon="phosphor-map-pin"
                        placeholder="-104.9903"
                        :hint="$this->isLocationSuggestion('longitude')
                            ? 'Grid square center. Enter your exact spot for guestbook check-in.'
                            : 'Decimal degrees (e.g. -104.9903). Used for weather forecasts, NWS alerts, and guestbook proximity check-in.'"
                    />

                    <x-input
                        label="Grid Square"
                        wire:model.blur.live="gridSquare"
                        wire:key="location-gridSquare"
                        autocomplete="off"
                        autocapitalize="none"
                        autocorrect="off"
                        spellcheck="false"
                        icon="phosphor-map-trifold"
                        placeholder="DM79"
                        :hint="$this->isLocationSuggestion('gridSquare')
                            ? 'Filled in from your latitude and longitude.'
                            : 'Maidenhead locator, such as DM79 or DM79ab.'"
                        maxlength="6"
                    />

                    <div></div>{{-- spacer --}}

                    <x-input
                        label="City / Town"
                        wire:model.blur.live="city"
                        autocapitalize="words"
                        icon="phosphor-buildings"
                        placeholder="Denver"
                        hint="Shown in auto-filled Section Manager messages as your place of origin."
                    />

                    <x-input
                        label="State / Province"
                        wire:model.blur.live="state"
                        autocapitalize="characters"
                        icon="phosphor-flag"
                        placeholder="CO"
                        hint="2-letter abbreviation. Shown in auto-filled Section Manager messages."
                    />

                    <x-input
                        label="Talk-in Frequency"
                        wire:model.blur.live="talk_in_frequency"
                        icon="phosphor-broadcast"
                        placeholder="146.52 MHz FM"
                        hint="Frequency visitors can tune to for directions to your site."
                        maxlength="50"
                    />
                </div>

                {{-- Offered here, next to the fields it saves, so it isn't missed at the end of a long form. --}}
                @if($this->locationOffer)
                    <div class="border-t border-base-content/10 pt-4 space-y-3" data-testid="saved-location-offer">
                        <h3 class="font-semibold">Saved Location</h3>

                        @if($this->locationOffer === 'new')
                            <x-checkbox
                                label="Save this location for next time"
                                wire:model.live="saveNewLocation"
                                hint="Next year's event, or a second callsign at this site, can pick it instead of typing it again."
                            />
                        @else
                            <fieldset>
                                <legend class="text-sm font-medium mb-1">You changed the location from {{ $this->selectedSavedLocation?->name }}.</legend>
                                <div class="flex flex-col">
                                    <label class="flex items-center gap-3 cursor-pointer min-h-11">
                                        <input type="radio" class="radio radio-sm" wire:model.live="changedLocationChoice" value="none" />
                                        <span class="text-sm">Use the changes for this event only</span>
                                    </label>
                                    <label class="flex items-center gap-3 cursor-pointer min-h-11">
                                        <input type="radio" class="radio radio-sm" wire:model.live="changedLocationChoice" value="update" />
                                        <span class="text-sm">Also update {{ $this->selectedSavedLocation?->name }}</span>
                                    </label>
                                    <label class="flex items-center gap-3 cursor-pointer min-h-11">
                                        <input type="radio" class="radio radio-sm" wire:model.live="changedLocationChoice" value="new" />
                                        <span class="text-sm">Save as a new location</span>
                                    </label>
                                </div>
                            </fieldset>
                        @endif

                        @if(($this->locationOffer === 'new' && $saveNewLocation) || ($this->locationOffer === 'changed' && $changedLocationChoice === 'new'))
                            <x-input
                                label="Location name"
                                wire:model="newLocationName"
                                autocapitalize="words"
                                icon="phosphor-map-pin"
                                placeholder="Riverside Park"
                                maxlength="100"
                                required
                            />
                        @endif

                        <p class="text-sm text-base-content/70">Events that already used a saved location keep their own copy if it changes later.</p>
                    </div>
                @endif
            </div>
        </x-card>
        </div>

        <div @class(['hidden' => $step !== 'visitors']) data-step="visitors">
        <x-card class="mb-6">
            <x-slot:title>Public Visitors</x-slot:title>

            <div class="space-y-4" data-testid="public-visitors-section">
                <x-toggle
                    label="Open to the public"
                    wire:model.live="is_open_to_public"
                    hint="Visitors are welcome. Details below are published only when this is on."
                />

                {{-- The details only matter once the site is open, so they appear with the toggle. --}}
                <div @class(['space-y-4', 'hidden' => ! $is_open_to_public]) data-testid="public-visitor-details">

                    <x-textarea
                        label="Directions / how to find us"
                        wire:model.blur.live="public_directions"
                        rows="3"
                        maxlength="1000"
                        hint="Address, landmarks, parking. Plain text only."
                    />

                    <x-textarea
                        label="Setup, operating, and best visiting times"
                        wire:model="public_visiting_hours"
                        rows="2"
                        maxlength="500"
                        hint="Plain text only."
                    />

                    <x-input
                        label="Contact email"
                        wire:model="public_contact_email"
                        type="email"
                        icon="phosphor-envelope"
                        maxlength="255"
                        placeholder="info@example.org"
                        hint="Optional. Shown on the public page."
                    />

                    <x-input
                        label="Contact phone"
                        wire:model="public_contact_phone"
                        type="tel"
                        icon="phosphor-phone"
                        maxlength="50"
                        placeholder="555-555-0100"
                        hint="Optional. Shown on the public page."
                    />

                    <x-input
                        label="Website or social page"
                        wire:model="public_website_url"
                        type="url"
                        icon="phosphor-globe"
                        maxlength="255"
                        placeholder="https://example.org"
                        hint="Optional. Website or social page, starting with http:// or https://. Shown on the public page."
                    />

                    <x-textarea
                        label="What visitors will see"
                        wire:model="public_description"
                        rows="5"
                        maxlength="2000"
                        hint="Two or three short paragraphs about what is happening at your site. Plain text only."
                    />
                </div>
            </div>
        </x-card>

        <x-card class="mb-6">
            <x-slot:title>Guestbook Settings</x-slot:title>

            <div class="space-y-4">
                <x-toggle
                    label="Enable Guestbook"
                    wire:model.live="guestbook_enabled"
                    hint="Let visitors sign your guestbook in person or online."
                />

                @if($guestbook_enabled)
                    <x-alert icon="phosphor-info" class="alert-info">
                        <div class="text-sm">
                            <strong>Location-based Check-in:</strong>
                            The guestbook picks In Person for visitors within the detection radius of the latitude and longitude in <strong>Event Location</strong>, and for visitors on a listed subnet, who don't need to share their location.
                            Everyone else starts on Online. Visitors can always change it.
                            Location checks need HTTPS.
                        </div>
                    </x-alert>

                    <div>
                        <x-input
                            label="Detection Radius (meters)"
                            wire:model.live="guestbook_detection_radius"
                            type="number"
                            min="100"
                            max="2000"
                            step="50"
                            icon="phosphor-cell-signal-high"
                            hint="How far from the event location visitors can check in (100-2000m)"
                        />
                        <div class="mt-2">
                            <x-range
                                wire:model.live="guestbook_detection_radius"
                                min="100"
                                max="2000"
                                step="50"
                                class="range-primary range-sm"
                            />
                            <div class="text-xs text-base-content/60 text-center mt-1">
                                Current: {{ $guestbook_detection_radius }}m
                                ({{ number_format($guestbook_detection_radius * 3.28084, 0) }} feet)
                            </div>
                        </div>
                    </div>

                    <div class="collapse collapse-arrow bg-base-200">
                        <input type="checkbox" aria-label="Toggle local network settings" />
                        <div class="collapse-title text-sm font-medium">Guestbook local networks</div>
                        <div class="collapse-content">
                            <x-textarea
                                label="Local Subnets (Optional)"
                                wire:model.blur.live="guestbook_local_subnets"
                                rows="4"
                                icon="phosphor-globe"
                                :placeholder="'192.168.1.0/24'.PHP_EOL.'10.0.0.0/8'"
                                hint="Enter one network per line in CIDR notation, such as 192.168.1.0/24 or fd00::/64. Visitors on these networks start on In Person without sharing their location."
                            />
                        </div>
                    </div>
                @endif
            </div>
        </x-card>
        </div>
        @endunless

        <div @class(['hidden' => $step !== 'review']) data-step="review">
        <x-card class="mb-6" data-testid="setup-review">
            <x-slot:title>Review</x-slot:title>
            <dl class="divide-y divide-base-300">
                @foreach($this->setupReview as $row)
                    <div wire:key="review-{{ $row['key'] }}" class="flex items-start gap-3 py-3" data-review-row="{{ $row['key'] }}">
                        <dt class="w-20 sm:w-28 shrink-0 text-sm font-semibold text-base-content/70 pt-0.5">{{ $row['label'] }}</dt>
                        <dd class="flex-1 min-w-0 break-words">
                            @foreach($row['lines'] as $line)
                                <div>{{ $line }}</div>
                            @endforeach
                        </dd>
                        <x-button label="Edit" class="btn-ghost btn-sm shrink-0" wire:click="goToStep('{{ $row['step'] }}')" aria-label="Edit {{ strtolower($row['label']) }}" />
                    </div>
                @endforeach
            </dl>
            @if($mode !== 'edit')
                <p class="text-sm text-base-content/70 mt-4">The event type, callsign, class, and power lock when the event starts or you log your first contact, whichever comes first. You can still edit the name, section, and end time.</p>
            @endif
        </x-card>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-base-300 pt-4">
            @if($this->stepIndex > 0)
                <x-button label="Back" icon="phosphor-arrow-left" class="btn-ghost" wire:click="previousStep" />
            @else
                <span></span>
            @endif
            <div class="flex flex-wrap justify-end gap-3">
                @if($mode === 'edit')
                    @if($nextStepLabel)
                        <x-button
                            label="Next: {{ $nextStepLabel }}"
                            icon-right="phosphor-arrow-right"
                            class="btn-outline"
                            wire:click="nextStep"
                            spinner="nextStep"
                        />
                    @endif
                    <x-button type="submit" label="Update Event" icon="phosphor-check" class="btn-primary" spinner="submitStep" />
                @elseif($nextStepLabel)
                    <x-button type="submit" label="Next: {{ $nextStepLabel }}" icon-right="phosphor-arrow-right" class="btn-primary" spinner="submitStep" />
                @else
                    <x-button type="submit" label="Create Event" icon="phosphor-check" class="btn-primary" spinner="submitStep" />
                @endif
            </div>
        </div>
    </form>

    <x-modal wire:model="showRemoveSiteCallsignModal" title="Remove {{ $this->rowPendingRemoval['callsign'] ?? 'this callsign' }}?" persistent box-class="max-h-[90dvh] overflow-y-auto overscroll-contain">
        @if($this->rowPendingRemoval)
            <p>
                {{ $this->rowPendingRemoval['callsign'] }} has {{ trans_choice('{1} :count contact|[2,*] :count contacts', $this->rowPendingRemoval['contacts'], ['count' => number_format($this->rowPendingRemoval['contacts'])]) }}.
                Saving the event archives this callsign and its log.
            </p>

            <x-slot:actions class="flex-wrap max-sm:w-full">
                <x-button label="Cancel" wire:click="cancelRemoveSiteCallsign" />
                <x-button
                    label="Remove {{ $this->rowPendingRemoval['callsign'] }}"
                    icon="phosphor-trash"
                    class="btn-error"
                    wire:click="confirmRemoveSiteCallsign"
                    spinner="confirmRemoveSiteCallsign"
                />
            </x-slot:actions>
        @endif
    </x-modal>
</div>
