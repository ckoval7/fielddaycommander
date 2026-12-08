<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Tests\Browser\Support\Browser;
use Tests\Browser\Support\FieldDayScene;
use Tests\Browser\Support\LayoutAudit;

/*
 * Signed-in screens for the dashboards, logging, the logbook, relays and
 * stations, at every viewport size, with every LayoutAudit check.
 */

dataset('layout logging screens', [
    'dashboard' => '/',
    'tv dashboard' => '/dashboard/tv',
    'logging session' => '/logging/session/{session}',
    'transcribe station picker' => '/logging/transcribe',
    'transcribe' => '/logging/transcribe/{station}',
    'logbook' => '/logbook',
    'relays' => '/relays',
    'stations' => '/stations',
    'create station' => '/stations/create',
    'edit station' => '/stations/{station}/edit',
]);

it('lays out signed-in screens cleanly', function (string $path, int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    LayoutAudit::assertClean(Browser::visitAt($scene->path($path), $width, $height, $touch));
})->with('layout logging screens')->with('viewports');
