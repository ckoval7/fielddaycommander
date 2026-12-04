<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Events\EventForm;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftRole;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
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
    $this->actingAs($this->user);

    $this->window = [
        'start_time' => now()->addDays(30)->setTime(16, 0),
        'end_time' => now()->addDays(31)->setTime(21, 59),
    ];

    $this->primary = Event::factory()->create(['name' => 'Site Primary'] + $this->window);
    EventConfiguration::factory()->create(['event_id' => $this->primary->id, 'callsign' => 'W1AW']);

    $this->second = Event::factory()->create(['name' => 'Second Call'] + $this->window);
    $this->secondConfig = EventConfiguration::factory()->create(['event_id' => $this->second->id, 'callsign' => 'K1ABC']);
});

function editForm(Event $event): Testable
{
    return Livewire::test(EventForm::class, ['eventId' => $event->id, 'mode' => 'edit']);
}

test('offers only same-type, overlapping, unlinked events other than this one', function () {
    $wfd = EventType::create(['code' => 'WFD', 'name' => 'Winter Field Day', 'description' => 'WFD', 'is_active' => true]);
    $otherType = Event::factory()->create(['name' => 'Other Type', 'event_type_id' => $wfd->id] + $this->window);
    $otherDates = Event::factory()->create([
        'name' => 'Other Dates',
        'start_time' => now()->addDays(90),
        'end_time' => now()->addDays(91),
    ]);
    $alreadyLinked = Event::factory()->create(['name' => 'Already Linked', 'linked_event_id' => $this->primary->id] + $this->window);

    $ids = collect(editForm($this->second)->instance()->linkableEvents)->pluck('id');

    expect($ids)->toContain($this->primary->id)
        ->not->toContain($this->second->id)
        ->not->toContain($otherType->id)
        ->not->toContain($otherDates->id)
        ->not->toContain($alreadyLinked->id);
});

test('labels each option with its callsign and name', function () {
    $options = editForm($this->second)->instance()->linkableEvents;

    expect(collect($options)->firstWhere('id', $this->primary->id)['name'])->toBe('W1AW · Site Primary');
});

test('links an event to the primary on save', function () {
    editForm($this->second)
        ->set('linked_event_id', $this->primary->id)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->second->fresh()->linked_event_id)->toBe($this->primary->id);
});

test('unlinks an event when the link is cleared', function () {
    $this->second->update(['linked_event_id' => $this->primary->id]);

    editForm($this->second)
        ->set('linked_event_id', null)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->second->fresh()->linked_event_id)->toBeNull();
});

test('refuses a link to an event of a different type', function () {
    $wfd = EventType::create(['code' => 'WFD', 'name' => 'Winter Field Day', 'description' => 'WFD', 'is_active' => true]);
    $this->primary->update(['event_type_id' => $wfd->id]);

    editForm($this->second)
        ->set('linked_event_id', $this->primary->id)
        ->call('save')
        ->assertHasErrors('linked_event_id');

    expect($this->second->fresh()->linked_event_id)->toBeNull();
});

test('refuses a link when the dates do not overlap, even after the dates change', function () {
    editForm($this->second)
        ->set('linked_event_id', $this->primary->id)
        ->set('start_time', now()->addDays(60)->setTime(16, 0)->format('Y-m-d H:i:s'))
        ->set('end_time', now()->addDays(61)->setTime(21, 59)->format('Y-m-d H:i:s'))
        ->call('save')
        ->assertHasErrors('linked_event_id');

    expect($this->second->fresh()->linked_event_id)->toBeNull();
});

test('refuses a link to an event that is itself linked', function () {
    $third = Event::factory()->create(['name' => 'Third'] + $this->window);
    EventConfiguration::factory()->create(['event_id' => $third->id, 'callsign' => 'N1XYZ']);
    $this->second->update(['linked_event_id' => $this->primary->id]);

    Livewire::test(EventForm::class, ['eventId' => $third->id, 'mode' => 'edit'])
        ->set('linked_event_id', $this->second->id)
        ->call('save')
        ->assertHasErrors('linked_event_id');

    expect($third->fresh()->linked_event_id)->toBeNull();
});

test('refuses to link an event that other events already link to', function () {
    $third = Event::factory()->create(['name' => 'Third'] + $this->window);
    EventConfiguration::factory()->create(['event_id' => $third->id, 'callsign' => 'N1XYZ']);
    $this->second->update(['linked_event_id' => $this->primary->id]);

    editForm($this->primary)
        ->assertSet('hasLinkedEvents', true)
        ->assertSee('K1ABC runs at the same site as this event')
        ->set('linked_event_id', $third->id)
        ->call('save')
        ->assertHasErrors('linked_event_id');

    expect($this->primary->fresh()->linked_event_id)->toBeNull();
});

test('creates a linked event', function () {
    Livewire::test(EventForm::class, ['mode' => 'create'])
        ->set('name', 'Second Call 2027')
        ->set('event_type_id', $this->primary->event_type_id)
        ->set('start_time', $this->primary->start_time->format('Y-m-d H:i:s'))
        ->set('end_time', $this->primary->end_time->format('Y-m-d H:i:s'))
        ->set('callsign', 'N1NEW')
        ->set('section_id', $this->secondConfig->section_id)
        ->set('operating_class_id', $this->secondConfig->operating_class_id)
        ->set('transmitter_count', 1)
        ->set('max_power_watts', 100)
        ->set('uses_battery', true)
        ->set('linked_event_id', $this->primary->id)
        ->call('save')
        ->assertHasNoErrors();

    $created = EventConfiguration::where('callsign', 'N1NEW')->firstOrFail()->event;

    expect($created->linked_event_id)->toBe($this->primary->id);
});

test('refuses to link an event when someone is signed up for its shifts', function () {
    $role = ShiftRole::factory()->create(['event_configuration_id' => $this->secondConfig->id]);
    $shift = Shift::create([
        'event_configuration_id' => $this->secondConfig->id,
        'shift_role_id' => $role->id,
        'start_time' => now()->addDays(30),
        'end_time' => now()->addDays(30)->addHours(2),
        'capacity' => 1,
    ]);
    ShiftAssignment::factory()->create(['shift_id' => $shift->id]);

    editForm($this->second)
        ->set('linked_event_id', $this->primary->id)
        ->call('save')
        ->assertHasErrors('linked_event_id')
        ->assertSet('showDeleteShiftsModal', false);

    expect($this->second->fresh()->linked_event_id)->toBeNull()
        ->and(Shift::whereKey($shift->id)->exists())->toBeTrue();
});

test('asks before deleting empty shifts, then deletes them and links', function () {
    $role = ShiftRole::factory()->create(['event_configuration_id' => $this->secondConfig->id]);
    $shift = Shift::create([
        'event_configuration_id' => $this->secondConfig->id,
        'shift_role_id' => $role->id,
        'start_time' => now()->addDays(30),
        'end_time' => now()->addDays(30)->addHours(2),
        'capacity' => 1,
    ]);

    $form = editForm($this->second)
        ->set('linked_event_id', $this->primary->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showDeleteShiftsModal', true);

    expect($this->second->fresh()->linked_event_id)->toBeNull()
        ->and(Shift::whereKey($shift->id)->exists())->toBeTrue();

    $form->call('confirmLinkAndDeleteShifts')->assertHasNoErrors();

    expect($this->second->fresh()->linked_event_id)->toBe($this->primary->id)
        ->and(Shift::whereKey($shift->id)->exists())->toBeFalse()
        ->and(ShiftRole::whereKey($role->id)->exists())->toBeFalse();
});

test('a cloned event does not keep the site link', function () {
    $this->second->update(['linked_event_id' => $this->primary->id]);

    Livewire::test(EventForm::class, ['eventId' => $this->second->id, 'mode' => 'clone'])
        ->assertSet('linked_event_id', null);
});

test('the empty "No other event" choice unlinks instead of erroring', function () {
    $this->second->update(['linked_event_id' => $this->primary->id]);

    editForm($this->second)
        ->set('linked_event_id', '')
        ->assertSet('linked_event_id', null)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->second->fresh()->linked_event_id)->toBeNull();
});

test('a link whose primary was archived stays selectable and can be cleared', function () {
    $this->second->update(['linked_event_id' => $this->primary->id]);
    $this->primary->delete();

    $form = editForm($this->second);

    expect(collect($form->instance()->linkableEvents)->pluck('id')->all())->toContain($this->primary->id);

    $form->call('save')->assertHasErrors('linked_event_id');
    $form->set('linked_event_id', '')->call('save')->assertHasNoErrors();

    expect($this->second->fresh()->linked_event_id)->toBeNull();
});

test('an existing link is checked again when the linked event\'s dates move away', function () {
    $this->second->update(['linked_event_id' => $this->primary->id]);

    editForm($this->second)
        ->set('start_time', now()->addDays(60)->setTime(16, 0)->format('Y-m-d H:i:s'))
        ->set('end_time', now()->addDays(61)->setTime(21, 59)->format('Y-m-d H:i:s'))
        ->call('save')
        ->assertHasErrors('linked_event_id');

    expect($this->second->fresh()->start_time->isSameDay($this->window['start_time']))->toBeTrue();
});

test('a primary can\'t move its dates away from its linked events', function () {
    $this->second->update(['linked_event_id' => $this->primary->id]);

    editForm($this->primary)
        ->set('start_time', now()->addDays(60)->setTime(16, 0)->format('Y-m-d H:i:s'))
        ->set('end_time', now()->addDays(61)->setTime(21, 59)->format('Y-m-d H:i:s'))
        ->call('save')
        ->assertHasErrors('event_type_id');
});

test('a held link that no longer qualifies stays in the options so it can be cleared', function () {
    $form = editForm($this->second)
        ->set('linked_event_id', $this->primary->id)
        ->set('start_time', now()->addDays(60)->setTime(16, 0)->format('Y-m-d H:i:s'))
        ->set('end_time', now()->addDays(61)->setTime(21, 59)->format('Y-m-d H:i:s'));

    expect(collect($form->instance()->linkableEvents)->pluck('id')->all())->toContain($this->primary->id);

    $form->set('linked_event_id', '')->call('save')->assertHasNoErrors();
});

test('linking clears roles left from the event\'s own schedule', function () {
    ShiftRole::factory()->create(['event_configuration_id' => $this->secondConfig->id]);

    editForm($this->second)
        ->set('linked_event_id', $this->primary->id)
        ->call('save')
        ->assertHasNoErrors();

    expect(ShiftRole::where('event_configuration_id', $this->secondConfig->id)->count())->toBe(0);
});

test('the callsign is saved trimmed and upper-case', function () {
    editForm($this->second)
        ->set('callsign', ' k1abc ')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->secondConfig->fresh()->callsign)->toBe('K1ABC');
});

test('resending an unchanged locked field shows no locked-field toast', function () {
    $this->second->update(['start_time' => now()->subHour(), 'end_time' => now()->addDay()]);
    $form = editForm($this->second)->assertSet('isLocked', true);

    $form->set('max_power_watts', (string) $form->get('max_power_watts'))
        ->assertNotDispatched('notify');

    $form->set('max_power_watts', 5)->assertDispatched('notify');
});

test('a confirmed save that fails asks again before deleting shifts', function () {
    $role = ShiftRole::factory()->create(['event_configuration_id' => $this->secondConfig->id]);
    $shift = Shift::create([
        'event_configuration_id' => $this->secondConfig->id,
        'shift_role_id' => $role->id,
        'start_time' => now()->addDays(30),
        'end_time' => now()->addDays(30)->addHours(2),
        'capacity' => 1,
    ]);

    $form = editForm($this->second)
        ->set('linked_event_id', $this->primary->id)
        ->call('save')
        ->assertSet('showDeleteShiftsModal', true)
        ->set('name', '')
        ->call('confirmLinkAndDeleteShifts')
        ->assertHasErrors('name')
        ->assertSet('deleteShiftsConfirmed', false);

    $form->set('name', 'Second Call')
        ->call('save')
        ->assertSet('showDeleteShiftsModal', true);

    expect(Shift::whereKey($shift->id)->exists())->toBeTrue()
        ->and($this->second->fresh()->linked_event_id)->toBeNull();
});

test('shifts added after the confirmation prompt are asked about again', function () {
    $role = ShiftRole::factory()->create(['event_configuration_id' => $this->secondConfig->id]);
    $makeShift = fn () => Shift::create([
        'event_configuration_id' => $this->secondConfig->id,
        'shift_role_id' => $role->id,
        'start_time' => now()->addDays(30),
        'end_time' => now()->addDays(30)->addHours(2),
        'capacity' => 1,
    ]);
    $makeShift();

    $form = editForm($this->second)
        ->set('linked_event_id', $this->primary->id)
        ->call('save')
        ->assertSet('showDeleteShiftsModal', true);

    $makeShift();

    $form->call('confirmLinkAndDeleteShifts')->assertSet('showDeleteShiftsModal', true);

    expect(Shift::where('event_configuration_id', $this->secondConfig->id)->count())->toBe(2)
        ->and($this->second->fresh()->linked_event_id)->toBeNull();
});

test('refuses a link when the callsign matches the other event\'s callsign', function () {
    $this->secondConfig->update(['callsign' => 'W1AW']);

    editForm($this->second)
        ->set('linked_event_id', $this->primary->id)
        ->call('save')
        ->assertHasErrors('callsign');

    expect($this->second->fresh()->linked_event_id)->toBeNull();
});

test('refuses a callsign that matches a linked event\'s GOTA callsign', function () {
    $this->primary->eventConfiguration->update(['gota_callsign' => 'K1ABC']);

    editForm($this->second)
        ->set('linked_event_id', $this->primary->id)
        ->call('save')
        ->assertHasErrors('callsign');
});

test('refuses a GOTA callsign used by another event at the site', function () {
    $this->second->update(['linked_event_id' => $this->primary->id]);
    $third = Event::factory()->create(['name' => 'Third', 'linked_event_id' => $this->primary->id] + $this->window);
    EventConfiguration::factory()->create(['event_id' => $third->id, 'callsign' => 'N1XYZ']);

    editForm($this->second)
        ->set('has_gota_station', true)
        ->set('gota_callsign', 'n1xyz')
        ->call('save')
        ->assertHasErrors('gota_callsign');
});

test('the primary can\'t take a linked event\'s callsign', function () {
    $this->second->update(['linked_event_id' => $this->primary->id]);

    editForm($this->primary)
        ->set('callsign', 'K1ABC')
        ->call('save')
        ->assertHasErrors('callsign');
});

test('the link help points GOTA stations to the GOTA Station card', function () {
    $this->secondConfig->operatingClass->update(['allows_gota' => true]);

    editForm($this->second)
        ->assertSeeHtml('data-testid="site-link-gota-note"')
        ->assertSeeHtml('href="#gota-station"')
        ->assertSeeHtml('id="gota-station"');
});

test('the link help explains where GOTA lives when the class has no GOTA', function () {
    $this->secondConfig->operatingClass->update(['allows_gota' => false]);
    $this->secondConfig->update(['has_gota_station' => false]);

    editForm($this->second)
        ->assertSeeHtml('data-testid="site-link-gota-note"')
        ->assertDontSeeHtml('href="#gota-station"')
        ->assertSee('appears when the operating class allows GOTA');
});

test('a linked event points to the shared guestbook instead of showing its own settings', function () {
    editForm($this->second)
        ->assertSee('Enable Guestbook')
        ->set('linked_event_id', $this->primary->id)
        ->assertDontSee('Enable Guestbook')
        ->assertSee('Linked events share one guestbook')
        ->assertSee('W1AW · Site Primary');
});

test('an unlinked event keeps its own guestbook settings', function () {
    editForm($this->primary)
        ->assertSee('Enable Guestbook')
        ->assertDontSee('Linked events share one guestbook');
});
