<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Components;

use App\Models\Event;
use App\Services\EventContextService;
use App\Support\StationMode;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Component;

class EventContextSelector extends Component
{
    /**
     * Switch to viewing a specific event by setting the session override.
     */
    public function switchEvent(int $eventId): void
    {
        if (! Event::where('id', $eventId)->exists()) {
            return;
        }

        $service = app(EventContextService::class);
        $service->setViewingEvent($eventId);

        $this->redirect(request()->header('Referer', '/'), navigate: true);
    }

    /**
     * Clear the session override and return to the active event.
     */
    public function returnToActive(): void
    {
        $service = app(EventContextService::class);
        $service->clearViewingEvent();

        $this->redirect(request()->header('Referer', '/'), navigate: true);
    }

    /**
     * The events running at the context event's site, for the one-tap
     * callsign switcher. Empty unless the event is linked to another.
     *
     * @return Collection<int, Event>
     */
    private function siteEvents(?Event $contextEvent): Collection
    {
        if ($contextEvent === null || StationMode::isActive()) {
            return new Collection;
        }

        $siblings = $contextEvent->siblingEvents()
            ->filter(fn (Event $event): bool => $event->eventConfiguration !== null
                && ($event->id === $contextEvent->id || $event->status !== 'completed'))
            ->values();

        return $siblings->count() > 1 ? $siblings : new Collection;
    }

    public function render(): View
    {
        $service = app(EventContextService::class);
        $contextEvent = $service->getContextEvent();
        $activeEvent = $service->getActiveEvent();
        $isViewingPast = $service->isViewingPastEvent();
        $gracePeriodStatus = $contextEvent ? $service->getGracePeriodStatus($contextEvent) : null;

        // Get all events with configurations, ordered by start_time desc
        $events = Event::with('eventConfiguration')
            ->orderByDesc('start_time')
            ->get();

        // Group events by status
        $grouped = [
            'active' => collect(),
            'grace' => collect(),
            'setup' => collect(),
            'upcoming' => collect(),
            'archived' => collect(),
        ];

        foreach ($events as $event) {
            $status = $service->getGracePeriodStatus($event);
            $grouped[$status]->push($event);
        }

        return view('livewire.components.event-context-selector', [
            'contextEvent' => $contextEvent,
            'activeEvent' => $activeEvent,
            'isViewingPast' => $isViewingPast,
            'gracePeriodStatus' => $gracePeriodStatus,
            'grouped' => $grouped,
            'siteEvents' => $this->siteEvents($contextEvent),
        ]);
    }
}
