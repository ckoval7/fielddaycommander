<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\EventType;
use App\Models\OperatingClass;
use Database\Seeders\EventTypeSeeder;
use Database\Seeders\OperatingClassSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);
uses()->group('unit', 'seeders');

/**
 * ARRL Field Day rule 4 definitions, keyed by class code.
 *
 * @return array<string, array{description: string, requires_emergency_power: bool}>
 */
function fieldDayClassDefinitions(): array
{
    return [
        'A' => ['description' => 'Club or group portable, three or more operators', 'requires_emergency_power' => true],
        'B' => ['description' => 'One or two person portable', 'requires_emergency_power' => true],
        'C' => ['description' => 'Mobile stations', 'requires_emergency_power' => false],
        'D' => ['description' => 'Home stations on commercial power', 'requires_emergency_power' => false],
        'E' => ['description' => 'Home stations on emergency power', 'requires_emergency_power' => true],
        'F' => ['description' => 'Emergency Operations Center', 'requires_emergency_power' => false],
    ];
}

/**
 * @return array<string, array{description: string, requires_emergency_power: bool}>
 */
function seededFieldDayClasses(): array
{
    $fdId = EventType::where('code', 'FD')->value('id');

    return OperatingClass::where('event_type_id', $fdId)
        ->orderBy('code')
        ->get()
        ->mapWithKeys(fn (OperatingClass $class): array => [$class->code => [
            'description' => $class->description,
            'requires_emergency_power' => $class->requires_emergency_power,
        ]])
        ->all();
}

test('seeder matches the ARRL Field Day class definitions', function () {
    $this->seed([EventTypeSeeder::class, OperatingClassSeeder::class]);

    expect(seededFieldDayClasses())->toEqual(fieldDayClassDefinitions());
});

test('migration corrects Field Day classes seeded with the old definitions', function () {
    $this->seed(EventTypeSeeder::class);
    $fdId = EventType::where('code', 'FD')->value('id');
    $wfdId = EventType::where('code', 'WFD')->value('id');

    $old = [
        'A' => ['Portable emergency power, not at home', true],
        'B' => ['Home stations using commercial power', false],
        'C' => ['Mobile stations', false],
        'D' => ['Home stations using emergency power', true],
        'E' => ['Home stations using any power source', false],
        'F' => ['Emergency Operations Center', true],
    ];

    foreach ($old as $code => [$description, $requiresEmergencyPower]) {
        OperatingClass::create([
            'event_type_id' => $fdId,
            'code' => $code,
            'name' => "Class {$code}",
            'description' => $description,
            'requires_emergency_power' => $requiresEmergencyPower,
        ]);
    }

    $wfdHome = OperatingClass::create([
        'event_type_id' => $wfdId,
        'code' => 'H',
        'name' => 'Home',
        'description' => 'Home station',
        'requires_emergency_power' => false,
    ]);

    $migration = require database_path('migrations/2026_12_07_000001_fix_field_day_operating_class_definitions.php');
    $migration->up();

    expect(seededFieldDayClasses())->toEqual(fieldDayClassDefinitions())
        ->and($wfdHome->fresh()->description)->toBe('Home station');

    $migration->down();

    expect(OperatingClass::where('event_type_id', $fdId)->where('code', 'D')->first())
        ->description->toBe('Home stations using emergency power')
        ->requires_emergency_power->toBeTrue();
});
