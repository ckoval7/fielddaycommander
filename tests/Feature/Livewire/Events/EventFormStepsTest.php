<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Events\EventForm;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\OperatingClass;
use App\Models\Section;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->user = User::factory()->create();

    Permission::create(['name' => 'create-events']);
    Permission::create(['name' => 'edit-events']);

    $role = Role::create(['name' => 'Event Manager', 'guard_name' => 'web']);
    $role->givePermissionTo(['create-events', 'edit-events']);
    $this->user->assignRole($role);
    $this->actingAs($this->user);

    $this->eventType = EventType::create([
        'code' => 'FD',
        'name' => 'Field Day',
        'description' => 'ARRL Field Day',
        'is_active' => true,
        'setup_offset_hours' => 24,
    ]);

    $this->section = Section::create([
        'code' => 'CT',
        'name' => 'Connecticut',
        'region' => 'W1',
        'country' => 'USA',
        'is_active' => true,
    ]);

    $this->classA = OperatingClass::create([
        'event_type_id' => $this->eventType->id,
        'code' => 'A',
        'name' => 'Class A',
        'description' => 'Portable emergency power',
        'allows_gota' => true,
        'requires_emergency_power' => true,
    ]);
});

function newEventForm(): Testable
{
    return Livewire::test(EventForm::class, ['mode' => 'create']);
}

/**
 * A new event form with the Event step filled in.
 */
function newEventFormWithEvent(EventType $type): Testable
{
    return newEventForm()
        ->set('name', 'Field Day 2027')
        ->set('event_type_id', $type->id)
        ->set('start_time', '2027-06-26 18:00:00')
        ->set('end_time', '2027-06-27 20:59:00');
}

test('a new event starts on the Event step with only that step reachable', function () {
    newEventForm()
        ->assertSet('step', 'event')
        ->assertSet('furthestStep', 0)
        ->assertSee('Step 1 of 6: Event')
        ->assertSeeHtml('data-testid="setup-steps"')
        ->assertSeeHtml('aria-current="step"');
});

test('next checks only the current step\'s fields', function () {
    newEventForm()
        ->set('name', '')
        ->call('nextStep')
        ->assertHasErrors(['name', 'start_time', 'end_time'])
        ->assertHasNoErrors(['callsign', 'section_id', 'max_power_watts'])
        ->assertSet('step', 'event');
});

test('a finished step moves on to the next one', function () {
    newEventFormWithEvent($this->eventType)
        ->call('nextStep')
        ->assertHasNoErrors()
        ->assertSet('step', 'station')
        ->assertSet('furthestStep', 1)
        ->assertSee('Step 2 of 6: Station');
});

test('pressing Enter on a step moves on instead of saving a new event', function () {
    newEventFormWithEvent($this->eventType)
        ->call('submitStep')
        ->assertSet('step', 'station')
        ->assertNoRedirect();

    expect(Event::count())->toBe(0);
});

test('a new event can go back but not skip ahead to a step it has not reached', function () {
    newEventFormWithEvent($this->eventType)
        ->call('nextStep')
        ->call('goToStep', 'review')
        ->assertSet('step', 'station')
        ->call('goToStep', 'event')
        ->assertSet('step', 'event')
        ->call('previousStep')
        ->assertSet('step', 'event');
});

test('a new event is created from the last step', function () {
    $form = newEventFormWithEvent($this->eventType)
        ->call('nextStep')
        ->set('callsign', 'w1aw')
        ->set('section_id', $this->section->id)
        ->set('operating_class_id', $this->classA->id)
        ->set('transmitter_count', 3)
        ->call('nextStep')
        ->set('max_power_watts', 100)
        ->set('uses_battery', true)
        ->call('nextStep')
        ->call('nextStep')
        ->call('nextStep')
        ->assertSet('step', 'review')
        ->assertSee('W1AW 3A CT')
        ->assertSee('Not set');

    $form->call('submitStep')
        ->assertHasNoErrors()
        ->assertRedirect(route('events.index'));

    expect(Event::where('name', 'Field Day 2027')->first()?->eventConfiguration?->callsign)->toBe('W1AW');
});

test('the Station step shows the class hints and the exchange', function () {
    newEventFormWithEvent($this->eventType)
        ->call('nextStep')
        ->set('section_id', $this->section->id)
        ->set('operating_class_id', $this->classA->id)
        ->set('transmitter_count', 2)
        ->assertSeeHtml('data-testid="operating-class-choices"')
        ->assertSee('Club or group, portable')
        ->assertSee('GOTA station allowed.')
        ->assertSee('2A CT');
});

test('the Event step shows a card for each event type', function () {
    newEventForm()
        ->assertSeeHtml('data-testid="event-type-choices"')
        ->assertSee('Fourth full weekend of June');
});

describe('editing an event', function () {
    beforeEach(function () {
        $this->event = Event::factory()->create([
            'event_type_id' => $this->eventType->id,
            'start_time' => now()->addMonth(),
            'end_time' => now()->addMonth()->addDay(),
        ]);

        EventConfiguration::factory()->create([
            'event_id' => $this->event->id,
            'callsign' => 'W1AW',
            'section_id' => $this->section->id,
            'operating_class_id' => $this->classA->id,
            'transmitter_count' => 1,
            'max_power_watts' => 100,
            'uses_battery' => true,
        ]);
    });

    test('opens every step so any one can be reached', function () {
        Livewire::test(EventForm::class, ['eventId' => $this->event->id, 'mode' => 'edit'])
            ->assertSet('furthestStep', 5)
            ->call('goToStep', 'visitors')
            ->assertSet('step', 'visitors');
    });

    test('saves from any step', function () {
        Livewire::test(EventForm::class, ['eventId' => $this->event->id, 'mode' => 'edit'])
            ->set('club_name', 'Springfield Amateur Radio Club')
            ->call('submitStep')
            ->assertHasNoErrors()
            ->assertRedirect(route('events.index'));

        expect($this->event->eventConfiguration->fresh()->club_name)->toBe('Springfield Amateur Radio Club');
    });

    test('a failed save shows the first step with an error', function () {
        Livewire::test(EventForm::class, ['eventId' => $this->event->id, 'mode' => 'edit'])
            ->call('goToStep', 'review')
            ->set('max_power_watts', null)
            ->call('save')
            ->assertHasErrors(['max_power_watts'])
            ->assertSet('step', 'power');
    });
});
