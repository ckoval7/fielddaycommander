<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Database\Factories;

use App\Models\SavedLocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SavedLocation>
 */
class SavedLocationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $city = fake()->city();

        return [
            'name' => $city.' Park',
            'grid_square' => 'FN31pr',
            'latitude' => fake()->latitude(25, 48),
            'longitude' => fake()->longitude(-124, -67),
            'city' => $city,
            'state' => fake()->stateAbbr(),
            'section_id' => null,
            'talk_in_frequency' => '146.52 MHz FM',
            'public_directions' => fake()->sentence(),
            'guestbook_detection_radius' => 500,
            'guestbook_local_subnets' => null,
        ];
    }
}
