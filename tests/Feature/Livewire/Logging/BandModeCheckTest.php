<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Logging\LoggingInterface;
use App\Models\Band;
use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Mode;
use App\Models\OperatingSession;
use App\Models\Station;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    DB::table('system_config')->insert(['key' => 'setup_completed', 'value' => 'true']);

    $this->band = Band::first() ?? Band::create([
        'name' => '20m', 'meters' => 20, 'frequency_mhz' => 14.175,
        'allowed_fd' => true, 'sort_order' => 4,
    ]);
    $this->mode = Mode::where('name', 'Phone')->first() ?? Mode::create([
        'name' => 'Phone', 'category' => 'Phone', 'points_fd' => 1, 'points_wfd' => 1,
    ]);

    $event = Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    $this->config = EventConfiguration::factory()->create(['event_id' => $event->id]);
    $station = Station::factory()->create(['event_configuration_id' => $this->config->id]);

    $this->user = User::factory()->create();
    Permission::firstOrCreate(['name' => 'log-contacts']);
    $role = Role::firstOrCreate(['name' => 'Operator', 'guard_name' => 'web']);
    $role->givePermissionTo('log-contacts');
    $this->user->assignRole($role);

    $this->session = OperatingSession::factory()->active()->create([
        'station_id' => $station->id,
        'operator_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->mode->id,
        'start_time' => now()->subMinutes(45),
    ]);

    $this->actingAs($this->user);
});

test('a session with no contacts counts idle time from when it started', function () {
    $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session]);

    expect($component->instance()->bandModeIdleSeconds())->toBeBetween(45 * 60, 45 * 60 + 5);
});

test('the latest contact resets the idle time', function () {
    Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->mode->id,
        'qso_time' => now()->subMinutes(10),
    ]);

    $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session]);

    expect($component->instance()->bandModeIdleSeconds())->toBeBetween(10 * 60, 10 * 60 + 5);
});

test('a session that just started is not idle', function () {
    $this->session->update(['start_time' => now()]);

    $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session]);

    expect($component->instance()->bandModeIdleSeconds())->toBeLessThan(5);
});

test('the logging page carries the band and mode check prompt', function () {
    $this->get(route('logging.session', $this->session))
        ->assertOk()
        ->assertSee('data-band-mode-check', false)
        ->assertSee('band_mode_check_after_ms: '.(LoggingInterface::BAND_MODE_CHECK_AFTER_SECONDS * 1000), false)
        ->assertSee("Yes, still on {$this->band->name} {$this->mode->name}");
});
