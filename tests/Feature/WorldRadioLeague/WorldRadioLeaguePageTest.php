<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Jobs\UploadToWorldRadioLeague;
use App\Livewire\Admin\WorldRadioLeague;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\User;
use App\Models\WorldRadioLeagueConnection;
use App\Models\WorldRadioLeagueContactSync;
use App\Models\WorldRadioLeagueUpload;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    DB::table('system_config')->insert(['key' => 'setup_completed', 'value' => 'true']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    $this->config = EventConfiguration::factory()
        ->for(Event::factory()->state(['name' => '2027 Field Day', 'start_time' => now()->subHour(), 'end_time' => now()->addHour()]))
        ->create(['callsign' => 'W1AW']);

    $this->manager = User::factory()->create()->assignRole('Event Manager');
});

function wrlAccount(array $overrides = []): array
{
    return ['data' => array_merge([
        'uid' => 'acct-1',
        'environment' => 'live',
        'membershipTier' => 'premium',
        'email' => 'club@example.com',
        'defaultLogbook' => ['logbookId' => 'book-1', 'resolution' => 'sole'],
        'limits' => ['importContactsPerDay' => 50000],
    ], $overrides)];
}

test('operators cannot open the page', function () {
    $this->actingAs(User::factory()->create()->assignRole('Operator'))
        ->get(route('admin.world-radio-league'))
        ->assertForbidden();
});

test('sits under External Loggers in the sidebar instead of having its own entry', function () {
    $response = $this->actingAs($this->manager)
        ->get(route('admin.world-radio-league'))
        ->assertOk();

    $html = $response->getContent();
    $sidebarLink = '/<a[^>]*class="[^"]*mary-active-menu[^"]*"[^>]*href="'.preg_quote(route('admin.external-loggers'), '/').'"/s';
    $sidebarLinkReversed = '/<a[^>]*href="'.preg_quote(route('admin.external-loggers'), '/').'"[^>]*class="[^"]*mary-active-menu/s';

    expect(preg_match($sidebarLink, $html) || preg_match($sidebarLinkReversed, $html))->toBeTrue()
        ->and(substr_count($html, 'href="'.route('admin.world-radio-league').'"'))->toBe(0);
});

test('event managers can open the page from a phone-friendly key form', function () {
    $this->actingAs($this->manager)
        ->get(route('admin.world-radio-league'))
        ->assertOk()
        ->assertSee('Connect to World Radio League')
        ->assertSee('autocapitalize="off"', false);
});

test('connecting checks the key, stores it encrypted, and picks the sole logbook', function () {
    Http::fake([
        'api.worldradioleague.com/v1/me' => Http::response(wrlAccount()),
        'api.worldradioleague.com/v1/logbooks*' => Http::response(['data' => [['id' => 'book-1', 'name' => 'Club log']], 'meta' => ['nextCursor' => null]]),
    ]);

    Livewire::actingAs($this->manager)->test(WorldRadioLeague::class)
        ->set('apiKey', ' wrl_live_secret ')
        ->call('connect')
        ->assertHasNoErrors()
        ->assertSet('logbookId', 'book-1')
        ->call('chooseLogbook')
        ->assertHasNoErrors()
        ->assertSee('Club log');

    $connection = WorldRadioLeagueConnection::sole();
    expect($connection->api_key)->toBe('wrl_live_secret')
        ->and($connection->logbook_name)->toBe('Club log')
        ->and($connection->account)->not->toHaveKey('email')
        ->and(DB::table('world_radio_league_connections')->value('api_key'))->not->toContain('wrl_live_secret');

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer wrl_live_secret'));
});

test('a refused key shows why and saves nothing', function () {
    Http::fake(['api.worldradioleague.com/v1/me' => Http::response(['error' => ['code' => 'MEMBERSHIP_REQUIRED', 'message' => 'Upgrade']], 403)]);

    Livewire::actingAs($this->manager)->test(WorldRadioLeague::class)
        ->set('apiKey', 'wrl_live_secret')
        ->call('connect')
        ->assertHasErrors('apiKey')
        ->assertSee('doesn&#039;t include the Developer API', false);

    expect(WorldRadioLeagueConnection::count())->toBe(0);
});

test('creating a logbook names it for the event and call sign', function () {
    WorldRadioLeagueConnection::factory()->create(['event_configuration_id' => $this->config->id, 'logbook_id' => null]);
    Http::fake(['api.worldradioleague.com/v1/logbooks' => Http::response(['data' => ['id' => 'book-9', 'name' => '2027 Field Day - W1AW']], 201)]);

    Livewire::actingAs($this->manager)->test(WorldRadioLeague::class)
        ->call('createLogbook')
        ->assertHasNoErrors();

    Http::assertSent(fn (Request $request) => $request['name'] === '2027 Field Day - W1AW' && $request['defaultCallSign'] === 'W1AW');
    expect(WorldRadioLeagueConnection::sole()->logbook_id)->toBe('book-9');
});

test('keeps the create logbook button after the event logbook is selected', function () {
    WorldRadioLeagueConnection::factory()->create([
        'event_configuration_id' => $this->config->id,
        'logbook_id' => 'book-9',
        'logbook_name' => '2027 Field Day - W1AW',
    ]);

    Livewire::actingAs($this->manager)->test(WorldRadioLeague::class)
        ->assertSeeHtml('wire:click="createLogbook"');
});

test('shows why World Radio League refused to create another logbook', function () {
    WorldRadioLeagueConnection::factory()->create(['event_configuration_id' => $this->config->id, 'logbook_id' => 'book-1']);
    Http::fake(['api.worldradioleague.com/v1/logbooks' => Http::response([
        'error' => ['code' => 'FORBIDDEN', 'message' => 'This API key has already created a logbook.'],
    ], 403)]);

    Livewire::actingAs($this->manager)->test(WorldRadioLeague::class)
        ->call('createLogbook')
        ->assertHasErrors('logbookId')
        ->assertSeeHtml('wire:click="createLogbook"');

    expect(WorldRadioLeagueConnection::sole()->logbook_id)->toBe('book-1');
});

test('the logbook card says how to use a WRL contest logbook', function () {
    WorldRadioLeagueConnection::factory()->create(['event_configuration_id' => $this->config->id]);

    Livewire::actingAs($this->manager)->test(WorldRadioLeague::class)
        ->assertSee('create a contest logbook in World Radio League first');
});

test('switching logbooks starts live sync over for the new one', function () {
    $connection = WorldRadioLeagueConnection::factory()->create(['event_configuration_id' => $this->config->id, 'logbook_id' => 'book-1']);
    WorldRadioLeagueContactSync::factory()->create(['event_configuration_id' => $this->config->id]);
    Http::fake(['api.worldradioleague.com/v1/logbooks' => Http::response(['data' => ['id' => 'book-2', 'name' => 'New']], 201)]);

    Livewire::actingAs($this->manager)->test(WorldRadioLeague::class)->call('createLogbook');

    expect(WorldRadioLeagueContactSync::count())->toBe(0)
        ->and($connection->fresh()->logbook_id)->toBe('book-2');
});

test('uploading queues one upload at a time', function () {
    Queue::fake();
    WorldRadioLeagueConnection::factory()->create(['event_configuration_id' => $this->config->id]);

    Livewire::actingAs($this->manager)->test(WorldRadioLeague::class)
        ->call('uploadLog')
        ->call('uploadLog')
        ->assertSeeHtml('data-test="wrl-upload-stage"');

    Queue::assertPushed(UploadToWorldRadioLeague::class, 1);
    expect(WorldRadioLeagueUpload::sole()->user_id)->toBe($this->manager->id);
});

test('live sync can be turned on and off', function () {
    $connection = WorldRadioLeagueConnection::factory()->create(['event_configuration_id' => $this->config->id]);

    $page = Livewire::actingAs($this->manager)->test(WorldRadioLeague::class)->call('toggleLiveSync');
    expect($connection->fresh()->live_sync_enabled)->toBeTrue();
    $page->assertSee('Waiting');

    $page->call('toggleLiveSync');
    expect($connection->fresh()->live_sync_enabled)->toBeFalse();
});

test('disconnecting deletes the key', function () {
    WorldRadioLeagueConnection::factory()->create(['event_configuration_id' => $this->config->id]);

    Livewire::actingAs($this->manager)->test(WorldRadioLeague::class)
        ->call('disconnect')
        ->assertSee('Connect to World Radio League');

    expect(WorldRadioLeagueConnection::count())->toBe(0);
});

test('the key never reaches the browser', function () {
    WorldRadioLeagueConnection::factory()->create(['event_configuration_id' => $this->config->id, 'api_key' => 'wrl_live_topsecret1234']);

    $this->actingAs($this->manager)
        ->get(route('admin.world-radio-league'))
        ->assertOk()
        ->assertSee('1234')
        ->assertDontSee('wrl_live_topsecret');
});

test('names each World Radio League import stage differently', function () {
    $stages = collect(['preparing', 'awaiting_upload', 'uploaded', 'queued', 'processing'])
        ->map(fn (string $status) => (new WorldRadioLeagueUpload(['status' => $status]))->stageDescription());

    expect($stages->unique())->toHaveCount(5)
        ->and($stages)->not->toContain((new WorldRadioLeagueUpload(['status' => 'something_new']))->stageDescription());
});

test('shows which stage a running upload is at, without the empty counts', function () {
    WorldRadioLeagueConnection::factory()->create(['event_configuration_id' => $this->config->id]);
    $upload = WorldRadioLeagueUpload::factory()->create([
        'event_configuration_id' => $this->config->id,
        'import_id' => 'imp-1',
        'status' => 'queued',
        'contact_count' => 1,
        'counts' => ['total' => 1, 'imported' => 0, 'duplicates' => 0, 'failed' => 0],
        'finished_at' => null,
    ]);

    Livewire::actingAs($this->manager)->test(WorldRadioLeague::class)
        ->assertSee($upload->stageDescription())
        ->assertSee('(1 QSO)')
        ->assertDontSee('already there');
});
