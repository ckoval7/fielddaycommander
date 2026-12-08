<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Notifications\Digest;

/**
 * One line in a digest email, filed under a section heading.
 */
final readonly class DigestEntry
{
    public function __construct(
        public string $section,
        public string $line,
        public ?string $url = null,
    ) {}
}
