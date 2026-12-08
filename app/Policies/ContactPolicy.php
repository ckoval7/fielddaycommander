<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Policies;

use App\Models\Contact;
use App\Models\User;

class ContactPolicy
{
    /**
     * A member can fix and remove contacts in their own home entry.
     */
    private function ownsEntry(User $user, Contact $contact): bool
    {
        return $contact->eventConfiguration?->isOwnedBy($user) ?? false;
    }

    public function update(User $user, Contact $contact): bool
    {
        return $user->can('edit-contacts') || $this->ownsEntry($user, $contact);
    }

    public function delete(User $user, Contact $contact): bool
    {
        return $user->can('edit-contacts') || $this->ownsEntry($user, $contact);
    }

    public function restore(User $user, Contact $contact): bool
    {
        return $user->can('edit-contacts') || $this->ownsEntry($user, $contact);
    }
}
