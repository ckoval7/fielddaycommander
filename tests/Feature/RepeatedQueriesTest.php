<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Scoring;
use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\OperatingClass;
use App\Models\OperatingSession;
use App\Models\Section;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\BandSeeder;
use Database\Seeders\BonusTypeSeeder;
use Database\Seeders\EventTypeSeeder;
use Database\Seeders\ModeSeeder;
use Database\Seeders\OperatingClassSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SectionSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\RepeatedQueries;

/**
 * Pages are served from small hardware during the event, so the shared layout
 * and the Scoring page load each row once per request and reuse it.
 */
beforeEach(function () {
    DB::table('system_config')->updateOrInsert(['key' => 'setup_completed'], ['value' => 'true', 'updated_at' => now()]);
    $this->seed([
        EventTypeSeeder::class, BandSeeder::class, ModeSeeder::class, SectionSeeder::class,
        OperatingClassSeeder::class, BonusTypeSeeder::class, PermissionSeeder::class, RoleSeeder::class,
    ]);

    $type = EventType::where('code', 'FD')->firstOrFail();
    $event = Event::factory()->create([
        'event_type_id' => $type->id,
        'year' => 2025,
        'rules_version' => '2025',
        'start_time' => appNow()->subHours(6),
        'end_time' => appNow()->addHours(18),
    ]);
    $config = EventConfiguration::factory()->create([
        'event_id' => $event->id,
        'section_id' => Section::firstOrFail()->id,
        'operating_class_id' => OperatingClass::where('event_type_id', $type->id)->where('code', 'D')->firstOrFail()->id,
        'callsign' => 'W1AW',
        'max_power_watts' => 100,
    ]);

    $this->user = User::factory()->create();
    $this->user->assignRole('Operator');

    $station = Station::factory()->create(['event_configuration_id' => $config->id]);
    $session = OperatingSession::factory()->create(['station_id' => $station->id, 'operator_user_id' => $this->user->id]);
    Contact::factory()->count(5)->create([
        'event_configuration_id' => $config->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $this->user->id,
        'qso_time' => appNow()->subHour(),
    ]);
    Contact::factory()->duplicate()->create([
        'event_configuration_id' => $config->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $this->user->id,
        'qso_time' => appNow()->subMinutes(30),
    ]);

    $this->withoutVite();
    $this->actingAs($this->user);
});

/**
 * The active event and the event switcher's list each eager-load their
 * configurations; the two lists are different queries.
 */
const CONFIGURATION_EAGER_LOADS = ['select * from "event_configurations" where "event_configurations"."event_id" in' => 2];

it('loads each row once when rendering the dashboard', function () {
    expect(RepeatedQueries::during(fn () => $this->get(route('dashboard'))->assertOk(), CONFIGURATION_EAGER_LOADS))->toBe([]);
});

it('loads each row once when rendering the scoring page', function () {
    expect(RepeatedQueries::during(fn () => $this->get(route('scoring.index'))->assertOk(), CONFIGURATION_EAGER_LOADS))->toBe([]);
});

it('shows the same contact counts on the scoring page after counting them in one query', function () {
    $component = Livewire::test(Scoring::class);

    expect($component->totalContacts)->toBe(6)
        ->and($component->validContacts)->toBe(5)
        ->and($component->duplicateCount)->toBe(1)
        ->and($component->gotaContactCount)->toBe(0);
});
