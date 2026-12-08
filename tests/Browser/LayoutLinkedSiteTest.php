<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Tests\Browser\Support\Browser;
use Tests\Browser\Support\FieldDayScene;
use Tests\Browser\Support\LayoutAudit;

/*
 * Signed-in screens for a site running two linked callsigns.
 */

it('lays out a site running two linked callsigns', function (string $path, int $width, int $height, bool $touch) {
    $primary = FieldDayScene::create();
    $second = $primary->linkSecondCallsign();
    $this->actingAs($primary->admin)->withSession(['viewing_event_id' => $second->event->id]);

    $page = Browser::visitAt($second->path($path), $width, $height, $touch);
    $page->assertSee('K1ABC');
    LayoutAudit::assertClean($page);
})->with([
    'dashboard' => '/',
    'edit linked event' => '/events/{event}/edit',
    'event' => '/events/{event}',
    'schedule' => '/schedule',
    'manage schedule' => '/schedule/manage',
    'my shifts' => '/schedule/my-shifts',
    'edit station' => '/stations/{station}/edit',
    'weather' => '/weather',
    'w1aw bulletin' => '/w1aw-bulletin',
    'site safety' => '/site-safety',
    'manage site safety' => '/site-safety/manage',
    'event guestbook' => '/events/{event}/guestbook',
])->with('viewports');
