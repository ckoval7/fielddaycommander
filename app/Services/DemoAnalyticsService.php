<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Models\DemoEvent;
use App\Models\DemoParticipant;
use App\Models\DemoSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds the demo analytics figures shared by the signed dashboard, its JSON
 * API and the analytics MCP server. Reads only the central analytics tables.
 */
class DemoAnalyticsService
{
    /**
     * Date ranges the dashboard and API can show, with their labels.
     *
     * @var array<string, string>
     */
    public const RANGES = [
        'today' => 'Today',
        '7d' => '7 Days',
        '30d' => '30 Days',
        '90d' => '90 Days',
        'all' => 'All time',
    ];

    public const DEFAULT_RANGE = '7d';

    /**
     * Display names for the event types a visitor can pick on the landing page.
     *
     * @var array<string, string>
     */
    public const EVENT_TYPES = [
        'FD' => 'ARRL Field Day',
        'WFD' => 'Winter Field Day',
    ];

    /**
     * Route names that are framework plumbing rather than pages a visitor saw.
     *
     * @var array<int, string>
     */
    public const PLUMBING_ROUTES = ['default-livewire.update'];

    /**
     * Prefix Laravel gives unnamed routes when routes are cached, such as
     * Echo's /broadcasting/auth. They are never pages a visitor saw.
     */
    public const GENERATED_ROUTE_PREFIX = 'generated::';

    /**
     * Time-on-page readings at or below this many seconds are left out of the
     * averages. Older tracker builds sent a stray 1-second reading for most
     * pages, and a page left within a second wasn't really viewed anyway.
     */
    public const MIN_TIME_ON_PAGE_SECONDS = 1;

    public static function isPlumbingRoute(?string $routeName): bool
    {
        return $routeName !== null
            && (in_array($routeName, self::PLUMBING_ROUTES, true) || str_starts_with($routeName, self::GENERATED_ROUTE_PREFIX));
    }

    public function resolveRange(?string $range): string
    {
        return array_key_exists((string) $range, self::RANGES) ? $range : self::DEFAULT_RANGE;
    }

    public function startDateForRange(string $range): ?Carbon
    {
        return match ($range) {
            'all' => null,
            'today' => now()->startOfDay(),
            '30d' => now()->subDays(30)->startOfDay(),
            '90d' => now()->subDays(90)->startOfDay(),
            default => now()->subDays(7)->startOfDay(),
        };
    }

    /**
     * Sessions provisioned within the range, newest first.
     *
     * @return Collection<int, DemoSession>
     */
    public function sessionsInRange(string $range): Collection
    {
        $startDate = $this->startDateForRange($range);

        return DemoSession::query()
            ->withActivity()
            ->excludingOwnTraffic()
            ->when($startDate, fn ($query) => $query->where('provisioned_at', '>=', $startDate))
            ->orderByDesc('provisioned_at')
            ->get();
    }

    /**
     * The full report the JSON API returns, ready to encode.
     *
     * @return array<string, mixed>
     */
    public function report(string $range): array
    {
        $sessions = $this->sessionsInRange($range);
        $sessionIds = $sessions->pluck('id');

        return [
            'range' => $range,
            'generated_at' => now()->toIso8601String(),
            'overview' => $this->overview($sessions),
            'role_distribution' => $this->roleDistribution($sessions),
            'event_type_distribution' => $this->eventTypeDistribution($sessions),
            'session_funnel' => $this->sessionFunnel($sessions, $sessionIds),
            'page_popularity' => $this->pagePopularity($sessionIds),
            'feature_engagement' => $this->featureEngagement($sessionIds),
            'time_on_page' => $this->timeOnPage($sessionIds),
            'repeat_visitors' => $this->repeatVisitors($sessions),
            'recent_sessions' => $sessions->take(25)->map(fn (DemoSession $s) => $this->sessionSummary($s))->values(),
            'participants' => $this->participants($sessionIds)->map(fn (DemoParticipant $participant) => [
                'visitor_id' => $participant->demoSession->visitor_id,
                ...$this->participantData($participant),
            ]),
        ];
    }

    /**
     * One session's headline figures.
     *
     * @return array<string, mixed>
     */
    public function sessionSummary(DemoSession $session): array
    {
        return [
            'session_id' => $session->id,
            'visitor_id' => $session->visitor_id,
            'role' => $session->role,
            'event_type' => $session->event_type,
            'total_page_views' => $session->pageViewCount(),
            'total_actions' => $session->total_actions,
            'participant_count' => $session->participant_count,
            'was_reset' => $session->was_reset,
            'duration_minutes' => round(self::durationMinutes($session), 1),
            'device_type' => $session->device_type,
            'referrer' => $session->referrer,
            'ip_country' => $session->ip_country,
            'provisioned_at' => $session->provisioned_at->toIso8601String(),
            'last_seen_at' => $session->last_seen_at->toIso8601String(),
            'last_active_at' => $session->lastActiveAt()->toIso8601String(),
        ];
    }

    /**
     * A session's events in order, without Livewire updates or Echo sign-ins.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function sessionTimeline(DemoSession $session): Collection
    {
        return $session->events
            ->reject(fn (DemoEvent $event) => self::isPlumbingRoute($event->route_name))
            ->values()
            ->map(fn (DemoEvent $event) => [
                'type' => $event->type,
                'name' => $event->name,
                'route_name' => $event->route_name,
                'friendly_name' => self::friendlyPageName($event->route_name),
                'metadata' => $event->metadata,
                'created_at' => $event->created_at->toIso8601String(),
                'seconds_from_start' => (int) $session->provisioned_at->diffInSeconds($event->created_at),
            ]);
    }

    /**
     * Everyone who signed into the given sessions, newest first.
     *
     * @param  Collection<int, int>  $sessionIds
     * @return Collection<int, DemoParticipant>
     */
    public function participants(Collection $sessionIds): Collection
    {
        return DemoParticipant::with('demoSession')
            ->whereIn('demo_session_id', $sessionIds)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return array{name: string|null, call_sign: string|null, role: string, via_invite: bool, joined_at: string}
     */
    public function participantData(DemoParticipant $participant): array
    {
        return [
            'name' => $participant->displayName(),
            'call_sign' => $participant->call_sign,
            'role' => $participant->role,
            'via_invite' => $participant->via_invite,
            'joined_at' => $participant->created_at->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<int, DemoSession>  $sessions
     * @return array{total_sessions: int, unique_visitors: int, repeat_visitor_rate: float, avg_duration_minutes: float, bounce_rate: float}
     */
    public function overview(Collection $sessions): array
    {
        $total = $sessions->count();
        $uniqueVisitors = $sessions->unique('visitor_hash')->count();

        $repeatVisitorRate = 0.0;
        if ($uniqueVisitors > 0) {
            $repeatCount = $sessions->groupBy('visitor_hash')
                ->filter(fn ($group) => $group->count() > 1)
                ->count();
            $repeatVisitorRate = round(($repeatCount / $uniqueVisitors) * 100, 1);
        }

        $avgDuration = 0.0;
        if ($total > 0) {
            $totalMinutes = $sessions->sum(fn (DemoSession $s) => self::durationMinutes($s));
            $avgDuration = round($totalMinutes / $total, 1);
        }

        $bounceRate = 0.0;
        if ($total > 0) {
            $bounces = $sessions->filter(fn (DemoSession $s) => $s->pageViewCount() <= 2)->count();
            $bounceRate = round(($bounces / $total) * 100, 1);
        }

        return [
            'total_sessions' => $total,
            'unique_visitors' => $uniqueVisitors,
            'repeat_visitor_rate' => $repeatVisitorRate,
            'avg_duration_minutes' => $avgDuration,
            'bounce_rate' => $bounceRate,
        ];
    }

    /**
     * @param  Collection<int, DemoSession>  $sessions
     * @return array{labels: array<int, string>, data: array<int, int>}
     */
    public function roleDistribution(Collection $sessions): array
    {
        $counts = $sessions->groupBy('role')->map->count()->sortDesc();

        return [
            'labels' => $counts->keys()->map(fn ($r) => ucwords(str_replace('_', ' ', $r)))->values()->toArray(),
            'data' => $counts->values()->toArray(),
        ];
    }

    /**
     * @param  Collection<int, DemoSession>  $sessions
     * @return array{labels: array<int, string>, data: array<int, int>}
     */
    public function eventTypeDistribution(Collection $sessions): array
    {
        $counts = $sessions->groupBy('event_type')->map->count()->sortDesc();

        return [
            'labels' => $counts->keys()->map(fn ($code) => self::EVENT_TYPES[$code] ?? $code)->values()->toArray(),
            'data' => $counts->values()->toArray(),
        ];
    }

    /**
     * @param  Collection<int, DemoSession>  $sessions
     * @param  Collection<int, int>  $sessionIds
     * @return array<int, array{label: string, count: int, pct: float|int}>
     */
    public function sessionFunnel(Collection $sessions, Collection $sessionIds): array
    {
        $total = $sessions->count();
        if ($total === 0) {
            return [];
        }

        $viewedDashboard = DemoEvent::whereIn('demo_session_id', $sessionIds)
            ->where('type', 'page_view')
            ->where(function ($q) {
                $q->where('route_name', 'like', '%dashboard%')
                    ->orWhere('route_name', 'like', '%home%');
            })
            ->distinct('demo_session_id')
            ->count('demo_session_id');

        $loggedContact = DemoEvent::whereIn('demo_session_id', $sessionIds)
            ->where('name', 'contact.logged')
            ->distinct('demo_session_id')
            ->count('demo_session_id');

        $explored3Pages = $sessions->filter(fn (DemoSession $s) => $s->pageViewCount() >= 3)->count();

        $active10Min = $sessions->filter(fn (DemoSession $s) => self::durationMinutes($s) >= 10)->count();

        return [
            ['label' => 'Provisioned', 'count' => $total, 'pct' => 100],
            ['label' => 'Viewed Dashboard', 'count' => $viewedDashboard, 'pct' => round(($viewedDashboard / $total) * 100, 1)],
            ['label' => 'Logged a Contact', 'count' => $loggedContact, 'pct' => round(($loggedContact / $total) * 100, 1)],
            ['label' => 'Explored 3+ Pages', 'count' => $explored3Pages, 'pct' => round(($explored3Pages / $total) * 100, 1)],
            ['label' => 'Active 10+ Min', 'count' => $active10Min, 'pct' => round(($active10Min / $total) * 100, 1)],
        ];
    }

    /**
     * @param  Collection<int, int>  $sessionIds
     */
    public function pagePopularity(Collection $sessionIds): Collection
    {
        return DemoEvent::whereIn('demo_session_id', $sessionIds)
            ->realPageViews()
            ->whereNotNull('route_name')
            ->selectRaw('route_name, COUNT(*) as views, COUNT(DISTINCT demo_session_id) as unique_sessions')
            ->groupBy('route_name')
            ->orderByDesc('views')
            ->limit(20)
            ->get()
            ->each(fn ($page) => $page->friendly_name = self::friendlyPageName($page->route_name));
    }

    /**
     * @param  Collection<int, int>  $sessionIds
     */
    public function featureEngagement(Collection $sessionIds): Collection
    {
        return DemoEvent::whereIn('demo_session_id', $sessionIds)
            ->where('type', 'action')
            ->selectRaw('name, COUNT(*) as count, COUNT(DISTINCT demo_session_id) as unique_sessions')
            ->groupBy('name')
            ->orderByDesc('count')
            ->get();
    }

    /**
     * Average time on page, from the client beacon. Needs MySQL JSON functions.
     *
     * @param  Collection<int, int>  $sessionIds
     */
    public function timeOnPage(Collection $sessionIds): Collection
    {
        $driver = DemoEvent::query()->getConnection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return collect();
        }

        return DemoEvent::whereIn('demo_session_id', $sessionIds)
            ->where('type', 'client')
            ->where('name', 'time_on_page')
            ->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.seconds')) AS UNSIGNED) > ?", [self::MIN_TIME_ON_PAGE_SECONDS])
            ->selectRaw("route_name, JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.page')) as page, AVG(JSON_EXTRACT(metadata, '$.seconds')) as avg_seconds, COUNT(*) as views")
            ->groupByRaw("route_name, JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.page'))")
            ->orderByDesc('avg_seconds')
            ->limit(10)
            ->get()
            ->each(fn ($page) => $page->friendly_name = self::friendlyPageName($page->route_name));
    }

    /**
     * @param  Collection<int, DemoSession>  $sessions
     */
    public function repeatVisitors(Collection $sessions): Collection
    {
        return $sessions
            ->groupBy('visitor_hash')
            ->filter(fn ($group) => $group->count() > 1)
            ->map(fn ($group) => [
                'visitor_id' => substr($group->first()->visitor_hash, 0, 8),
                'sessions_count' => $group->count(),
                'roles_tried' => $group->pluck('role')->unique()->values()->toArray(),
                'event_types_tried' => $group->pluck('event_type')->unique()->values()->toArray(),
                'first_visit' => $group->min('provisioned_at')->toIso8601String(),
                'last_visit' => $group->max('provisioned_at')->toIso8601String(),
                'device_type' => $group->first()->device_type,
            ])
            ->sortByDesc('sessions_count')
            ->values();
    }

    /**
     * Minutes from provisioning to the visitor's last page, action or
     * time-on-page reading. Idle tabs and Echo reconnects don't extend it.
     */
    public static function durationMinutes(DemoSession $session): float
    {
        return $session->provisioned_at->diffInMinutes($session->lastActiveAt(), true);
    }

    public static function friendlyPageName(?string $routeName): string
    {
        if (! $routeName) {
            return '(unknown)';
        }

        $map = [
            'dashboard' => 'Dashboard',
            'dashboard.alt' => 'Dashboard',
            'dashboard.tv' => 'TV Dashboard',
            'public.landing' => 'Public Landing',
            'profile' => 'Profile',
            'logging.station-select' => 'Station Select',
            'logging.session' => 'Logging Session',
            'logging.contacts.store' => 'Contact Sync',
            'logging.transcribe.select' => 'Transcribe Select',
            'logging.transcribe.session' => 'Transcribe Session',
            'logbook.index' => 'Logbook',
            'logbook.export' => 'Logbook Export',
            'section-map' => 'Section Map',
            'scoring.index' => 'Scoring',
            'guestbook.index' => 'Guestbook',
            'gallery.index' => 'Gallery',
            'gallery.show' => 'Gallery Album',
            'gallery.upload' => 'Gallery Upload',
            'bonuses.index' => 'Bonuses',
            'stations.index' => 'Stations',
            'stations.create' => 'Create Station',
            'stations.edit' => 'Edit Station',
            'equipment.index' => 'My Equipment',
            'equipment.create' => 'Add Equipment',
            'equipment.edit' => 'Edit Equipment',
            'equipment.all' => 'All Equipment',
            'equipment.club' => 'Club Equipment',
            'events.index' => 'Events',
            'events.create' => 'Create Event',
            'events.edit' => 'Edit Event',
            'events.clone' => 'Clone Event',
            'events.show' => 'Event Dashboard',
            'events.equipment.dashboard' => 'Equipment Dashboard',
            'events.guestbook' => 'Guestbook Manager',
            'events.messages.index' => 'Message Traffic',
            'events.messages.create' => 'Create Message',
            'events.messages.edit' => 'Edit Message',
            'events.messages.print-all' => 'Print All Messages',
            'events.w1aw-bulletin' => 'W1AW Bulletin',
            'schedule.index' => 'Schedule',
            'schedule.my-shifts' => 'My Shifts',
            'schedule.manage' => 'Manage Schedule',
            'site-safety.index' => 'Site Safety',
            'site-safety.manage' => 'Manage Safety Checklist',
            'reports.index' => 'Reports',
            'reports.cabrillo' => 'Cabrillo Export',
            'reports.submission-sheet' => 'Submission Sheet',
            'settings.index' => 'Settings',
            'users.index' => 'User Management',
            'admin.audit-logs' => 'Audit Logs',
            'admin.developer' => 'Developer Tools',
            'demo.landing' => 'Demo Landing',
        ];

        return $map[$routeName] ?? str_replace(['.', '-'], ' ', Str::title($routeName));
    }
}
