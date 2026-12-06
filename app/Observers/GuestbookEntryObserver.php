<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Observers;

use App\Enums\NotificationCategory;
use App\Models\GuestbookEntry;
use App\Scoring\DomainEvents\GuestbookEntryChanged;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Log;

class GuestbookEntryObserver
{
    public function __construct(protected NotificationService $notificationService) {}

    /**
     * Handle the GuestbookEntry "created" event.
     */
    public function created(GuestbookEntry $entry): void
    {
        try {
            $visitorName = trim("{$entry->first_name} {$entry->last_name}");
            $callsign = $entry->callsign ? " ({$entry->callsign})" : '';

            // Linked events share one guestbook, so the message doesn't name
            // a callsign. The group key keeps other sites' entries apart.
            $this->notificationService->notifyAll(
                category: NotificationCategory::Guestbook,
                title: 'New Guestbook Entry',
                message: "{$visitorName}{$callsign} signed the guestbook",
                url: '/guestbook',
                groupKey: "guestbook_entries_{$entry->event_configuration_id}",
            );
        } catch (\Exception $e) {
            Log::error('Failed to send guestbook notification', [
                'entry_id' => $entry->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function saved(GuestbookEntry $entry): void
    {
        $this->dispatchChanged($entry);
    }

    public function deleted(GuestbookEntry $entry): void
    {
        $this->dispatchChanged($entry);
    }

    /**
     * Linked events at one site share the guestbook, so an entry can change
     * the guestbook bonuses of every event there: reconcile each of them.
     */
    private function dispatchChanged(GuestbookEntry $entry): void
    {
        $configIds = $entry->eventConfiguration?->siteConfigurationIds() ?? [$entry->event_configuration_id];

        foreach ($configIds as $configId) {
            event(new GuestbookEntryChanged($entry, $configId));
        }
    }
}
