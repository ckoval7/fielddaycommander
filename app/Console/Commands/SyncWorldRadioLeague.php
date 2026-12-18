<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Console\Commands;

use App\Models\WorldRadioLeagueConnection;
use App\Services\WorldRadioLeague\LiveSync;
use Illuminate\Console\Command;

class SyncWorldRadioLeague extends Command
{
    protected $signature = 'wrl:sync';

    protected $description = 'Send new, changed and deleted contacts to World Radio League for events with live sync on';

    public function handle(LiveSync $sync): int
    {
        $connections = WorldRadioLeagueConnection::query()
            ->where('live_sync_enabled', true)
            ->whereNotNull('logbook_id')
            ->where(fn ($query) => $query->whereNull('paused_until')->orWhere('paused_until', '<=', now()))
            ->with('eventConfiguration')
            ->get();

        foreach ($connections as $connection) {
            $result = $sync->run($connection);

            $this->line(sprintf(
                'Event entry %d: %d sent, %d removed, %d refused%s',
                $connection->event_configuration_id,
                $result['sent'],
                $result['removed'],
                $result['refused'],
                $result['stopped'] !== null ? ', stopped: '.$result['stopped'] : '',
            ));
        }

        return self::SUCCESS;
    }
}
