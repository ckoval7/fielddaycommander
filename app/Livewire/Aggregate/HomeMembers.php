<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Aggregate;

use App\Enums\ClubMemberStatus;
use App\Models\Event;
use App\Services\AggregateEntryService;
use App\Services\ClubAggregateService;
use App\Support\QrCode;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Managers' page for members operating from home under a club event: turn
 * home entries on, share the join link, approve or remove members and see
 * the club aggregate total.
 */
class HomeMembers extends Component
{
    #[Locked]
    public int $eventId;

    public bool $enabled = false;

    public bool $requiresApproval = false;

    public function mount(Event $event): void
    {
        abort_if($event->isHomeEntry(), 404);

        $club = $event->siteEvent();
        $this->eventId = $club->id;
        $this->enabled = (bool) $club->aggregate_enabled;
        $this->requiresApproval = (bool) $club->aggregate_requires_approval;
    }

    #[Computed]
    public function club(): Event
    {
        return Event::with(['eventConfiguration', 'eventType'])->findOrFail($this->eventId);
    }

    /**
     * Why the event can't take home entries, or null when it can.
     */
    #[Computed]
    public function blocker(): ?string
    {
        $club = $this->club;

        return match (true) {
            $club->eventType?->code !== 'FD' => 'Club aggregate scoring is available for ARRL Field Day only.',
            blank($club->eventConfiguration?->club_name) => 'Set Club Name on the event form first. Members will use that exact name on their ARRL entries.',
            default => null,
        };
    }

    /**
     * @return Collection<int, Event>
     */
    #[Computed]
    public function members(): Collection
    {
        return $this->club->homeEntries()
            ->with(['eventConfiguration.owner', 'eventConfiguration.operatingClass', 'eventConfiguration.section'])
            ->withCount(['contacts as qso_count' => fn ($query) => $query->where('is_duplicate', false)])
            ->get()
            ->sortBy(fn (Event $entry): string => ($entry->eventConfiguration?->club_status === ClubMemberStatus::Pending ? '0' : '1').$entry->eventConfiguration?->callsign)
            ->values();
    }

    /**
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function aggregate(): ?array
    {
        return app(ClubAggregateService::class)->forClub($this->club);
    }

    public function joinUrl(): ?string
    {
        $token = $this->club->aggregate_join_token;

        return $token === null ? null : route('home-entry.join', $token);
    }

    public function joinQrSvg(): ?string
    {
        $url = $this->joinUrl();

        return $url === null ? null : QrCode::svg($url);
    }

    public function saveSettings(): void
    {
        $this->authorize('manage-home-entries');

        if ($this->enabled && $this->blocker !== null) {
            $this->enabled = false;
            $this->addError('enabled', $this->blocker);

            return;
        }

        app(AggregateEntryService::class)->configure($this->club, $this->enabled, $this->requiresApproval);
        ClubAggregateService::forget($this->eventId);
        unset($this->club, $this->aggregate);

        $this->dispatch('toast', title: 'Settings saved', description: $this->enabled ? 'Share the join link or QR code with members.' : 'The join link is closed.', icon: 'phosphor-check-circle', css: 'alert-success');
    }

    public function newLink(): void
    {
        $this->authorize('manage-home-entries');

        app(AggregateEntryService::class)->rotateJoinToken($this->club);
        unset($this->club);

        $this->dispatch('toast', title: 'Join link replaced', description: 'The old join link no longer works.', icon: 'phosphor-check-circle', css: 'alert-success');
    }

    public function setStatus(int $entryId, string $status): void
    {
        $this->authorize('manage-home-entries');

        $entry = $this->club->homeEntries()->with('eventConfiguration')->findOrFail($entryId);
        $newStatus = ClubMemberStatus::from($status);

        app(AggregateEntryService::class)->setStatus($entry, $newStatus);
        unset($this->members, $this->aggregate);
    }

    public function render(): View
    {
        return view('livewire.aggregate.home-members')->layout('layouts.app', ['title' => 'Members operating from home']);
    }
}
