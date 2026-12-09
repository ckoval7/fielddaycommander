<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Components;

use App\Models\Event;
use App\Policies\HomeEntryPolicy;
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
        $event = Event::find($eventId);

        $user = auth()->user();

        if ($event === null || ($event->isHomeEntry() && ($user === null || ! app(HomeEntryPolicy::class)->use($user, $event)))) {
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

        // A member's home entry switches with the calls at its club's site.
        $service = app(EventContextService::class);
        $site = $contextEvent->isHomeEntry() ? $contextEvent->clubEvent : $contextEvent;

        if ($site === null) {
            return new Collection;
        }

        $homeEntry = $contextEvent->isHomeEntry() ? $contextEvent : $service->homeEntryUnder($site);

        // A site with one call and no home entry has nothing to switch to.
        if ($homeEntry === null && ! $site->hasSiteSiblings()) {
            return new Collection;
        }

        $siblings = $site->siblingEvents()
            ->when($homeEntry !== null, fn (Collection $events) => $events->push($homeEntry))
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
            ->excludingHomeEntries()
            ->orderByDesc('start_time')
            ->get();

        // Fill linkedEvents from this list so pickerName() needs no extra query.
        $linkedByPrimary = $events->whereNotNull('linked_event_id')->groupBy('linked_event_id');
        $events->each(fn (Event $event) => $event->setRelation(
            'linkedEvents',
            $linkedByPrimary->get($event->id, new Collection),
        ));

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
