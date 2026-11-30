<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Database\Factories;

use App\Models\ActivityLogNote;
use App\Models\EventConfiguration;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ActivityLogNote>
 */
class ActivityLogNoteFactory extends Factory
{
    /**
     * A note about a person.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_configuration_id' => EventConfiguration::factory(),
            'user_id' => User::factory(),
            'station_id' => null,
            'logged_at' => appNow(),
            'note' => fake()->sentence(),
            'created_by_user_id' => null,
        ];
    }

    /**
     * A note about a station instead of a person.
     */
    public function forStation(Station $station): static
    {
        return $this->state(fn (): array => [
            'event_configuration_id' => $station->event_configuration_id,
            'user_id' => null,
            'station_id' => $station->id,
        ]);
    }
}
