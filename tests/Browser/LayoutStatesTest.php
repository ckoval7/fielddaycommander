<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Setting;
use App\Models\StationDevice;
use App\Models\WorldRadioLeagueConnection;
use App\Models\WorldRadioLeagueUpload;
use App\Services\UpdateCheckService;
use App\Support\StationMode;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\URL;
use Tests\Browser\Support\Browser;
use Tests\Browser\Support\FieldDayScene;
use Tests\Browser\Support\LayoutAudit;

/*
 * States that only appear after an action or in a particular setup: relays
 * over HTTP and HTTPS, the station picker, selected logbook rows, modals,
 * station mode on an enrolled browser and the update banner.
 */

it('lays out the relays screen over plain HTTP from another computer', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = visit('/relays', ['extraHTTPHeaders' => [['name' => 'X-Forwarded-For', 'value' => '192.168.1.20']]]);
    $page = ($touch ? $page->on()->mobile() : $page->on()->desktop())->resize($width, $height);

    $page->assertSee('HTTPS required for relays');
    LayoutAudit::assertClean($page);
})->with('viewports');

it('lays out the relays screen over HTTPS, with the form and a new code', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    // The test server is plain HTTP, so stand in for a TLS proxy. Assets stay
    // relative, since the browser can't reach them at an https:// address.
    URL::useAssetOrigin('/');
    $page = visit('/relays', ['extraHTTPHeaders' => [['name' => 'X-Forwarded-Proto', 'value' => 'https']]]);
    $page = ($touch ? $page->on()->mobile() : $page->on()->desktop())->resize($width, $height);

    $page->assertSee('Enroll a relay');
    LayoutAudit::assertClean($page);

    $page->type('input[maxlength="50"]', 'Phone Tent Laptop')
        ->press('Create Code')
        ->assertSee('Enter this code in the relay');
    LayoutAudit::assertClean($page);
})->with('viewports');

it('lays out the station picker cleanly', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $scene->session->update(['end_time' => now()]);
    $this->actingAs($scene->admin);

    LayoutAudit::assertClean(Browser::visitAt('/logging', $width, $height, $touch));
})->with('viewports');

it('lays out the logbook with rows selected', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = Browser::visitAt('/logbook', $width, $height, $touch);
    $page->script('() => document.querySelector(\'[aria-label="Select all contacts on this page"]\').click()');

    LayoutAudit::assertClean($page);
})->with('viewports');

it('keeps a modal\'s buttons clear of the validation summary', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = Browser::visitAt('/users', $width, $height, $touch);
    $page->script('() => [...document.querySelectorAll("button")].find((b) => b.textContent.includes("Add User")).click()');
    $page->wait(0.8);
    $page->script('() => [...document.querySelectorAll(".modal-box button")].find((b) => b.textContent.includes("Create User")).click()');
    $page->wait(0.8);

    LayoutAudit::assertClean($page, skip: ['gutter']);
})->with('viewports');

it('lays out the add a radio modal on the station form, with bands open', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = Browser::visitAt('/stations/create', $width, $height, $touch);
    $page->script('() => [...document.querySelectorAll("button")].find((b) => b.textContent.includes("Add a Radio")).click()');
    $page->wait(0.8);
    $page->script('() => document.querySelector(".modal-box details summary").click()');
    $page->wait(0.3);

    $page->assertSee('70cm');
    LayoutAudit::assertClean($page, skip: ['gutter']);
})->with('viewports');

it('lays out station mode on an enrolled browser', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $token = str_repeat('a', 64);
    StationDevice::create([
        'station_id' => $scene->station->id,
        'token_hash' => StationDevice::hashToken($token),
        'name' => 'Front table laptop',
        'enrolled_by_user_id' => $scene->admin->id,
    ]);
    $cookie = encrypt(CookieValuePrefix::create(StationMode::COOKIE, app('encrypter')->getKey()).$token, false);

    $page = Browser::visitAt('/login', $width, $height, $touch);
    $page->script("() => { document.cookie = 'station_device={$cookie}; path=/'; location.href = '/station-mode'; }");
    $page->wait(1.5);

    expect($page->url())->toContain('/station-mode');
    LayoutAudit::assertClean($page);
})->with('viewports');

it('lays out the update banner on the dashboard', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);
    config(['app.version' => '26.12.1', 'services.updates.enabled' => true]);
    Setting::set(UpdateCheckService::LATEST_KEY, [
        'version' => '26.12.2',
        'notes_url' => 'https://github.com/ckoval7/fielddaycommander/releases/tag/v26.12.2',
        'security_versions' => ['26.12.2'],
        'checked_at' => now()->toIso8601String(),
    ]);

    $page = Browser::visitAt('/', $width, $height, $touch);

    $page->assertSee('26.12.2');
    LayoutAudit::assertClean($page);
})->with('viewports');

it('lays out the World Radio League screen when connected, uploaded and syncing', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    WorldRadioLeagueConnection::factory()->syncing()->create([
        'event_configuration_id' => $scene->config->id,
        'logbook_name' => '2027 ARRL Field Day - W1AW',
        'last_synced_at' => now()->subMinute(),
        'last_error_code' => 'NETWORK',
    ]);
    WorldRadioLeagueUpload::factory()->create([
        'event_configuration_id' => $scene->config->id,
        'import_id' => 'imp-1',
        'status' => 'complete',
        'contact_count' => 412,
        'skipped_count' => 3,
        'counts' => ['total' => 412, 'imported' => 400, 'duplicates' => 12, 'failed' => 0],
        'finished_at' => now()->subMinutes(5),
    ]);

    $page = Browser::visitAt('/admin/world-radio-league', $width, $height, $touch);

    $page->assertSee('2027 ARRL Field Day - W1AW');
    LayoutAudit::assertClean($page);
})->with('viewports');

it('opens and closes the external logger cards, and keeps them that way', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = Browser::visitAt('/admin/external-loggers', $width, $height, $touch);
    $page->assertMissing('#external-logger-n3fjp-details');

    foreach (['n3fjp', 'n1mm', 'wsjtx', 'fdserver', 'udp-adif'] as $listener) {
        $page->click("[aria-controls=\"external-logger-{$listener}-details\"]")
            ->assertVisible("#external-logger-{$listener}-details");
    }
    $page->wait(1);
    LayoutAudit::assertClean($page);

    $page->click('[aria-controls="external-logger-n1mm-details"]')
        ->wait(1)
        ->assertMissing('#external-logger-n1mm-details');

    // A status poll re-renders the page every 5 seconds and must leave the cards alone.
    $page->wait(6)
        ->assertMissing('#external-logger-n1mm-details')
        ->assertVisible('#external-logger-n3fjp-details')
        ->assertAttribute('[aria-controls="external-logger-n3fjp-details"]', 'aria-expanded', 'true');

    $page->refresh()
        ->assertVisible('#external-logger-n3fjp-details')
        ->assertMissing('#external-logger-n1mm-details');
})->with('viewports');
