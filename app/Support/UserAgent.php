<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Support;

/**
 * How Field Day Commander names itself to fieldday.tools (call sign lookups
 * and the update check): a generic product name and the version, never the
 * club or the person. The public call sign mirror only answers clients that
 * name themselves this way.
 */
final class UserAgent
{
    public const string PRODUCT = 'FieldDayCommander';

    public const string URL = 'https://fieldday.tools';

    private function __construct()
    {
        // Static helpers only: never instantiated.
    }

    /**
     * "FieldDayCommander/<version> (+https://fieldday.tools)".
     */
    public static function value(): string
    {
        return sprintf('%s/%s (+%s)', self::PRODUCT, config('app.version'), self::URL);
    }
}
