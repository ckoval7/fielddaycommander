<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Tests\Browser\Support\Browser;
use Tests\Browser\Support\FieldDayScene;
use Tests\Browser\Support\LayoutAudit;

/*
 * Signed-in screens for the schedule and equipment, at every viewport size,
 * with every LayoutAudit check.
 */

dataset('layout schedule screens', [
    'schedule' => '/schedule',
    'schedule dashboard' => '/schedule/dashboard',
    'manage schedule' => '/schedule/manage',
    'my shifts' => '/schedule/my-shifts',
    'manage schedule interest' => '/schedule/manage?tab=interest',
    'interest form' => '/interest',
    'my equipment' => '/equipment',
    'all equipment' => '/equipment/all',
    'club equipment' => '/equipment/club',
    'create equipment' => '/equipment/create',
]);

it('lays out signed-in screens cleanly', function (string $path, int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    LayoutAudit::assertClean(Browser::visitAt($scene->path($path), $width, $height, $touch));
})->with('layout schedule screens')->with('viewports');
