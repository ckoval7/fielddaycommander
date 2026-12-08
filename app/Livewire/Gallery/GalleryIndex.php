<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Gallery;

use App\Models\EventConfiguration;
use App\Models\Image;
use App\Services\EventContextService;
use App\Support\StationMode;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

class GalleryIndex extends Component
{
    public bool $showEventSelector = false;

    public ?int $selectedEventId = null;

    /**
     * One album per club site: photos from every call at the site and from
     * members operating from home are counted under the site's main event.
     */
    #[Computed]
    public function events(): Collection
    {
        return EventConfiguration::query()
            ->whereHas('images')
            ->withCount('images')
            ->with('event')
            ->get()
            ->groupBy(fn (EventConfiguration $config): int => $config->galleryConfiguration()->id)
            ->map(function (Collection $configs): EventConfiguration {
                $album = $configs->first()->galleryConfiguration()->loadMissing('event');
                $album->setAttribute('images_count', $configs->sum('images_count'));
                $album->setRelation('images', Image::query()
                    ->whereIn('event_configuration_id', $configs->pluck('id'))
                    ->latest()
                    ->limit(1)
                    ->get());

                return $album;
            })
            ->filter(fn (EventConfiguration $album): bool => $album->event !== null)
            ->sortByDesc(fn (EventConfiguration $album) => $album->event->start_time)
            ->values();
    }

    #[Computed]
    public function activeEventConfiguration(): ?EventConfiguration
    {
        $activeEvent = app(EventContextService::class)->getContextEvent();

        return $activeEvent?->eventConfiguration?->galleryConfiguration();
    }

    /**
     * Albums a photo can go in: each club site's main event, not its other
     * calls or members' home entries, which share that album.
     */
    #[Computed]
    public function uploadableEvents(): Collection
    {
        return EventConfiguration::query()
            ->with('event')
            ->whereHas('event', fn ($q) => $q->whereNull('linked_event_id')->whereNull('club_event_id'))
            ->get()
            ->sortByDesc(fn ($ec) => $ec->event->start_time);
    }

    /**
     * Whether the current user may upload photos. Station-mode operators may not.
     */
    #[Computed]
    public function canUpload(): bool
    {
        return auth()->check() && ! StationMode::isActive();
    }

    public function uploadToEvent(): void
    {
        if ($this->selectedEventId && $this->canUpload) {
            $this->redirect(route('gallery.upload', $this->selectedEventId));
        }
    }

    public function render(): View
    {
        return view('livewire.gallery.gallery-index')
            ->layout('layouts.app', ['title' => 'Photo Gallery']);
    }
}
