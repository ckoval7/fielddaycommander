<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Band;
use App\Models\Contact;
use App\Models\OperatingSession;
use Tests\Browser\Support\FieldDayScene;

/*
 * The sub-mode stays set between contacts, and also when the operator
 * leaves the logging page and comes back to the same session.
 */

beforeEach(function () {
    $this->scene = FieldDayScene::create();
    $this->actingAs($this->scene->admin);
});

it('keeps the sub-mode after leaving the session and coming back', function () {
    $path = test()->scene->path('/logging/session/{session}');

    $page = visit($path)->on()->desktop()->resize(1280, 800)
        ->assertNoJavaScriptErrors();

    $page->type('#log-submode', 'USB');
    $page->wait(0.2);

    $page->navigate('/logbook');
    $page->navigate($path);
    $page->assertValue('#log-submode', 'USB');

    $page->script('() => location.reload()');
    $page->wait(1.5);
    $page->assertValue('#log-submode', 'USB');

    $page->type('#exchange-input', 'K9ZZZ 2A CT')->keys('#exchange-input', 'Enter');
    $page->wait(4);

    expect(Contact::where('callsign', 'K9ZZZ')->value('submode'))->toBe('USB');
});

it('shows the saved sub-mode in the phone layout too', function () {
    $path = test()->scene->path('/logging/session/{session}');

    $page = visit($path)->on()->desktop()->resize(1280, 800);
    $page->type('#log-submode', 'LSB');
    $page->wait(0.2);

    $page->resize(390, 844);
    $page->navigate($path);
    $page->wait(0.5);

    $visible = '() => [...document.querySelectorAll("[data-submode-input]")].find((i) => i.offsetParent !== null)?.value';
    expect($page->script($visible))->toBe('LSB');
});

it('carries the sub-mode to the new session on a band change in the same mode', function () {
    $scene = test()->scene;
    $forty = Band::where('name', '40m')->value('id');

    $page = visit($scene->path('/logging/session/{session}'))->on()->desktop()->resize(1280, 800)
        ->assertNoJavaScriptErrors();
    $page->type('#log-submode', 'USB');
    $page->wait(0.2);

    $page->script("() => Alpine.\$data(document.querySelector('[x-data^=\"contactQueue\"]')).switchBandMode({$forty}, {$scene->session->mode_id})");
    $page->wait(2);

    $next = OperatingSession::where('station_id', $scene->session->station_id)->whereNull('end_time')->latest('id')->first();
    expect($next->id)->not->toBe($scene->session->id)
        ->and($next->band_id)->toBe($forty);

    $page->assertPathIs("/logging/session/{$next->id}");
    $page->assertValue('#log-submode', 'USB');
});
