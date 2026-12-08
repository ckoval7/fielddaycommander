<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Tests\Browser\Support\Browser;
use Tests\Browser\Support\FieldDayScene;
use Tests\Browser\Support\LayoutAudit;

/*
 * Public screens, Winter Field Day screens and the public pages for a site
 * running two linked callsigns.
 */

it('lays out public screens cleanly', function (string $path, int $width, int $height, bool $touch) {
    FieldDayScene::create();

    LayoutAudit::assertClean(Browser::visitAt($path, $width, $height, $touch));
})->with([
    'login' => '/login',
    'public page' => '/public',
    'guestbook kiosk' => '/guestbook/kiosk',
    'station mode' => '/station-mode',
])->with('viewports');

it('lays out Winter Field Day screens cleanly', function (string $path, int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create('WFD');
    $this->actingAs($scene->admin);

    LayoutAudit::assertClean(Browser::visitAt($scene->path($path), $width, $height, $touch));
})->with([
    'dashboard' => '/',
    'event guestbook' => '/events/{event}/guestbook',
    'scoring' => '/scoring',
    'reports' => '/reports',
    'event' => '/events/{event}',
])->with('viewports');

it('lays out the public page for a site running two linked callsigns', function (string $path, int $width, int $height, bool $touch) {
    FieldDayScene::create()->linkSecondCallsign();

    $page = Browser::visitAt($path, $width, $height, $touch);
    $page->assertSee('K1ABC');
    LayoutAudit::assertClean($page);
})->with([
    'public page' => '/public',
    'interest form' => '/interest',
])->with('viewports');
