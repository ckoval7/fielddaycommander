{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<p @class(['text-lg font-bold [overflow-wrap:anywhere]', 'text-primary' => $selected])>{{ $row['callsign'] }}</p>
<dl class="flex flex-wrap gap-x-4 gap-y-0.5 text-sm">
    <div class="flex gap-1">
        <dt class="text-base-content/70">QSOs</dt>
        <dd class="font-semibold tabular-nums">{{ number_format($row['qsos']) }}</dd>
    </div>
    <div class="flex gap-1">
        <dt class="text-base-content/70">Score</dt>
        <dd class="font-semibold tabular-nums">{{ number_format($row['score']) }}</dd>
    </div>
</dl>
