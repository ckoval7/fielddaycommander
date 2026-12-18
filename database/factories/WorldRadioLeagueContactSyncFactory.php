<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Database\Factories;

use App\Models\Contact;
use App\Models\WorldRadioLeagueContactSync;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WorldRadioLeagueContactSync>
 */
class WorldRadioLeagueContactSyncFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'contact_id' => Contact::factory(),
            'event_configuration_id' => fn (array $attributes) => Contact::find($attributes['contact_id'])?->event_configuration_id,
            'wrl_contact_id' => (string) Str::uuid(),
            'synced_at' => now(),
        ];
    }
}
