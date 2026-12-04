<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Components;

use App\Models\Contact;
use App\Models\Event;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Every callsign at a linked site with its own QSO count and score, for the
 * public page. One grouped count query per refresh; scores are cached
 * briefly so a page left open on a Pi doesn't rescore on every poll.
 */
class SiteCallsignStats extends Component
{
    /**
     * Seconds a callsign's score is reused before it is worked out again.
     */
    private const int SCORE_CACHE_SECONDS = 30;

    #[Locked]
    public int $eventId;

    public function mount(int $eventId): void
    {
        $this->eventId = $eventId;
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
        return view('livewire.components.site-callsign-stats', [
            'callsigns' => $this->callsigns(),
        ]);
    }
}
