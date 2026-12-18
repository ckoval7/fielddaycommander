<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Database\Factories;

use App\Models\EventConfiguration;
use App\Models\WorldRadioLeagueUpload;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorldRadioLeagueUpload>
 */
class WorldRadioLeagueUploadFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_configuration_id' => EventConfiguration::factory(),
            'status' => WorldRadioLeagueUpload::STATUS_PREPARING,
            'contact_count' => 0,
            'skipped_count' => 0,
        ];
    }
}
