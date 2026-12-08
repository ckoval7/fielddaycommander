<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Notifications\Equipment\Concerns;

use App\Models\Equipment;
use App\Models\User;

/**
 * Short names for equipment and its owner in digest lines.
 */
trait DescribesEquipment
{
    /**
     * Make and model, or the equipment type when neither is set.
     */
    protected function equipmentLabel(Equipment $equipment): string
    {
        $name = trim("{$equipment->make} {$equipment->model}");

        return $name !== '' ? $name : ucfirst(str_replace('_', ' ', (string) $equipment->type));
    }

    /**
     * Equipment name with its owner, for people who don't own it.
     */
    protected function equipmentWithOwner(Equipment $equipment): string
    {
        $owner = $equipment->owner;

        if (! $owner instanceof User) {
            return $this->equipmentLabel($equipment);
        }

        $ownerName = trim("{$owner->first_name} {$owner->last_name}");
        $ownerName = $owner->call_sign ? "{$ownerName} ({$owner->call_sign})" : $ownerName;

        return $this->equipmentLabel($equipment).' (owner: '.trim($ownerName).')';
    }
}
