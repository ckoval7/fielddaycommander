<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Band;
use App\Models\Contact;
use App\Models\Event;
use App\Models\Mode;
use App\Models\OperatingSession;
use App\Models\Station;
use App\Models\User;
use Tests\Browser\Support\Browser;
use Tests\Browser\Support\FieldDayScene;
use Tests\Browser\Support\LayoutAudit;

/*
 * Screens for members operating from home, and the GOTA certificates.
 */

it('lays out the screens for members operating from home', function (string $screen, int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $member = $scene->addHomeMembers();
    $event = $scene->event->fresh();

    $path = match ($screen) {
        'my field day' => '/my-field-day',
        'home members' => $scene->path('/events/{event}/home-members'),
        'join page' => route('home-entry.join', $event->aggregate_join_token, false),
    };

    match ($screen) {
        'my field day' => $this->actingAs($member),
        'home members' => $this->actingAs($scene->admin),
        'join page' => null,
    };

    $page = Browser::visitAt($path, $width, $height, $touch);
    $page->assertSee($screen === 'home members' ? 'N1PND' : ($screen === 'join page' ? 'Podunk Hollow Amateur Radio Club' : 'K1HOM'));
    LayoutAudit::assertClean($page);
})->with(['my field day', 'home members', 'join page'])->with('viewports');

it('lays out the shared screens for a member in home mode', function (string $path, int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->addHomeMembers());

    $page = Browser::visitAt($path, $width, $height, $touch);
    $page->assertSee('Home mode')->assertSee('K1HOM');
    LayoutAudit::assertClean($page);
})->with([
    'logbook with station picker' => '/logbook',
    'section map with station picker' => '/section-map',
    'site safety' => '/site-safety',
    'gallery' => '/gallery',
])->with('viewports');

it('lays out site mode and the club site station question', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $scene->addHomeMembers();
    $this->actingAs(User::where('call_sign', 'N1PND')->firstOrFail());

    $page = Browser::visitAt('/logging', $width, $height, $touch);
    $page->click('Switch to club site');
    $page->wait(1);
    $page->navigate('/logging');
    $page->assertSee('Site mode');
    LayoutAudit::assertClean($page);

    $page->script('() => [...document.querySelectorAll("button")].find((b) => (b.getAttribute("wire:click") || "").startsWith("selectStation")).click()');
    $page->wait(1);
    $page->assertSee('Are you at the club site?')->screenshot(false, "home-site-question-{$width}");
    LayoutAudit::assertClean($page);
})->with('viewports');

it('lays out the dashboard invite to join from home', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $scene->addHomeMembers();
    $this->actingAs($scene->admin);

    $page = Browser::visitAt('/', $width, $height, $touch);
    $page->assertPresent('[data-home-entry-invite]');
    LayoutAudit::assertClean($page);
})->with('viewports');

it('lays out the countdown on a home entry without the club setup tasks', function (string $who, int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $member = $scene->addHomeMembers();
    // Move the club event and its home entries to the day after tomorrow.
    Event::query()->whereKey($scene->event->id)->orWhere('club_event_id', $scene->event->id)
        ->update(['start_time' => now()->addDays(2), 'end_time' => now()->addDays(3)]);
    $this->actingAs($who === 'member' ? $member : $scene->admin);

    $page = Browser::visitAt('/', $width, $height, $touch);
    $page->assertSee('Starts in');
    if ($who === 'member') {
        $page->assertDontSee('Setup Checklist')->assertDontSee('Invite participants');
    } else {
        $page->assertSee('Setup Checklist')->assertSee('Invite participants');
    }
    LayoutAudit::assertClean($page);
    $page->screenshot(false, "home-entry-countdown-{$who}-{$width}");
})->with(['member', 'admin'])->with('viewports');

it('lays out my field day while editing the entry', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->addHomeMembers());

    $page = Browser::visitAt('/my-field-day', $width, $height, $touch);
    $page->press('Change details')->assertSee('Save');
    LayoutAudit::assertClean($page);
})->with('viewports');

/**
 * Adds a GOTA station with an open session for the admin and two visitors'
 * contacts, so the GOTA certificate screens have something to show.
 */
function withGotaVisitors(FieldDayScene $scene): OperatingSession
{
    $scene->config->update(['has_gota_station' => true, 'gota_callsign' => 'W1AW/GOTA']);
    $station = Station::factory()->gota()->create(['event_configuration_id' => $scene->config->id, 'name' => 'GOTA']);
    $session = OperatingSession::factory()->active()->create([
        'station_id' => $station->id,
        'operator_user_id' => $scene->admin->id,
        'band_id' => Band::where('name', '20m')->value('id'),
        'mode_id' => Mode::where('name', 'Phone')->value('id'),
        'power_watts' => 100,
        'qso_count' => 0,
    ]);

    foreach ([['Maya', 'Chen', 'K8OH', 30], ['Alexandria', 'Montgomery-Fitzgerald', 'N7SEA', 20], ['Alexandria', 'Montgomery-Fitzgerald', 'VE3GH', 10]] as [$first, $last, $call, $ago]) {
        Contact::factory()->gota()->create([
            'event_configuration_id' => $scene->config->id,
            'operating_session_id' => $session->id,
            'logger_user_id' => $scene->admin->id,
            'callsign' => $call,
            'qso_time' => now()->subMinutes($ago),
            'is_duplicate' => false,
            'gota_operator_first_name' => $first,
            'gota_operator_last_name' => $last,
            'gota_operator_callsign' => null,
        ]);
    }

    return $session;
}

it('lays out the GOTA certificates on Reports', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    withGotaVisitors($scene);
    $this->actingAs($scene->admin);

    // With a mail server set up, the share dialog also shows Send.
    config(['mail.default' => 'smtp']);

    $page = Browser::visitAt('/reports', $width, $height, $touch);

    $page->assertSee('GOTA Certificates')->assertSee('Montgomery-Fitzgerald');
    LayoutAudit::assertClean($page);

    $page->script('() => [...document.querySelectorAll("button")].find((b) => b.textContent.trim() === "Certificate").click()');
    $page->wait(1);

    $page->assertSee('Certificate for Alexandria Montgomery-Fitzgerald')->assertSee('Send');
    LayoutAudit::assertClean($page);
})->with('viewports');

it('lays out the GOTA certificate dialog on the logging screen', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $session = withGotaVisitors($scene);
    $this->actingAs($scene->admin);
    // With a mail server set up, the dialog also shows Send.
    config(['mail.default' => 'smtp']);

    $page = Browser::visitAt("/logging/session/{$session->id}", $width, $height, $touch);
    LayoutAudit::assertClean($page);

    $page->script('() => [...document.querySelectorAll("button")].find((b) => b.textContent.trim() === "Certificate").click()');
    $page->wait(1);

    $page->assertSee('Certificate for Alexandria Montgomery-Fitzgerald')->assertSee('Send');
    LayoutAudit::assertClean($page);
})->with('viewports');

it('lays out the GOTA certificate designs in Site Branding', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = Browser::visitAt('/settings', $width, $height, $touch);
    $page->script('() => [...document.querySelectorAll("[role=tab], a, button")].find((b) => b.textContent.trim() === "Site Branding").click()');
    $page->wait(1);

    $page->assertSee('GOTA Certificate')->assertSee('Woodland');
    LayoutAudit::assertClean($page);
})->with('viewports');
