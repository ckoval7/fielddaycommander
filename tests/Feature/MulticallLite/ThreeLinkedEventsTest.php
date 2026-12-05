<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Components\EventContextSelector;
use App\Livewire\Events\EventForm;
use App\Livewire\Events\EventsList;
use App\Models\Equipment;
use App\Models\EquipmentEvent;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\User;
use App\Services\EquipmentCommitmentGuard;
use App\Services\LoggingWarningService;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Permission::create(['name' => 'create-events']);
    Permission::create(['name' => 'edit-events']);
    $role = Role::create(['name' => 'Event Manager', 'guard_name' => 'web']);
    $role->givePermissionTo(['create-events', 'edit-events']);

    $this->user = User::factory()->create();
    $this->user->assignRole($role);

    $type = EventType::firstOrCreate(['code' => 'FD'], ['name' => 'Field Day', 'is_active' => true]);
    $window = ['event_type_id' => $type->id, 'start_time' => now()->subHours(2), 'end_time' => now()->addHours(20)];

    $this->primary = Event::factory()->create(['name' => 'Site Primary'] + $window);
    $this->primaryConfig = EventConfiguration::factory()->create(['event_id' => $this->primary->id, 'callsign' => 'W1AW']);

    $this->second = Event::factory()->create(['name' => 'Second Call', 'linked_event_id' => $this->primary->id] + $window);
    $this->secondConfig = EventConfiguration::factory()->create(['event_id' => $this->second->id, 'callsign' => 'K1ABC']);

    $this->third = Event::factory()->create(['name' => 'Third Call'] + $window);
    $this->thirdConfig = EventConfiguration::factory()->create(['event_id' => $this->third->id, 'callsign' => 'N1XYZ']);
});

test('a third callsign can be added to a site that already has two', function () {
    $this->actingAs($this->user);
    $classId = $this->primaryConfig->operating_class_id;

    Livewire::test(EventForm::class, ['eventId' => $this->primary->id, 'mode' => 'edit'])
        ->call('addSiteCallsign')
        ->set('siteCallsigns.1.callsign', 'n1new')
        ->set('siteCallsigns.1.operating_class_id', $classId)
        ->set('siteCallsigns.1.transmitter_count', 1)
        ->call('save')
        ->assertHasNoErrors();

    $added = EventConfiguration::where('callsign', 'N1NEW')->firstOrFail()->event;

    expect($added->linked_event_id)->toBe($this->primary->id)
        ->and($this->primary->siblingEventIds())->toBe([$this->primary->id, $this->second->id, $added->id]);
});

describe('with three events at one site', function () {
    beforeEach(function () {
        $this->third->update(['linked_event_id' => $this->primary->id]);
    });

    test('the switcher offers all three callsigns', function () {
        Livewire::actingAs($this->user)
            ->test(EventContextSelector::class)
            ->assertSee('W1AW')
            ->assertSee('K1ABC')
            ->assertSee('N1XYZ');
    });

    test('every linked event uses the primary\'s volunteer schedule', function () {
        expect($this->second->fresh()->scheduleConfiguration()?->id)->toBe($this->primaryConfig->id)
            ->and($this->third->fresh()->scheduleConfiguration()?->id)->toBe($this->primaryConfig->id);
    });

    test('gear committed to both other calls is allowed with a warning naming them', function () {
        $equipment = Equipment::factory()->create();
        EquipmentEvent::factory()->create(['equipment_id' => $equipment->id, 'event_id' => $this->second->id, 'status' => 'committed']);
        EquipmentEvent::factory()->create(['equipment_id' => $equipment->id, 'event_id' => $this->third->id, 'status' => 'committed']);

        $guard = app(EquipmentCommitmentGuard::class);
        $primary = $this->primary->fresh();

        expect($guard->hasOverlappingCommitment($equipment->id, $primary))->toBeFalse()
            ->and($guard->siblingCommitmentWarning([$equipment->id], $primary))
            ->toStartWith('Also committed to the events for K1ABC and N1XYZ.')
            ->toContain('more than one callsign');
    });

    test('a contact with any call at the site gets the participant warning', function () {
        $service = app(LoggingWarningService::class);

        expect($service->participantWarning('N1XYZ', $this->secondConfig->id))->toContain('N1XYZ is taking part at your site')
            ->and($service->participantWarning('K1ABC', $this->thirdConfig->id))->toContain('K1ABC is taking part at your site')
            ->and($service->participantWarning('W1AW', $this->thirdConfig->id))->toContain('W1AW is taking part at your site');
    });

    test('a callsign already used by any event at the site is refused', function () {
        $this->actingAs($this->user);

        Livewire::test(EventForm::class, ['eventId' => $this->third->id, 'mode' => 'edit'])
            ->set('callsign', 'K1ABC')
            ->call('save')
            ->assertHasErrors('callsign');
    });

    test('deleting the primary names every linked call', function () {
        Permission::firstOrCreate(['name' => 'delete-events']);
        Permission::firstOrCreate(['name' => 'view-events']);
        $this->user->givePermissionTo(['delete-events', 'view-events']);
        $this->actingAs($this->user);

        $list = Livewire::test(EventsList::class)->call('delete', $this->primary->id);

        expect($list->get('showSiteDeleteModal'))->toBeTrue()
            ->and($list->instance()->siteDeleteSummary['others'])->toBe(['K1ABC', 'N1XYZ']);
    });
});
