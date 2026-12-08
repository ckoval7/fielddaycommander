<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Support;

use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\User;

/**
 * Whether the sidebar shows "My Field Day": the user has a home entry, or a
 * club event is taking home entries they could join. Never in station mode.
 */
final class HomeEntryMenu
{
    public static function showsFor(?User $user): bool
    {
        if ($user === null || StationMode::isActive()) {
            return false;
        }

        return EventConfiguration::query()->where('owner_user_id', $user->id)->exists()
            || Event::query()
                ->excludingHomeEntries()
                ->where('aggregate_enabled', true)
                ->where('end_time', '>=', appNow())
                ->exists();
    }
}
