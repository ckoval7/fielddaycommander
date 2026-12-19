<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Components;

use App\Models\Event;
use App\Models\Setting;
use App\Services\EventContextService;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class EventCountdown extends Component
{
    public ?Event $event = null;

    public string $state = '';

    public int $pollingInterval = 60;

    public array $countdown = [];

    public string $timezoneLabel = '';

    public string $timezone = 'UTC';

    public ?int $targetTimestamp = null;

    /** Server time in milliseconds when this state was computed, to anchor the client clock. */
    public int $serverTimeMs = 0;

    public string $label = '';

    public string $badgeClass = '';

    public string $textClass = '';

    public function mount(): void
    {
        $this->updateComponent();
    }

    public function updateComponent(): void
    {
        $this->event = $this->getRelevantEvent();

        if (! $this->event) {
            return;
        }

        $this->state = $this->determineState();
        $this->calculateCountdown();
        $this->updateTimezone();
        $this->determinePollingInterval();
        $this->setStateStyles();
    }

    /**
     * Deliberately ignores a browsed past event: the header countdown always
     * points at the real current or next event, so a screen left on the
     * dashboard never counts toward an event that's long over. The exceptions
     * are a linked event running alongside the active one at the same site,
     * and an upcoming or grace-period event picked while nothing is running.
     */
    protected function getRelevantEvent(): ?Event
    {
        // Priority 1: Active event (currently in date range). While linked
        // events at one site run together, show the call this browser is
        // working; otherwise the site's primary.
        $service = app(EventContextService::class);
        // The shared instance memoizes its first contact time, and the
        // countdown's 24-hour end must follow a contact just logged, so drop
        // that memo. The layout renders several countdowns, so the relations
        // operatingEndsAt() and the display read are loaded once and shared.
        $activeEvent = $service->getActiveEvent()
            ?->loadMissing(['eventType', 'eventConfiguration.operatingClass', 'linkedEvents'])
            ->forgetMemoizedFirstContactAt();

        if ($activeEvent) {
            $contextEvent = $service->getContextEvent();

            return $contextEvent !== null
                && $contextEvent->id !== $activeEvent->id
                && $contextEvent->status === 'active'
                && $contextEvent->isSiblingOf($activeEvent)
                ? $contextEvent
                : $activeEvent;
        }

        // Priority 2: an upcoming or grace-period event picked in the sidebar,
        // so the header shows the event the rest of the app is showing.
        if ($service->hasPickedEvent()) {
            $picked = $service->getContextEvent();

            if ($picked !== null && $service->getGracePeriodStatus($picked) !== 'archived') {
                return $picked;
            }
        }

        // Priority 3: Compare recently completed vs upcoming events
        return $this->resolveNearestEvent();
    }

    /**
     * Resolve the nearest relevant event when no active event exists.
     *
     * Prefers upcoming events within 4 weeks over recently completed,
     * then completed within 4 weeks, then any upcoming.
     */
    protected function resolveNearestEvent(): ?Event
    {
        $completed = Event::completed()->orderBy('end_time', 'desc')->first();
        $completedWithin4Weeks = $completed && abs(appNow()->diffInDays($completed->end_time, false)) <= 28;

        $upcoming = Event::upcoming()->orderBy('start_time')->first();
        $upcomingWithin4Weeks = $upcoming && abs(appNow()->diffInDays($upcoming->start_time, false)) < 28;

        if ($completedWithin4Weeks && $upcomingWithin4Weeks) {
            return $upcoming;
        }

        return $completedWithin4Weeks ? $completed : $upcoming;
    }

    protected function determineState(): string
    {
        if (! $this->event) {
            return '';
        }

        $now = appNow();

        // Counted to the operating end, which comes before end_time when a
        // Field Day station's 24 hours from its first contact run out first.
        $endsAt = $this->event->operatingEndsAt();

        return match (true) {
            $this->event->start_time <= $now && $endsAt >= $now => 'active',
            $this->event->setup_allowed_from && $this->event->setup_allowed_from <= $now && $this->event->start_time > $now => 'setup',
            $this->event->start_time > $now => 'upcoming',
            $endsAt < $now => 'ended',
            default => '',
        };
    }

    protected function calculateCountdown(): void
    {
        if (! $this->event) {
            $this->countdown = [];

            return;
        }

        $targetTime = match ($this->state) {
            'upcoming', 'setup' => $this->event->start_time,
            'active', 'ended' => $this->event->operatingEndsAt(),
            default => null,
        };

        if (! $targetTime) {
            $this->countdown = [];

            return;
        }

        $now = appNow();
        $diff = $this->state === 'ended'
            ? $now->diff($targetTime)
            : $targetTime->diff($now);

        $this->countdown = [
            'days' => $diff->days,
            'hours' => $diff->h,
            'minutes' => $diff->i,
            'seconds' => $diff->s,
        ];

        $this->targetTimestamp = $targetTime ? (int) $targetTime->timestamp : null;
    }

    protected function updateTimezone(): void
    {
        // Use user's preferred timezone if authenticated, otherwise use system timezone
        $timezone = auth()->check() && auth()->user()->preferred_timezone
            ? auth()->user()->preferred_timezone
            : Setting::get('timezone', config('app.timezone'));

        $now = appNow();

        // Get timezone abbreviation (e.g., EST, EDT, PST, PDT)
        $this->timezoneLabel = $now->timezone($timezone)->format('T');
        $this->timezone = $timezone;
        $this->serverTimeMs = (int) $now->getTimestampMs();
    }

    protected function determinePollingInterval(): void
    {
        // Slow poll for event state sync; clocks and countdown tick client-side via Alpine
        $this->pollingInterval = 30;
    }

    protected function setStateStyles(): void
    {
        match ($this->state) {
            'setup' => [
                $this->label = 'Setup Open · Starts in',
                $this->badgeClass = 'badge-warning',
                $this->textClass = 'text-warning',
            ],
            'upcoming' => [
                $this->label = 'Starts in',
                $this->badgeClass = 'badge-info',
                $this->textClass = 'text-info',
            ],
            'active' => [
                $this->label = 'Ends in',
                $this->badgeClass = 'badge-success',
                $this->textClass = 'text-success',
            ],
            'ended' => [
                $this->label = 'Ended',
                $this->badgeClass = 'badge-neutral',
                $this->textClass = 'text-neutral',
            ],
            default => [
                $this->label = '',
                $this->badgeClass = '',
                $this->textClass = '',
            ],
        };
    }

    public function getFormattedCountdownProperty(): string
    {
        if (empty($this->countdown)) {
            return '';
        }

        ['days' => $days, 'hours' => $hours, 'minutes' => $minutes, 'seconds' => $seconds] = $this->countdown;

        return match (true) {
            $days > 0 => "{$days}d {$hours}h {$minutes}m",
            $hours > 0 => "{$hours}h {$minutes}m",
            default => "{$minutes}m {$seconds}s",
        };
    }

    /**
     * Lazy-load placeholder: the same markup, rendered statically from the
     * current state, so the header keeps its height while the component loads
     * instead of growing under the page once it arrives.
     *
     * @param  array<string, mixed>  $params
     */
    public function placeholder(array $params = []): View
    {
        $this->updateComponent();

        return view('livewire.components.event-countdown-placeholder', [
            'event' => $this->event,
            'state' => $this->state,
            'label' => $this->label,
            'badgeClass' => $this->badgeClass,
            'textClass' => $this->textClass,
            'timezone' => $this->timezone,
            'timezoneLabel' => $this->timezoneLabel,
            'formattedCountdown' => $this->formattedCountdown,
        ]);
    }

    public function render(): View
    {
        return view('livewire.components.event-countdown');
    }
}
