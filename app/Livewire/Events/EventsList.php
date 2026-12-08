<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Events;

use App\Livewire\Concerns\DeletesSiteEvents;
use App\Models\AuditLog;
use App\Models\Event;
use App\Services\ParticipantCountService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;
use Livewire\WithPagination;

class EventsList extends Component
{
    use AuthorizesRequests, DeletesSiteEvents, WithPagination;

    public bool $showArchived = false;

    /**
     * Columns the events table may sort by.
     *
     * @var list<string>
     */
    private const SORTABLE_COLUMNS = ['name', 'start_time', 'end_time', 'year', 'created_at'];

    public string $sortField = 'created_at';

    public string $sortDirection = 'desc';

    public function mount(): void
    {
        $this->authorize('view-events');
    }

    public function updatedShowArchived(): void
    {
        $this->resetPage();
    }

    public function getEventsProperty()
    {
        return Event::query()
            ->excludingHomeEntries()
            ->when(! $this->showArchived, fn (Builder $query) => $query->withoutTrashed())
            ->when($this->showArchived, fn (Builder $query) => $query->withTrashed())
            // Other callsigns at a site show on their main event's row; archived ones keep their own row.
            ->where(fn (Builder $query) => $query->whereNull('linked_event_id')->orWhereNotNull('deleted_at'))
            ->withCount('linkedEvents')
            ->with([
                'eventType',
                'eventConfiguration' => function ($query) {
                    $query->withCount('contacts');
                },
                'eventConfiguration.section',
                'eventConfiguration.operatingClass',
                'linkedEvents' => fn ($query) => $query->orderBy('id'),
                'linkedEvents.eventConfiguration:id,event_id,callsign',
            ])
            ->orderBy(
                in_array($this->sortField, self::SORTABLE_COLUMNS, true) ? $this->sortField : 'created_at',
                $this->sortDirection === 'asc' ? 'asc' : 'desc',
            )
            ->paginate(25);
    }

    public function sortBy(string $field): void
    {
        if (! in_array($field, self::SORTABLE_COLUMNS, true)) {
            $field = 'created_at';
        }

        if ($this->sortField === $field) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortField = $field;
            $this->sortDirection = 'asc';
        }

        $this->resetPage();
    }

    public function delete(int $eventId): void
    {
        $this->authorize('delete-events');

        $event = Event::findOrFail($eventId);

        if ($this->offerSiteDeleteChoices($event)) {
            return;
        }

        // Check if event has contacts
        $hasContacts = $event->eventConfiguration?->hasContacts() ?? false;

        AuditLog::log('event.deleted', auditable: $event, oldValues: [
            'name' => $event->name,
            'year' => $event->year,
            'has_contacts' => $hasContacts,
        ]);

        if ($hasContacts) {
            // Soft delete if has contacts
            $event->delete();
            $this->dispatch('notify', title: 'Event Archived', description: "Event '{$event->name}' has been archived because it has contacts.");
        } else {
            // Hard delete if no contacts
            $event->forceDelete();
            $this->dispatch('notify', title: 'Event Deleted', description: "Event '{$event->name}' has been permanently deleted.");
        }
    }

    protected function siteEventDeleted(string $message): void
    {
        $this->dispatch('notify', title: 'Event Deleted', description: $message);
    }

    public function render(): View
    {
        $events = $this->events;

        return view('livewire.events.events-list', [
            'events' => $events,
            'participantCounts' => app(ParticipantCountService::class)->forConfigurations(
                $events->getCollection()->pluck('eventConfiguration.id')
            ),
        ])->layout('layouts.app', ['title' => 'Events']);
    }
}
