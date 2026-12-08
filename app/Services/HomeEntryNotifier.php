<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Enums\ClubMemberStatus;
use App\Enums\NotificationCategory;
use App\Models\Event;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the club's event managers when a member joins from home, so a club
 * that approves members first sees who is waiting.
 */
class HomeEntryNotifier
{
    public function __construct(private NotificationService $notifications) {}

    public function joined(Event $club, Event $entry): void
    {
        try {
            $configuration = $entry->loadMissing('eventConfiguration.owner')->eventConfiguration;
            $owner = $configuration?->owner;
            $pending = $configuration?->club_status === ClubMemberStatus::Pending;
            $name = trim(($owner?->first_name ?? '').' '.($owner?->last_name ?? ''));
            $who = $configuration?->callsign.($name !== '' ? " ({$name})" : '');

            $managers = User::permission('edit-events')
                ->excludeSystem()
                ->when($owner !== null, fn ($query) => $query->whereKeyNot($owner->id))
                ->get();

            foreach ($managers as $manager) {
                $this->notifications->notify(
                    user: $manager,
                    category: NotificationCategory::HomeMembers,
                    title: $pending ? 'Member Waiting for Approval' : 'Member Joined From Home',
                    message: $pending
                        ? "{$who} joined from home. Approve the entry to include it in the club total."
                        : "{$who} joined from home and counts in the club total.",
                    url: route('events.home-members', $club),
                    groupKey: "home_members_{$club->id}",
                    eventId: $club->id,
                );
            }
        } catch (Throwable $e) {
            Log::error('Failed to notify managers about a home entry', [
                'event_id' => $entry->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
