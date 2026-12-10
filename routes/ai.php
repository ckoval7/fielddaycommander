<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Http\Middleware\EnsureDemoAnalyticsMcpToken;
use App\Mcp\Servers\DemoAnalyticsServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp/demo-analytics', DemoAnalyticsServer::class)
    ->middleware(['throttle:demo-analytics-mcp', EnsureDemoAnalyticsMcpToken::class]);
