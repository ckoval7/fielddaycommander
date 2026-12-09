<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Dashboard\Widgets\Chart;
use App\Livewire\Dashboard\Widgets\Feed;
use App\Livewire\Dashboard\Widgets\InfoCard;
use App\Livewire\Dashboard\Widgets\ListWidget;
use App\Livewire\Dashboard\Widgets\ProgressBar;
use App\Livewire\Dashboard\Widgets\SectionsWorked;
use App\Livewire\Dashboard\Widgets\StatCard;

test('each widget placeholder fills its tile and holds the widget height', function (string $class, string $type) {
    $html = (new $class)->placeholder(['size' => 'normal'])->render();

    expect($html)
        ->toContain("data-widget-placeholder=\"{$type}\"")
        ->toContain('h-full')
        ->toMatch('/min-h-\[[0-9.]+rem\]/')
        ->toContain('aria-busy="true"');
})->with([
    [StatCard::class, 'stat-card'],
    [Chart::class, 'chart'],
    [ProgressBar::class, 'progress-bar'],
    [ListWidget::class, 'list-widget'],
    [InfoCard::class, 'info-card'],
    [Feed::class, 'feed'],
    [SectionsWorked::class, 'sections-worked'],
]);

test('the tv placeholder uses the tv size', function () {
    $normal = (new StatCard)->placeholder(['size' => 'normal'])->render();
    $tv = (new StatCard)->placeholder(['size' => 'tv'])->render();

    expect($tv)->not->toBe($normal);
});
