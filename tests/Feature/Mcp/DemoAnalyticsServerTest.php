<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Mcp\Servers\DemoAnalyticsServer;
use App\Mcp\Tools\DemoAnalytics\GetAnalyticsReport;
use App\Mcp\Tools\DemoAnalytics\GetSessionTimeline;
use App\Mcp\Tools\DemoAnalytics\ListSessions;
use App\Mcp\Tools\DemoAnalytics\QueryEvents;
use App\Models\DemoEvent;
use App\Models\DemoParticipant;
use App\Models\DemoSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;

uses(RefreshDatabase::class);

const MCP_TOKEN = 'test-token-0123456789abcdef0123456789abcdef';

/**
 * @param  array<string, mixed>  $attributes
 */
function makeDemoSession(array $attributes = []): DemoSession
{
    return DemoSession::create([
        'session_uuid' => fake()->uuid(),
        'role' => 'operator',
        'event_type' => 'FD',
        'visitor_hash' => hash('sha256', fake()->ipv4()),
        'user_agent' => 'Test',
        'device_type' => 'desktop',
        'provisioned_at' => now()->subMinutes(15),
        'last_seen_at' => now(),
        'expires_at' => now()->addHours(24),
        ...$attributes,
    ]);
}

/**
 * @return array<string, mixed>
 */
function mcpInitialize(): array
{
    return [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => [],
            'clientInfo' => ['name' => 'test', 'version' => '1.0'],
        ],
    ];
}

beforeEach(function () {
    Config::set('demo.enabled', true);
    Config::set('demo.analytics_mcp_token', MCP_TOKEN);
});

describe('endpoint', function () {
    it('answers an initialize request with a valid token', function () {
        $this->withToken(MCP_TOKEN)
            ->postJson('/mcp/demo-analytics', mcpInitialize(), ['Accept' => 'application/json, text/event-stream'])
            ->assertOk()
            ->assertJsonPath('result.serverInfo.name', 'Field Day Commander Demo Analytics');
    });

    it('rejects a missing or wrong token', function (?string $token) {
        $request = $token === null ? $this : $this->withToken($token);

        $request->postJson('/mcp/demo-analytics', mcpInitialize())
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", error="invalid_token"');
    })->with([
        'missing' => [null],
        'wrong' => ['wrong-token-0123456789abcdef0123456789abcdef'],
    ]);

    it('does not exist when no usable token is configured', function (?string $configured) {
        Config::set('demo.analytics_mcp_token', $configured);

        $this->withToken((string) $configured)
            ->postJson('/mcp/demo-analytics', mcpInitialize())
            ->assertNotFound();
    })->with([
        'unset' => [null],
        'too short' => ['short'],
    ]);

    it('does not exist when demo mode is off', function () {
        Config::set('demo.enabled', false);

        $this->withToken(MCP_TOKEN)
            ->postJson('/mcp/demo-analytics', mcpInitialize())
            ->assertNotFound();
    });

    it('does not record its own requests as demo page views', function () {
        $session = makeDemoSession();

        $this->withToken(MCP_TOKEN)
            ->withCookie('demo_session', $session->session_uuid.'|1')
            ->postJson('/mcp/demo-analytics', mcpInitialize(), ['Accept' => 'application/json, text/event-stream'])
            ->assertOk();

        expect(DemoEvent::count())->toBe(0)
            ->and($session->fresh()->total_page_views)->toBe(0);
    });
});

describe('tools', function () {
    it('reports the overview with positive durations', function () {
        $session = makeDemoSession(['total_page_views' => 5]);
        makeDemoSession(['provisioned_at' => now()->subDays(20), 'last_seen_at' => now()->subDays(20)]);
        DemoParticipant::record($session, ['role' => 'operator', 'call_sign' => 'w1aw'], false);
        DemoEvent::create(['demo_session_id' => $session->id, 'type' => 'page_view', 'name' => 'dashboard', 'route_name' => 'dashboard', 'created_at' => now()]);

        DemoAnalyticsServer::tool(GetAnalyticsReport::class, ['range' => '7d'])
            ->assertOk()
            ->assertStructuredContentPath('range', '7d')
            ->assertStructuredContentPath('overview.total_sessions', 1)
            ->assertStructuredContentPath('overview.avg_duration_minutes', 15)
            ->assertStructuredContentPath('session_funnel.4.count', 1)
            ->assertStructuredContentPath('recent_sessions.0.session_id', $session->id)
            ->assertStructuredContentPath('participants.0.call_sign', 'W1AW');
    });

    it('defaults to the last seven days', function () {
        DemoAnalyticsServer::tool(GetAnalyticsReport::class)
            ->assertOk()
            ->assertStructuredContentPath('range', '7d');
    });

    it('rejects an unknown range', function () {
        DemoAnalyticsServer::tool(GetAnalyticsReport::class, ['range' => 'forever'])
            ->assertHasErrors();
    });

    it('lists and filters sessions with paging', function () {
        $captain = makeDemoSession(['role' => 'station_captain', 'event_type' => 'WFD', 'device_type' => 'mobile']);
        makeDemoSession(['role' => 'operator']);
        makeDemoSession(['role' => 'operator']);

        DemoAnalyticsServer::tool(ListSessions::class, ['event_type' => 'wfd'])
            ->assertOk()
            ->assertStructuredContentPath('total', 1)
            ->assertStructuredContentPath('sessions.0.session_id', $captain->id)
            ->assertStructuredContentPath('sessions.0.device_type', 'mobile');

        DemoAnalyticsServer::tool(ListSessions::class, ['role' => 'operator', 'limit' => 1, 'offset' => 1])
            ->assertOk()
            ->assertStructuredContentPath('total', 2)
            ->assertStructuredContentCount(1, 'sessions');

        DemoAnalyticsServer::tool(ListSessions::class, ['visitor_id' => $captain->visitor_id])
            ->assertOk()
            ->assertStructuredContentPath('total', 1);
    });

    it('replays a session timeline without Livewire updates', function () {
        $session = makeDemoSession();
        DemoParticipant::record($session, ['role' => 'operator', 'first_name' => 'Ada'], false);
        DemoEvent::create(['demo_session_id' => $session->id, 'type' => 'page_view', 'name' => 'dashboard', 'route_name' => 'dashboard']);
        DemoEvent::create(['demo_session_id' => $session->id, 'type' => 'page_view', 'name' => 'default-livewire.update', 'route_name' => 'default-livewire.update']);
        DemoEvent::create(['demo_session_id' => $session->id, 'type' => 'action', 'name' => 'contact.logged']);

        DemoAnalyticsServer::tool(GetSessionTimeline::class, ['session_id' => $session->id])
            ->assertOk()
            ->assertStructuredContentPath('session.session_id', $session->id)
            ->assertStructuredContentPath('participants.0.name', 'Ada')
            ->assertStructuredContentCount(2, 'events')
            ->assertStructuredContentPath('events.0.friendly_name', 'Dashboard')
            ->assertStructuredContentPath('events.1.name', 'contact.logged');
    });

    it('explains a missing session', function () {
        DemoAnalyticsServer::tool(GetSessionTimeline::class, ['session_id' => 999])
            ->assertHasErrors(['No demo session with id 999']);
    });

    it('groups events and lists them', function () {
        $first = makeDemoSession();
        $second = makeDemoSession();
        $old = makeDemoSession(['provisioned_at' => now()->subDays(30)]);

        foreach ([$first, $first, $second, $old] as $session) {
            DemoEvent::create(['demo_session_id' => $session->id, 'type' => 'action', 'name' => 'contact.logged']);
        }
        DemoEvent::create(['demo_session_id' => $first->id, 'type' => 'page_view', 'name' => 'logbook.index', 'route_name' => 'logbook.index']);

        DemoAnalyticsServer::tool(QueryEvents::class, ['group_by' => 'name'])
            ->assertOk()
            ->assertStructuredContentPath('groups.0.name', 'contact.logged')
            ->assertStructuredContentPath('groups.0.count', 3)
            ->assertStructuredContentPath('groups.0.unique_sessions', 2)
            ->assertStructuredContentPath('groups.1.name', 'logbook.index');

        DemoAnalyticsServer::tool(QueryEvents::class, ['group_by' => 'day', 'range' => 'all'])
            ->assertOk()
            ->assertStructuredContentPath('groups.0.count', 5);

        DemoAnalyticsServer::tool(QueryEvents::class, ['type' => 'page_view', 'session_id' => $first->id])
            ->assertOk()
            ->assertStructuredContentPath('total', 1)
            ->assertStructuredContentPath('events.0.friendly_name', 'Logbook')
            ->assertStructuredContentPath('events.0.visitor_id', $first->visitor_id);
    });

    it('leaves the owner\'s own sessions out of event counts and lists', function () {
        $hash = hash('sha256', 'owner');
        $named = makeDemoSession(['visitor_hash' => $hash]);
        $anonymous = makeDemoSession(['visitor_hash' => $hash]);
        $excludedById = makeDemoSession();
        $visitor = makeDemoSession();
        DemoParticipant::record($named, ['role' => 'operator', 'call_sign' => 'W1AW'], false);

        Config::set('demo.analytics_excluded_call_signs', ['w1aw']);
        Config::set('demo.analytics_excluded_visitors', [$excludedById->visitor_id]);

        foreach ([$named, $anonymous, $excludedById, $visitor] as $session) {
            DemoEvent::create(['demo_session_id' => $session->id, 'type' => 'action', 'name' => 'contact.logged']);
        }

        foreach (['7d', 'all'] as $range) {
            DemoAnalyticsServer::tool(QueryEvents::class, ['group_by' => 'name', 'range' => $range])
                ->assertOk()
                ->assertStructuredContentPath('groups.0.count', 1)
                ->assertStructuredContentPath('groups.0.unique_sessions', 1);

            DemoAnalyticsServer::tool(QueryEvents::class, ['range' => $range])
                ->assertOk()
                ->assertStructuredContentPath('total', 1)
                ->assertStructuredContentPath('events.0.session_id', $visitor->id);
        }

        DemoAnalyticsServer::tool(QueryEvents::class, ['session_id' => $named->id])
            ->assertOk()
            ->assertStructuredContentPath('total', 1)
            ->assertStructuredContentPath('events.0.session_id', $named->id);
    });
});
