{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div wire:poll.60s.visible>
    @if($callsigns !== [])
        <section class="mb-6" data-testid="site-callsign-stats" aria-labelledby="site-callsigns-heading">
            <h3 id="site-callsigns-heading" class="text-lg font-semibold text-center mb-3">Callsigns at this site</h3>
            <ul class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                @foreach($callsigns as $row)
                    <li wire:key="site-callsign-{{ $row['event_id'] }}" class="rounded-box border border-base-300 bg-base-100 p-4">
                        <p class="text-xl font-bold [overflow-wrap:anywhere]">{{ $row['callsign'] }}</p>
                        <dl class="mt-1 flex flex-wrap gap-x-6 gap-y-1 text-sm">
                            <div class="flex gap-1">
                                <dt class="text-base-content/70">QSOs</dt>
                                <dd class="font-semibold tabular-nums">{{ number_format($row['qsos']) }}</dd>
                            </div>
                            <div class="flex gap-1">
                                <dt class="text-base-content/70">Score</dt>
                                <dd class="font-semibold tabular-nums">{{ number_format($row['score']) }}</dd>
                            </div>
                        </dl>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
