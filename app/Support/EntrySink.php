<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Support;

/**
 * Somewhere named entries are written one after another, front to back:
 * a streamed ZIP, or files in a folder.
 */
interface EntrySink
{
    public function beginEntry(string $name, bool $compress = true): void;

    public function write(string $data): void;

    public function endEntry(): void;
}
