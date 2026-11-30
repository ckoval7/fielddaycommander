<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

return [

    /*
    |--------------------------------------------------------------------------
    | Default Branding
    |--------------------------------------------------------------------------
    |
    | These values are used when no active event is configured.
    |
    */

    'default_logo' => env('APP_LOGO', '/images/logo.png'),

    'default_callsign' => env('APP_CALLSIGN', config('app.name')),

    'default_tagline' => env('APP_TAGLINE', null),

    /*
    |--------------------------------------------------------------------------
    | Email Footer
    |--------------------------------------------------------------------------
    |
    | The footer on every email. The label links to the app. A hosting
    | service can add links to its privacy policy and terms.
    |
    */

    'mail_footer' => [
        'text' => env('MAIL_FOOTER_TEXT') ?: 'Field Day Commander',
        'privacy_url' => env('MAIL_PRIVACY_URL') ?: null,
        'terms_url' => env('MAIL_TERMS_URL') ?: null,
    ],

];
