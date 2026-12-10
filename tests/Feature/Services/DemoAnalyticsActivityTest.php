<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Http\Middleware\DemoAnalyticsMiddleware;
use App\Models\DemoEvent;
use App\Models\DemoParticipant;
use App\Models\DemoSession;
use App\Services\DemoAnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Config;

uses(RefreshDatabase::class);

beforeEach(function () {
    Config::set('demo.enabled', true);
    Config::set('demo.analytics_excluded_call_signs', []);
    Config::set('demo.analytics_excluded_visitors', []);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function activitySession(array $attributes = []): DemoSession
{
    return DemoSession::create([
        'session_uuid' => fake()->uuid(),
        'role' => 'operator',
        'event_type' => 'FD',
        'visitor_hash' => hash('sha256', fake()->ipv4()),
        'user_agent' => 'Test',
        'device_type' => 'desktop',
        'provisioned_at' => now()->subHours(6),
        'last_seen_at' => now(),
        'expires_at' => now()->addHours(18),
        ...$attributes,
    ]);
}

function activityEvent(DemoSession $session, string $type, ?string $routeName, int $minutesAfterStart): DemoEvent
{
    return DemoEvent::create([
        'demo_session_id' => $session->id,
        'type' => $type,
        'name' => $routeName ?? 'contact.logged',
        'route_name' => $routeName,
        'created_at' => $session->provisioned_at->copy()->addMinutes($minutesAfterStart),
    ]);
}

function trackRequest(DemoSession $session, string $path, ?string $routeName, array $headers = []): void
{
    $request = Request::create($path, 'POST', server: collect($headers)->mapWithKeys(fn ($v, $k) => ['HTTP_'.strtoupper(str_replace('-', '_', $k)) => $v])->all());
    $request->cookies->set('demo_session', $session->session_uuid.'|1');

    if ($routeName !== null) {
        $route = (new Route('POST', ltrim($path, '/'), fn () => null))->name($routeName);
        $request->setRouteResolver(fn () => $route);
    }

    app(DemoAnalyticsMiddleware::class)->handle($request, fn () => response('ok'));
}

describe('tracking', function () {
    it('ignores Echo channel sign-ins entirely', function () {
        $session = activitySession(['last_seen_at' => now()->subHour()]);

        trackRequest($session, '/broadcasting/auth', 'generated::abc123');

        $session->refresh();
        expect(DemoEvent::count())->toBe(0)
            ->and($session->total_page_views)->toBe(0)
            ->and($session->last_seen_at->isBefore(now()->subMinutes(59)))->toBeTrue();
    });

    it('keeps the sandbox active on Livewire updates without counting a page view', function () {
        $session = activitySession(['last_seen_at' => now()->subHour()]);

        trackRequest($session, '/livewire-abc/update', 'default-livewire.update', ['X-Livewire' => '1']);

        $session->refresh();
        expect(DemoEvent::count())->toBe(0)
            ->and($session->total_page_views)->toBe(0)
            ->and($session->last_seen_at->isAfter(now()->subMinute()))->toBeTrue();
    });

    it('does not count unnamed routes as page views', function () {
        $session = activitySession();

        trackRequest($session, '/some/closure', 'generated::xyz');

        expect(DemoEvent::count())->toBe(0)
            ->and($session->refresh()->total_page_views)->toBe(0);
    });
});

describe('figures', function () {
    it('measures duration to the last real activity, not the last Echo sign-in', function () {
        $session = activitySession();
        activityEvent($session, 'page_view', 'dashboard', 0);
        activityEvent($session, 'client', 'dashboard', 3);
        activityEvent($session, 'page_view', 'generated::abc123', 300);
        activityEvent($session, 'page_view', 'default-livewire.update', 300);

        $loaded = DemoSession::withActivity()->find($session->id);

        expect(DemoAnalyticsService::durationMinutes($loaded))->toEqual(3.0)
            ->and(DemoAnalyticsService::durationMinutes($session->fresh()))->toEqual(3.0)
            ->and($loaded->pageViewCount())->toBe(1)
            ->and($session->fresh()->pageViewCount())->toBe(1);
    });

    it('gives a session with no activity no duration', function () {
        $session = activitySession();

        expect(DemoAnalyticsService::durationMinutes(DemoSession::withActivity()->find($session->id)))->toEqual(0.0);
    });

    it('counts bounces and the funnel from real page views', function () {
        $session = activitySession();
        activityEvent($session, 'page_view', 'dashboard', 0);
        foreach (range(1, 5) as $minute) {
            activityEvent($session, 'page_view', 'generated::abc123', $minute);
        }

        $report = app(DemoAnalyticsService::class)->report('7d');

        expect($report['overview']['bounce_rate'])->toEqual(100.0)
            ->and($report['session_funnel'][3]['count'])->toBe(0)
            ->and($report['recent_sessions'][0]['total_page_views'])->toBe(1);
    });

    it('leaves Echo sign-ins out of a session timeline', function () {
        $session = activitySession();
        activityEvent($session, 'page_view', 'dashboard', 0);
        activityEvent($session, 'page_view', 'generated::abc123', 1);

        expect(app(DemoAnalyticsService::class)->sessionTimeline($session->load('events')))->toHaveCount(1);
    });
});

describe('own traffic', function () {
    it('leaves out every session from an address that signed in with an excluded call sign', function () {
        $hash = hash('sha256', 'owner');
        $named = activitySession(['visitor_hash' => $hash]);
        activitySession(['visitor_hash' => $hash]);
        $visitor = activitySession();
        DemoParticipant::record($named, ['role' => 'operator', 'call_sign' => 'K3CPK'], false);
        DemoParticipant::record($visitor, ['role' => 'operator', 'call_sign' => 'W1AW'], false);

        Config::set('demo.analytics_excluded_call_signs', ['k3cpk']);

        $sessions = app(DemoAnalyticsService::class)->sessionsInRange('7d');

        expect($sessions->pluck('id')->all())->toBe([$visitor->id]);
    });

    it('leaves out excluded visitor ids', function () {
        $owner = activitySession();
        $visitor = activitySession();

        Config::set('demo.analytics_excluded_visitors', [strtoupper($owner->visitor_id)]);

        expect(app(DemoAnalyticsService::class)->sessionsInRange('7d')->pluck('id')->all())->toBe([$visitor->id]);
    });
});

describe('country', function () {
    it('reads the country Cloudflare sends', function (?string $header, ?string $expected) {
        $request = Request::create('/demo/provision', 'POST');

        if ($header !== null) {
            $request->headers->set('CF-IPCountry', $header);
        }

        expect(DemoSession::countryFromRequest($request))->toBe($expected);
    })->with([
        'country' => ['us', 'US'],
        'unknown' => ['XX', null],
        'tor' => ['T1', null],
        'garbage' => ['nope', null],
        'missing' => [null, null],
    ]);
});
