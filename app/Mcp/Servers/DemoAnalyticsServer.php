<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Mcp\Servers;

use App\Mcp\Tools\DemoAnalytics\GetAnalyticsReport;
use App\Mcp\Tools\DemoAnalytics\GetSessionTimeline;
use App\Mcp\Tools\DemoAnalytics\ListSessions;
use App\Mcp\Tools\DemoAnalytics\QueryEvents;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * Read-only access to the public demo's visitor analytics: sandbox sessions,
 * their page views and actions, and the people who signed into them.
 */
#[Name('Field Day Commander Demo Analytics')]
#[Version('1.0.0')]
#[Instructions(<<<'TEXT'
    Read-only analytics for the Field Day Commander public demo. Each visitor
    gets a throwaway sandbox ("session") with a role (operator, station
    captain, event manager, system admin) and an event type (FD = ARRL Field
    Day, WFD = Winter Field Day). Sessions record page views (type page_view,
    name = route name), actions (type action, e.g. contact.logged) and
    client beacons (type client, name time_on_page, metadata.seconds).

    visitor_id is the first 8 characters of a salted IP hash: one visitor can
    have many sessions. Ranges are today, 7d, 30d, 90d and all (default 7d),
    counted from when the session was provisioned. Data older than the
    retention window has been pruned.

    Start with get-analytics-report for the overview, use list-sessions to
    find interesting sessions, get-session-timeline to replay one, and
    query-events to count or list raw events.
    TEXT)]
class DemoAnalyticsServer extends Server
{
    protected array $tools = [
        GetAnalyticsReport::class,
        ListSessions::class,
        GetSessionTimeline::class,
        QueryEvents::class,
    ];
}
