<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Notifications\Digest;

use App\Models\PendingDigestMail;
use Illuminate\Database\Eloquent\Model;

/**
 * Holds a Digestible email until the digest sender gathers it up.
 */
class DigestChannel
{
    public function send(Model $notifiable, Digestible $notification): void
    {
        $entry = $notification->digestEntry($notifiable);

        PendingDigestMail::create([
            'notifiable_type' => $notifiable->getMorphClass(),
            'notifiable_id' => $notifiable->getKey(),
            'digest_group' => $notification->digestGroup()->value,
            'section' => $entry->section,
            'line' => $entry->line,
            'url' => $entry->url,
            'notification' => serialize($notification),
        ]);
    }
}
