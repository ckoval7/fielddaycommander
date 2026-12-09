<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Models\EventConfiguration;
use App\Scoring\Dto\ScoreSnapshot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * One score per configuration, worked out once and shared by every widget,
 * My Field Day and the Scoring page for a few seconds.
 *
 * A contact logged, edited or deleted (or a bonus, station or event setting
 * saved) clears it, and moves the event's data version on so the dashboard
 * widgets drop their cached data too. Exports and the submission sheet still
 * work the score out fresh.
 */
class ScoreCache
{
    /**
     * Seconds a score is kept. Short, because something that changes the
     * score without clearing it (a user marked as youth) should still show
     * soon.
     */
    public const TTL_SECONDS = 10;

    public function forConfiguration(EventConfiguration $config): ScoreSnapshot
    {
        $data = Cache::remember(
            self::snapshotKey($config->id),
            self::TTL_SECONDS,
            fn (): array => ScoreSnapshot::compute($config)->toArray(),
        );

        return ScoreSnapshot::fromArray($data);
    }

    /**
     * Clear a configuration's score and move its event's data version on, now
     * and again once the surrounding transaction commits, so a reader that
     * cached the old score before the commit doesn't keep it.
     */
    public static function forget(?int $eventConfigurationId, ?int $eventId = null): void
    {
        if ($eventConfigurationId === null) {
            return;
        }

        $eventId ??= EventConfiguration::query()->whereKey($eventConfigurationId)->value('event_id');

        $clear = function () use ($eventConfigurationId, $eventId): void {
            Cache::forget(self::snapshotKey($eventConfigurationId));

            if ($eventId !== null) {
                Cache::forever(self::versionKey((int) $eventId), hrtime(true));
            }
        };

        $clear();
        DB::afterCommit($clear);
    }

    /**
     * A value that changes whenever the event's contacts or score change,
     * for cache keys that should be dropped at the same moment.
     */
    public static function dataVersion(?int $eventId): string
    {
        if ($eventId === null) {
            return '0';
        }

        return (string) Cache::get(self::versionKey($eventId), '0');
    }

    private static function snapshotKey(int $eventConfigurationId): string
    {
        return "event-configuration:{$eventConfigurationId}:score";
    }

    private static function versionKey(int $eventId): string
    {
        return "event:{$eventId}:data-version";
    }
}
