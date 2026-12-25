<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Mcp\Tools\DemoAnalytics;

use App\Models\DemoEvent;
use App\Services\DemoAnalyticsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Count or list raw demo analytics events. Filter by type (page_view, action, client), name, route name or session, then either group them (by name, route_name, type or day) for counts and distinct sessions, or leave group_by empty to list events newest first. Livewire update requests and Echo channel sign-ins are left out, and so are the site owner\'s own sessions unless session_id asks for one.')]
#[IsReadOnly]
class QueryEvents extends Tool
{
    private const MAX_LIMIT = 500;

    /**
     * Columns events can be grouped by.
     *
     * @var array<int, string>
     */
    private const GROUPS = ['name', 'route_name', 'type', 'day'];

    public function __construct(private readonly DemoAnalyticsService $analytics) {}

    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'range' => ['nullable', 'string', 'in:'.implode(',', array_keys(DemoAnalyticsService::RANGES))],
            'type' => ['nullable', 'string', 'in:page_view,action,client'],
            'name' => ['nullable', 'string', 'max:255'],
            'route_name' => ['nullable', 'string', 'max:255'],
            'session_id' => ['nullable', 'integer', 'min:1'],
            'group_by' => ['nullable', 'string', 'in:'.implode(',', self::GROUPS)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);

        $range = $this->analytics->resolveRange($validated['range'] ?? null);
        $limit = $validated['limit'] ?? 100;
        $offset = $validated['offset'] ?? 0;
        $query = $this->filteredQuery($range, $validated);
        $groupBy = $validated['group_by'] ?? null;

        if ($groupBy !== null) {
            $column = $groupBy === 'day' ? 'DATE(created_at)' : $groupBy;

            $groups = $query->selectRaw("{$column} as {$groupBy}, COUNT(*) as count, COUNT(DISTINCT demo_session_id) as unique_sessions")
                ->groupByRaw($column)
                ->orderByRaw($groupBy === 'day' ? "{$column} desc" : 'count desc')
                ->limit($limit)
                ->get()
                ->map(fn (DemoEvent $row) => [
                    $groupBy => $row->getAttribute($groupBy),
                    'count' => (int) $row->getAttribute('count'),
                    'unique_sessions' => (int) $row->getAttribute('unique_sessions'),
                ])
                ->values()
                ->all();

            return Response::structured(['range' => $range, 'group_by' => $groupBy, 'groups' => $groups]);
        }

        $total = (clone $query)->count();

        $events = $query->with('demoSession:id,visitor_hash')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->offset($offset)
            ->limit($limit)
            ->get()
            ->map(fn (DemoEvent $event) => [
                'session_id' => $event->demo_session_id,
                'visitor_id' => $event->demoSession?->visitor_id,
                'type' => $event->type,
                'name' => $event->name,
                'route_name' => $event->route_name,
                'friendly_name' => DemoAnalyticsService::friendlyPageName($event->route_name),
                'metadata' => $event->metadata,
                'created_at' => $event->created_at->toIso8601String(),
            ])
            ->values()
            ->all();

        return Response::structured([
            'range' => $range,
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'events' => $events,
        ]);
    }

    /**
     * Events from sessions provisioned in the range, narrowed by the filters.
     * The owner's own sessions are left out, as in the report, unless one is
     * asked for by id, which get-session-timeline allows too.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<DemoEvent>
     */
    private function filteredQuery(string $range, array $filters): Builder
    {
        $startDate = $this->analytics->startDateForRange($range);

        return DemoEvent::query()
            ->unless($filters['session_id'] ?? null, fn (Builder $q) => $q->whereHas('demoSession', fn (Builder $s) => $s->excludingOwnTraffic()))
            ->when($startDate, fn (Builder $q) => $q->whereHas('demoSession', fn (Builder $s) => $s->where('provisioned_at', '>=', $startDate)))
            ->where(fn (Builder $q) => $q->whereNull('route_name')->orWhere(fn (Builder $named) => $named
                ->whereNotIn('route_name', DemoAnalyticsService::PLUMBING_ROUTES)
                ->where('route_name', 'not like', DemoAnalyticsService::GENERATED_ROUTE_PREFIX.'%')))
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->where('type', $type))
            ->when($filters['name'] ?? null, fn (Builder $q, string $name) => $q->where('name', $name))
            ->when($filters['route_name'] ?? null, fn (Builder $q, string $route) => $q->where('route_name', $route))
            ->when($filters['session_id'] ?? null, fn (Builder $q, int $id) => $q->where('demo_session_id', $id));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'range' => $schema->string()
                ->enum(array_keys(DemoAnalyticsService::RANGES))
                ->description('Events from sessions provisioned within this range. Defaults to 7d.'),
            'type' => $schema->string()->enum(['page_view', 'action', 'client']),
            'name' => $schema->string()->description('Exact event name, e.g. contact.logged or time_on_page. For page views it is the route name.'),
            'route_name' => $schema->string()->description('Exact route name, e.g. logging.session.'),
            'session_id' => $schema->integer()->min(1)->description('Only events from this session.'),
            'group_by' => $schema->string()->enum(self::GROUPS)->description('Return counts per group instead of individual events.'),
            'limit' => $schema->integer()->min(1)->max(self::MAX_LIMIT)->description('Rows or groups to return. Defaults to 100.'),
            'offset' => $schema->integer()->min(0)->description('Events to skip, for paging. Ignored when grouping.'),
        ];
    }
}
