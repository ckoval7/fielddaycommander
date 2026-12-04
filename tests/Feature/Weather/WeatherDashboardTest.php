<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\CannedWeatherAlert;
use App\Livewire\Weather\WeatherDashboard;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Setting;
use App\Models\User;
use App\Services\EventContextService;
use App\Services\WeatherService;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Setting::set('weather.forecast', []);
    Setting::set('weather.manual_override', null);
    Setting::set('weather.alerts', []);
    Setting::set('weather.last_fetch', null);
    Setting::set('weather.units', 'imperial');
    Setting::set('weather.location', null);

    app(EventContextService::class)->clearCache();
});

test('dashboard is accessible to guests', function () {
    Livewire::test(WeatherDashboard::class)->assertOk();
});

test('dashboard drops side padding on mobile', function () {
    Livewire::test(WeatherDashboard::class)->assertSeeHtml('class="p-6 max-sm:px-0"');
});

test('dashboard renders for authenticated users', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertOk();
});

test('dashboard shows neutral empty state when no data and user lacks manage-weather', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertSet('hasData', false)
        ->assertSee('No weather data available');
});

test('dashboard shows manage-weather empty state hint when user has permission', function () {
    Permission::firstOrCreate(['name' => 'manage-weather']);
    $user = User::factory()->create();
    $user->givePermissionTo('manage-weather');

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertSet('hasData', false)
        ->assertSee('No weather data yet');
});

test('dashboard shows manage weather button for users with manage-weather permission', function () {
    Permission::firstOrCreate(['name' => 'manage-weather']);
    $user = User::factory()->create();
    $user->givePermissionTo('manage-weather');

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertSee('Manage Weather')
        ->assertSee(route('weather.manage'));
});

test('dashboard hides manage weather button for users without permission', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertDontSee('Manage Weather');
});

test('dashboard hides manage weather button for guests', function () {
    Livewire::test(WeatherDashboard::class)
        ->assertDontSee('Manage Weather');
});

test('dashboard shows current conditions when forecast data is present', function () {
    Setting::set('weather.forecast', [
        'current' => [
            'temperature_2m' => 72.5,
            'wind_speed_10m' => 12.0,
            'wind_gusts_10m' => 18.0,
            'precipitation' => 0.1,
            'weather_code' => 3,
        ],
        'hourly' => ['time' => [], 'temperature_2m' => [], 'precipitation_probability' => [], 'wind_speed_10m' => [], 'weather_code' => [], 'cape' => []],
        'daily' => ['time' => [], 'temperature_2m_max' => [], 'temperature_2m_min' => [], 'precipitation_probability_max' => [], 'wind_speed_10m_max' => [], 'wind_gusts_10m_max' => [], 'weather_code' => []],
    ]);

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertSet('hasData', true)
        ->assertSee('73°')
        ->assertSee('Overcast');
});

test('dashboard shows active alerts section when alerts are present', function () {
    Setting::set('weather.forecast', [
        'current' => ['temperature_2m' => 70.0, 'wind_speed_10m' => 5.0, 'wind_gusts_10m' => 10.0, 'precipitation' => 0.0, 'weather_code' => 0],
        'hourly' => ['time' => [], 'temperature_2m' => [], 'precipitation_probability' => [], 'wind_speed_10m' => [], 'weather_code' => [], 'cape' => []],
        'daily' => ['time' => [], 'temperature_2m_max' => [], 'temperature_2m_min' => [], 'precipitation_probability_max' => [], 'wind_speed_10m_max' => [], 'wind_gusts_10m_max' => [], 'weather_code' => []],
    ]);
    Setting::set('weather.alerts', [[
        'event' => 'Severe Thunderstorm Warning',
        'headline' => 'Severe Thunderstorm Warning for New Haven County',
        'description' => 'Damaging winds expected.',
        'severity' => 'Severe',
        'expires' => null,
    ]]);

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertSee('Severe Thunderstorm Warning for New Haven County');
});

test('dashboard shows instructions for a canned local alert', function () {
    Setting::set('weather.forecast', [
        'current' => ['temperature_2m' => 70.0, 'wind_speed_10m' => 5.0, 'wind_gusts_10m' => 10.0, 'precipitation' => 0.0, 'weather_code' => 0],
        'hourly' => ['time' => [], 'temperature_2m' => [], 'precipitation_probability' => [], 'wind_speed_10m' => [], 'weather_code' => [], 'cape' => []],
        'daily' => ['time' => [], 'temperature_2m_max' => [], 'temperature_2m_min' => [], 'precipitation_probability_max' => [], 'wind_speed_10m_max' => [], 'wind_gusts_10m_max' => [], 'weather_code' => []],
    ]);
    app(WeatherService::class)->setManualAlert(
        CannedWeatherAlert::LightningWithinTenMiles->headline(),
        CannedWeatherAlert::LightningWithinTenMiles->description(),
    );

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertSee(CannedWeatherAlert::LightningWithinTenMiles->headline())
        ->assertSee(CannedWeatherAlert::LightningWithinTenMiles->description());
});

test('dashboard hourly strip shows CAPE warning at or above 500', function () {
    Setting::set('weather.forecast', [
        'current' => ['temperature_2m' => 70.0, 'wind_speed_10m' => 5.0, 'wind_gusts_10m' => 10.0, 'precipitation' => 0.0, 'weather_code' => 2],
        'hourly' => [
            'time' => ['2026-06-28T14:00', '2026-06-28T15:00'],
            'temperature_2m' => [70.0, 71.0],
            'precipitation_probability' => [10, 20],
            'wind_speed_10m' => [8.0, 9.0],
            'weather_code' => [2, 2],
            'cape' => [600, 0],
        ],
        'daily' => ['time' => [], 'temperature_2m_max' => [], 'temperature_2m_min' => [], 'precipitation_probability_max' => [], 'wind_speed_10m_max' => [], 'wind_gusts_10m_max' => [], 'weather_code' => []],
    ]);

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertSee('Elevated Lightning Risk');
});

test('dashboard hourly strip shows significant CAPE warning at or above 1500', function () {
    Setting::set('weather.forecast', [
        'current' => ['temperature_2m' => 70.0, 'wind_speed_10m' => 5.0, 'wind_gusts_10m' => 10.0, 'precipitation' => 0.0, 'weather_code' => 2],
        'hourly' => [
            'time' => ['2026-06-28T14:00'],
            'temperature_2m' => [70.0],
            'precipitation_probability' => [10],
            'wind_speed_10m' => [8.0],
            'weather_code' => [2],
            'cape' => [1600],
        ],
        'daily' => ['time' => [], 'temperature_2m_max' => [], 'temperature_2m_min' => [], 'precipitation_probability_max' => [], 'wind_speed_10m_max' => [], 'wind_gusts_10m_max' => [], 'weather_code' => []],
    ]);

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertSee('Significant Lightning Risk');
});

test('dashboard hides hourly strip and daily cards when manual override is active', function () {
    Setting::set('weather.manual_override', [
        'temperature' => 75,
        'wind_speed' => 12,
        'wind_direction' => 'SW',
        'precipitation_chance' => 30,
        'notes' => 'Test note',
        'updated_by' => 'N1ABC',
        'updated_at' => now()->toIso8601String(),
    ]);

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertSet('isManual', true)
        ->assertDontSee('Next 12 Hours')
        ->assertDontSee('3-Day Forecast');
});

test('dashboard shows manual override active in footer', function () {
    Setting::set('weather.manual_override', [
        'temperature' => 75,
        'wind_speed' => 12,
        'wind_direction' => 'SW',
        'precipitation_chance' => 30,
        'notes' => '',
        'updated_by' => 'W1ABC',
        'updated_at' => now()->toIso8601String(),
    ]);

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertSet('isManual', true)
        ->assertSee('Manual override active')
        ->assertSee('W1ABC');
});

test('dashboard shows last fetch time in footer when using forecast data', function () {
    Setting::set('weather.forecast', [
        'current' => ['temperature_2m' => 70.0, 'wind_speed_10m' => 5.0, 'wind_gusts_10m' => 10.0, 'precipitation' => 0.0, 'weather_code' => 0],
        'hourly' => ['time' => [], 'temperature_2m' => [], 'precipitation_probability' => [], 'wind_speed_10m' => [], 'weather_code' => [], 'cape' => []],
        'daily' => ['time' => [], 'temperature_2m_max' => [], 'temperature_2m_min' => [], 'precipitation_probability_max' => [], 'wind_speed_10m_max' => [], 'wind_gusts_10m_max' => [], 'weather_code' => []],
    ]);
    Setting::set('weather.last_fetch', now()->subMinutes(5)->toIso8601String());

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertSee('Open-Meteo');
});

test('dashboard exposes mph windUnit by default', function () {
    Setting::set('weather.forecast', [
        'current' => ['temperature_2m' => 72.5, 'wind_speed_10m' => 12.0, 'wind_gusts_10m' => 18.0, 'precipitation' => 0.0, 'weather_code' => 0],
        'hourly' => ['time' => [], 'temperature_2m' => [], 'precipitation_probability' => [], 'wind_speed_10m' => [], 'weather_code' => [], 'cape' => []],
        'daily' => ['time' => [], 'temperature_2m_max' => [], 'temperature_2m_min' => [], 'precipitation_probability_max' => [], 'wind_speed_10m_max' => [], 'wind_gusts_10m_max' => [], 'weather_code' => []],
    ]);

    Livewire::test(WeatherDashboard::class)
        ->assertSet('windUnit', 'mph')
        ->assertSee('mph');
});

test('dashboard exposes km/h windUnit when metric setting is active', function () {
    Setting::set('weather.units', 'metric');
    Setting::set('weather.forecast', [
        'current' => ['temperature_2m' => 22.0, 'wind_speed_10m' => 20.0, 'wind_gusts_10m' => 30.0, 'precipitation' => 0.0, 'weather_code' => 0],
        'hourly' => ['time' => [], 'temperature_2m' => [], 'precipitation_probability' => [], 'wind_speed_10m' => [], 'weather_code' => [], 'cape' => []],
        'daily' => ['time' => [], 'temperature_2m_max' => [], 'temperature_2m_min' => [], 'precipitation_probability_max' => [], 'wind_speed_10m_max' => [], 'wind_gusts_10m_max' => [], 'weather_code' => []],
    ]);

    Livewire::test(WeatherDashboard::class)
        ->assertSet('windUnit', 'km/h')
        ->assertSee('km/h');
});

// --- Open-Meteo disabled redirect ---

test('dashboard redirects to dashboard route when Open-Meteo disabled and no manual override', function () {
    Setting::set('weather.openmeteo_enabled', false);
    Setting::set('weather.manual_override', null);

    Livewire::test(WeatherDashboard::class)
        ->assertRedirect(route('dashboard'));
});

test('dashboard does not redirect when Open-Meteo disabled but manual override is active', function () {
    Setting::set('weather.openmeteo_enabled', false);
    Setting::set('weather.manual_override', [
        'temperature' => 75,
        'wind_speed' => 12,
        'wind_direction' => 'SW',
        'precipitation_chance' => 30,
        'notes' => '',
        'updated_by' => 'W1AW',
        'updated_at' => now()->toIso8601String(),
    ]);

    Livewire::test(WeatherDashboard::class)
        ->assertOk();
});

test('dashboard does not redirect when Open-Meteo is enabled', function () {
    Setting::set('weather.openmeteo_enabled', true);
    Setting::set('weather.manual_override', null);

    Livewire::test(WeatherDashboard::class)
        ->assertOk();
});

test('dashboard in demo mode reads forecast and alerts from shared cache', function () {
    config()->set('demo.enabled', true);
    cache()->put('weather:demo:forecast', [
        'current' => ['temperature_2m' => 68.0, 'weather_code' => 0, 'is_day' => 1, 'wind_speed_10m' => 5.0, 'wind_gusts_10m' => 10.0, 'precipitation' => 0.0],
        'hourly' => ['time' => [], 'temperature_2m' => [], 'precipitation_probability' => [], 'wind_speed_10m' => [], 'weather_code' => [], 'cape' => []],
        'daily' => ['time' => [], 'temperature_2m_max' => [], 'temperature_2m_min' => [], 'precipitation_probability_max' => [], 'wind_speed_10m_max' => [], 'wind_gusts_10m_max' => [], 'weather_code' => []],
    ], now()->addHour());
    cache()->put('weather:demo:last_fetch', '2026-04-16T12:00:00+00:00', now()->addHour());
    cache()->put('weather:demo:alerts', [[
        'event' => 'Severe Thunderstorm Warning',
        'headline' => 'Shared',
        'description' => '',
        'severity' => 'Severe',
        'expires' => null,
        'severity_level' => 'yellow',
    ]], now()->addHour());

    Livewire::test(WeatherDashboard::class)
        ->assertSet('hasData', true);
});

test('dashboard header shows city and state from active event configuration', function () {
    $event = Event::factory()->create([
        'start_time' => now()->subHour(),
        'end_time' => now()->addHours(23),
    ]);
    EventConfiguration::factory()->create([
        'event_id' => $event->id,
        'latitude' => 41.3083,
        'longitude' => -72.9279,
        'city' => 'New Haven',
        'state' => 'CT',
    ]);
    app(EventContextService::class)->clearCache();

    Livewire::test(WeatherDashboard::class)
        ->assertSet('locationLabel', 'New Haven, CT')
        ->assertSee('Weather for New Haven, CT');
});

test('dashboard header falls back to plain Weather when no city or state configured', function () {
    $event = Event::factory()->create([
        'start_time' => now()->subHour(),
        'end_time' => now()->addHours(23),
    ]);
    EventConfiguration::factory()->create([
        'event_id' => $event->id,
        'city' => null,
        'state' => null,
    ]);
    app(EventContextService::class)->clearCache();

    Livewire::test(WeatherDashboard::class)
        ->assertSet('locationLabel', null)
        ->assertSee('Weather')
        ->assertDontSee('Weather for');
});

test('dashboard header is plain Weather when no event is configured', function () {
    Livewire::test(WeatherDashboard::class)
        ->assertSet('locationLabel', null)
        ->assertSee('Weather')
        ->assertDontSee('Weather for');
});

test('dashboard header prefers NWS-sourced location over event configuration', function () {
    Setting::set('weather.location', ['city' => 'Madison', 'state' => 'CT']);

    $event = Event::factory()->create([
        'start_time' => now()->subHour(),
        'end_time' => now()->addHours(23),
    ]);
    EventConfiguration::factory()->create([
        'event_id' => $event->id,
        'city' => 'New Haven',
        'state' => 'CT',
    ]);
    app(EventContextService::class)->clearCache();

    Livewire::test(WeatherDashboard::class)
        ->assertSet('locationLabel', 'Madison, CT')
        ->assertSee('Weather for Madison, CT');
});

test('dashboard header uses NWS location even with no event configuration', function () {
    Setting::set('weather.location', ['city' => 'Madison', 'state' => 'CT']);

    Livewire::test(WeatherDashboard::class)
        ->assertSet('locationLabel', 'Madison, CT')
        ->assertSee('Weather for Madison, CT');
});

test('dashboard shows active alerts even when there is no forecast', function () {
    Setting::set('weather.alerts', [[
        'event' => 'Local Alert',
        'headline' => 'Lightning within 10 miles',
        'description' => 'Lightning within 10 miles',
        'severity' => 'Severe',
        'expires' => null,
    ]]);

    Livewire::actingAs(User::factory()->create())
        ->test(WeatherDashboard::class)
        ->assertSet('hasData', false)
        ->assertSee('Active Alerts')
        ->assertSee('Lightning within 10 miles');
});

test('gust highlight threshold follows the wind unit', function (string $units, float $gust, bool $highlighted) {
    Setting::set('weather.units', $units);
    Setting::set('weather.forecast', [
        'current' => ['temperature_2m' => 20.0, 'wind_speed_10m' => 10.0, 'wind_gusts_10m' => $gust, 'precipitation' => 0.0, 'weather_code' => 0],
        'hourly' => ['time' => [], 'temperature_2m' => [], 'precipitation_probability' => [], 'wind_speed_10m' => [], 'weather_code' => [], 'cape' => []],
        'daily' => ['time' => [], 'temperature_2m_max' => [], 'temperature_2m_min' => [], 'precipitation_probability_max' => [], 'wind_speed_10m_max' => [], 'wind_gusts_10m_max' => [], 'weather_code' => []],
    ]);

    $test = Livewire::actingAs(User::factory()->create())->test(WeatherDashboard::class);

    $highlighted
        ? $test->assertSeeHtml('text-warning font-medium">gusts')
        : $test->assertDontSeeHtml('text-warning font-medium">gusts');
})->with([
    'metric 25 km/h is not highlighted' => ['metric', 25.0, false],
    'metric 40 km/h is highlighted' => ['metric', 40.0, true],
    'imperial 25 mph is highlighted' => ['imperial', 25.0, true],
    'imperial 24 mph is not highlighted' => ['imperial', 24.0, false],
]);

test('the empty state says the location is set when the site has one', function () {
    Permission::firstOrCreate(['name' => 'manage-weather']);
    $user = User::factory()->create();
    $user->givePermissionTo('manage-weather');
    $primary = Event::factory()->create(['start_time' => now()->subHour(), 'end_time' => now()->addHours(23)]);
    EventConfiguration::factory()->create(['event_id' => $primary->id, 'latitude' => 41.7, 'longitude' => -72.7, 'state' => 'CT']);
    $linked = Event::factory()->create(['start_time' => now()->subHour(), 'end_time' => now()->addHours(23), 'linked_event_id' => $primary->id]);
    EventConfiguration::factory()->create(['event_id' => $linked->id, 'latitude' => null, 'longitude' => null, 'state' => null]);
    app(EventContextService::class)->setViewingEvent($linked->id);

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertSee('location is set')
        ->assertDontSee('Set the latitude, longitude, and state');
});

test('the empty state names the site event to set a location on', function () {
    Permission::firstOrCreate(['name' => 'manage-weather']);
    $user = User::factory()->create();
    $user->givePermissionTo('manage-weather');
    $primary = Event::factory()->create(['name' => 'Site Primary', 'start_time' => now()->subHour(), 'end_time' => now()->addHours(23)]);
    EventConfiguration::factory()->create(['event_id' => $primary->id, 'latitude' => null, 'longitude' => null, 'state' => null]);
    $linked = Event::factory()->create(['name' => 'Second Call', 'start_time' => now()->subHour(), 'end_time' => now()->addHours(23), 'linked_event_id' => $primary->id]);
    EventConfiguration::factory()->create(['event_id' => $linked->id, 'latitude' => null, 'longitude' => null, 'state' => null]);
    app(EventContextService::class)->setViewingEvent($linked->id);

    Livewire::actingAs($user)
        ->test(WeatherDashboard::class)
        ->assertSee('Set the latitude, longitude, and state in Site Primary')
        ->assertDontSee('Second Call’s settings');
});
