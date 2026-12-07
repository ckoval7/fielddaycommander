<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bring the ARRL Field Day operating classes in line with rule 4. B, D and E
 * were seeded with the wrong definitions (D and E swapped, B described as a
 * home station), and F was marked as requiring emergency power although rule
 * 4.8.4.1 says an EOC need not run on it. B follows Class A's power rules
 * (rule 4.3). Production updates do not run seeders.
 */
return new class extends Migration
{
    /**
     * @return array<string, array{old: array{description: string, requires_emergency_power: bool}, new: array{description: string, requires_emergency_power: bool}}>
     */
    private function classes(): array
    {
        return [
            'A' => [
                'old' => ['description' => 'Portable emergency power, not at home', 'requires_emergency_power' => true],
                'new' => ['description' => 'Club or group portable, three or more operators', 'requires_emergency_power' => true],
            ],
            'B' => [
                'old' => ['description' => 'Home stations using commercial power', 'requires_emergency_power' => false],
                'new' => ['description' => 'One or two person portable', 'requires_emergency_power' => true],
            ],
            'D' => [
                'old' => ['description' => 'Home stations using emergency power', 'requires_emergency_power' => true],
                'new' => ['description' => 'Home stations on commercial power', 'requires_emergency_power' => false],
            ],
            'E' => [
                'old' => ['description' => 'Home stations using any power source', 'requires_emergency_power' => false],
                'new' => ['description' => 'Home stations on emergency power', 'requires_emergency_power' => true],
            ],
            'F' => [
                'old' => ['description' => 'Emergency Operations Center', 'requires_emergency_power' => true],
                'new' => ['description' => 'Emergency Operations Center', 'requires_emergency_power' => false],
            ],
        ];
    }

    public function up(): void
    {
        $this->apply('new');
    }

    public function down(): void
    {
        $this->apply('old');
    }

    private function apply(string $key): void
    {
        $eventTypeId = DB::table('event_types')->where('code', 'FD')->value('id');

        if ($eventTypeId === null) {
            return;
        }

        foreach ($this->classes() as $code => $values) {
            DB::table('operating_classes')
                ->where('event_type_id', $eventTypeId)
                ->where('code', $code)
                ->update($values[$key]);
        }
    }
};
