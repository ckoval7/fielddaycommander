<?php

// SPDX-FileCopyrightText: Taylor Otwell
// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later AND MIT

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
     * UDP listeners for external loggers (N1MM+, WSJT-X, UDP ADIF). Bind to a
     * specific interface address to keep them off other networks.
     */
    'external_loggers' => [
        'bind_address' => env('EXTERNAL_LOGGER_BIND_ADDRESS', '0.0.0.0'),
    ],

    /*
     * HamDB-compatible callbook used to suggest names from call signs (turned
     * on and off in System Preferences). Empty uses the Field Day Commander
     * mirror. Point HAMDB_URL at any server that serves the same
     * /v1/{call}/json/{app} API, such as https://api.hamdb.org.
     */
    'hamdb' => [
        'url' => env('HAMDB_URL') ?: 'https://callsign.fieldday.tools',
    ],

    /*
     * Once a day, ask fieldday.tools whether a newer release is out, and
     * tell admins with a banner (also turned off in System Preferences).
     * Sends only the version, in the User-Agent. Off for hosted clubs,
     * which are updated for them. No answer, no banner.
     */
    'updates' => [
        'enabled' => (bool) env('UPDATE_CHECK', true),
        'url' => env('UPDATE_CHECK_URL') ?: 'https://fieldday.tools/api/v1/releases/latest',
    ],

    /*
     * World Radio League's logbook API. Only called when an event manager
     * connects an event to a WRL account, to upload its contacts.
     */
    'world_radio_league' => [
        'url' => 'https://api.worldradioleague.com',
        'program_id' => 'FieldDayCommander',
    ],

];
