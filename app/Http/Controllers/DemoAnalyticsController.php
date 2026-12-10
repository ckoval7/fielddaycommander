<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Http\Controllers;

use App\Models\DemoEvent;
use App\Models\DemoParticipant;
use App\Models\DemoSession;
use App\Services\DemoAnalyticsService;
use App\Support\DemoCookie;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;

class DemoAnalyticsController extends Controller
{
    /**
     * Date ranges the dashboard and API can show, with their labels.
     *
     * @var array<string, string>
     */
    public const RANGES = DemoAnalyticsService::RANGES;

    /**
     * Display names for the event types a visitor can pick on the landing page.
     *
     * @var array<string, string>
     */
    public const EVENT_TYPES = DemoAnalyticsService::EVENT_TYPES;

    public function __construct(private readonly DemoAnalyticsService $analytics) {}

    /**
     * How often, at most, a heartbeat writes last_seen_at.
     */
    private const HEARTBEAT_WRITE_SECONDS = 60;

    /**
     * Mark the visitor's sandbox as in use while one of its tabs is on screen.
     *
     * Reading a page without clicking sends no other requests, so without
     * this a visitor could look idle and lose their sandbox to cleanup or to
     * a newcomer while still using it. The page only sends heartbeats while
     * it is visible; a hidden, frozen or closed tab sends none. Touches only
     * the central demo_sessions row, never the visitor's database.
     */
    public function heartbeat(Request $request): Response
    {
        abort_unless(config('demo.enabled'), 404);

        $uuid = DemoCookie::fromRequest($request)?->uuid;

        if ($uuid !== null) {
            DemoSession::query()
                ->where('session_uuid', $uuid)
                ->where('expires_at', '>', now())
                ->where('last_seen_at', '<', now()->subSeconds(self::HEARTBEAT_WRITE_SECONDS))
                ->update(['last_seen_at' => now()]);
        }

        return response()->noContent();
    }

    public function beacon(Request $request): Response
    {
        abort_unless(config('demo.enabled'), 404);

        $uuid = DemoCookie::fromRequest($request)?->uuid;

        if ($uuid === null) {
            return response('', 302, ['Location' => route('demo.landing')]);
        }

        $validated = $request->validate([
            'page' => 'required|string|max:500',
            'seconds' => 'required|integer|min:0|max:86400',
            'route' => 'nullable|string|max:100',
        ]);

        $session = DemoSession::where('session_uuid', $uuid)->first();

        if (! $session) {
            return response()->noContent();
        }

        DemoEvent::create([
            'demo_session_id' => $session->id,
            'type' => 'client',
            'name' => 'time_on_page',
            'route_name' => $validated['route'] ?? null,
            'metadata' => [
                'seconds' => $validated['seconds'],
                'page' => $validated['page'],
            ],
        ]);

        return response()->noContent();
    }

    public function dashboard(Request $request): View
    {
        abort_unless(config('demo.enabled'), 404);

        $range = $this->analytics->resolveRange($request->query('range'));
        $sessions = $this->analytics->sessionsInRange($range);
        $sessionIds = $sessions->pluck('id');

        $rangeLinks = [];
        foreach (array_keys(self::RANGES) as $r) {
            $rangeLinks[$r] = URL::temporarySignedRoute(
                'demo.analytics.dashboard',
                now()->addHours(24),
                ['range' => $r]
            );
        }

        $sessionsWithUrls = $sessions->map(function (DemoSession $session) {
            $session->events_url = URL::temporarySignedRoute(
                'demo.analytics.session-events',
                now()->addHours(24),
                ['session' => $session->id]
            );

            return $session;
        });

        return view('demo.analytics', [
            'range' => $range,
            'ranges' => self::RANGES,
            'rangeLinks' => $rangeLinks,
            'overview' => $this->analytics->overview($sessions),
            'roleDistribution' => $this->analytics->roleDistribution($sessions),
            'eventTypeDistribution' => $this->analytics->eventTypeDistribution($sessions),
            'sessionFunnel' => $this->analytics->sessionFunnel($sessions, $sessionIds),
            'pagePopularity' => $this->analytics->pagePopularity($sessionIds),
            'featureEngagement' => $this->analytics->featureEngagement($sessionIds),
            'timeOnPage' => $this->analytics->timeOnPage($sessionIds),
            'repeatVisitors' => $this->analytics->repeatVisitors($sessions),
            'recentSessions' => $sessions->take(25),
            'allSessions' => $sessionsWithUrls,
            'participants' => $this->analytics->participants($sessionIds),
        ]);
    }

    public function sessionEvents(Request $request, DemoSession $session): JsonResponse
    {
        abort_unless(config('demo.enabled'), 404);

        return response()->json([
            'session' => [
                'visitor_id' => $session->visitor_id,
                'role' => $session->role,
                'event_type' => $session->event_type,
                'device_type' => $session->device_type,
                'provisioned_at' => $session->provisioned_at->toIso8601String(),
                'last_seen_at' => $session->last_seen_at->toIso8601String(),
                'last_active_at' => $session->lastActiveAt()->toIso8601String(),
                'total_page_views' => $session->pageViewCount(),
                'total_actions' => $session->total_actions,
            ],
            'participants' => $session->participants->map(fn (DemoParticipant $participant) => $this->analytics->participantData($participant)),
            'events' => $this->analytics->sessionTimeline($session),
        ]);
    }

    public function api(Request $request): JsonResponse
    {
        abort_unless(config('demo.enabled'), 404);

        return response()->json($this->analytics->report($this->analytics->resolveRange($request->query('range'))));
    }
}
