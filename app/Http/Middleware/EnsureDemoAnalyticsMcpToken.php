<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the demo analytics MCP endpoint with a static bearer token. The
 * endpoint does not exist unless demo mode is on and a token is configured.
 */
class EnsureDemoAnalyticsMcpToken
{
    /**
     * Shortest token accepted, so a placeholder can't open the endpoint.
     */
    public const int MIN_TOKEN_LENGTH = 32;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('demo.analytics_mcp_token');

        abort_unless(config('demo.enabled') && strlen($expected) >= self::MIN_TOKEN_LENGTH, 404);

        $given = (string) $request->bearerToken();

        if ($given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return $next($request);
    }
}
