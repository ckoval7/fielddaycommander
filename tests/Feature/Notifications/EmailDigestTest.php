<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Equipment;
use App\Models\EquipmentEvent;
use App\Models\Event;
use App\Models\PendingDigestMail;
use App\Models\User;
use App\Notifications\Digest\DigestChannel;
use App\Notifications\Digest\EmailDigest;
use App\Notifications\Equipment\EquipmentCommitted;
use App\Notifications\Equipment\EquipmentIncident;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    config(['mail.digest_minutes' => 2]);

    Permission::findOrCreate('manage-event-equipment');
    Role::findOrCreate('System Administrator');

    $this->owner = User::factory()->create(['first_name' => 'John', 'call_sign' => 'W1AW']);
    $this->manager = User::factory()->create(['first_name' => 'Jane']);
    $this->manager->givePermissionTo('manage-event-equipment');
    $this->event = Event::factory()->create(['name' => 'Field Day 2026']);
});

/**
 * Commit a new item of the owner's equipment to the event.
 */
function commitEquipment(User $owner, Event $event, string $model): EquipmentEvent
{
    $equipment = Equipment::factory()->create([
        'owner_user_id' => $owner->id,
        'make' => 'Icom',
        'model' => $model,
    ]);

    return EquipmentEvent::factory()->create([
        'equipment_id' => $equipment->id,
        'event_id' => $event->id,
        'status' => 'committed',
    ]);
}

test('equipment emails are held instead of sent while a digest window is set', function () {
    expect((new EquipmentCommitted(commitEquipment($this->owner, $this->event, 'IC-7300'))->via($this->owner)))
        ->toBe([DigestChannel::class]);

    expect(PendingDigestMail::query()->count())->toBe(2);
});

test('equipment emails send straight away when the window is 0', function () {
    config(['mail.digest_minutes' => 0]);
    Notification::fake();

    commitEquipment($this->owner, $this->event, 'IC-7300');

    Notification::assertSentTo($this->owner, EquipmentCommitted::class, fn ($n, array $channels) => $channels === ['mail']);
    expect(PendingDigestMail::query()->count())->toBe(0);
});

test('held emails wait until the window has passed', function () {
    commitEquipment($this->owner, $this->event, 'IC-7300');

    Notification::fake();
    $this->travel(1)->minutes();
    $this->artisan('mail:send-digests')->assertSuccessful();

    Notification::assertNothingSent();
    expect(PendingDigestMail::query()->count())->toBe(2);
});

test('a bulk commit sends one digest per person listing every item', function () {
    foreach (['IC-7300', 'IC-705', 'IC-9700'] as $model) {
        commitEquipment($this->owner, $this->event, $model);
    }

    Notification::fake();
    $this->travel(2)->minutes();
    $this->artisan('mail:send-digests')->assertSuccessful();

    Notification::assertSentToTimes($this->owner, EmailDigest::class, 1);
    Notification::assertSentToTimes($this->manager, EmailDigest::class, 1);
    Notification::assertNotSentTo($this->owner, EquipmentCommitted::class);

    Notification::assertSentTo($this->owner, EmailDigest::class, function (EmailDigest $digest) {
        $mail = $digest->toMail($this->owner);
        $body = implode("\n", $mail->introLines);

        return count($digest->entries) === 3
            && str_contains($mail->subject, '3')
            && str_contains($body, 'Committed to Field Day 2026')
            && str_contains($body, 'Icom IC-7300')
            && str_contains($body, 'Icom IC-705')
            && str_contains($body, 'Icom IC-9700')
            && $mail->actionUrl === route('equipment.index');
    });

    Notification::assertSentTo($this->manager, EmailDigest::class, function (EmailDigest $digest) {
        $body = implode("\n", $digest->toMail($this->manager)->introLines);

        return str_contains($body, 'W1AW');
    });

    expect(PendingDigestMail::query()->count())->toBe(0);
});

test('a lone held email goes out as the original email', function () {
    commitEquipment($this->owner, $this->event, 'IC-7300');

    Notification::fake();
    $this->travel(2)->minutes();
    $this->artisan('mail:send-digests')->assertSuccessful();

    Notification::assertSentTo(
        $this->owner,
        EquipmentCommitted::class,
        fn (EquipmentCommitted $n, array $channels) => $channels === ['mail'] && $n->recipient === 'operator',
    );
    Notification::assertNotSentTo($this->owner, EmailDigest::class);
});

test('a lone held email whose records were deleted still goes out as a digest line', function () {
    $equipmentEvent = commitEquipment($this->owner, $this->event, 'IC-7300');
    $equipmentEvent->deleteQuietly();

    Notification::fake();
    $this->travel(2)->minutes();
    $this->artisan('mail:send-digests')->assertSuccessful();

    Notification::assertSentTo($this->owner, EmailDigest::class, fn (EmailDigest $d) => count($d->entries) === 1);
});

test('emails held after a digest goes out start a new window', function () {
    commitEquipment($this->owner, $this->event, 'IC-7300');
    $this->travel(2)->minutes();
    $this->artisan('mail:send-digests');

    commitEquipment($this->owner, $this->event, 'IC-705');

    Notification::fake();
    $this->artisan('mail:send-digests');

    Notification::assertNothingSent();
    expect(PendingDigestMail::query()->where('notifiable_id', $this->owner->id)->count())->toBe(1);
});

test('lost or damaged reports are never held', function () {
    $equipmentEvent = commitEquipment($this->owner, $this->event, 'IC-7300');

    Notification::fake();
    $equipmentEvent->update(['status' => 'lost']);

    Notification::assertSentTo($this->owner, EquipmentIncident::class);
});
