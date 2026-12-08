<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Notifications\Digest;

/**
 * Kinds of email that are gathered into a digest together.
 */
enum DigestGroup: string
{
    case Equipment = 'equipment';

    /**
     * Subject line of the digest, given how many updates it holds.
     */
    public function subject(int $count): string
    {
        return match ($this) {
            self::Equipment => "Equipment update summary ({$count})",
        };
    }

    /**
     * Opening line of the digest.
     */
    public function intro(int $count): string
    {
        return match ($this) {
            self::Equipment => "This email lists {$count} equipment updates.",
        };
    }

    /**
     * Label for the digest's button.
     */
    public function actionLabel(): string
    {
        return match ($this) {
            self::Equipment => 'View details',
        };
    }
}
