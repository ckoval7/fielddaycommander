<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Schedule\ScheduleTimeline;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

function linkedSite(): array
{
    $primary = Event::factory()->create([
        'name' => 'Field Day 2027',
        'start_time' => now()->subHour(),
        'end_time' => now()->addDay(),
    ]);
    EventConfiguration::factory()->create(['event_id' => $primary->id, 'callsign' => 'W1AW']);

    $linked = Event::factory()->create([
        'name' => 'Youth Station',
        'start_time' => now()->subHour(),
        'end_time' => now()->addDay(),
        'linked_event_id' => $primary->id,
    ]);
    EventConfiguration::factory()->create(['event_id' => $linked->id, 'callsign' => 'K1YTH']);

    return [$primary, $linked];
}

test('an unlinked event shows its name', function () {
    $event = Event::factory()->create(['name' => 'Solo Field Day']);

    $html = Blade::render('<x-site-events :event="$event" />', ['event' => $event]);

    expect($html)->toContain('Solo Field Day')
        ->not->toContain('data-site-events');
});

test('an unlinked event shows nothing when linked only', function () {
    $event = Event::factory()->create(['name' => 'Solo Field Day']);

    $html = Blade::render('<x-site-events :event="$event" linked-only />', ['event' => $event]);

    expect(trim($html))->toBe('');
});

test('linked events list every callsign at the site, primary first', function () {
    [, $linked] = linkedSite();

    $html = Blade::render('<x-site-events :event="$event" linked-only />', ['event' => $linked]);

    expect($html)->toContain('aria-label="Events at this site"')
        ->and(strpos($html, 'W1AW'))->toBeLessThan(strpos($html, 'K1YTH'))
        ->and($html)->toContain('Field Day 2027')
        ->and($html)->toContain('Youth Station');
});

test('linked events that share a name show the name once after the callsigns', function () {
    [$primary, $linked] = linkedSite();
    $linked->update(['name' => 'Field Day 2027']);

    $html = Blade::render('<x-site-events :event="$event" linked-only />', ['event' => $linked->fresh()]);

    expect($html)->toContain('data-site-events')
        ->and(substr_count($html, 'Field Day 2027'))->toBe(1)
        ->and(strpos($html, 'W1AW'))->toBeLessThan(strpos($html, 'K1YTH'))
        ->and(strpos($html, 'K1YTH'))->toBeLessThan(strpos($html, 'Field Day 2027'));
});

test('the shift schedule lists every event at a linked site under its title', function () {
    [, $linked] = linkedSite();
    session(['viewing_event_id' => $linked->id]);

    Livewire::actingAs(User::factory()->create())
        ->test(ScheduleTimeline::class)
        ->assertSeeHtml('data-site-events')
        ->assertSee('W1AW')
        ->assertSee('K1YTH');
});
