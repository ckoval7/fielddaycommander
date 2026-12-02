<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Dashboard\Widgets\BandModeGrid;
use App\Livewire\Equipment\EquipmentList;
use App\Models\BulletinScheduleEntry;
use App\Models\Equipment;
use App\Models\EquipmentEvent;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\User;
use App\Services\EventContextService;
use App\Services\Reminders\BulletinReminderSource;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function equipmentUser(): User
{
    $user = User::factory()->create();
    Permission::findOrCreate('manage-own-equipment');
    $role = Role::findOrCreate('Operator', 'web');
    $role->givePermissionTo('manage-own-equipment');
    $user->assignRole($role);

    return $user;
}

function linkedPair(string $typeCode = 'FD'): array
{
    $type = EventType::firstOrCreate(['code' => $typeCode], ['name' => $typeCode, 'is_active' => true]);
    $window = [
        'event_type_id' => $type->id,
        'start_time' => now()->addDays(7),
        'end_time' => now()->addDays(9),
        'setup_allowed_from' => now()->addDays(6),
    ];
    $primary = Event::factory()->create($window);
    $linked = Event::factory()->create($window + ['linked_event_id' => $primary->id]);
    EventConfiguration::factory()->create(['event_id' => $primary->id, 'callsign' => 'W1AW']);
    EventConfiguration::factory()->create(['event_id' => $linked->id, 'callsign' => 'K1ABC']);

    return [$primary, $linked];
}

test('committing gear already committed to a sibling succeeds with a rule 6.2 warning on Field Day', function () {
    $user = equipmentUser();
    $this->actingAs($user);
    [$primary, $linked] = linkedPair('FD');
    $equipment = Equipment::factory()->create(['owner_user_id' => $user->id]);
    EquipmentEvent::factory()->create(['equipment_id' => $equipment->id, 'event_id' => $primary->id, 'status' => 'committed']);

    Livewire::test(EquipmentList::class)
        ->set('commitEquipmentId', $equipment->id)
        ->set('commitEventId', $linked->id)
        ->call('commitEquipment')
        ->assertHasNoErrors()
        ->assertDispatched('notify', fn ($name, $params) => ($params['type'] ?? null) === 'warning'
            && str_contains($params['description'], "Also committed to W1AW's event.")
            && str_contains($params['description'], 'rule 6.2'));

    expect(EquipmentEvent::where('equipment_id', $equipment->id)->count())->toBe(2);
});

test('the sibling warning leaves out rule 6.2 on other event types', function () {
    $user = equipmentUser();
    $this->actingAs($user);
    [$primary, $linked] = linkedPair('WFD');
    $equipment = Equipment::factory()->create(['owner_user_id' => $user->id]);
    EquipmentEvent::factory()->create(['equipment_id' => $equipment->id, 'event_id' => $primary->id, 'status' => 'committed']);

    Livewire::test(EquipmentList::class)
        ->set('commitEquipmentId', $equipment->id)
        ->set('commitEventId', $linked->id)
        ->call('commitEquipment')
        ->assertDispatched('notify', fn ($name, $params) => ($params['type'] ?? null) === 'warning'
            && ! str_contains($params['description'], '6.2'));
});

test('an unrelated overlapping commitment is still refused', function () {
    $user = equipmentUser();
    $this->actingAs($user);
    [, $linked] = linkedPair('FD');
    $other = Event::factory()->create([
        'start_time' => $linked->start_time,
        'end_time' => $linked->end_time,
        'setup_allowed_from' => $linked->setup_allowed_from,
    ]);
    $equipment = Equipment::factory()->create(['owner_user_id' => $user->id]);
    EquipmentEvent::factory()->create(['equipment_id' => $equipment->id, 'event_id' => $other->id, 'status' => 'committed']);

    Livewire::test(EquipmentList::class)
        ->set('commitEquipmentId', $equipment->id)
        ->set('commitEventId', $linked->id)
        ->call('commitEquipment')
        ->assertHasErrors('commitEquipmentId');

    expect(EquipmentEvent::where('equipment_id', $equipment->id)->where('event_id', $linked->id)->exists())->toBeFalse();
});

test('the band and mode grid follows the context event', function () {
    $window = ['start_time' => now()->subHours(2), 'end_time' => now()->addHours(20)];
    $primary = Event::factory()->create($window);
    $linked = Event::factory()->create($window + ['linked_event_id' => $primary->id]);

    app(EventContextService::class)->setViewingEvent($linked->id);

    Livewire::test(BandModeGrid::class)->assertSet('event.id', $linked->id);
});

test('bulletin reminders cover every active event and skip unlinked silence', function () {
    $window = ['start_time' => now()->subHours(2), 'end_time' => now()->addHours(20)];
    $primary = Event::factory()->create($window);
    $linked = Event::factory()->create($window + ['linked_event_id' => $primary->id]);
    $a = BulletinScheduleEntry::factory()->create(['event_id' => $primary->id, 'scheduled_at' => now()->addMinutes(10)]);
    $b = BulletinScheduleEntry::factory()->create(['event_id' => $linked->id, 'scheduled_at' => now()->addMinutes(10)]);

    $source = new BulletinReminderSource;
    $items = $source->getUpcomingRemindables();

    expect($items->pluck('id')->sort()->values()->all())->toBe([$a->id, $b->id])
        ->and($source->getGroupKey($a, 10))->not->toBe($source->getGroupKey($b, 10));
});

test('bulletin reminders for a single active event are unchanged', function () {
    $event = Event::factory()->create(['start_time' => now()->subHours(2), 'end_time' => now()->addHours(20)]);
    $other = Event::factory()->create(['start_time' => now()->addDays(30), 'end_time' => now()->addDays(32)]);
    $a = BulletinScheduleEntry::factory()->create(['event_id' => $event->id, 'scheduled_at' => now()->addMinutes(10)]);
    BulletinScheduleEntry::factory()->create(['event_id' => $other->id, 'scheduled_at' => now()->addMinutes(10)]);

    expect((new BulletinReminderSource)->getUpcomingRemindables()->pluck('id')->all())->toBe([$a->id]);
});
