<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

return [

    /*
    |--------------------------------------------------------------------------
    | Demo Mode
    |--------------------------------------------------------------------------
    |
    | When enabled, each visitor receives an isolated MySQL database provisioned
    | on demand. This should NEVER be enabled in production environments.
    |
    */

    'enabled' => env('DEMO_MODE', false),

    /*
    |--------------------------------------------------------------------------
    | Session TTL
    |--------------------------------------------------------------------------
    |
    | How many hours a demo session lives before cleanup removes its database.
    |
    */

    'ttl_hours' => (int) env('DEMO_TTL_HOURS', 24),

    /*
    |--------------------------------------------------------------------------
    | Maximum Concurrent Sessions
    |--------------------------------------------------------------------------
    |
    | The maximum number of active demo_* databases allowed at one time.
    | Requests to provision beyond this cap receive a "try again" message.
    |
    */

    'max_sessions' => (int) env('DEMO_MAX_SESSIONS', 25),

    /*
    |--------------------------------------------------------------------------
    | Idle Timeout
    |--------------------------------------------------------------------------
    |
    | How many hours a sandbox may go without a single request before cleanup
    | drops it early, freeing its seat for someone else. Set to 0 to keep
    | every sandbox for the full TTL.
    |
    */

    'idle_hours' => (int) env('DEMO_IDLE_HOURS', 3),

    /*
    |--------------------------------------------------------------------------
    | Unused Timeout
    |--------------------------------------------------------------------------
    |
    | Minutes before cleanup drops a sandbox that was never used past the
    | first page it opened on. Set to 0 to leave those to the idle timeout.
    |
    */

    'unused_minutes' => (int) env('DEMO_UNUSED_MINUTES', 30),

    /*
    |--------------------------------------------------------------------------
    | Early Drops Only When Busy
    |--------------------------------------------------------------------------
    |
    | The idle and unused timeouts only apply once this percentage of
    | max_sessions is taken. Below it, every sandbox keeps its full TTL, since
    | a tab the browser froze to save memory looks the same as a closed one.
    | Set to 0 to always apply them.
    |
    */

    'early_drop_percent' => (int) env('DEMO_EARLY_DROP_PERCENT', 70),

    /*
    |--------------------------------------------------------------------------
    | Reclaiming Seats
    |--------------------------------------------------------------------------
    |
    | When the demo is full, a new visitor can take a seat from an address
    | holding more than its fair share, but only a sandbox nobody has touched
    | for this many minutes.
    |
    */

    'reclaim_idle_minutes' => (int) env('DEMO_RECLAIM_IDLE_MINUTES', 10),

    /*
    |--------------------------------------------------------------------------
    | Users Per Session
    |--------------------------------------------------------------------------
    |
    | How many people may share one demo sandbox, counting the visitor who
    | provisioned it. Visitors invite others with a join link; once this many
    | people are in, the link stops admitting anyone new. Set to 1 to turn
    | invitations off.
    |
    */

    'max_users_per_session' => (int) env('DEMO_MAX_USERS_PER_SESSION', 5),

    /*
    |--------------------------------------------------------------------------
    | Database Pool
    |--------------------------------------------------------------------------
    |
    | Number of migrated, unclaimed demo databases kept ready by the
    | demo:fill-pool command. A visitor who claims one only waits for
    | seeding. Pooled databases do not count toward max_sessions.
    |
    */

    'pool_size' => (int) env('DEMO_POOL_SIZE', 5),

    /*
    |--------------------------------------------------------------------------
    | Provisioning Concurrency
    |--------------------------------------------------------------------------
    |
    | How many sandboxes may be built at once, and how many seconds a request
    | waits for a free slot. Each build holds a web worker, so this keeps a
    | burst of visitors from stalling the site. A visitor who still finds no
    | free slot is sent back to the landing page, which retries for them.
    |
    */

    'provision_concurrency' => (int) env('DEMO_PROVISION_CONCURRENCY', 2),

    'provision_wait_seconds' => (int) env('DEMO_PROVISION_WAIT_SECONDS', 3),

    /*
    |--------------------------------------------------------------------------
    | Analytics Retention
    |--------------------------------------------------------------------------
    |
    | How many days to keep demo analytics before pruning: sessions, their
    | events and the names and call signs participants entered.
    |
    */

    'analytics_retention_days' => (int) env('DEMO_ANALYTICS_RETENTION_DAYS', 90),

    /*
    |--------------------------------------------------------------------------
    | Analytics Exclusions
    |--------------------------------------------------------------------------
    |
    | Comma-separated lists of the owner's own traffic to leave out of the
    | analytics report, session list and MCP tools. Call signs exclude every
    | session from an address that ever signed in with one of them, including
    | its anonymous sessions. Visitor ids are the 8-character ids the report
    | shows.
    |
    */

    'analytics_excluded_call_signs' => array_values(array_filter(array_map('trim', explode(',', (string) env('DEMO_ANALYTICS_EXCLUDED_CALL_SIGNS', ''))))),

    'analytics_excluded_visitors' => array_values(array_filter(array_map('trim', explode(',', (string) env('DEMO_ANALYTICS_EXCLUDED_VISITORS', ''))))),

    /*
    |--------------------------------------------------------------------------
    | Analytics Connection
    |--------------------------------------------------------------------------
    |
    | Database connection that stores demo sessions and events. It must be the
    | main database, not the per-visitor demo connection.
    |
    */

    'analytics_connection' => env('DEMO_ANALYTICS_CONNECTION', 'mysql'),

    /*
    |--------------------------------------------------------------------------
    | Analytics MCP Token
    |--------------------------------------------------------------------------
    |
    | Bearer token for the read-only analytics MCP server at
    | /mcp/demo-analytics. The endpoint returns 404 until this is set to at
    | least 32 characters. Generate one with: openssl rand -hex 32
    |
    */

    'analytics_mcp_token' => env('DEMO_ANALYTICS_MCP_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | Simulator Cache Store
    |--------------------------------------------------------------------------
    |
    | Cache store used by the activity simulator to remember which operating
    | sessions it owns per demo database. Must be a store that lives outside
    | the demo databases themselves (Redis in production, array in tests) so
    | that the simulator does not pollute sessions started by demo visitors.
    |
    */

    'simulator_cache_store' => env('DEMO_SIMULATOR_CACHE_STORE', 'redis'),

    /*
    |--------------------------------------------------------------------------
    | Shared Cache Store
    |--------------------------------------------------------------------------
    |
    | Store that demo sessions are scoped within. Each visitor's requests get
    | a per-database copy of it as their default store so cached widgets and
    | settings never leak between sessions. Data meant to be shared across
    | sessions (the demo weather feed) reads and writes this store directly.
    |
    */

    'shared_cache_store' => env('DEMO_SHARED_CACHE_STORE', env('CACHE_STORE', 'database')),

    /*
    |--------------------------------------------------------------------------
    | Weather
    |--------------------------------------------------------------------------
    |
    | Shared weather location and cache settings for demo sessions. Requires
    | a shared cache driver (Redis, Memcached, or database) in production —
    | `file` / `array` drivers are per-node and break cross-session visibility.
    |
    */

    'weather' => [
        'latitude' => env('DEMO_WEATHER_LAT', 41.8781),
        'longitude' => env('DEMO_WEATHER_LON', -87.6298),
        'state' => env('DEMO_WEATHER_STATE', 'IL'),
        'cache_ttl_minutes' => (int) env('DEMO_WEATHER_CACHE_TTL', 30),
    ],

];
