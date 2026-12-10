<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Mcp\Tools\DemoAnalytics;

use App\Services\DemoAnalyticsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('The demo analytics report for a date range: overview (sessions, unique visitors, repeat rate, average duration, bounce rate), role and event type mix, the engagement funnel, popular pages, feature actions, time on page, repeat visitors, the 25 newest sessions and everyone who signed in. Same data as the signed analytics dashboard.')]
#[IsReadOnly]
class GetAnalyticsReport extends Tool
{
    public function __construct(private readonly DemoAnalyticsService $analytics) {}

    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'range' => ['nullable', 'string', 'in:'.implode(',', array_keys(DemoAnalyticsService::RANGES))],
        ]);

        return Response::structured($this->analytics->report($this->analytics->resolveRange($validated['range'] ?? null)));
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
        ];
    }
}
