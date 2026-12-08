<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Notifications\Digest;

use Illuminate\Database\Eloquent\Model;

/**
 * Route a Digestible notification through the digest unless told to send now.
 */
trait SendsThroughDigest
{
    /**
     * Set when the digest sender releases a lone held email as it was.
     */
    public bool $sendImmediately = false;

    /**
     * Channels for via(): the digest while a window is set, otherwise mail.
     *
     * Only stored recipients (users) can be held, since the digest has to
     * find them again later.
     *
     * @return array<int, string>
     */
    protected function deliveryChannels(object $notifiable): array
    {
        if ($this->sendImmediately || ! $notifiable instanceof Model || (int) config('mail.digest_minutes') <= 0) {
            return ['mail'];
        }

        return [DigestChannel::class];
    }
}
