<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Database\Factories;

use App\Models\EventConfiguration;
use App\Models\WorldRadioLeagueConnection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WorldRadioLeagueConnection>
 */
class WorldRadioLeagueConnectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_configuration_id' => EventConfiguration::factory(),
            'api_key' => 'wrl_test_'.Str::random(32),
            'account' => [
                'environment' => 'test',
                'membershipTier' => 'premium',
                'defaultLogbook' => ['logbookId' => null, 'resolution' => 'ambiguous'],
                'limits' => ['writePerMin' => 60, 'writePerDay' => 5000, 'importContactsPerDay' => 50000, 'importStartsPerDay' => 20],
            ],
            'logbook_id' => (string) Str::uuid(),
            'logbook_name' => 'Field Day',
            'live_sync_enabled' => false,
            'checked_at' => now(),
        ];
    }

    /**
     * Live sync switched on.
     */
    public function syncing(): static
    {
        return $this->state(['live_sync_enabled' => true]);
    }
}
