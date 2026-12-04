<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\ChecklistType;
use App\Livewire\Safety\ManageSafetyChecklist;
use App\Livewire\Safety\SiteSafetyChecklist;
use App\Models\BonusType;
use App\Models\Event;
use App\Models\EventBonus;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\OperatingClass;
use App\Models\SafetyChecklistEntry;
use App\Models\SafetyChecklistItem;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftRole;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    $wfd = EventType::firstOrCreate(['code' => 'WFD'], ['name' => 'Winter Field Day', 'description' => 'WFD', 'is_active' => true]);
    $classO = OperatingClass::firstOrCreate(['event_type_id' => $wfd->id, 'code' => 'O'], ['name' => 'Outdoor']);

    $this->event = Event::factory()->create([
        'event_type_id' => $wfd->id,
        'rules_version' => '2027',
        'start_time' => appNow()->subHours(12),
        'end_time' => appNow()->addHours(12),
    ]);
    $this->eventConfig = EventConfiguration::factory()->create([
        'event_id' => $this->event->id,
        'operating_class_id' => $classO->id,
    ]);
    Setting::set('active_event_id', $this->event->id);

    $this->item = SafetyChecklistItem::factory()->general()->create([
        'event_configuration_id' => $this->eventConfig->id,
        'label' => 'Generator grounded and fueled away from tents',
        'is_required' => true,
    ]);
    $this->entry = SafetyChecklistEntry::factory()->create(['safety_checklist_item_id' => $this->item->id]);

    $this->volunteer = User::factory()->create();
    $role = ShiftRole::factory()->create(['event_configuration_id' => $this->eventConfig->id, 'name' => 'Station Operator']);
    $shift = Shift::factory()->create(['event_configuration_id' => $this->eventConfig->id, 'shift_role_id' => $role->id]);
    ShiftAssignment::factory()->create([
        'shift_id' => $shift->id,
        'user_id' => $this->volunteer->id,
        'status' => ShiftAssignment::STATUS_SCHEDULED,
    ]);
});

test('a Winter Field Day event shows its general safety checklist without a bonus badge', function () {
    $this->actingAs($this->volunteer);

    Livewire::test(SiteSafetyChecklist::class)
        ->assertSee('General Safety')
        ->assertSee('Generator grounded and fueled away from tents')
        ->assertDontSee('bonus points');
});

test('the required count only shows when the checklist has required items', function () {
    $this->actingAs($this->volunteer);

    Livewire::test(SiteSafetyChecklist::class)->assertSee('0 of 1 required');

    $this->item->update(['is_required' => false]);

    Livewire::test(SiteSafetyChecklist::class)
        ->assertSee('0 of 1 complete')
        ->assertDontSee('0 of 0 required');
});

test('a volunteer with any shift at the event can check off general items', function () {
    $this->actingAs($this->volunteer);

    Livewire::test(SiteSafetyChecklist::class)
        ->call('toggleItem', $this->item->id)
        ->call('updateNotes', $this->item->id, 'Checked at 0900');

    expect($this->entry->fresh()->is_completed)->toBeTrue()
        ->and($this->entry->fresh()->notes)->toBe('Checked at 0900');
});

test('a schedule manager without a shift can check off general items', function () {
    Permission::firstOrCreate(['name' => 'manage-shifts']);
    $manager = User::factory()->create();
    $manager->givePermissionTo('manage-shifts');
    $this->actingAs($manager);

    Livewire::test(SiteSafetyChecklist::class)->call('toggleItem', $this->item->id);

    expect($this->entry->fresh()->is_completed)->toBeTrue();
});

test('a user without a shift or schedule permission cannot check off general items', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(SiteSafetyChecklist::class)
        ->assertSee('Only volunteers with a shift at this event can check off items.')
        ->call('toggleItem', $this->item->id);

    expect($this->entry->fresh()->is_completed)->toBeFalse();
});

test('a shift volunteer still cannot check off bonus checklist items', function () {
    $classA = OperatingClass::firstOrCreate(['event_type_id' => $this->event->event_type_id, 'code' => '2A'], ['name' => 'Class 2A']);
    $this->eventConfig->update(['operating_class_id' => $classA->id]);

    $bonusItem = SafetyChecklistItem::factory()->safetyOfficer()->create(['event_configuration_id' => $this->eventConfig->id]);
    $bonusEntry = SafetyChecklistEntry::factory()->create(['safety_checklist_item_id' => $bonusItem->id]);

    $this->actingAs($this->volunteer);

    Livewire::test(SiteSafetyChecklist::class)
        ->call('toggleItem', $bonusItem->id)
        ->call('toggleItem', $this->item->id);

    expect($bonusEntry->fresh()->is_completed)->toBeFalse()
        ->and($this->entry->fresh()->is_completed)->toBeTrue();
});

test('completing the general checklist claims no bonus', function () {
    BonusType::factory()->create(['code' => 'safety_officer', 'base_points' => 100]);
    $this->actingAs($this->volunteer);

    Livewire::test(SiteSafetyChecklist::class)
        ->call('toggleItem', $this->item->id)
        ->assertNotDispatched('bonus-claimed');

    expect(EventBonus::where('event_configuration_id', $this->eventConfig->id)->exists())->toBeFalse();
});

test('the manage page offers only the general type for a Winter Field Day event', function () {
    Permission::firstOrCreate(['name' => 'manage-shifts']);
    $manager = User::factory()->create();
    $manager->givePermissionTo('manage-shifts');
    $this->actingAs($manager);

    $component = Livewire::test(ManageSafetyChecklist::class);

    expect($component->instance()->checklistTypes)->toBe([ChecklistType::General]);

    $component->call('openItemModal')
        ->set('itemLabel', 'Safety officer has the first aid kit')
        ->set('itemChecklistType', ChecklistType::SafetyOfficer->value)
        ->call('saveItem')
        ->assertHasErrors(['itemChecklistType'])
        ->set('itemChecklistType', ChecklistType::General->value)
        ->call('saveItem')
        ->assertHasNoErrors();

    expect(SafetyChecklistItem::where('label', 'Safety officer has the first aid kit')->value('checklist_type'))
        ->toBe(ChecklistType::General);
});
