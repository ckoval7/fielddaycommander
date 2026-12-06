<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Policies;

use App\Models\SavedLocation;
use App\Models\User;

/**
 * Saved locations are global, like the equipment catalog. Anyone who can
 * create events can use and manage them.
 */
class SavedLocationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('create-events');
    }

    public function create(User $user): bool
    {
        return $user->can('create-events');
    }

    public function update(User $user, SavedLocation $savedLocation): bool
    {
        return $user->can('create-events');
    }

    public function delete(User $user, SavedLocation $savedLocation): bool
    {
        return $user->can('create-events');
    }
}
