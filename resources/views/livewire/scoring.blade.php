{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div class="min-h-dvh" style="background-color: var(--score-bg); color: var(--score-text);">

    {{-- EMPTY STATE --}}
    @if (! $this->event)
        <div class="flex flex-col items-center justify-center min-h-[60vh] gap-4">
            <x-mary-icon name="phosphor-trophy" class="w-16 h-16 opacity-30" />
            <div class="text-2xl font-semibold text-base-content/70">No active event</div>
            <p class="text-sm text-base-content/70">Scores appear here when an event is selected.</p>
        </div>
    @else

    {{-- ZONE 1: MASTHEAD --}}
    <div class="px-3 sm:px-6 pt-8 pb-4" style="border-bottom: 2px solid var(--score-divider);">
        <div class="text-center font-black tracking-[0.25em] uppercase text-base-content"
             style="font-size: clamp(2rem, 6vw, 4rem);">
            {{ $this->event->eventConfiguration->callsign }}
        </div>
        <div class="text-center text-sm tracking-widest uppercase mt-2 font-medium"
             style="color: var(--score-text-muted); border-top: 1px solid var(--score-divider); border-bottom: 1px solid var(--score-divider); padding: 0.375rem 0; margin-top: 0.5rem;">
            {{ $this->event->eventConfiguration->operatingClass?->name ?? 'Unknown Class' }}
            &nbsp;·&nbsp;
            {{ $this->event->eventConfiguration->section?->name ?? 'Unknown Section' }}
            &nbsp;·&nbsp;
            {{ $this->event->eventConfiguration->transmitter_count }}
            {{ Str::plural('Transmitter', $this->event->eventConfiguration->transmitter_count) }}
            &nbsp;·&nbsp;
            {{ $this->event->start_time->format('M j, Y') }}
        </div>
        @if ($this->event->eventConfiguration->club_name)
            <div class="text-center text-xs tracking-wider mt-1" style="color: var(--score-text-muted);">
                {{ $this->event->eventConfiguration->club_name }}
            </div>
        @endif
    </div>

    {{-- ZONE 2: HEADLINE EQUATION --}}
    <div class="px-3 sm:px-6 py-10" style="border-bottom: 2px solid var(--score-divider);">
        <div class="flex flex-wrap items-center justify-center gap-2 md:gap-4">

            {{-- Equation shape comes from the event's ruleset, so Field Day renders
                 (QSO x Power) + Bonus while Winter Field Day renders QSO x (OM + 1). --}}
            @foreach ($this->headline as $part)
                @if (is_string($part))
                    <span class="{{ in_array($part, ['(', ')'], true) ? 'text-4xl md:text-5xl' : 'text-3xl md:text-4xl' }} font-light select-none"
                          style="color: var(--score-text-muted);">{{ $part }}</span>
                @else
                    <a href="{{ $part->anchor ?? '#' }}" class="text-center group no-underline">
                        <div class="font-black tabular-nums transition-opacity group-hover:opacity-75"
                             style="font-size: clamp(2.5rem, 5vw, 4rem); color: var(--score-headline);">
                            {{ $part->value }}
                        </div>
                        <div class="text-xs uppercase tracking-widest mt-1" style="color: var(--score-text-muted);">
                            {{ spoken($part->label, spokenAbbreviations($part->label)) }}
                        </div>
                    </a>
                @endif
            @endforeach

            <span class="text-3xl md:text-4xl font-light select-none" style="color: var(--score-text-muted);">=</span>

            <div class="text-center">
                <div class="font-black tabular-nums"
                     style="font-size: clamp(3.5rem, 8vw, 6rem); color: var(--score-headline-lg); line-height: 1;">
                    {{ number_format($this->finalScore) }}
                </div>
                <div class="text-xs uppercase tracking-widest mt-1 font-bold" style="color: var(--score-text-muted);">
                    Final Score
                </div>
            </div>

        </div>
    </div>

    {{-- ZONE 3: THREE COLUMNS --}}
    <div class="grid grid-cols-1 {{ $this->usesPowerMultiplier ? 'md:grid-cols-3' : 'md:grid-cols-2' }}" style="border-bottom: 1px solid var(--score-divider);">

        {{-- Column 1: QSO Points --}}
        <div id="col-qso" class="p-3 sm:p-6 md:border-r" style="border-color: var(--score-border);">
            <div class="text-xs font-bold uppercase tracking-widest mb-4" style="color: var(--score-text-muted);">
                QSO Points
            </div>

            {{-- Scoring key --}}
            <div class="flex flex-wrap gap-2 mb-4">
                @foreach ($this->modes as $mode)
                    @php $modePoints = $this->pointsForMode($mode); @endphp
                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-xs font-medium"
                          style="background: var(--score-surface-alt); color: var(--score-text);">
                        {{ $mode->name }} = {{ $modePoints }} <x-points-unit :count="$modePoints" />
                    </span>
                @endforeach
            </div>

            {{-- Band/Mode Grid --}}
            @if (count($this->bandModeGrid) > 0 && collect($this->bandModeGrid)->sum('total_count') > 0)
                {{-- Only bands with contacts, so the table fits its column --}}
                @php $loggedBands = $this->bands->filter(fn ($band) => ($this->bandColumnTotals[$band->id] ?? 0) > 0); @endphp
                <div class="overflow-x-auto mb-4">
                    <table class="w-full text-xs">
                        <thead>
                            <tr style="border-bottom: 1px solid var(--score-divider);">
                                <th scope="col" class="text-left pb-2 font-semibold uppercase tracking-wide pr-2"
                                    style="color: var(--score-text-muted);">Mode</th>
                                @foreach ($loggedBands as $band)
                                    <th scope="col" class="text-center pb-2 font-semibold uppercase tracking-wide px-1"
                                        style="color: var(--score-text-muted); white-space: nowrap;">
                                        {{ $band->name }}
                                    </th>
                                @endforeach
                                <th scope="col" class="text-right pb-2 font-semibold uppercase tracking-wide pl-2"
                                    style="color: var(--score-text-muted);">QSOs</th>
                                <th scope="col" class="text-right pb-2 font-semibold uppercase tracking-wide pl-2"
                                    style="color: var(--score-text-muted);">QSO Points</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($this->bandModeGrid as $row)
                                <tr style="border-bottom: 1px solid var(--score-divider);">
                                    <td class="py-2 pr-2 font-semibold" style="color: var(--score-text);">
                                        {{ $row['label'] }}
                                    </td>
                                    @foreach ($loggedBands as $band)
                                        <td class="py-2 text-center px-1 tabular-nums">
                                            @if ($row['cells'][$band->id] > 0)
                                                <span class="font-bold" style="color: var(--score-headline-sm);">
                                                    {{ $row['cells'][$band->id] }}
                                                </span>
                                            @else
                                                <span style="color: var(--score-text-muted);">—</span>
                                            @endif
                                        </td>
                                    @endforeach
                                    <td class="py-2 text-right pl-2 font-bold tabular-nums"
                                        style="color: {{ $row['total_count'] > 0 ? 'var(--score-text)' : 'var(--score-text-muted)' }};">
                                        {{ $row['total_count'] ?: '—' }}
                                    </td>
                                    <td class="py-2 text-right pl-2 tabular-nums"
                                        style="color: var(--score-text-muted);">
                                        {{ $row['total_points'] ?: '—' }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="font-bold border-t" style="border-color: var(--score-divider);">
                                <td class="pt-2 pr-2" style="color: var(--score-text);">Total</td>
                                @foreach ($loggedBands as $band)
                                    <td class="pt-2 text-center px-1 tabular-nums" style="color: var(--score-text);">
                                        {{ $this->bandColumnTotals[$band->id] ?? 0 ?: '—' }}
                                    </td>
                                @endforeach
                                <td class="pt-2 text-right pl-2 tabular-nums" style="color: var(--score-text);">
                                    {{ collect($this->bandModeGrid)->sum('total_count') }}
                                </td>
                                <td class="pt-2 text-right pl-2 tabular-nums" style="color: var(--score-text);">
                                    {{ $this->qsoBasePoints }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @else
                <div class="text-sm py-4 text-center mb-4" style="color: var(--score-text-muted);">
                    No contacts logged yet.
                </div>
            @endif

            {{-- Contact summary stats --}}
            <div class="grid grid-cols-2 gap-3 mt-2" style="border-top: 1px solid var(--score-divider); padding-top: 1rem;">
                <div>
                    <div class="text-xs uppercase tracking-wide" style="color: var(--score-text-muted);">Total Logged</div>
                    <div class="text-2xl font-bold tabular-nums mt-0.5" style="color: var(--score-text);">
                        {{ number_format($this->totalContacts) }}
                    </div>
                </div>
                <div>
                    <div class="text-xs uppercase tracking-wide" style="color: var(--score-text-muted);">Valid QSOs</div>
                    <div class="text-2xl font-bold tabular-nums mt-0.5" style="color: var(--score-headline);">
                        {{ number_format($this->validContacts) }}
                    </div>
                </div>
                <div>
                    <div class="text-xs uppercase tracking-wide" style="color: var(--score-text-muted);">Dupes</div>
                    <div class="text-xl font-semibold tabular-nums mt-0.5"
                         style="color: {{ $this->duplicateCount > 0 ? 'var(--score-warning)' : 'var(--score-text-muted)' }};">
                        {{ $this->duplicateCount }}
                        <span class="text-sm font-normal">({{ number_format($this->duplicateRate, 1) }}%)</span>
                    </div>
                </div>
                @if ($this->noCreditContactCount > 0)
                    <div>
                        <div class="text-xs uppercase tracking-wide" style="color: var(--score-text-muted);">No Credit</div>
                        <div class="text-xl font-semibold tabular-nums mt-0.5" style="color: var(--score-warning);"
                             title="{{ $this->breakdown?->line('no_credit_contacts')?->detail }}">
                            {{ $this->noCreditContactCount }}
                        </div>
                    </div>
                @endif
                @if ($this->gotaContactCount > 0)
                    <div>
                        <div class="text-xs uppercase tracking-wide" style="color: var(--score-text-muted);">GOTA Contacts</div>
                        <div class="text-xl font-semibold tabular-nums mt-0.5" style="color: var(--score-text);">
                            {{ $this->gotaContactCount }}
                        </div>
                        <div class="text-xs" style="color: var(--score-text-muted);">Included in valid QSOs</div>
                    </div>
                @endif
            </div>
        </div>

        {{-- Column 2: Power Multiplier (Field Day only — WFD caps every station
             at 100 W PEP and has no multiplier) --}}
        @if ($this->usesPowerMultiplier)
        <div id="col-power" class="p-3 sm:p-6 md:border-r" style="border-color: var(--score-border);">
            <div class="text-xs font-bold uppercase tracking-widest mb-4" style="color: var(--score-text-muted);">
                Power Multiplier
            </div>

            {{-- Big multiplier display --}}
            <div class="text-center mb-6">
                <div class="font-black tabular-nums leading-none"
                     style="font-size: 5rem; color: var(--score-headline);">
                    {{ $this->powerMultiplier }}×
                </div>
            </div>

            {{-- Why this multiplier --}}
            <div class="rounded p-3 mb-4 text-sm leading-relaxed"
                 style="background: var(--score-surface-alt); color: var(--score-text);">
                {{ $this->powerMultiplierReason }}
            </div>

            {{-- Power source chips --}}
            <div class="mb-4">
                <div class="text-xs uppercase tracking-wide mb-2" style="color: var(--score-text-muted);">
                    Power Sources Configured
                </div>
                <div class="flex flex-wrap gap-2">
                    @foreach ($this->powerSources as $source)
                        @if ($source['active'])
                            <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-semibold"
                                  style="background: var(--score-amber-fill); color: var(--score-on-amber-fill);">
                                {{ $source['label'] }}
                            </span>
                        @else
                            <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs"
                                  style="border: 1px solid var(--score-border); color: var(--score-text-muted);">
                                {{ $source['label'] }}
                            </span>
                        @endif
                    @endforeach
                </div>
            </div>

            {{-- Multiplier rules reference --}}
            <div style="border-top: 1px solid var(--score-divider); padding-top: 1rem;">
                <div class="text-xs uppercase tracking-wide mb-2" style="color: var(--score-text-muted);">
                    Multiplier Rules
                </div>
                <table class="w-full text-xs">
                    <thead>
                        <tr>
                            <th scope="col" class="text-left pb-1 font-semibold uppercase tracking-wide" style="color: var(--score-text-muted);">Condition</th>
                            <th scope="col" class="text-right pb-1 font-semibold uppercase tracking-wide" style="color: var(--score-text-muted);">Multiplier</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->powerMultiplierRules as $rule)
                            <tr style="@if($rule['active']) font-weight: 700; color: var(--score-headline-sm); @else color: var(--score-text-muted); @endif">
                                <td class="py-1 pr-3">{{ $rule['condition'] }}@if($rule['active'])<span class="sr-only"> (applies)</span>@endif</td>
                                <td class="py-1 text-right font-mono">{{ $rule['multiplier'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        @endif

        {{-- Column 3: the rulebook's awards — "Bonus Points" for Field Day,
             "Objectives" for Winter Field Day --}}
        <div id="col-bonus" class="p-3 sm:p-6">
            <div class="text-xs font-bold uppercase tracking-widest mb-4" style="color: var(--score-text-muted);">
                {{ $this->terms->awardSectionTitle }}
            </div>

            {{-- Objective completion — WFDA tracks this percentage year over year --}}
            @if ($this->objectiveProgress)
                <div class="mb-4">
                    <div class="flex items-baseline justify-between mb-1">
                        <span class="text-xs uppercase tracking-wide" style="color: var(--score-text-muted);">
                            Objectives Completed
                        </span>
                        <span class="text-sm font-bold tabular-nums" style="color: var(--score-headline-sm);">
                            {{ $this->objectiveProgress['achieved'] }}/{{ $this->objectiveProgress['available'] }}
                            ({{ $this->objectiveProgress['percent'] }}%)
                        </span>
                    </div>
                    <div class="h-2 w-full rounded-full overflow-hidden" style="background: var(--score-surface-alt);">
                        <div class="h-full rounded-full"
                             style="width: {{ $this->objectiveProgress['percent'] }}%; background: var(--score-headline);"></div>
                    </div>
                </div>
            @endif

            {{-- Bonus summary totals: each tile counts awards, with what they're worth below --}}
            <div class="grid grid-cols-3 gap-2 mb-4 text-center">
                <div>
                    <div class="text-xs uppercase tracking-wide" style="color: var(--score-text-muted);">Verified</div>
                    <div class="text-xl font-bold tabular-nums" style="color: var(--score-verified);">
                        {{ $this->bonusSummary['verified_count'] }}
                    </div>
                    <div class="text-xs tabular-nums" style="color: var(--score-text-muted);">
                        @if ($this->awardsAreMultipliers)
                            OM ×{{ $this->bonusSummary['verified_multiplier'] }}
                        @else
                            {{ number_format($this->bonusSummary['verified_pts']) }} <x-points-unit />
                        @endif
                    </div>
                </div>
                <div>
                    <div class="text-xs uppercase tracking-wide" style="color: var(--score-text-muted);">Claimed</div>
                    <div class="text-xl font-bold tabular-nums" style="color: var(--score-warning);">
                        {{ $this->bonusSummary['claimed_count'] }}
                    </div>
                    <div class="text-xs tabular-nums" style="color: var(--score-text-muted);">
                        @if ($this->awardsAreMultipliers)
                            OM ×{{ $this->bonusSummary['claimed_multiplier'] }} pending
                        @else
                            {{ number_format($this->bonusSummary['claimed_pts']) }} <x-points-unit /> pending
                        @endif
                    </div>
                </div>
                <div>
                    <div class="text-xs uppercase tracking-wide" style="color: var(--score-text-muted);">Unclaimed</div>
                    <div class="text-xl font-bold tabular-nums" style="color: var(--score-text-muted);">
                        {{ $this->bonusSummary['unclaimed_count'] }}
                    </div>
                </div>
            </div>

            {{-- Bonus checklist --}}
            <div class="space-y-1" style="border-top: 1px solid var(--score-divider); padding-top: 0.75rem;">
                @foreach ($this->bonusList as $item)
                    <div class="flex items-start justify-between gap-2 py-1.5"
                         style="border-bottom: 1px solid var(--score-divider);">
                        <div class="flex-1 min-w-0">
                            <x-bonus-rule-help :rulebook="$this->terms->rulebookName" :rule="$this->bonusRule($item['type']->code)">
                                <span class="text-sm font-medium leading-tight" style="color: var(--score-text);">
                                    {{ spoken($item['type']->name, spokenAbbreviations($item['type']->name)) }}
                                </span>
                            </x-bonus-rule-help>
                            @if ($item['type']->is_per_occurrence && $item['bonus'])
                                <div class="text-xs mt-0.5" style="color: var(--score-text-muted);">
                                    {{ $item['bonus']->quantity }} × {{ $item['type']->base_points }} <x-points-unit />
                                </div>
                            @elseif ($item['type']->is_per_transmitter && $item['points'] > 0)
                                <div class="text-xs mt-0.5" style="color: var(--score-text-muted);">
                                    {{ min($this->event->eventConfiguration->transmitter_count, 20) }} {{ Str::plural('transmitter', min($this->event->eventConfiguration->transmitter_count, 20)) }} × {{ $item['type']->base_points }} <x-points-unit />
                                </div>
                            @endif
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <span class="text-xs tabular-nums font-semibold"
                                  style="color: {{ $item['status'] !== 'unclaimed' ? 'var(--score-headline-sm)' : 'var(--score-text-muted)' }};">
                                @if ($item['type']->objective_multiplier !== null)
                                    OM ×{{ $item['type']->objective_multiplier }}
                                @elseif ($item['status'] === 'claimed')
                                    {{ $item['points'] }} <x-points-unit />
                                @elseif ($item['points'] > 0)
                                    +{{ $item['points'] }}
                                @else
                                    {{ $item['type']->base_points }} <x-points-unit />
                                @endif
                            </span>

                            @if ($item['status'] === 'verified')
                                <span class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-semibold"
                                      style="background: var(--score-verified-fill); color: var(--score-on-verified-fill);">
                                    Verified
                                </span>
                            @elseif ($item['status'] === 'claimed')
                                <span class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-semibold"
                                      style="background: var(--score-amber-fill); color: var(--score-on-amber-fill);">
                                    Claimed
                                </span>
                            @else
                                <span class="inline-flex items-center px-1.5 py-0.5 rounded text-xs"
                                      style="border: 1px solid var(--score-border); color: var(--score-text-muted);">
                                    Unclaimed
                                </span>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>

            {{-- GOTA Bonus Section --}}
            @if ($this->event?->eventConfiguration?->has_gota_station)
                <div class="mt-4" style="border-top: 1px solid var(--score-divider); padding-top: 0.75rem;">
                    <div class="text-xs font-bold uppercase tracking-widest mb-3" style="color: var(--score-text-muted);">
                        GOTA Station Bonus
                    </div>
                    <div class="space-y-2">
                        <div class="flex items-start justify-between py-1.5" style="border-bottom: 1px solid var(--score-divider);">
                            <div>
                                <x-bonus-rule-help :rulebook="$this->terms->rulebookName" :rule="$this->bonusRule('gota_qso')">
                                    <span class="text-sm font-medium" style="color: var(--score-text);">GOTA QSO Bonus</span>
                                </x-bonus-rule-help>
                                <div class="text-xs mt-0.5" style="color: var(--score-text-muted);">
                                    {{ $this->gotaContactCount }} contacts × 5 <x-points-unit />
                                </div>
                            </div>
                            <span class="text-xs tabular-nums font-semibold" style="color: var(--score-headline-sm);">
                                +{{ $this->gotaBonus }}
                            </span>
                        </div>
                        <div class="flex items-start justify-between py-1.5" style="border-bottom: 1px solid var(--score-divider);">
                            <div>
                                <x-bonus-rule-help :rulebook="$this->terms->rulebookName" :rule="$this->bonusRule('gota_coach')">
                                    <span class="text-sm font-medium" style="color: var(--score-text);">GOTA Coach Bonus</span>
                                </x-bonus-rule-help>
                                <div class="text-xs mt-0.5" style="color: var(--score-text-muted);">
                                    {{ $this->gotaSupervisedCount }} supervised contacts (10 required)
                                </div>
                            </div>
                            @if ($this->gotaCoachBonus > 0)
                                <span class="text-xs tabular-nums font-semibold" style="color: var(--score-headline-sm);">+100</span>
                            @else
                                <span class="text-xs tabular-nums" style="color: var(--score-text-muted);">0</span>
                            @endif
                        </div>
                    </div>
                </div>
            @endif

        </div>

    </div>

    {{-- ===================================================================
         ZONE 4 — CORRECTIONS & NOTICES
         Only shown when errors/warnings/opportunities exist
         =================================================================== --}}
    @if (count($this->notices) > 0)
        <div class="mx-6 my-6 rounded p-4"
             style="border-left: 4px solid var(--score-warning); background: var(--score-surface);">

            <div class="text-xs font-black uppercase tracking-[0.2em] mb-3"
                 style="color: var(--score-warning);">
                Corrections &amp; Notices
            </div>

            <div class="space-y-2">
                @foreach ($this->notices as $notice)
                    @php
                        $color = match($notice['severity']) {
                            'error'       => 'var(--score-error)',
                            'opportunity' => 'var(--score-opportunity)',
                            default       => 'var(--score-warning)',
                        };
                        $icon = match($notice['severity']) {
                            'error'       => 'phosphor-x-circle',
                            'opportunity' => 'phosphor-lightbulb',
                            default       => 'phosphor-warning',
                        };
                    @endphp
                    <div class="flex items-start gap-2">
                        <x-mary-icon :name="$icon" class="w-4 h-4 shrink-0 mt-0.5"
                                     :style="'color: ' . $color" />
                        <span class="text-sm" style="color: var(--score-text);">
                            {{ $notice['message'] }}
                        </span>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    @endif

    @if ($this->clubAggregate)
        <div class="px-3 sm:px-6 mt-8">
            <x-club-aggregate :aggregate="$this->clubAggregate" :highlight="$event->id" />
        </div>
    @endif

    @if ($event?->resolved_rules_version)
        <div class="mt-8 text-center text-xs text-base-content/70 border-t border-base-200 pt-3">
            Scored per {{ $event->eventType->name ?? 'ARRL Field Day' }}
            rules version <span class="font-mono">{{ $event->resolved_rules_version }}</span>@if ($event->effective_rules_version !== $event->resolved_rules_version)
                <span class="text-warning"> (event pinned to {{ $event->effective_rules_version }}, which is not yet available)</span>@endif.
        </div>
    @endif
</div>
