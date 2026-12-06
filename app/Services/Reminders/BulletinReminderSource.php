<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services\Reminders;

use App\Contracts\ReminderSource;
use App\Enums\NotificationCategory;
use App\Models\BulletinScheduleEntry;
use App\Models\Event;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

class BulletinReminderSource implements ReminderSource
{
    public function getUpcomingRemindables(): Collection
    {
        // Every active event has its own bulletin bonus. Fall back to the
        // setup window only when nothing is active. Linked events share their
        // site's schedule, so each slot is reminded once.
        $events = Event::active()->get(['id', 'linked_event_id']);

        if ($events->isEmpty()) {
            $events = Event::inSetupWindow()->get(['id', 'linked_event_id']);
        }

        $eventIds = $events->map(fn (Event $event): int => $event->linked_event_id ?? $event->id)->unique()->values();

        if ($eventIds->isEmpty()) {
            return collect();
        }

        return BulletinScheduleEntry::query()
            ->whereIn('event_id', $eventIds)
            ->inReminderWindow()
            ->get();
    }

    public function getReminderCategory(): NotificationCategory
    {
        return NotificationCategory::BulletinReminder;
    }

    public function buildNotificationData(Model $item, User $user, int $minutes): array
    {
        /** @var BulletinScheduleEntry $item */
        $timeFormatted = $item->scheduled_at->format('Hi').' UTC';
        $minuteLabel = $minutes === 1 ? '1 minute' : "{$minutes} minutes";

        return [
            'title' => "{$item->event->nomenclature()->bulletinName} in {$minuteLabel}",
            'message' => "{$item->mode_label} on {$item->frequencies} MHz at {$timeFormatted}",
            'url' => '/w1aw-bulletin',
        ];
    }

    public function buildMailNotification(Model $item, User $user, int $minutes): ?Notification
    {
        return null;
    }

    public function getGroupKey(Model $item, int $minutes): string
    {
        return "bulletin_reminder_{$item->id}_{$minutes}m";
    }

    public function getUsersToNotify(Model $item): Collection
    {
        return User::excludeSystem()->get();
    }

    public function getScheduledTime(Model $item): Carbon
    {
        /** @var BulletinScheduleEntry $item */
        return $item->scheduled_at;
    }

    public function getUserReminderMinutes(User $user): array
    {
        return $user->getBulletinReminderMinutes();
    }

    public function getMinutesPreferenceKey(): string
    {
        return 'bulletin_reminder_minutes';
    }

    public function getEmailPreferenceKey(): ?string
    {
        return null;
    }
}
