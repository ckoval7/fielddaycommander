<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Support;

use App\Enums\PowerSource;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\OperatingClass;
use App\Models\Section;
use App\Models\Setting;
use App\Models\User;
use App\Services\AggregateEntryService;

/**
 * A running ARRL Field Day club event that takes home entries, and helpers
 * to add members to it, for the aggregate club scoring tests.
 */
final class AggregateClub
{
    /**
     * @param  array<string, mixed>  $eventAttributes
     */
    public static function create(array $eventAttributes = [], bool $requiresApproval = false): Event
    {
        Setting::set('setup_completed', 'true');
        $type = EventType::firstOrCreate(['code' => 'FD'], ['name' => 'Field Day', 'is_active' => true]);

        $club = Event::factory()->create([
            'name' => 'Field Day 2027',
            'event_type_id' => $type->id,
            'year' => 2026,
            'rules_version' => '2026',
            'start_time' => now()->subHours(2),
            'end_time' => now()->addHours(20),
            ...$eventAttributes,
        ]);

        EventConfiguration::factory()->create([
            'event_id' => $club->id,
            'callsign' => 'W1AW',
            'club_name' => 'Podunk Hollow Radio Club',
        ]);

        app(AggregateEntryService::class)->configure($club, true, $requiresApproval);

        return $club->fresh(['eventConfiguration', 'eventType']);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function join(Event $club, ?User $owner = null, array $values = []): Event
    {
        $owner ??= User::factory()->create();

        return app(AggregateEntryService::class)->createEntry($club, $owner, [
            'callsign' => $owner->call_sign ?? 'K1XYZ',
            'operating_class_id' => self::classId($values['class'] ?? 'D'),
            'transmitter_count' => 1,
            'section_id' => Section::query()->value('id'),
            'max_power_watts' => 100,
            'power_source' => PowerSource::CommercialMains->value,
            ...$values,
        ]);
    }

    public static function classId(string $code): int
    {
        $type = EventType::firstOrCreate(['code' => 'FD'], ['name' => 'Field Day', 'is_active' => true]);

        return OperatingClass::firstOrCreate(
            ['event_type_id' => $type->id, 'code' => $code],
            ['name' => 'Class '.$code, 'description' => 'Class '.$code, 'allows_gota' => in_array($code, ['A', 'F'], true)],
        )->id;
    }
}
