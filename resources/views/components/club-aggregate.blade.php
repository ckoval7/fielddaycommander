{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{--
    The club aggregate score (ARRL Field Day): the club site plus members
    operating from home. Always its own block, never merged into the site score.
--}}
@props(['aggregate', 'highlight' => null, 'public' => false])

@if($aggregate && $aggregate['home_count'] > 0)
    <section {{ $attributes->merge(['class' => 'card bg-base-100 border border-base-300 p-4 sm:p-6']) }} aria-labelledby="club-aggregate-heading">
        <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
            <div class="min-w-0">
                <h2 id="club-aggregate-heading" class="text-lg font-semibold flex items-center gap-2">
                    <x-icon name="phosphor-users-three" class="w-5 h-5 text-primary shrink-0" />
                    Club aggregate
                </h2>
                <p class="text-sm text-base-content/70 break-words">{{ $aggregate['club_name'] }} · Site entries and {{ $aggregate['home_count'] }} {{ $public ? '' : 'approved ' }}member {{ str('entry')->plural($aggregate['home_count']) }}</p>
            </div>
            <div class="text-right">
                <p class="text-3xl font-black tabular-nums">{{ number_format($aggregate['total']) }}</p>
                <p class="text-sm text-base-content/70">{{ $aggregate['entry_count'] }} {{ str('entry')->plural($aggregate['entry_count']) }}</p>
            </div>
        </div>

        <ul class="mt-4 divide-y divide-base-200">
            @foreach($aggregate['rows'] as $row)
                <li @class(['flex items-center gap-3 py-2', 'font-semibold' => $highlight === $row['event_id']])>
                    <x-icon :name="$row['is_home'] ? 'phosphor-house-line' : 'phosphor-flag'" class="w-4 h-4 shrink-0 text-base-content/60" />
                    <span class="sr-only">{{ $row['is_home'] ? 'Member entry' : 'Club site' }}</span>
                    <span class="min-w-0 truncate">{{ $row['callsign'] }}</span>
                    <span class="text-sm text-base-content/70 shrink-0">{{ $row['entry_class'] }} {{ $row['section'] }}</span>
                    <span class="ml-auto text-sm text-base-content/70 tabular-nums shrink-0 hidden sm:inline">{{ number_format($row['qsos']) }} QSOs</span>
                    <span class="tabular-nums shrink-0 w-20 text-right">{{ number_format($row['score']) }}</span>
                </li>
            @endforeach
        </ul>

        @unless($aggregate['listed_by_arrl'])
            <p class="mt-3 text-sm text-base-content/70">ARRL lists clubs when at least 3 submitted entries name the same club.</p>
        @endunless
    </section>
@endif
