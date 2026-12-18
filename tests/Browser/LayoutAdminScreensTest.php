<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Tests\Browser\Support\Browser;
use Tests\Browser\Support\FieldDayScene;
use Tests\Browser\Support\LayoutAudit;

/*
 * Signed-in screens for users, profile, settings, admin tools, scoring,
 * reports, weather, site safety, the section map and the W1AW bulletin, at
 * every viewport size, with every LayoutAudit check.
 */

dataset('layout admin screens', [
    'users' => '/users',
    'profile' => '/profile',
    'settings' => '/settings',
    'audit logs' => '/admin/audit-logs',
    'developer' => '/admin/developer',
    'external loggers' => '/admin/external-loggers',
    'adif import' => '/admin/import/adif',
    'world radio league' => '/admin/world-radio-league',
    'scoring' => '/scoring',
    'reports' => '/reports',
    'weather' => '/weather',
    'manage weather' => '/weather/manage',
    'site safety' => '/site-safety',
    'manage site safety' => '/site-safety/manage',
    'section map' => '/section-map',
    'w1aw bulletin' => '/w1aw-bulletin',
]);

it('lays out signed-in screens cleanly', function (string $path, int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    LayoutAudit::assertClean(Browser::visitAt($scene->path($path), $width, $height, $touch));
})->with('layout admin screens')->with('viewports');
