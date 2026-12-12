<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Messages\W1awBulletinForm;
use App\Models\AuditLog;
use App\Models\BulletinScheduleEntry;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\User;
use App\Models\W1awBulletin;
use Database\Seeders\BonusTypeSeeder;
use Database\Seeders\EventTypeSeeder;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    $this->seed([EventTypeSeeder::class, BonusTypeSeeder::class]);

    Permission::firstOrCreate(['name' => 'log-contacts']);

    $this->eventType = EventType::where('code', 'FD')->first();
    $this->event = Event::factory()->create(['event_type_id' => $this->eventType->id]);
    $this->eventConfig = EventConfiguration::factory()->create(['event_id' => $this->event->id]);

    $this->operator = User::factory()->create();
    $this->operator->givePermissionTo('log-contacts');

    session(['viewing_event_id' => $this->event->id]);
});

describe('access control', function () {
    test('allows viewing page without log-contacts permission', function () {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(W1awBulletinForm::class)
            ->assertSuccessful();
    });

    test('requires log-contacts permission to save', function () {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(W1awBulletinForm::class)
            ->set('frequency', '7.0475')
            ->set('mode', 'cw')
            ->set('receivedAt', now()->format('Y-m-d\TH:i'))
            ->set('bulletinText', 'ARRL FIELD DAY MESSAGE TEST')
            ->call('save')
            ->assertForbidden();
    });
});

describe('creating bulletin', function () {
    test('can save a W1AW bulletin', function () {
        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->set('frequency', '7.0475')
            ->set('mode', 'cw')
            ->set('receivedAt', now()->format('Y-m-d\TH:i'))
            ->set('bulletinText', 'ARRL FIELD DAY MESSAGE TEST')
            ->call('save')
            ->assertHasNoErrors();

        expect(W1awBulletin::where('event_configuration_id', $this->eventConfig->id)->count())->toBe(1);
    });

    test('validates required fields', function () {
        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->call('save')
            ->assertHasErrors(['frequency', 'mode', 'receivedAt', 'bulletinText']);
    });
});

describe('editing bulletin', function () {
    test('loads existing bulletin for editing', function () {
        W1awBulletin::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'user_id' => $this->operator->id,
            'frequency' => '14.0475',
        ]);

        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->assertSet('frequency', '14.0475');
    });
});

// Reminder settings tests have been relocated to tests/Feature/Livewire/Profile/UserProfileReminderSettingsTest.php
// since the reminder interval UI now lives in the profile notification preferences section.

describe('audit logging', function () {
    test('creating a bulletin logs to audit log', function () {
        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->set('frequency', '7.0475')
            ->set('mode', 'cw')
            ->set('receivedAt', now()->format('Y-m-d\TH:i'))
            ->set('bulletinText', 'ARRL FIELD DAY MESSAGE')
            ->call('save')
            ->assertHasNoErrors();

        $bulletin = W1awBulletin::where('event_configuration_id', $this->eventConfig->id)->first();

        $auditLog = AuditLog::where('action', 'bulletin.created')->first();
        expect($auditLog)->not->toBeNull();
        expect($auditLog->user_id)->toBe($this->operator->id);
        expect($auditLog->auditable_type)->toBe(W1awBulletin::class);
        expect($auditLog->auditable_id)->toBe($bulletin->id);
        expect($auditLog->new_values)->toMatchArray([
            'frequency' => '7.0475',
            'mode' => 'cw',
            'bulletin_text' => 'ARRL FIELD DAY MESSAGE',
        ]);
    });

    test('updating a bulletin logs old and new values', function () {
        $bulletin = W1awBulletin::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'user_id' => $this->operator->id,
            'frequency' => '7.0475',
            'mode' => 'cw',
            'received_at' => now(),
            'bulletin_text' => 'ORIGINAL TEXT',
        ]);

        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->set('bulletinText', 'UPDATED TEXT')
            ->set('frequency', '14.0475')
            ->call('save')
            ->assertHasNoErrors();

        $auditLog = AuditLog::where('action', 'bulletin.updated')->first();
        expect($auditLog)->not->toBeNull();
        expect($auditLog->auditable_id)->toBe($bulletin->id);
        expect($auditLog->old_values)->toMatchArray([
            'frequency' => '7.0475',
            'bulletin_text' => 'ORIGINAL TEXT',
        ]);
        expect($auditLog->new_values)->toMatchArray([
            'frequency' => '14.0475',
            'bulletin_text' => 'UPDATED TEXT',
        ]);
    });

    test('deleting a bulletin logs to audit log', function () {
        $bulletin = W1awBulletin::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'user_id' => $this->operator->id,
            'frequency' => '7.0475',
            'mode' => 'cw',
            'received_at' => now(),
            'bulletin_text' => 'DELETE ME',
        ]);

        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->call('deleteBulletin')
            ->assertHasNoErrors();

        $auditLog = AuditLog::where('action', 'bulletin.deleted')->first();
        expect($auditLog)->not->toBeNull();
        expect($auditLog->old_values)->toMatchArray([
            'frequency' => '7.0475',
            'mode' => 'cw',
            'bulletin_text' => 'DELETE ME',
        ]);
    });
});

describe('edit history', function () {
    test('shows edit history when bulletin has been updated', function () {
        $bulletin = W1awBulletin::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'user_id' => $this->operator->id,
            'frequency' => '7.0475',
            'mode' => 'cw',
            'received_at' => now(),
            'bulletin_text' => 'ORIGINAL TEXT',
        ]);

        AuditLog::create([
            'user_id' => $this->operator->id,
            'action' => 'bulletin.updated',
            'auditable_type' => W1awBulletin::class,
            'auditable_id' => $bulletin->id,
            'old_values' => ['bulletin_text' => 'FIRST DRAFT'],
            'new_values' => ['bulletin_text' => 'ORIGINAL TEXT'],
            'ip_address' => '127.0.0.1',
            'is_critical' => false,
        ]);

        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->assertSee('Edit History')
            ->assertSee('FIRST DRAFT')
            ->assertSee('ORIGINAL TEXT');
    });

    test('does not show edit history when bulletin has no edits', function () {
        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->assertDontSee('Edit History');
    });

    test('shows creation entry in edit history', function () {
        $bulletin = W1awBulletin::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'user_id' => $this->operator->id,
            'frequency' => '7.0475',
            'mode' => 'cw',
            'received_at' => now(),
            'bulletin_text' => 'INITIAL TEXT',
        ]);

        AuditLog::create([
            'user_id' => $this->operator->id,
            'action' => 'bulletin.created',
            'auditable_type' => W1awBulletin::class,
            'auditable_id' => $bulletin->id,
            'new_values' => ['frequency' => '7.0475', 'mode' => 'cw', 'bulletin_text' => 'INITIAL TEXT'],
            'ip_address' => '127.0.0.1',
            'is_critical' => false,
        ]);

        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->assertSee('Edit History')
            ->assertSee('Created bulletin');
    });
});

describe('per-event naming', function () {
    beforeEach(function () {
        Permission::firstOrCreate(['name' => 'manage-bulletins']);
        $this->operator->givePermissionTo('manage-bulletins');
    });

    test('field day names the W1AW bulletin and offers its senders', function () {
        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->assertSee('W1AW Bulletin')
            ->assertSeeHtml('<span class="sr-only">Whiskey One Alpha Whiskey Bulletin</span>')
            ->assertSee('K6KPH')
            ->assertSet('scheduleSource', 'W1AW');
    });

    test('winter field day names the WFD bulletin without W1AW', function () {
        $this->event->update(['event_type_id' => EventType::where('code', 'WFD')->first()->id]);
        // The title names the event's call, so keep it from being W1AW itself.
        $this->event->eventConfiguration->update(['callsign' => 'K3WFD']);

        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->assertSee('WFD')
            ->assertDontSee('W1AW')
            ->assertDontSee('K6KPH')
            ->assertSet('scheduleSource', '');
    });

    test('winter field day accepts any sending callsign as the schedule source', function () {
        $this->event->update(['event_type_id' => EventType::where('code', 'WFD')->first()->id]);

        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->set('scheduleMode', 'cw')
            ->set('scheduleFrequencies', '7.040')
            ->set('scheduleScheduledAt', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('scheduleSource', 'K4WFD')
            ->call('saveScheduleEntry')
            ->assertHasNoErrors();

        expect(BulletinScheduleEntry::where('event_id', $this->event->id)->value('source'))->toBe('K4WFD');
    });
});

describe('bulletin ownership', function () {
    test('operator can edit another operators bulletin and the author is kept', function () {
        $owner = User::factory()->create();
        $owner->givePermissionTo('log-contacts');

        $bulletin = W1awBulletin::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'user_id' => $owner->id,
            'bulletin_text' => 'ORIGINAL TEXT',
        ]);

        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->assertSet('bulletinId', $bulletin->id)
            ->set('bulletinText', 'CORRECTED TEXT')
            ->call('save')
            ->assertHasNoErrors();

        $bulletin->refresh();
        expect($bulletin->bulletin_text)->toBe('CORRECTED TEXT')
            ->and($bulletin->user_id)->toBe($owner->id);
    });

    test('user without log-contacts cannot edit the bulletin', function () {
        $user = User::factory()->create();

        $bulletin = W1awBulletin::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'user_id' => $this->operator->id,
            'bulletin_text' => 'ORIGINAL TEXT',
        ]);

        Livewire::actingAs($user)
            ->test(W1awBulletinForm::class)
            ->assertSet('bulletinId', $bulletin->id)
            ->set('bulletinText', 'CHANGED TEXT')
            ->call('save')
            ->assertForbidden();

        expect($bulletin->refresh()->bulletin_text)->toBe('ORIGINAL TEXT');
    });

    test('a bulletin from another event is not loaded or edited', function () {
        $otherEvent = Event::factory()->create(['event_type_id' => $this->eventType->id]);
        $otherConfig = EventConfiguration::factory()->create(['event_id' => $otherEvent->id]);

        $otherBulletin = W1awBulletin::factory()->create([
            'event_configuration_id' => $otherConfig->id,
            'user_id' => $this->operator->id,
            'bulletin_text' => 'OTHER EVENT TEXT',
        ]);

        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->assertSet('bulletinId', null);

        expect($otherBulletin->refresh()->bulletin_text)->toBe('OTHER EVENT TEXT');
    });

    test('manager editing a bulletin keeps the original author', function () {
        Permission::firstOrCreate(['name' => 'verify-bonuses']);
        $manager = User::factory()->create();
        $manager->givePermissionTo(['log-contacts', 'verify-bonuses']);

        $bulletin = W1awBulletin::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'user_id' => $this->operator->id,
        ]);

        Livewire::actingAs($manager)
            ->test(W1awBulletinForm::class)
            ->set('bulletinText', 'CORRECTED TEXT')
            ->call('save')
            ->assertHasNoErrors();

        $bulletin->refresh();
        expect($bulletin->bulletin_text)->toBe('CORRECTED TEXT')
            ->and($bulletin->user_id)->toBe($this->operator->id);
    });

    test('bulletin id cannot be changed from the client', function () {
        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->set('bulletinId', 12345);
    })->throws(CannotUpdateLockedPropertyException::class);
});

describe('schedule entries are scoped to the current event', function () {
    beforeEach(function () {
        Permission::firstOrCreate(['name' => 'manage-bulletins']);
        $this->operator->givePermissionTo('manage-bulletins');

        $this->otherEntry = BulletinScheduleEntry::factory()->create([
            'event_id' => Event::factory()->create(['event_type_id' => $this->eventType->id])->id,
        ]);
    });

    test('cannot edit another events entry', function () {
        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->call('editScheduleEntry', $this->otherEntry->id)
            ->assertNotFound();
    });

    test('cannot update another events entry', function () {
        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->set('editingEntryId', $this->otherEntry->id)
            ->set('scheduleMode', 'cw')
            ->set('scheduleFrequencies', '7.0475')
            ->set('scheduleScheduledAt', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('scheduleSource', 'W1AW')
            ->call('saveScheduleEntry')
            ->assertNotFound();

        expect($this->otherEntry->fresh()->frequencies)->toBe($this->otherEntry->frequencies);
    });

    test('cannot delete another events entry', function () {
        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->call('deleteScheduleEntry', $this->otherEntry->id)
            ->assertNotFound();

        expect(BulletinScheduleEntry::find($this->otherEntry->id))->not->toBeNull();
    });

    test('can still delete its own events entry', function () {
        $entry = BulletinScheduleEntry::factory()->create(['event_id' => $this->event->id]);

        Livewire::actingAs($this->operator)
            ->test(W1awBulletinForm::class)
            ->call('deleteScheduleEntry', $entry->id);

        expect(BulletinScheduleEntry::find($entry->id))->toBeNull();
    });
});
