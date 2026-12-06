<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Models\Event;
use App\Models\EventConfiguration;

/**
 * Request-scoped cache for the active event and configuration.
 *
 * Prevents repeated Event::active()->first() queries during a single request.
 * All widgets and dashboard components should use this service instead of
 * querying the Event model directly.
 *
 * Registered as a singleton in the service container, so there's one instance
 * per request that all components share.
 */
class ActiveEventService
{
    /**
     * Cached active event instance.
     */
    protected ?Event $activeEvent = null;

    /**
     * Whether the active event has been loaded.
     *
     * Tracks whether we've queried for the event (null = not queried yet,
     * false = queried but no active event found).
     */
    protected bool $loaded = false;

    /**
     * Get the active event with eventConfiguration eager-loaded.
     *
     * Queries the database on first call, then returns the cached instance
     * for subsequent calls within the same request. When linked events at one
     * site are running together, the site's primary event wins; otherwise the
     * lowest id does.
     *
     * @return Event|null The active event, or null if no event is currently active
     */
    public function getActiveEvent(): ?Event
    {
        if (! $this->loaded) {
            $events = Event::active()
                ->with('eventConfiguration')
                ->orderBy('id')
                ->get();
            $activeIds = $events->pluck('id');

            // A linked event yields to its primary only while the primary is
            // running too; once the primary ends or is archived, the linked
            // event stands in for the site rather than an unrelated event.
            $this->activeEvent = $events->first(
                fn (Event $event): bool => $event->linked_event_id === null || ! $activeIds->contains($event->linked_event_id)
            ) ?? $events->first();

            $this->loaded = true;
        }

        return $this->activeEvent;
    }

    /**
     * Get the active event's configuration.
     *
     * Convenience method that returns null if no event is active or if the
     * event has no configuration record.
     */
    public function getEventConfiguration(): ?EventConfiguration
    {
        return $this->getActiveEvent()?->eventConfiguration;
    }

    /**
     * Get the event the public guestbook belongs to right now: the running
     * event, or one in its setup window. Ignores a past event being browsed,
     * so the form and the entry list always agree. Linked events at one site
     * share the primary event's guestbook, so this is always a site's
     * primary event.
     */
    public function getGuestbookEvent(): ?Event
    {
        $event = $this->getActiveEvent()
            ?? Event::inSetupWindow()->orderBy('start_time')->with('eventConfiguration')->first();

        return $event?->siteEvent()->loadMissing('eventConfiguration');
    }

    /**
     * Get the event taking guestbook entries right now: the guestbook event,
     * as long as its guestbook is turned on.
     */
    public function getOpenGuestbookEvent(): ?Event
    {
        $event = $this->getGuestbookEvent();

        return $event?->eventConfiguration?->guestbook_enabled ? $event : null;
    }

    /**
     * Get the event taking interest-form responses: the running or next
     * upcoming event whose interest form is turned on. Past events never
     * take responses. Linked events share their primary event's form, so
     * only a site's primary event takes responses.
     */
    public function getOpenInterestEvent(): ?Event
    {
        return Event::where('end_time', '>=', appNow())
            ->whereNull('linked_event_id')
            ->whereHas('eventConfiguration', fn ($query) => $query->where('interest_form_enabled', true))
            ->orderBy('start_time')
            ->with('eventConfiguration')
            ->first();
    }

    /**
     * Get the active event ID.
     *
     * Returns a string 'no-event' when no event is active, for use in cache keys.
     *
     * @return int|string Event ID or 'no-event'
     */
    public function getActiveEventId(): int|string
    {
        return $this->getActiveEvent()?->id ?? 'no-event';
    }

    /**
     * Check if there is an active event.
     */
    public function hasActiveEvent(): bool
    {
        return $this->getActiveEvent() !== null;
    }

    /**
     * Clear the cached event.
     *
     * Useful for testing or when you know the event status has changed
     * mid-request.
     */
    public function clearCache(): void
    {
        $this->activeEvent = null;
        $this->loaded = false;
    }
}
