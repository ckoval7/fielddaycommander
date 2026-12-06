<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Stations\EquipmentAssignment;
use App\Livewire\Stations\StationForm;
use App\Models\Equipment;
use App\Models\EquipmentEvent;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\Station;
use App\Models\User;
use App\Services\EquipmentCommitmentGuard;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    foreach (['manage-stations', 'view-all-equipment'] as $permission) {
        Permission::firstOrCreate(['name' => $permission]);
    }

    $this->user = User::factory()->create();
    $this->user->givePermissionTo(['manage-stations', 'view-all-equipment']);
    $this->actingAs($this->user);
});

/**
 * A primary event (W1AW) and a linked second call (K1ABC) at the same site,
 * with their configurations.
 *
 * @return array{0: Event, 1: Event, 2: EventConfiguration, 3: EventConfiguration}
 */
function radioLinkedPair(string $typeCode = 'FD'): array
{
    $type = EventType::firstOrCreate(['code' => $typeCode], ['name' => $typeCode, 'is_active' => true]);
    $window = [
        'event_type_id' => $type->id,
        'start_time' => now()->addDays(7),
        'end_time' => now()->addDays(9),
        'setup_allowed_from' => now()->addDays(6),
    ];
    $primary = Event::factory()->create($window + ['name' => 'Hilltop Field Day']);
    $linked = Event::factory()->create($window + ['name' => 'Hilltop Field Day', 'linked_event_id' => $primary->id]);
    $primaryConfig = EventConfiguration::factory()->create(['event_id' => $primary->id, 'callsign' => 'W1AW']);
    $linkedConfig = EventConfiguration::factory()->create(['event_id' => $linked->id, 'callsign' => 'K1ABC']);

    return [$primary, $linked, $primaryConfig, $linkedConfig];
}

function radioForLinkedTest(): Equipment
{
    return Equipment::factory()->create(['type' => 'radio', 'make' => 'Icom', 'model' => 'IC-7300']);
}

test('the station form flags a radio that is the primary radio at a linked event station', function () {
    [, , $primaryConfig, $linkedConfig] = radioLinkedPair();
    $radio = radioForLinkedTest();
    Station::factory()->create(['event_configuration_id' => $primaryConfig->id, 'radio_equipment_id' => $radio->id, 'name' => 'Phone 1']);

    $component = Livewire::test(StationForm::class)
        ->set('event_configuration_id', $linkedConfig->id)
        ->call('searchRadios');

    $option = collect($component->get('availableRadios'))->firstWhere('id', $radio->id);

    expect($option)->not->toBeNull()
        ->and($option['name'])->toContain('[Primary radio at W1AW]');

    // The option wraps instead of truncating, so the flag at the end shows on a phone.
    expect($component->html())->toMatch('~<div class="[^"]*\bbreak-words\b[^"]*">[^<]*\[Primary radio at W1AW\]</div>~');

    $component->set('radio_equipment_id', $radio->id)
        ->assertSee('This radio is also the primary radio at Phone 1 (W1AW).')
        ->assertSee("ARRL rule 6.2 doesn't allow a radio to be used under more than one callsign.");
});

test('saving a station with a radio in use at a linked event warns but still saves', function () {
    [, $linked, $primaryConfig, $linkedConfig] = radioLinkedPair();
    $radio = radioForLinkedTest();
    Station::factory()->create(['event_configuration_id' => $primaryConfig->id, 'radio_equipment_id' => $radio->id, 'name' => 'Phone 1']);

    Livewire::test(StationForm::class)
        ->set('name', 'K1ABC Phone')
        ->set('event_configuration_id', $linkedConfig->id)
        ->set('radio_equipment_id', $radio->id)
        ->call('save')
        ->assertHasNoErrors();

    $station = Station::where('name', 'K1ABC Phone')->firstOrFail();

    expect($station->radio_equipment_id)->toBe($radio->id)
        ->and(EquipmentEvent::where('equipment_id', $radio->id)->where('event_id', $linked->id)->exists())->toBeTrue()
        ->and(session('toast.css'))->toBe('alert-warning')
        ->and(session('toast.description'))->toContain('This radio is also the primary radio at Phone 1 (W1AW).');
});

test('the radio warning leaves out ARRL rule 6.2 on Winter Field Day', function () {
    [$primary] = radioLinkedPair('WFD');
    $radio = radioForLinkedTest();
    Station::factory()->create(['event_configuration_id' => $primary->eventConfiguration->id, 'radio_equipment_id' => $radio->id, 'name' => 'Phone 1']);
    $linked = Event::where('linked_event_id', $primary->id)->firstOrFail();

    $warning = app(EquipmentCommitmentGuard::class)->siblingPrimaryRadioWarning($radio->id, $linked);

    expect($warning)->toBe('This radio is also the primary radio at Phone 1 (W1AW).');
});

test('a radio used only in this event gets no linked event warning', function () {
    [, , , $linkedConfig] = radioLinkedPair();
    $radio = radioForLinkedTest();

    Livewire::test(StationForm::class)
        ->set('event_configuration_id', $linkedConfig->id)
        ->set('radio_equipment_id', $radio->id)
        ->assertDontSee('is also the primary radio at');
});

test('the station equipment catalog offers gear committed to a linked event and warns on assignment', function () {
    [$primary, $linked, , $linkedConfig] = radioLinkedPair();
    $station = Station::factory()->create(['event_configuration_id' => $linkedConfig->id, 'name' => 'K1ABC Phone']);
    $radio = Equipment::factory()->create(['type' => 'antenna']);
    EquipmentEvent::factory()->create(['equipment_id' => $radio->id, 'event_id' => $primary->id, 'status' => 'committed']);

    $component = Livewire::test(EquipmentAssignment::class, ['stationId' => $station->id]);

    expect($component->instance()->catalogEquipment->pluck('id'))->toContain($radio->id);

    $component->call('assignEquipment', $radio->id, true)
        ->assertSet('showWarningModal', true)
        ->assertSet('pendingEquipmentId', $radio->id);

    expect(collect($component->get('warningMessages'))->pluck('message')->implode(' '))
        ->toContain("Also committed to W1AW's event.")
        ->toContain('ARRL rule 6.2');

    $component->call('confirmWarningAssignment');

    expect(EquipmentEvent::where('equipment_id', $radio->id)->where('event_id', $linked->id)->value('station_id'))
        ->toBe($station->id);
});

test('assigning catalog gear committed to an overlapping unlinked event is refused', function () {
    [, $linked, , $linkedConfig] = radioLinkedPair();
    $station = Station::factory()->create(['event_configuration_id' => $linkedConfig->id]);
    $radio = Equipment::factory()->create(['type' => 'antenna']);
    $other = Event::factory()->create([
        'event_type_id' => $linked->event_type_id,
        'start_time' => $linked->start_time,
        'end_time' => $linked->end_time,
    ]);
    EquipmentEvent::factory()->create(['equipment_id' => $radio->id, 'event_id' => $other->id, 'status' => 'committed']);

    $component = Livewire::test(EquipmentAssignment::class, ['stationId' => $station->id]);

    expect($component->instance()->catalogEquipment->pluck('id'))->not->toContain($radio->id);

    $component->call('assignEquipment', $radio->id, true)
        ->assertDispatched('toast', fn (mixed ...$event) => ($event[1][0]['description'] ?? null) === 'This equipment is already committed to another event at the same time.')
        ->assertSet('showWarningModal', false);

    expect(EquipmentEvent::where('equipment_id', $radio->id)->where('event_id', $linked->id)->exists())->toBeFalse();
});
