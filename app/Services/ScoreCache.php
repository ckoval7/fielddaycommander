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
 * A contact logged, edited or deleted (or a bonus, station, configuration or
 * event saved) moves the event's data version on. The score is cached under
 * that version, as are the dashboard widgets, so all of them drop together.
 * Exports and the submission sheet still work the score out fresh.
 */
class ScoreCache
{
    /**
     * Seconds a score is kept. Short, because something that changes the
     * score without clearing it (a user marked as youth) should still show
     * soon.
     */
    public const TTL_SECONDS = 10;

    /**
     * The version is read before the score is worked out, so a score that was
     * being worked out when a contact was saved is stored under the old
     * version, which nothing reads any more.
     */
    public function forConfiguration(EventConfiguration $config): ScoreSnapshot
    {
        $version = self::dataVersion($config->event_id);

        $data = Cache::remember(
            self::snapshotKey($config->id, $version),
            self::TTL_SECONDS,
            fn (): array => ScoreSnapshot::compute($config)->toArray(),
        );

        return ScoreSnapshot::fromArray($data);
    }

    /**
     * Drop a configuration's score by moving its event's data version on.
     */
    public static function forget(?int $eventConfigurationId, ?int $eventId = null): void
    {
        if ($eventConfigurationId === null) {
            return;
        }

        self::forgetEvent($eventId ?? self::eventIdFor($eventConfigurationId));
    }

    /**
     * Move an event's data version on, dropping the score of every entry in
     * it and the dashboard widgets' data, now and again once the surrounding
     * transaction commits, so a reader that cached the old score before the
     * commit doesn't keep it.
     */
    public static function forgetEvent(?int $eventId): void
    {
        if ($eventId === null) {
            return;
        }

        $bump = fn () => Cache::forever(self::versionKey($eventId), hrtime(true));

        $bump();
        DB::afterCommit($bump);
    }

    /**
     * Remember which event a configuration belongs to, after it is saved.
     */
    public static function rememberEventId(EventConfiguration $config): void
    {
        Cache::forever(self::eventIdKey($config->id), $config->event_id);
    }

    /**
     * The event a configuration belongs to, cached so saving a contact
     * doesn't look it up every time.
     */
    private static function eventIdFor(int $eventConfigurationId): ?int
    {
        $eventId = Cache::rememberForever(
            self::eventIdKey($eventConfigurationId),
            fn (): mixed => EventConfiguration::query()->whereKey($eventConfigurationId)->value('event_id'),
        );

        return $eventId === null ? null : (int) $eventId;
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

    private static function snapshotKey(int $eventConfigurationId, string $version): string
    {
        return "event-configuration:{$eventConfigurationId}:score:{$version}";
    }

    private static function eventIdKey(int $eventConfigurationId): string
    {
        return "event-configuration:{$eventConfigurationId}:event-id";
    }

    private static function versionKey(int $eventId): string
    {
        return "event:{$eventId}:data-version";
    }
}
