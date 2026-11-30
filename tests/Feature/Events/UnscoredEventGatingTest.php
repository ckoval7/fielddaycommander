<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Reports\ReportsIndex;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\User;
use App\Services\DashboardService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    DB::table('system_config')->insert([
        'key' => 'setup_completed',
        'value' => 'true',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Permission::firstOrCreate(['name' => 'view-reports']);

    $this->user = User::factory()->create();
    $this->user->givePermissionTo('view-reports');
});

function activeEventConfiguration(bool $scored): EventConfiguration
{
    $event = ($scored ? Event::factory() : Event::factory()->publicService())->create([
        'start_time' => now()->subHours(2),
        'end_time' => now()->addHours(6),
    ]);

    return ($scored ? EventConfiguration::factory() : EventConfiguration::factory()->publicService())
        ->create(['event_id' => $event->id]);
}

test('contest-only pages return 404 for an unscored event', function (string $uri) {
    activeEventConfiguration(scored: false);

    $this->actingAs($this->user)->get($uri)->assertNotFound();
})->with([
    'scoring' => '/scoring',
    'section map' => '/section-map',
    'cabrillo' => '/reports/cabrillo',
    'wfd summary' => '/reports/wfd-event-summary',
    'submission sheet' => '/reports/submission-sheet',
    'bulletin' => '/w1aw-bulletin',
    'adif' => '/reports/adif',
    'logbook' => '/logbook',
    'logbook export' => '/logbook/export',
]);

test('contact logging returns 404 for an unscored event', function (string $uri) {
    Permission::firstOrCreate(['name' => 'log-contacts']);
    Permission::firstOrCreate(['name' => 'import-contacts']);
    $this->user->givePermissionTo(['log-contacts', 'import-contacts']);
    activeEventConfiguration(scored: false);

    $this->actingAs($this->user)->get($uri)->assertNotFound();
})->with([
    'station select' => '/logging',
    'transcribe' => '/logging/transcribe',
    'external loggers' => '/admin/external-loggers',
    'adif import' => '/admin/import/adif',
]);

test('the nav offers the net log instead of the contact log for an unscored event', function () {
    Permission::firstOrCreate(['name' => 'log-contacts']);
    $this->user->givePermissionTo('log-contacts');
    $config = activeEventConfiguration(scored: false);

    $this->actingAs($this->user)->get('/reports')
        ->assertOk()
        ->assertDontSee('href="'.route('logging.station-select').'"', false)
        ->assertDontSee('href="'.route('logbook.index').'"', false)
        ->assertSee('href="'.route('events.net-log', $config->event_id).'"', false);
});

test('contest pages stay available for a scored event', function (string $uri) {
    activeEventConfiguration(scored: true);

    $this->actingAs($this->user)->get($uri)->assertOk();
})->with([
    'scoring' => '/scoring',
    'section map' => '/section-map',
    'cabrillo' => '/reports/cabrillo',
]);

test('the ADIF export stays available for a scored event', function () {
    activeEventConfiguration(scored: true);

    $this->actingAs($this->user)->get('/reports/adif')->assertOk();
});

test('the nav hides scoring links for an unscored event', function () {
    activeEventConfiguration(scored: false);

    $this->actingAs($this->user)->get('/reports')
        ->assertOk()
        ->assertDontSee('href="/scoring"', false)
        ->assertDontSee('href="'.route('section-map').'"', false);
});

test('the nav shows scoring links for a scored event', function () {
    activeEventConfiguration(scored: true);

    $this->actingAs($this->user)->get('/reports')
        ->assertOk()
        ->assertSee('href="/scoring"', false)
        ->assertSee('href="'.route('section-map').'"', false);
});

test('reports hide contest exports for an unscored event', function () {
    activeEventConfiguration(scored: false);

    Livewire::actingAs($this->user)->test(ReportsIndex::class)
        ->assertDontSee(route('reports.cabrillo'))
        ->assertDontSee(route('reports.wfd-event-summary'))
        ->assertDontSee(route('reports.submission-sheet'))
        ->assertDontSee('Sections Worked')
        ->assertDontSee(route('reports.adif'))
        ->assertDontSee(route('logbook.export'))
        ->assertDontSee('QSO Rate by Hour')
        ->assertSee(route('reports.ics-309'))
        ->assertSee('Public Service / Other');
});

test('scored-only dashboard widgets are recognised', function () {
    $service = app(DashboardService::class);

    expect($service->isScoredOnly(['type' => 'sections_worked', 'config' => []]))->toBeTrue()
        ->and($service->isScoredOnly(['type' => 'stat_card', 'config' => ['metric' => 'total_score']]))->toBeTrue()
        ->and($service->isScoredOnly(['type' => 'stat_card', 'config' => ['metric' => 'qso_count']]))->toBeTrue()
        ->and($service->isScoredOnly(['type' => 'progress_bar', 'config' => ['metric' => 'class_target']]))->toBeTrue()
        ->and($service->isScoredOnly(['type' => 'info_card', 'config' => ['info_type' => 'operating_class']]))->toBeTrue()
        ->and($service->isScoredOnly(['type' => 'list_widget', 'config' => ['list_type' => 'recent_contacts']]))->toBeTrue()
        ->and($service->isScoredOnly(['type' => 'chart', 'config' => []]))->toBeTrue()
        ->and($service->isScoredOnly(['type' => 'stat_card', 'config' => ['metric' => 'operators_count']]))->toBeTrue()
        ->and($service->isScoredOnly(['type' => 'stat_card', 'config' => ['metric' => 'guestbook_count']]))->toBeFalse()
        ->and($service->isScoredOnly(['type' => 'list_widget', 'config' => ['list_type' => 'equipment_status']]))->toBeFalse()
        ->and($service->isScoredOnly(['type' => 'info_card', 'config' => ['info_type' => 'location']]))->toBeFalse()
        ->and($service->isScoredOnly(['type' => 'timer', 'config' => []]))->toBeFalse();
});

test('the TV dashboard drops scored-only widgets for an unscored event', function () {
    activeEventConfiguration(scored: false);

    $widgets = $this->get(route('dashboard.tv'))->assertOk()->viewData('widgets');

    expect($widgets->pluck('type'))->not->toContain('sections_worked')
        ->and($widgets->pluck('config.metric')->filter())->not->toContain('total_score');
});

test('the public page leaves out live contest stats for an unscored event', function () {
    activeEventConfiguration(scored: false);

    $this->get(route('public.landing'))
        ->assertOk()
        ->assertDontSee('Live Stats')
        ->assertDontSee('No active event at this time');
});

test('the public page shows live stats for a scored event', function () {
    activeEventConfiguration(scored: true);

    $this->get(route('public.landing'))->assertOk()->assertSee('Live Stats');
});

test('the default net traffic widget shows only at unscored events', function () {
    $service = app(DashboardService::class);
    $netTraffic = collect(config('dashboard.default_dashboards.user.widgets'))->firstWhere('id', 'net-traffic');
    $added = ['type' => 'list_widget', 'config' => ['list_type' => 'net_traffic']];

    expect($netTraffic)->not->toBeNull()
        ->and($service->isHiddenForEvent($netTraffic, eventIsScored: true))->toBeTrue()
        ->and($service->isHiddenForEvent($netTraffic, eventIsScored: false))->toBeFalse()
        ->and($service->isHiddenForEvent($added, eventIsScored: true))->toBeFalse()
        ->and($service->isHiddenForEvent(['type' => 'sections_worked', 'config' => []], eventIsScored: false))->toBeTrue();
});

test('the default station status widget shows only at unscored events', function () {
    $stationStatus = collect(config('dashboard.default_dashboards.user.widgets'))->firstWhere('id', 'station-status');

    expect($stationStatus['config']['list_type'])->toBe('station_status')
        ->and(app(DashboardService::class)->isHiddenForEvent($stationStatus, eventIsScored: true))->toBeTrue()
        ->and(app(DashboardService::class)->isHiddenForEvent($stationStatus, eventIsScored: false))->toBeFalse();
});
