<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Aggregate;

use App\Livewire\Aggregate\Concerns\EditsHomeEntry;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Policies\HomeEntryPolicy;
use App\Services\AggregateEntryService;
use App\Services\EventContextService;
use App\Services\ParticipantCountService;
use App\Services\ScoreCache;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Validator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "My Field Day": a member's home entry in one place. Start logging, connect
 * Relay or upload a log, see the score and bonuses, download the Cabrillo
 * file and submission sheet, and copy what the ARRL entry form asks for.
 */
class HomeEntryPage extends Component
{
    use EditsHomeEntry;

    #[Locked]
    public ?int $entryId = null;

    public bool $editing = false;

    /**
     * The entry as already loaded while this request mounts the page (the
     * route's event or the newest of myEntries), so entry() doesn't query
     * for it again. Never kept between requests.
     */
    protected ?Event $mountedEntry = null;

    public function mount(?Event $event = null): void
    {
        $user = Auth::user();

        if ($event !== null) {
            abort_unless($event->isHomeEntry(), 404);
            abort_unless(app(HomeEntryPolicy::class)->use($user, $event), 403);
            $this->mountedEntry = $event;
        } else {
            $this->mountedEntry = $this->entryForContext();
        }

        $this->entryId = $this->mountedEntry?->id;

        if ($this->entry?->eventConfiguration !== null) {
            $this->fillFromEntry($this->entry->eventConfiguration);
        }
    }

    /**
     * The member's entry for the event picked in the sidebar: the entry
     * itself, or their entry under the picked club event. With nothing
     * picked, the default event's entry, else their newest. A picked event
     * they have no entry in shows the join options instead of another
     * event's entry.
     */
    private function entryForContext(): ?Event
    {
        $service = app(EventContextService::class);
        $context = $service->getContextEvent();

        if ($context?->isHomeEntry() && $context->eventConfiguration?->owner_user_id === Auth::id()) {
            $entry = $context;
        } else {
            $club = $context?->isHomeEntry() ? $context->clubEvent : $context;
            $entry = $service->homeEntryUnder($club);
        }

        if ($entry !== null || $service->hasPickedEvent()) {
            return $entry;
        }

        return $this->myEntries->first();
    }

    #[Computed]
    public function entry(): ?Event
    {
        if ($this->entryId === null) {
            return null;
        }

        $entry = $this->loadedEntry() ?? Event::query()->find($this->entryId);

        if ($entry === null) {
            return null;
        }

        $entry->loadMissing(['eventType', 'eventConfiguration.operatingClass', 'eventConfiguration.section', 'eventConfiguration.owner']);

        // The club's event is usually the running event the header has
        // already loaded.
        $active = app(EventContextService::class)->getActiveEvent();

        if (! $entry->relationLoaded('clubEvent') && $active !== null && $active->id === $entry->club_event_id) {
            $entry->setRelation('clubEvent', $active);
        }

        $entry->loadMissing('clubEvent.eventConfiguration');

        // Point the configuration back at the entry, so scoring and the bonus
        // card don't load the event and its type a second time.
        if ($entry->eventConfiguration !== null && ! $entry->eventConfiguration->relationLoaded('event')) {
            $entry->eventConfiguration->setRelation('event', $entry);
        }

        return $entry;
    }

    /**
     * The entry when this request already holds it: the one the page mounted
     * with, or the viewer's context event (a member's home entry is their
     * default), which the header shares.
     */
    private function loadedEntry(): ?Event
    {
        if ($this->mountedEntry?->id === $this->entryId) {
            $context = app(EventContextService::class)->getContextEvent();

            return $context?->id === $this->entryId ? $context : $this->mountedEntry;
        }

        return null;
    }

    /**
     * The signed-in member's home entries, the one still to come or running
     * first, then the most recent.
     *
     * @return Collection<int, Event>
     */
    #[Computed]
    public function myEntries(): Collection
    {
        return Event::query()
            ->whereNotNull('club_event_id')
            ->whereHas('eventConfiguration', fn ($query) => $query->where('owner_user_id', Auth::id()))
            ->with('eventConfiguration')
            ->orderByRaw('end_time < ?', [appNow()])
            ->orderByDesc('start_time')
            ->get();
    }

    /**
     * Club events the member could join from home and hasn't yet.
     *
     * @return Collection<int, Event>
     */
    #[Computed]
    public function joinableClubs(): Collection
    {
        return app(AggregateEntryService::class)->joinableClubsFor(Auth::user());
    }

    protected function clubEvent(): ?Event
    {
        return $this->entry?->clubEvent;
    }

    protected function editingConfiguration(): ?EventConfiguration
    {
        return $this->entry?->eventConfiguration;
    }

    /**
     * Whether callsign, class and transmitters are locked by logged contacts.
     */
    #[Computed]
    public function classLocked(): bool
    {
        return $this->hasContacts;
    }

    /**
     * Whether the entry has any contacts logged, dupes included.
     */
    #[Computed]
    public function hasContacts(): bool
    {
        return $this->entry?->eventConfiguration?->hasContacts() ?? false;
    }

    /**
     * Score and the details the ARRL entry form asks for. The score comes
     * from ScoreCache, shared with the Scoring page and the dashboard.
     *
     * @return array{final_score: int, power_multiplier: int, entry_class: string, section: string, participant_count: int}|array{}
     */
    #[Computed]
    public function summary(): array
    {
        $configuration = $this->entry?->eventConfiguration;

        if ($configuration === null) {
            return [];
        }

        $score = app(ScoreCache::class)->forConfiguration($configuration);

        return [
            'final_score' => $score->total(),
            'power_multiplier' => $score->powerMultiplier,
            'entry_class' => $configuration->transmitter_count.($configuration->operatingClass?->code ?? ''),
            'section' => $configuration->section?->code ?? '',
            'participant_count' => app(ParticipantCountService::class)->forConfiguration($configuration),
        ];
    }

    #[Computed]
    public function qsoCount(): int
    {
        return $this->entry?->eventConfiguration?->contacts()->where('is_duplicate', false)->count() ?? 0;
    }

    /**
     * Open the member's entry in the given part of the app.
     */
    public function open(string $where): void
    {
        $routes = [
            'logging' => 'logging.station-select',
            'relay' => 'relays.index',
            'import' => 'admin.import-adif',
            'scoring' => 'scoring.index',
            'logbook' => 'logbook.index',
        ];

        $entry = $this->authorizedEntry();

        if (! array_key_exists($where, $routes)) {
            return;
        }

        app(EventContextService::class)->setViewingEvent($entry->id);

        $this->redirectRoute($routes[$where], navigate: $where !== 'import');
    }

    public function startEditing(): void
    {
        $this->authorizedEntry();
        $this->fillFromEntry($this->entry->eventConfiguration);
        $this->editing = true;
    }

    public function cancelEditing(): void
    {
        $this->resetValidation();
        $this->editing = false;
    }

    public function save(): void
    {
        $entry = $this->authorizedEntry();
        $this->entryCallsign = mb_strtoupper(trim($this->entryCallsign));

        if ($this->classLocked) {
            $this->entryCallsign = $entry->eventConfiguration->callsign;
            $this->classCode = $entry->eventConfiguration->operatingClass?->code ?? $this->classCode;
            $this->transmitters = $entry->eventConfiguration->transmitter_count;
        }

        $this->withValidator(fn (Validator $validator) => $validator->after(fn (Validator $validator) => $this->validateEntryAgainstClub($validator)))
            ->validate($this->entryRules(), $this->entryMessages());

        app(AggregateEntryService::class)->updateEntry($entry, $this->entryValues());

        unset($this->entry, $this->summary);
        $this->editing = false;
        $this->dispatch('toast', title: 'Saved', description: 'Your entry is updated.', icon: 'phosphor-check-circle', css: 'alert-success');
    }

    /**
     * Withdraw from the club score. An entry with contacts is archived, not
     * deleted, so its log is kept.
     */
    public function leave(): void
    {
        $entry = $this->authorizedEntry();

        app(AggregateEntryService::class)->removeEntry($entry);
        app(EventContextService::class)->clearViewingEvent();

        $this->redirectRoute('home-entry.show', navigate: true);
    }

    private function authorizedEntry(): Event
    {
        $entry = $this->entry;

        abort_if($entry === null, 404);
        abort_unless(app(HomeEntryPolicy::class)->use(Auth::user(), $entry), 403);

        return $entry;
    }

    public function render(): View
    {
        return view('livewire.aggregate.home-entry-page')->layout('layouts.app', ['title' => 'My Field Day']);
    }
}
