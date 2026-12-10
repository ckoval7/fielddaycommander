<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\BonusType;
use App\Models\EventBonus;
use Tests\Browser\Support\Browser;
use Tests\Browser\Support\FieldDayScene;

/*
 * Livewire 4 changed wire:model.blur so it no longer sends the value to the
 * server when the field loses focus. Fields the server reacts to as soon as
 * you leave them need wire:model.live.blur. These drive the fields that used
 * .blur the way a person would: leave the field and expect the page to react,
 * or press Enter to save.
 */

/**
 * Waits up to five seconds for a condition read from the page or database.
 * The app is served from this same process, so wait through the page, which
 * lets the server answer the browser, rather than sleeping.
 */
function blurWaitFor(object $page, callable $condition, string $what): void
{
    for ($i = 0; $i < 25; $i++) {
        if ($condition()) {
            expect(true)->toBeTrue();

            return;
        }
        $page->wait(0.2);
    }

    throw new RuntimeException("Timed out waiting for {$what}.");
}

it('shows the over-limit warning as soon as you leave Max Power Output', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = Browser::visitAt("/stations/{$scene->station->id}/edit", $width, $height, $touch);
    $page->assertDontSee("exceeds the event's")
        ->type('[wire\\:model\\.live\\.blur="max_power_watts"]', '200')
        ->keys('[wire\\:model\\.live\\.blur="max_power_watts"]', 'Tab');

    blurWaitFor($page, fn () => str_contains($page->content(), "exceeds the event's"), 'the over-limit warning');
})->with([
    'phone 360' => [360, 740, true],
    'desktop 1280' => [1280, 800, false],
]);

it('saves a station name typed just before pressing Enter', function () {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = Browser::visitAt("/stations/{$scene->station->id}/edit", 1280, 800, false);
    $page->type('[wire\\:model\\.blur="name"]', 'Phone Tent')
        ->keys('[wire\\:model\\.blur="name"]', 'Enter');

    blurWaitFor($page, fn () => $scene->station->fresh()->name === 'Phone Tent', 'the station name to save');
});

it('saves a grid square typed just before pressing Enter', function () {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = Browser::visitAt("/events/{$scene->event->id}/edit", 1280, 800, false);
    $page->click('[data-testid="setup-steps"] button[wire\\:click="goToStep(\'location\')"]');
    $page->type('[wire\\:model\\.blur\\.live="gridSquare"]', 'FN31PR')
        ->keys('[wire\\:model\\.blur\\.live="gridSquare"]', 'Enter');

    blurWaitFor($page, fn () => $scene->config->fresh()->grid_square === 'FN31pr', 'the grid square to save');
});

it('fills the field you tab into from a grid square or coordinates', function () {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = Browser::visitAt("/events/{$scene->event->id}/edit", 1280, 800, false);
    $page->click('[data-testid="setup-steps"] button[wire\\:click="goToStep(\'location\')"]');

    // Grid Square sits below the coordinates; tabbing back into Longitude
    // must still show the filled value, and leaving it must not blank it.
    $page->type('[wire\\:model\\.blur\\.live="gridSquare"]', 'FN31')
        ->keys('[wire\\:model\\.blur\\.live="gridSquare"]', 'Shift+Tab');

    blurWaitFor($page, fn () => $page->value('[wire\\:model\\.blur\\.live="longitude"]') === '-73', 'the focused longitude to fill');
    expect($page->value('[wire\\:model\\.blur\\.live="latitude"]'))->toBe('41.5');

    // Typed coordinates fill Grid Square while it has focus.
    $page = Browser::visitAt("/events/{$scene->event->id}/edit", 1280, 800, false);
    $page->click('[data-testid="setup-steps"] button[wire\\:click="goToStep(\'location\')"]');
    $page->type('[wire\\:model\\.blur\\.live="latitude"]', '39.7392')
        ->keys('[wire\\:model\\.blur\\.live="latitude"]', 'Tab');
    $page->type('[wire\\:model\\.blur\\.live="longitude"]', '-104.9903')
        ->keys('[wire\\:model\\.blur\\.live="longitude"]', 'Tab');

    blurWaitFor($page, fn () => $page->value('[wire\\:model\\.blur\\.live="gridSquare"]') === 'DM79mr', 'the focused grid square to fill');
});

it('splits coordinates pasted into Latitude across both fields', function () {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = Browser::visitAt("/events/{$scene->event->id}/edit", 1280, 800, false);
    $page->click('[data-testid="setup-steps"] button[wire\\:click="goToStep(\'location\')"]');
    $page->click('[wire\\:model\\.blur\\.live="latitude"]');

    // How Google Maps copies a point.
    $page->script(<<<'JS'
        const data = new DataTransfer();
        data.setData('text/plain', '41.71477512345678, -72.72726012345678');
        document.querySelector('[wire\\:model\\.blur\\.live="latitude"]')
            .dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
    JS);

    expect($page->value('[wire\\:model\\.blur\\.live="latitude"]'))->toBe('41.71478')
        ->and($page->value('[wire\\:model\\.blur\\.live="longitude"]'))->toBe('-72.72726');

    blurWaitFor($page, fn () => $page->value('[wire\\:model\\.blur\\.live="gridSquare"]') === 'FN31pr', 'the grid square to fill from pasted coordinates');
    expect($page->value('[wire\\:model\\.blur\\.live="latitude"]'))->toBe('41.71478');
});

it('saves the additional youth count when you leave the field', function () {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = Browser::visitAt("/events/{$scene->event->id}", 1280, 800, false);
    $page->type('#additional-youth', '2')
        ->keys('#additional-youth', 'Tab');

    $youth = BonusType::resolveFor($scene->event, 'youth_participation');
    blurWaitFor($page, fn () => EventBonus::where('event_configuration_id', $scene->config->id)
        ->where('bonus_type_id', $youth->id)
        ->value('manual_quantity_adjustment') === 2, 'the youth count to save');
});
