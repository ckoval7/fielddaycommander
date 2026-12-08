<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Events\EventForm;
use App\Models\Event;
use App\Models\EventType;
use App\Models\Section;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\AggregateClub;

beforeEach(function () {
    foreach (['create-events', 'edit-events'] as $permission) {
        Permission::firstOrCreate(['name' => $permission]);
    }

    $manager = Role::firstOrCreate(['name' => 'Event Manager', 'guard_name' => 'web']);
    $manager->givePermissionTo(['create-events', 'edit-events']);

    $this->manager = User::factory()->create();
    $this->manager->assignRole($manager);

    $this->fieldDay = EventType::firstOrCreate(['code' => 'FD'], ['name' => 'Field Day', 'is_active' => true, 'setup_offset_hours' => 24]);
    $this->section = Section::firstOrCreate(['code' => 'CT'], ['name' => 'Connecticut', 'region' => 'W1', 'country' => 'USA', 'is_active' => true]);
});

/**
 * A new Field Day event form, filled in enough to save.
 */
function newFieldDayForm(array $overrides = []): Testable
{
    $form = Livewire::test(EventForm::class, ['mode' => 'create'])
        ->set('name', 'Field Day 2027')
        ->set('event_type_id', test()->fieldDay->id)
        ->set('start_time', '2027-06-26 18:00:00')
        ->set('end_time', '2027-06-27 20:59:00')
        ->set('callsign', 'W1AW')
        ->set('club_name', 'Podunk Hollow Radio Club')
        ->set('section_id', test()->section->id)
        ->set('operating_class_id', AggregateClub::classId('A'))
        ->set('transmitter_count', 1)
        ->set('max_power_watts', 100)
        ->set('uses_battery', true)
        ->set('uses_commercial_power', false);

    foreach ($overrides as $property => $value) {
        $form->set($property, $value);
    }

    return $form;
}

test('a new Field Day event can take home entries from the event form', function () {
    $this->actingAs($this->manager);

    newFieldDayForm()
        ->assertSeeHtml('data-testid="home-entries-section"')
        ->set('aggregate_enabled', true)
        ->set('aggregate_requires_approval', true)
        ->call('save')
        ->assertHasNoErrors();

    $event = Event::where('name', 'Field Day 2027')->firstOrFail();

    expect($event->aggregate_enabled)->toBeTrue()
        ->and($event->aggregate_requires_approval)->toBeTrue()
        ->and($event->aggregate_join_token)->not->toBeNull();
});

test('taking home entries needs a club name', function () {
    $this->actingAs($this->manager);

    newFieldDayForm(['club_name' => ''])
        ->set('aggregate_enabled', true)
        ->call('save')
        ->assertHasErrors(['club_name' => 'required']);

    newFieldDayForm(['club_name' => ''])
        ->call('save')
        ->assertHasNoErrors();
});

test('the event form shows and saves the settings Members at home uses', function () {
    $this->actingAs($this->manager);
    $club = AggregateClub::create(requiresApproval: true);
    $token = $club->aggregate_join_token;

    Livewire::test(EventForm::class, ['mode' => 'edit', 'eventId' => $club->id])
        ->assertSet('aggregate_enabled', true)
        ->assertSet('aggregate_requires_approval', true)
        ->assertSeeHtml(route('events.home-members', $club))
        ->set('aggregate_enabled', false)
        ->call('save')
        ->assertHasNoErrors();

    $club->refresh();

    expect($club->aggregate_enabled)->toBeFalse()
        ->and($club->aggregate_join_token)->toBe($token);
});

test('Winter Field Day events do not offer home entries', function () {
    $this->actingAs($this->manager);
    $winter = EventType::firstOrCreate(['code' => 'WFD'], ['name' => 'Winter Field Day', 'is_active' => true]);

    Livewire::test(EventForm::class, ['mode' => 'create'])
        ->set('event_type_id', $winter->id)
        ->assertDontSeeHtml('data-testid="home-entries-section"');
});

test('people who cannot edit events do not get the home entry settings', function () {
    $creator = User::factory()->create();
    $creator->givePermissionTo('create-events');
    $this->actingAs($creator);

    newFieldDayForm()
        ->assertDontSeeHtml('data-testid="home-entries-section"')
        ->set('aggregate_enabled', true)
        ->call('save')
        ->assertHasNoErrors();

    expect(Event::where('name', 'Field Day 2027')->firstOrFail()->aggregate_enabled)->toBeFalse();
});
