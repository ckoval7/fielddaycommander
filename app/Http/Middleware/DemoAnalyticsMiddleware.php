<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Http\Middleware;

use App\Models\DemoEvent;
use App\Models\DemoSession;
use App\Services\DemoAnalyticsService;
use App\Support\DemoCookie;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DemoAnalyticsMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('demo.enabled')) {
            return $next($request);
        }

        // Use path matching instead of routeIs() because this middleware runs
        // before SubstituteBindings in the priority list, so route names are not yet available.
        if ($request->is('demo', 'demo/provision', 'demo/reset', 'demo/join/*', 'demo/heartbeat', 'demo/analytics/beacon',
            'demo/analytics', 'demo/analytics/api', 'demo/analytics/sessions/*/events')) {
            return $next($request);
        }

        // Echo signs in to private channels on every page load and reconnect,
        // and keeps doing so while a tab sits idle, so it is neither a page
        // view nor a sign the visitor is still using the sandbox.
        if ($request->is('broadcasting/*')) {
            return $next($request);
        }

        $uuid = DemoCookie::fromRequest($request)?->uuid;

        if ($uuid === null) {
            return $next($request);
        }

        $session = DemoSession::where('session_uuid', $uuid)->first();

        if (! $session) {
            return $next($request);
        }

        $routeName = $request->route()?->getName();

        // Livewire updates and unnamed routes are clicks within a page, not
        // pages: they keep the sandbox from looking idle but aren't counted.
        if ($request->hasHeader('X-Livewire') || DemoAnalyticsService::isPlumbingRoute($routeName)) {
            $session->update(['last_seen_at' => now()]);

            return $next($request);
        }

        $session->increment('total_page_views', 1, ['last_seen_at' => now()]);

        DemoEvent::create([
            'demo_session_id' => $session->id,
            'type' => 'page_view',
            'name' => $routeName ?? $request->path(),
            'route_name' => $routeName,
            'metadata' => [
                'path' => '/'.ltrim($request->path(), '/'),
                'method' => $request->method(),
            ],
        ]);

        return $next($request);
    }
}
