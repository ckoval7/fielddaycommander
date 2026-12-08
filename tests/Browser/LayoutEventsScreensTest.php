<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Tests\Browser\Support\Browser;
use Tests\Browser\Support\FieldDayScene;
use Tests\Browser\Support\LayoutAudit;

/*
 * Signed-in screens for events, messages, the guestbook and the photo
 * gallery, at every viewport size, with every LayoutAudit check.
 */

dataset('layout events screens', [
    'events' => '/events',
    'event' => '/events/{event}',
    'create event' => '/events/create',
    'saved locations' => '/events/locations',
    'edit event' => '/events/{event}/edit',
    'event equipment' => '/events/{event}/equipment',
    'event guestbook' => '/events/{event}/guestbook',
    'messages' => '/events/{event}/messages',
    'new message' => '/events/{event}/messages/create',
    'guestbook' => '/guestbook',
    'gallery' => '/gallery',
    'album' => '/gallery/{config}',
    'upload photos' => '/gallery/{config}/upload',
]);

it('lays out signed-in screens cleanly', function (string $path, int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    LayoutAudit::assertClean(Browser::visitAt($scene->path($path), $width, $height, $touch));
})->with('layout events screens')->with('viewports');
