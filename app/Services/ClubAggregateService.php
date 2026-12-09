<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Enums\ClubMemberStatus;
use App\Models\Event;
use App\Models\EventConfiguration;
use Illuminate\Support\Facades\Cache;

/**
 * The club's aggregate score for ARRL Field Day: the club site's entries
 * plus every approved member's home entry, each scored on its own and added
 * up the way ARRL does. Kept apart from the site score everywhere it shows.
 */
class ClubAggregateService
{
    /**
     * Seconds a computed total is reused. Scoring every entry is too much
     * work to repeat on every page view of a small server.
     */
    public const CACHE_SECONDS = 30;

    /**
     * ARRL lists a club's aggregate score only with this many entries or more.
     */
    public const ARRL_MINIMUM_ENTRIES = 3;

    /**
     * Rows for the club site's callsigns and each approved home entry, and
     * their total. Null when the event takes no home entries.
     *
     * @return array{club_name: ?string, total: int, entry_count: int, home_count: int, listed_by_arrl: bool, rows: list<array{event_id: int, callsign: string, entry_class: string, section: ?string, qsos: int, score: int, is_home: bool}>}|null
     */
    public function forClub(Event $event): ?array
    {
        $club = $event->isHomeEntry() ? $event->clubEvent : $event->siteEvent();

        if ($club === null || ! $club->aggregate_enabled) {
            return null;
        }

        return Cache::remember(self::cacheKey($club->id), self::CACHE_SECONDS, fn (): array => $this->compute($club));
    }

    public static function forget(int $clubEventId): void
    {
        Cache::forget(self::cacheKey($clubEventId));
    }

    /**
     * @return array{club_name: ?string, total: int, entry_count: int, home_count: int, listed_by_arrl: bool, rows: list<array{event_id: int, callsign: string, entry_class: string, section: ?string, qsos: int, score: int, is_home: bool}>}
     */
    private function compute(Event $club): array
    {
        $siteEvents = $club->siblingEvents();
        $homeEntries = $club->homeEntries()
            ->whereHas('eventConfiguration', fn ($query) => $query->where('club_status', ClubMemberStatus::Approved))
            ->with('eventConfiguration')
            ->get();

        $rows = [];

        foreach ([...$siteEvents, ...$homeEntries] as $entry) {
            $configuration = $entry->eventConfiguration;

            if ($configuration === null) {
                continue;
            }

            $configuration->loadMissing(['operatingClass', 'section']);
            $rows[] = $this->row($entry, $configuration);
        }

        usort($rows, fn (array $a, array $b): int => [$a['is_home'], -$a['score']] <=> [$b['is_home'], -$b['score']]);

        return [
            'club_name' => $club->eventConfiguration?->club_name,
            'total' => array_sum(array_column($rows, 'score')),
            'entry_count' => count($rows),
            'home_count' => $homeEntries->count(),
            'listed_by_arrl' => count($rows) >= self::ARRL_MINIMUM_ENTRIES,
            'rows' => $rows,
        ];
    }

    /**
     * @return array{event_id: int, callsign: string, entry_class: string, section: ?string, qsos: int, score: int, is_home: bool}
     */
    private function row(Event $entry, EventConfiguration $configuration): array
    {
        return [
            'event_id' => $entry->id,
            'callsign' => $configuration->callsign,
            'entry_class' => $configuration->transmitter_count.($configuration->operatingClass?->code ?? ''),
            'section' => $configuration->section?->code,
            'qsos' => $configuration->contacts()->where('is_duplicate', false)->count(),
            'score' => app(ScoreCache::class)->forConfiguration($configuration)->total(),
            'is_home' => $entry->isHomeEntry(),
        ];
    }

    private static function cacheKey(int $clubEventId): string
    {
        return "club-aggregate.{$clubEventId}";
    }
}
