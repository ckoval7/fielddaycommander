<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Browser\Support;

/**
 * Helpers for driving Pest browser pages, shared by every browser test file.
 * Parallel runs load each test file in its own process, so a helper defined
 * in one test file isn't there for the others.
 */
final class Browser
{
    /**
     * Opens a path at a viewport size, as a touch device or with a mouse.
     */
    public static function visitAt(string $path, int $width, int $height, bool $touch): object
    {
        $page = visit($path);
        $page = $touch ? $page->on()->mobile() : $page->on()->desktop();

        return $page->resize($width, $height);
    }
}
