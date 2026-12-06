<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Messages\W1awBulletinForm;
use App\Models\BulletinScheduleEntry;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\User;
use Database\Seeders\BonusTypeSeeder;
use Database\Seeders\EventTypeSeeder;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    $this->travelTo(now());
    $this->seed([EventTypeSeeder::class, BonusTypeSeeder::class]);

    Permission::firstOrCreate(['name' => 'log-contacts']);
    Permission::firstOrCreate(['name' => 'manage-bulletins']);

    $this->eventType = EventType::where('code', 'FD')->first();
    $this->event = Event::factory()->create(['event_type_id' => $this->eventType->id]);
    $this->eventConfig = EventConfiguration::factory()->create(['event_id' => $this->event->id]);

    $this->operator = User::factory()->create();
    $this->operator->givePermissionTo('log-contacts');

    $this->manager = User::factory()->create();
    $this->manager->givePermissionTo(['log-contacts', 'manage-bulletins']);

    session(['viewing_event_id' => $this->event->id]);
});

describe('schedule display', function () {
    test('all users see the bulletin schedule', function () {
        BulletinScheduleEntry::factory()->create([
            'event_id' => $this->event->id,
            'mode' => 'cw',
            'frequencies' => '7.0475, 14.0475',
            'scheduled_at' => now()->addHours(2),
        ]);

        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->assertSee('7.0475, 14.0475')
            ->assertSee('CW');
    });

    test('operator cannot see schedule management controls', function () {
        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->assertDontSee('Add Transmission');
    });

    test('manager can see schedule management controls', function () {
        Livewire::actingAs($this->manager)
            ->test(W1awBulletinForm::class)
            ->assertSee('Add Transmission');
    });
});

describe('schedule management', function () {
    test('manager can add a schedule entry', function () {
        Livewire::actingAs($this->manager)
            ->test(W1awBulletinForm::class)
            ->set('scheduleMode', 'cw')
            ->set('scheduleFrequencies', '7.0475, 14.0475')
            ->set('scheduleSource', 'W1AW')
            ->set('scheduleScheduledAt', now()->addHours(2)->format('Y-m-d\TH:i'))
            ->call('saveScheduleEntry')
            ->assertHasNoErrors();

        expect(BulletinScheduleEntry::where('event_id', $this->event->id)->count())->toBe(1);
    });

    test('a linked event shows and adds to its primary event schedule', function () {
        $linked = Event::factory()->create([
            'event_type_id' => $this->eventType->id,
            'start_time' => $this->event->start_time,
            'end_time' => $this->event->end_time,
            'linked_event_id' => $this->event->id,
        ]);
        EventConfiguration::factory()->create(['event_id' => $linked->id]);
        session(['viewing_event_id' => $linked->id]);

        BulletinScheduleEntry::factory()->create([
            'event_id' => $this->event->id,
            'frequencies' => '3.5815, 7.0475',
            'scheduled_at' => now()->addHours(3),
        ]);

        Livewire::actingAs($this->manager)
            ->test(W1awBulletinForm::class)
            ->assertSee('3.5815, 7.0475')
            ->set('scheduleMode', 'cw')
            ->set('scheduleFrequencies', '14.0475')
            ->set('scheduleSource', 'W1AW')
            ->set('scheduleScheduledAt', now()->addHours(2)->format('Y-m-d\TH:i'))
            ->call('saveScheduleEntry')
            ->assertHasNoErrors();

        expect(BulletinScheduleEntry::where('event_id', $this->event->id)->count())->toBe(2)
            ->and(BulletinScheduleEntry::where('event_id', $linked->id)->exists())->toBeFalse();
    });

    test('operator cannot add a schedule entry', function () {
        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->set('scheduleMode', 'cw')
            ->set('scheduleFrequencies', '7.0475')
            ->set('scheduleSource', 'W1AW')
            ->set('scheduleScheduledAt', now()->addHours(2)->format('Y-m-d\TH:i'))
            ->call('saveScheduleEntry')
            ->assertForbidden();
    });

    test('manager can delete a schedule entry', function () {
        $entry = BulletinScheduleEntry::factory()->create([
            'event_id' => $this->event->id,
            'created_by' => $this->manager->id,
        ]);

        Livewire::actingAs($this->manager)
            ->test(W1awBulletinForm::class)
            ->call('deleteScheduleEntry', $entry->id)
            ->assertHasNoErrors();

        expect(BulletinScheduleEntry::find($entry->id))->toBeNull();
    });

    test('operator cannot delete a schedule entry', function () {
        $entry = BulletinScheduleEntry::factory()->create([
            'event_id' => $this->event->id,
        ]);

        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->call('deleteScheduleEntry', $entry->id)
            ->assertForbidden();
    });

    test('validates required fields when adding entry', function () {
        Livewire::actingAs($this->manager)
            ->test(W1awBulletinForm::class)
            ->call('saveScheduleEntry')
            ->assertHasErrors(['scheduleMode', 'scheduleFrequencies', 'scheduleScheduledAt']);
    });

    test('manager can edit a schedule entry', function () {
        $entry = BulletinScheduleEntry::factory()->create([
            'event_id' => $this->event->id,
            'mode' => 'cw',
            'frequencies' => '7.0475',
        ]);

        Livewire::actingAs($this->manager)
            ->test(W1awBulletinForm::class)
            ->call('editScheduleEntry', $entry->id)
            ->assertSet('scheduleMode', 'cw')
            ->assertSet('scheduleFrequencies', '7.0475')
            ->set('scheduleFrequencies', '7.0475, 14.0475')
            ->call('saveScheduleEntry')
            ->assertHasNoErrors();

        expect($entry->fresh()->frequencies)->toBe('7.0475, 14.0475');
    });

    test('manager can add a schedule entry with notes', function () {
        Livewire::actingAs($this->manager)
            ->test(W1awBulletinForm::class)
            ->set('scheduleMode', 'cw')
            ->set('scheduleFrequencies', '7.0475, 14.0475')
            ->set('scheduleSource', 'W1AW')
            ->set('scheduleScheduledAt', now()->addHours(2)->format('Y-m-d\TH:i'))
            ->set('scheduleNotes', 'Listen on USB, strong signal expected')
            ->call('saveScheduleEntry')
            ->assertHasNoErrors();

        expect(BulletinScheduleEntry::where('event_id', $this->event->id)->first()->notes)
            ->toBe('Listen on USB, strong signal expected');
    });

    test('manager can edit a schedule entry notes', function () {
        $entry = BulletinScheduleEntry::factory()->create([
            'event_id' => $this->event->id,
            'notes' => 'original note',
        ]);

        Livewire::actingAs($this->manager)
            ->test(W1awBulletinForm::class)
            ->call('editScheduleEntry', $entry->id)
            ->assertSet('scheduleNotes', 'original note')
            ->set('scheduleNotes', 'updated note')
            ->call('saveScheduleEntry')
            ->assertHasNoErrors();

        expect($entry->fresh()->notes)->toBe('updated note');
    });

    test('notes are optional when adding a schedule entry', function () {
        Livewire::actingAs($this->manager)
            ->test(W1awBulletinForm::class)
            ->set('scheduleMode', 'cw')
            ->set('scheduleFrequencies', '7.0475')
            ->set('scheduleSource', 'W1AW')
            ->set('scheduleScheduledAt', now()->addHours(2)->format('Y-m-d\TH:i'))
            ->call('saveScheduleEntry')
            ->assertHasNoErrors();

        expect(BulletinScheduleEntry::where('event_id', $this->event->id)->first()->notes)->toBeNull();
    });
});
