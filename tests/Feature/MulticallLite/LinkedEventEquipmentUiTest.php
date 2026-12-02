<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Equipment\ClubEquipmentList;
use App\Livewire\Equipment\EquipmentList;
use App\Livewire\Equipment\EventEquipmentDashboard;
use App\Models\Equipment;
use App\Models\EquipmentEvent;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\Organization;
use App\Models\User;
use App\Services\EquipmentCommitmentGuard;
use App\Services\EventContextService;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * A user who can manage their own equipment, club equipment and event equipment.
 */
function linkedUiUser(): User
{
    $user = User::factory()->create();
    $role = Role::findOrCreate('Equipment Lead', 'web');

    foreach (['manage-own-equipment', 'edit-any-equipment', 'manage-event-equipment', 'view-all-equipment'] as $permission) {
        Permission::findOrCreate($permission);
        $role->givePermissionTo($permission);
    }

    $user->assignRole($role);

    return $user;
}

/**
 * A primary event (W1AW) and a linked second call (K1ABC) at the same site.
 *
 * @return array{0: Event, 1: Event}
 */
function linkedUiPair(string $typeCode = 'FD'): array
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
    EventConfiguration::factory()->create(['event_id' => $primary->id, 'callsign' => 'W1AW']);
    EventConfiguration::factory()->create(['event_id' => $linked->id, 'callsign' => 'K1ABC']);

    return [$primary, $linked];
}

function linkedUiClubItem(): Equipment
{
    return Equipment::factory()->create([
        'owner_user_id' => null,
        'owner_organization_id' => Organization::factory()->create()->id,
    ]);
}

test('the actions menu offers a commit for an item that is already committed', function () {
    $user = linkedUiUser();
    $this->actingAs($user);
    [$primary] = linkedUiPair();
    $equipment = Equipment::factory()->create(['owner_user_id' => $user->id]);
    EquipmentEvent::factory()->create(['equipment_id' => $equipment->id, 'event_id' => $primary->id, 'status' => 'committed']);

    Livewire::test(EquipmentList::class)
        ->assertSee('Commit to Another Event')
        ->assertSee('View Commitment')
        ->assertSee('Mark as Delivered');
});

test('the actions menu lists one view entry per event for gear committed to two events', function () {
    $user = linkedUiUser();
    $this->actingAs($user);
    [$primary, $linked] = linkedUiPair();
    $equipment = Equipment::factory()->create(['owner_user_id' => $user->id]);
    EquipmentEvent::factory()->create(['equipment_id' => $equipment->id, 'event_id' => $primary->id, 'status' => 'committed']);
    EquipmentEvent::factory()->create(['equipment_id' => $equipment->id, 'event_id' => $linked->id, 'status' => 'committed']);

    Livewire::test(EquipmentList::class)
        ->assertSee('View W1AW Commitment')
        ->assertSee('View K1ABC Commitment')
        ->assertSee('Commit to Another Event')
        ->assertDontSee('Mark as Delivered');
});

test('the bulk commit button stays enabled when selected items are already committed', function () {
    $user = linkedUiUser();
    $this->actingAs($user);
    [$primary] = linkedUiPair();
    $equipment = linkedUiClubItem();
    EquipmentEvent::factory()->create(['equipment_id' => $equipment->id, 'event_id' => $primary->id, 'status' => 'committed']);

    Livewire::test(ClubEquipmentList::class)
        ->set('selectedIds', [$equipment->id])
        ->assertDontSeeHtml('Some selected items already have active commitments')
        ->assertSeeHtml('wire:click="openBulkCommitModal"');
});

test('bulk commit to a sibling event commits every item and warns about the other callsign', function () {
    $user = linkedUiUser();
    $this->actingAs($user);
    [$primary, $linked] = linkedUiPair('FD');
    $committed = linkedUiClubItem();
    $free = linkedUiClubItem();
    EquipmentEvent::factory()->create(['equipment_id' => $committed->id, 'event_id' => $primary->id, 'status' => 'committed']);

    Livewire::test(ClubEquipmentList::class)
        ->set('selectedIds', [$committed->id, $free->id])
        ->set('bulkCommitEventId', $linked->id)
        ->call('bulkCommitEquipment')
        ->assertHasNoErrors()
        ->assertDispatched('notify', fn ($name, $params) => ($params['type'] ?? null) === 'warning'
            && str_contains($params['description'], "Also committed to W1AW's event.")
            && str_contains($params['description'], 'rule 6.2'));

    expect(EquipmentEvent::where('event_id', $linked->id)->whereIn('equipment_id', [$committed->id, $free->id])->count())->toBe(2);
});

test('bulk commit refuses every item and names the conflict when one overlaps an unrelated event', function () {
    $user = linkedUiUser();
    $this->actingAs($user);
    [, $linked] = linkedUiPair();
    $other = Event::factory()->create([
        'start_time' => $linked->start_time,
        'end_time' => $linked->end_time,
        'setup_allowed_from' => $linked->setup_allowed_from,
    ]);
    $conflicting = linkedUiClubItem();
    $free = linkedUiClubItem();
    EquipmentEvent::factory()->create(['equipment_id' => $conflicting->id, 'event_id' => $other->id, 'status' => 'committed']);

    $component = Livewire::test(ClubEquipmentList::class)
        ->set('selectedIds', [$conflicting->id, $free->id])
        ->set('bulkCommitEventId', $linked->id)
        ->call('bulkCommitEquipment')
        ->assertHasErrors('bulkCommit');

    expect($component->errors()->first('bulkCommit'))
        ->toContain('Nothing was committed')
        ->toContain(trim("{$conflicting->make} {$conflicting->model}"))
        ->and(EquipmentEvent::where('event_id', $linked->id)->exists())->toBeFalse();
});

test('the event dashboard commits club gear already at a sibling event with a warning', function () {
    $this->actingAs(linkedUiUser());
    [$primary, $linked] = linkedUiPair('FD');
    $equipment = linkedUiClubItem();
    EquipmentEvent::factory()->create(['equipment_id' => $equipment->id, 'event_id' => $primary->id, 'status' => 'committed']);

    Livewire::test(EventEquipmentDashboard::class, ['event' => $linked])
        ->set('commitEquipmentId', $equipment->id)
        ->call('commitClubEquipment')
        ->assertHasNoErrors()
        ->assertDispatched('notify', fn ($name, $params) => ($params['type'] ?? null) === 'warning'
            && str_contains($params['description'], "Also committed to W1AW's event.")
            && str_contains($params['description'], 'rule 6.2'));

    expect(EquipmentEvent::where('equipment_id', $equipment->id)->where('event_id', $linked->id)->exists())->toBeTrue();
});

test('the event dashboard still refuses club gear committed to an unrelated overlapping event', function () {
    $this->actingAs(linkedUiUser());
    [, $linked] = linkedUiPair();
    $other = Event::factory()->create([
        'start_time' => $linked->start_time,
        'end_time' => $linked->end_time,
        'setup_allowed_from' => $linked->setup_allowed_from,
    ]);
    $equipment = linkedUiClubItem();
    EquipmentEvent::factory()->create(['equipment_id' => $equipment->id, 'event_id' => $other->id, 'status' => 'committed']);

    Livewire::test(EventEquipmentDashboard::class, ['event' => $linked])
        ->set('commitEquipmentId', $equipment->id)
        ->call('commitClubEquipment')
        ->assertHasErrors('commitEquipmentId');

    expect(EquipmentEvent::where('equipment_id', $equipment->id)->where('event_id', $linked->id)->exists())->toBeFalse();
});

test('the commit modals default to the context event', function () {
    $user = linkedUiUser();
    $this->actingAs($user);
    [, $linked] = linkedUiPair();
    Event::factory()->create(['start_time' => now()->subHours(2), 'end_time' => now()->addHours(20)]);
    $equipment = Equipment::factory()->create(['owner_user_id' => $user->id]);

    app(EventContextService::class)->setViewingEvent($linked->id);

    Livewire::test(EquipmentList::class)
        ->call('openCommitModal', $equipment->id)
        ->assertSet('commitEventId', $linked->id)
        ->set('selectedIds', [$equipment->id])
        ->call('openBulkCommitModal')
        ->assertSet('bulkCommitEventId', $linked->id);
});

test('the commit modal falls back to the active event when the context event has ended', function () {
    $user = linkedUiUser();
    $this->actingAs($user);
    $ended = Event::factory()->create(['start_time' => now()->subDays(10), 'end_time' => now()->subDays(8)]);
    $active = Event::factory()->create(['start_time' => now()->subHours(2), 'end_time' => now()->addHours(20)]);
    $equipment = Equipment::factory()->create(['owner_user_id' => $user->id]);

    app(EventContextService::class)->setViewingEvent($ended->id);

    Livewire::test(EquipmentList::class)
        ->call('openCommitModal', $equipment->id)
        ->assertSet('commitEventId', $active->id);
});

test('commit modal event options show the callsign with the name', function () {
    $this->actingAs(linkedUiUser());
    [$primary, $linked] = linkedUiPair();

    $component = Livewire::test(EquipmentList::class);
    $labels = collect($component->instance()->commitEventOptions)->pluck('label', 'value');

    expect($labels[$primary->id])->toStartWith('W1AW · Hilltop Field Day')
        ->and($labels[$linked->id])->toStartWith('K1ABC · Hilltop Field Day');

    $component->assertSee('K1ABC · Hilltop Field Day');
});

test('refusing to commit names the same event instead of another one', function () {
    $event = Event::factory()->create(['start_time' => now()->subHour(), 'end_time' => now()->addDay()]);
    $equipment = Equipment::factory()->create();
    EquipmentEvent::factory()->create(['equipment_id' => $equipment->id, 'event_id' => $event->id, 'status' => 'committed']);

    expect(app(EquipmentCommitmentGuard::class)->overlapMessage($equipment->id, $event))
        ->toBe('This equipment is already committed to this event.');
});
