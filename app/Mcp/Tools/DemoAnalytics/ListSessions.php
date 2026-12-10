<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Mcp\Tools\DemoAnalytics;

use App\Models\DemoSession;
use App\Services\DemoAnalyticsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List demo sessions, newest first, with optional filters. Each row has session_id (for get-session-timeline), visitor_id, role, event type, device, referrer, country, page views, actions, participant count, whether it was reset, duration and timestamps.')]
#[IsReadOnly]
class ListSessions extends Tool
{
    private const MAX_LIMIT = 200;

    public function __construct(private readonly DemoAnalyticsService $analytics) {}

    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'range' => ['nullable', 'string', 'in:'.implode(',', array_keys(DemoAnalyticsService::RANGES))],
            'role' => ['nullable', 'string', 'max:50'],
            'event_type' => ['nullable', 'string', 'max:10'],
            'device_type' => ['nullable', 'string', 'in:desktop,mobile,tablet'],
            'visitor_id' => ['nullable', 'string', 'size:8'],
            'min_page_views' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);

        $range = $this->analytics->resolveRange($validated['range'] ?? null);
        $startDate = $this->analytics->startDateForRange($range);
        $limit = $validated['limit'] ?? 50;
        $offset = $validated['offset'] ?? 0;

        $query = DemoSession::query()
            ->excludingOwnTraffic()
            ->when($startDate, fn ($q) => $q->where('provisioned_at', '>=', $startDate))
            ->when($validated['role'] ?? null, fn ($q, $role) => $q->where('role', $role))
            ->when($validated['event_type'] ?? null, fn ($q, $type) => $q->where('event_type', strtoupper($type)))
            ->when($validated['device_type'] ?? null, fn ($q, $device) => $q->where('device_type', $device))
            ->when($validated['visitor_id'] ?? null, fn ($q, $visitor) => $q->where('visitor_hash', 'like', strtolower($visitor).'%'))
            ->when(isset($validated['min_page_views']), fn ($q) => $q->whereHas('events', fn ($events) => $events->realPageViews(), '>=', $validated['min_page_views']));

        $total = (clone $query)->count();

        $sessions = $query->withActivity()
            ->orderByDesc('provisioned_at')
            ->orderByDesc('id')
            ->offset($offset)
            ->limit($limit)
            ->get()
            ->map(fn (DemoSession $session) => $this->analytics->sessionSummary($session))
            ->values()
            ->all();

        return Response::structured([
            'range' => $range,
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'sessions' => $sessions,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'range' => $schema->string()
                ->enum(array_keys(DemoAnalyticsService::RANGES))
                ->description('Sessions provisioned within this range. Defaults to 7d.'),
            'role' => $schema->string()->description('Only this role, e.g. operator, station_captain, event_manager, system_admin.'),
            'event_type' => $schema->string()->description('Only this event type: FD or WFD.'),
            'device_type' => $schema->string()->enum(['desktop', 'mobile', 'tablet']),
            'visitor_id' => $schema->string()->description('Only sessions from this 8-character visitor id.'),
            'min_page_views' => $schema->integer()->min(0)->description('Only sessions with at least this many page views.'),
            'limit' => $schema->integer()->min(1)->max(self::MAX_LIMIT)->description('Rows to return. Defaults to 50.'),
            'offset' => $schema->integer()->min(0)->description('Rows to skip, for paging. Defaults to 0.'),
        ];
    }
}
