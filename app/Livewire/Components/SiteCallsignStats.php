<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Components;

use App\Models\Contact;
use App\Models\Event;
use App\Support\StationMode;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Every callsign at a linked site as a tab with its own QSO count and score,
 * over a panel with the picked callsign's live stats, for the public page.
 * One grouped count query per refresh; scores are cached briefly so a page
 * left open on a Pi doesn't rescore on every poll.
 */
class SiteCallsignStats extends Component
{
    /**
     * Seconds a callsign's score is reused before it is worked out again.
     */
    private const int SCORE_CACHE_SECONDS = 30;

    #[Locked]
    public int $eventId;

    /**
     * The callsign the panel opens on; the tabs start here.
     */
    #[Locked]
    public ?int $defaultEventId = null;

    /**
     * The picked callsign, kept in the address bar so a reload or a shared
     * link opens the same tab. Empty means the default callsign. Picking a
     * tab never changes which event the visitor is looking at elsewhere.
     */
    #[Url(as: 'callsign', history: false, except: '')]
    public string $callsign = '';

    public function mount(int $eventId, ?int $defaultEventId = null): void
    {
        $this->eventId = $eventId;
        $this->defaultEventId = $defaultEventId ?? $eventId;
        $this->callsign = strtoupper(trim($this->callsign));
    }

    /**
     * A station-mode browser always shows its own station's call, so its
     * tabs don't switch.
     */
    public function canSwitch(): bool
    {
        return StationMode::currentDevice() === null;
    }

    /**
     * Show another callsign's stats in the panel, in place.
     */
    public function selectCallsign(string $callsign): void
    {
        if (! $this->canSwitch()) {
            return;
        }

        $callsign = strtoupper(trim($callsign));
        $picked = collect($this->callsigns())->firstWhere('callsign', $callsign);

        if ($picked === null) {
            return;
        }

        $this->callsign = $picked['event_id'] === $this->defaultEventId ? '' : $callsign;
    }

    /**
     * The event whose stats the panel shows.
     *
     * @param  list<array{event_id: int, callsign: string, qsos: int, score: int}>  $callsigns
     */
    public function selectedEventId(array $callsigns): int
    {
        if ($this->callsign !== '' && $this->canSwitch()) {
            $picked = collect($callsigns)->firstWhere('callsign', $this->callsign);

            if ($picked !== null) {
                return $picked['event_id'];
            }
        }

        return $this->defaultEventId ?? $this->eventId;
    }

    /**
     * @return list<array{event_id: int, callsign: string, qsos: int, score: int}>
     */
    public function callsigns(): array
    {
        $event = Event::find($this->eventId);

        if ($event === null) {
            return [];
        }

        $siblings = $event->siblingEvents()
            ->filter(fn (Event $sibling): bool => filled($sibling->eventConfiguration?->callsign));

        if ($siblings->count() < 2) {
            return [];
        }

        $qsoCounts = Contact::query()
            ->whereIn('event_configuration_id', $siblings->map(fn (Event $sibling): int => $sibling->eventConfiguration->id))
            ->notDuplicate()
            ->selectRaw('event_configuration_id, count(*) as qsos')
            ->groupBy('event_configuration_id')
            ->pluck('qsos', 'event_configuration_id');

        return $siblings->map(function (Event $sibling) use ($qsoCounts): array {
            $configuration = $sibling->eventConfiguration;

            return [
                'event_id' => $sibling->id,
                'callsign' => $configuration->callsign,
                'qsos' => (int) ($qsoCounts[$configuration->id] ?? 0),
                'score' => (int) Cache::remember(
                    "public:site-callsign-score:{$configuration->id}",
                    now()->addSeconds(self::SCORE_CACHE_SECONDS),
                    fn (): int => $configuration->calculateFinalScore(),
                ),
            ];
        })->values()->all();
    }

    public function render(): View
    {
        $callsigns = $this->callsigns();
        $selectedEventId = $this->selectedEventId($callsigns);

        return view('livewire.components.site-callsign-stats', [
            'callsigns' => $callsigns,
            'canSwitch' => $this->canSwitch(),
            'selectedEventId' => $selectedEventId,
            'selectedCallsign' => collect($callsigns)->firstWhere('event_id', $selectedEventId)['callsign'] ?? null,
        ]);
    }
}
