<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Concerns;

use App\Models\Event;
use App\Services\SiteEntryService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Deleting an event that other callsigns at its site are linked to. The
 * admin chooses between deleting only that event, which hands the site to
 * the next callsign, and deleting every callsign at the site, which needs
 * an explicit acknowledgement.
 */
trait DeletesSiteEvents
{
    #[Locked]
    public ?int $siteDeleteEventId = null;

    public bool $showSiteDeleteModal = false;

    public bool $acknowledgeSiteWipe = false;

    /**
     * Open the delete choices when other callsigns are linked to the event.
     * Returns false when nothing is linked, so the caller deletes as usual.
     */
    protected function offerSiteDeleteChoices(Event $event): bool
    {
        if ($event->linked_event_id !== null || ! $event->linkedEvents()->exists()) {
            return false;
        }

        $this->siteDeleteEventId = $event->id;
        $this->acknowledgeSiteWipe = false;
        $this->resetErrorBag('acknowledgeSiteWipe');
        $this->showSiteDeleteModal = true;

        return true;
    }

    /**
     * The event waiting in the delete choices, with the callsigns at its site.
     *
     * @return array{name: string, callsign: ?string, others: list<string>, contacts: bool}|null
     */
    #[Computed]
    public function siteDeleteSummary(): ?array
    {
        $event = $this->siteDeleteEvent();

        if ($event === null) {
            return null;
        }

        $others = $event->linkedEvents()->with('eventConfiguration:id,event_id,callsign')->orderBy('id')->get();

        return [
            'name' => $event->name,
            'callsign' => $event->eventConfiguration?->callsign,
            'others' => $others->map(fn (Event $other): string => $other->eventConfiguration->callsign ?? $other->name)->all(),
            'contacts' => ($event->eventConfiguration?->hasContacts() ?? false)
                || $others->contains(fn (Event $other): bool => $other->eventConfiguration?->hasContacts() ?? false),
        ];
    }

    /**
     * Delete only the chosen event. The next callsign takes over the site's
     * volunteer schedule, guestbook and bulletin schedule.
     */
    public function deleteMainEventOnly(): void
    {
        $this->authorize('delete-events');

        $event = $this->siteDeleteEvent();

        if ($event === null) {
            $this->closeSiteDeleteChoices();

            return;
        }

        $service = app(SiteEntryService::class);
        $next = $service->promoteNextEntry($event);
        $service->removeEntry($event->fresh(['eventConfiguration']));

        $this->closeSiteDeleteChoices();
        $this->siteEventDeleted(
            'The main event was removed. '.($next?->eventConfiguration?->callsign ?? 'The next callsign').' is now the main event for this site.',
        );
    }

    /**
     * Delete the chosen event and every callsign at its site.
     */
    public function deleteWholeSite(): void
    {
        $this->authorize('delete-events');

        if (! $this->acknowledgeSiteWipe) {
            $this->addError('acknowledgeSiteWipe', 'Check the box to remove every callsign at this site.');

            return;
        }

        $this->resetErrorBag('acknowledgeSiteWipe');
        $event = $this->siteDeleteEvent();

        if ($event === null) {
            $this->closeSiteDeleteChoices();

            return;
        }

        app(SiteEntryService::class)->deleteSite($event);

        $this->closeSiteDeleteChoices();
        $this->siteEventDeleted("All callsigns at the site for '{$event->name}' were removed. Callsigns with contacts were archived.");
    }

    public function closeSiteDeleteChoices(): void
    {
        $this->siteDeleteEventId = null;
        $this->acknowledgeSiteWipe = false;
        $this->showSiteDeleteModal = false;
    }

    /**
     * Tell the user the deletion is done, in the component's own way.
     */
    abstract protected function siteEventDeleted(string $message): void;

    private function siteDeleteEvent(): ?Event
    {
        return $this->siteDeleteEventId === null
            ? null
            : Event::with('eventConfiguration')->whereNull('linked_event_id')->find($this->siteDeleteEventId);
    }
}
