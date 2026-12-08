<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Policies;

use App\Models\Event;
use App\Models\User;
use App\Services\EventContextService;

/**
 * Who can work in a member's home entry (ARRL aggregate club scoring).
 *
 * A home entry belongs to the member who made it. They log on it, edit it,
 * export it and connect Relay to it. People who manage the club's events can
 * open any home entry under it to help, approve or remove it. Club events and
 * linked site callsigns are not home entries and are unaffected.
 */
class HomeEntryPolicy
{
    /**
     * Whether the user may work in the event: always for an event that is not
     * a home entry; for a home entry, its owner and event managers only.
     */
    public function use(User $user, Event $event): bool
    {
        if (! $event->isHomeEntry()) {
            return true;
        }

        return $event->loadMissing('eventConfiguration')->eventConfiguration?->isOwnedBy($user)
            || $this->manage($user);
    }

    /**
     * Whether the user may import an ADIF file into the event they are
     * working: anyone who imports contacts, or a member into their own entry.
     */
    public function importIntoContext(User $user): bool
    {
        if ($user->can('import-contacts')) {
            return true;
        }

        return app(EventContextService::class)->getEventConfiguration()?->isOwnedBy($user) ?? false;
    }

    /**
     * Whether the user may change the club's home-entry settings and approve
     * or remove members.
     */
    public function manage(User $user): bool
    {
        return $user->can('edit-events');
    }
}
