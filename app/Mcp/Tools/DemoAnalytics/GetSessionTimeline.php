<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Mcp\Tools\DemoAnalytics;

use App\Models\DemoParticipant;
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

#[Description('Replay one demo session: its summary, the people who signed into it, and every page view, action and time-on-page beacon in order, with seconds since the sandbox was provisioned.')]
#[IsReadOnly]
class GetSessionTimeline extends Tool
{
    public function __construct(private readonly DemoAnalyticsService $analytics) {}

    public function handle(Request $request): ResponseFactory|Response
    {
        $validated = $request->validate([
            'session_id' => ['required', 'integer', 'min:1'],
        ]);

        $session = DemoSession::with(['events', 'participants'])->find($validated['session_id']);

        if ($session === null) {
            return Response::error("No demo session with id {$validated['session_id']}. It may have been pruned by the retention window.");
        }

        return Response::structured([
            'session' => $this->analytics->sessionSummary($session),
            'participants' => $session->participants
                ->map(fn (DemoParticipant $participant) => $this->analytics->participantData($participant))
                ->values()
                ->all(),
            'events' => $this->analytics->sessionTimeline($session)->all(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'session_id' => $schema->integer()->min(1)->required()->description('The session_id from list-sessions or get-analytics-report.'),
        ];
    }
}
