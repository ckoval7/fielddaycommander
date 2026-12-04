<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\NotificationCategory;
use App\Livewire\Components\NotificationBell;
use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\GuestbookEntry;
use App\Models\Image;
use App\Models\OperatingSession;
use App\Models\Station;
use App\Models\User;
use App\Notifications\InAppNotification;
use App\Services\EventContextService;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/**
 * A linked event is created first so the primary doesn't win by lowest id.
 */
beforeEach(function () {
    $window = ['start_time' => now()->subHours(2), 'end_time' => now()->addHours(20)];

    $this->linked = Event::factory()->create(['name' => 'Site Second Call'] + $window);
    $this->primary = Event::factory()->create(['name' => 'Site Primary'] + $window);
    $this->linked->update(['linked_event_id' => $this->primary->id]);

    $this->primaryConfig = EventConfiguration::factory()->create(['event_id' => $this->primary->id, 'callsign' => 'W1AW']);
    $this->linkedConfig = EventConfiguration::factory()->create(['event_id' => $this->linked->id, 'callsign' => 'K1ABC']);

    $this->user = User::factory()->create();
});

test('a guestbook notification stays unnamed because linked events share the guestbook', function () {
    Notification::fake();

    GuestbookEntry::factory()->create([
        'event_configuration_id' => $this->primaryConfig->id,
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'callsign' => null,
    ]);

    Notification::assertSentTo($this->user, InAppNotification::class, fn (InAppNotification $notification) => $notification->category === NotificationCategory::Guestbook
        && $notification->message === 'Jane Doe signed the guestbook'
        && $notification->groupKey === "guestbook_entries_{$this->primaryConfig->id}"
        && $notification->eventId === null);
});

test('a guestbook notification for an event without linked events keeps its wording', function () {
    Notification::fake();
    $solo = EventConfiguration::factory()->create(['callsign' => 'N0CALL']);

    GuestbookEntry::factory()->create([
        'event_configuration_id' => $solo->id,
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'callsign' => null,
    ]);

    Notification::assertSentTo($this->user, InAppNotification::class, fn (InAppNotification $notification) => $notification->message === 'Jane Doe signed the guestbook');
});

test('a photo notification names the callsign whose gallery got the photo', function () {
    Notification::fake();

    Image::factory()->create([
        'event_configuration_id' => $this->primaryConfig->id,
        'uploaded_by_user_id' => $this->user->id,
        'caption' => 'Tower raising',
    ]);

    Notification::assertSentTo($this->user, InAppNotification::class, fn (InAppNotification $notification) => $notification->category === NotificationCategory::Photos
        && $notification->message === "{$this->user->call_sign} uploaded a photo to W1AW's gallery: Tower raising"
        && $notification->groupKey === "photo_uploads_{$this->primaryConfig->id}");
});

test('station status notifications name the callsign next to the station', function () {
    Notification::fake();
    $station = Station::factory()->create(['event_configuration_id' => $this->linkedConfig->id, 'name' => 'Phone 1']);

    OperatingSession::factory()->create([
        'station_id' => $station->id,
        'operator_user_id' => $this->user->id,
        'end_time' => null,
    ]);

    Notification::assertSentTo($this->user, InAppNotification::class, fn (InAppNotification $notification) => $notification->category === NotificationCategory::StationStatus
        && $notification->message === "{$this->user->call_sign} started operating at Phone 1 (K1ABC)");
});

test('QSO milestones name the callsign and are grouped per event', function () {
    $station = Station::factory()->create(['event_configuration_id' => $this->linkedConfig->id]);
    $session = OperatingSession::factory()->create(['station_id' => $station->id, 'operator_user_id' => $this->user->id]);

    Contact::factory()->count(49)->create([
        'event_configuration_id' => $this->linkedConfig->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $this->user->id,
        'is_duplicate' => false,
    ]);

    Notification::fake();

    Contact::factory()->create([
        'event_configuration_id' => $this->linkedConfig->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $this->user->id,
        'is_duplicate' => false,
    ]);

    Notification::assertSentTo($this->user, InAppNotification::class, fn (InAppNotification $notification) => $notification->category === NotificationCategory::QsoMilestone
        && $notification->title === 'QSO Milestone!'
        && $notification->message === 'Congratulations! 50 QSOs logged for K1ABC.'
        && $notification->groupKey === "qso_milestone_{$this->linkedConfig->id}_50"
        && $notification->eventId === $this->linked->id);
});

test('opening a notification from the other callsign switches to that event', function () {
    $this->actingAs($this->user);
    $this->user->notify(new InAppNotification(
        category: NotificationCategory::Guestbook,
        title: 'New Guestbook Entry',
        message: "Jane Doe signed K1ABC's guestbook",
        url: '/guestbook',
        groupKey: "guestbook_entries_{$this->linkedConfig->id}",
        eventId: $this->linked->id,
    ));
    $id = $this->user->notifications()->first()->id;

    expect(app(EventContextService::class)->getContextEvent()->id)->toBe($this->primary->id);

    Livewire::test(NotificationBell::class)
        ->call('openNotification', $id)
        ->assertRedirect('/guestbook');

    expect(session('viewing_event_id'))->toBe($this->linked->id);
});

test('opening a notification without an event leaves the event alone', function () {
    $this->actingAs($this->user);
    $this->user->notify(new InAppNotification(
        category: NotificationCategory::Photos,
        title: 'New Photo Uploaded',
        message: 'Someone uploaded a photo',
        url: '/gallery',
    ));
    $id = $this->user->notifications()->first()->id;

    Livewire::test(NotificationBell::class)
        ->call('openNotification', $id)
        ->assertRedirect('/gallery');

    expect(session('viewing_event_id'))->toBeNull();
});
