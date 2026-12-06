<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Support;

/**
 * When an install runs its daily update check: a time taken from its app
 * key, so installs spread across the day instead of all asking at midnight.
 */
final class UpdateCheckSchedule
{
    private function __construct()
    {
        // Static helpers only: never instantiated.
    }

    /**
     * "HH:MM", the same every day for the same key.
     */
    public static function time(string $appKey): string
    {
        $minute = crc32('update-check'.$appKey) % (24 * 60);

        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    }
}
