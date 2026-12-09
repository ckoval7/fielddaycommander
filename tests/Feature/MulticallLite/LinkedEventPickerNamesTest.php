<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Components\EventContextSelector;
use App\Livewire\Stations\StationsList;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/**
 * A primary event (W1AW) and a linked second call (K1ABC) sharing one name,
 * plus an unlinked event with its own callsign.
 *
 * @return array{0: Event, 1: Event, 2: Event}
 */
function pickerNameEvents(): array
{
    $window = [
        'start_time' => now()->addDays(7),
        'end_time' => now()->addDays(9),
        'setup_allowed_from' => now()->addDays(6),
    ];
    $primary = Event::factory()->create($window + ['name' => 'Hilltop Field Day']);
    $linked = Event::factory()->create($window + ['name' => 'Hilltop Field Day', 'linked_event_id' => $primary->id]);
    $solo = Event::factory()->create($window + ['name' => 'Valley Field Day']);
    EventConfiguration::factory()->create(['event_id' => $primary->id, 'callsign' => 'W1AW']);
    EventConfiguration::factory()->create(['event_id' => $linked->id, 'callsign' => 'K1ABC']);
    EventConfiguration::factory()->create(['event_id' => $solo->id, 'callsign' => 'N1XYZ']);

    return [$primary, $linked, $solo];
}

test('picker name adds the callsign only when other events share the site', function () {
    [$primary, $linked, $solo] = pickerNameEvents();

    expect($primary->pickerName())->toBe('Hilltop Field Day · W1AW')
        ->and($linked->pickerName())->toBe('Hilltop Field Day · K1ABC')
        ->and($solo->pickerName())->toBe('Valley Field Day');
});

test('nav event dropdown tells linked events apart by callsign', function () {
    pickerNameEvents();

    Livewire::actingAs(User::factory()->create())
        ->test(EventContextSelector::class)
        ->assertSee('Hilltop Field Day · W1AW')
        ->assertSee('Hilltop Field Day · K1ABC')
        ->assertSee('Valley Field Day')
        ->assertDontSee('Valley Field Day · N1XYZ');
});

test('stations page event filter tells linked events apart by callsign', function () {
    pickerNameEvents();
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('view-stations'));

    Livewire::actingAs($user)
        ->test(StationsList::class)
        ->assertSee('Hilltop Field Day · W1AW')
        ->assertSee('Hilltop Field Day · K1ABC')
        ->assertDontSee('Valley Field Day · N1XYZ');
});
