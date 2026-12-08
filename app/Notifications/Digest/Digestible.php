<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Notifications\Digest;

/**
 * A mail notification that may wait and go out in a digest with others.
 *
 * Use the SendsThroughDigest trait and return deliveryChannels() from via().
 */
interface Digestible
{
    /**
     * Emails in the same group for the same person share one digest.
     */
    public function digestGroup(): DigestGroup;

    /**
     * Describe this email as one line of a digest.
     */
    public function digestEntry(object $notifiable): DigestEntry;
}
