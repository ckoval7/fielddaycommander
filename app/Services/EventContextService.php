<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Setting;
use App\Policies\HomeEntryPolicy;
use App\Support\StationMode;
use Carbon\Carbon;

/**
 * Session-aware event context service.
 *
 * Wraps the existing date-based active event logic with session override
 * support, allowing users to browse past events while preserving the
 * ability to query the real active event.
 *
 * Registered as a singleton in the service container. The old
 * ActiveEventService class is aliased to this for backward compatibility.
 */
class EventContextService extends ActiveEventService
{
    /** Session key for the viewing-event override. */
    protected const SESSION_KEY = 'viewing_event_id';

    /** Cached context event instance (session override or active fallback). */
    protected ?Event $contextEvent = null;

    /** Whether the context event has been loaded. */
    protected bool $contextLoaded = false;

    /** Whether the context event came from a pick (session or station mode), not the default. */
    protected bool $contextPicked = false;

    /**
     * Pinned event id per station-mode device, so it is looked up once per request.
     *
     * @var array<int, int|null>
     */
    protected array $stationModeEventIds = [];

    /**
     * The signed-in user's home entry per club event id, looked up once per request.
     *
     * @var array<int, Event|null>
     */
    protected array $homeEntries = [];

    /**
     * Get the context event — session override, or active event fallback.
     *
     * If a session override is set, this returns that event (even if it is
     * in the past). Otherwise, falls back to the date-based active event.
     */
    public function getContextEvent(): ?Event
    {
        if (! $this->contextLoaded) {
            $overrideId = $this->stationModeEventId() ?? session($this::SESSION_KEY);

            $override = $overrideId !== null
                ? Event::where('id', $overrideId)->with('eventConfiguration')->first()
                : null;

            // A member's home entry is only ever the context for its owner
            // (and event managers); anyone else falls back to the default.
            if ($override !== null && ! $this->mayUse($override)) {
                $override = null;
                $overrideId = null;
            }

            $this->contextPicked = $overrideId !== null;

            if ($overrideId !== null) {
                $this->contextEvent = $override;
            } else {
                $this->contextEvent = $this->defaultEventForUser();
            }

            $this->contextLoaded = true;
        }

        return $this->contextEvent;
    }

    /**
     * Whether the context event was picked (in the event picker, or by a
     * station-mode device) rather than falling back to the default.
     */
    public function hasPickedEvent(): bool
    {
        $this->getContextEvent();

        return $this->contextPicked;
    }

    /**
     * The event this browser works when nothing else was picked: the running
     * (or just ended, or next) event, or the signed-in member's home entry
     * under it, so a member operating from home lands on their own log.
     */
    protected function defaultEventForUser(): ?Event
    {
        $default = $this->getActiveEvent()
            ?? $this->getGracePeriodEvent()
            ?? $this->getNearestUpcomingEvent();

        return $this->homeEntryUnder($default) ?? $default;
    }

    /**
     * The signed-in user's home entry under the given club event, if any.
     * Never in station mode: a shared station computer works the site.
     */
    public function homeEntryUnder(?Event $club): ?Event
    {
        $userId = auth()->id();

        if ($club === null || $userId === null || $club->isHomeEntry() || StationMode::isActive()) {
            return null;
        }

        if (! array_key_exists($club->id, $this->homeEntries)) {
            $site = $club->siteEvent();

            // The entry's club event is the site event in hand, so pages that
            // show the club don't load it again.
            $this->homeEntries[$club->id] = Event::query()
                ->where('club_event_id', $site->id)
                ->whereHas('eventConfiguration', fn ($query) => $query->where('owner_user_id', $userId))
                ->with('eventConfiguration')
                ->first()
                ?->setRelation('clubEvent', $site);
        }

        return $this->homeEntries[$club->id];
    }

    /**
     * The signed-in member's home entry when the browser is working a club
     * site call instead: the member operates from home but has switched to
     * the site, so screens can say so and offer the way back.
     */
    public function homeEntryAwayFrom(): ?Event
    {
        $context = $this->getContextEvent();

        if ($context === null || $context->isHomeEntry()) {
            return null;
        }

        return $this->homeEntryUnder($context);
    }

    /**
     * Whether the signed-in user may work in the event (see HomeEntryPolicy).
     */
    protected function mayUse(Event $event): bool
    {
        if (! $event->isHomeEntry()) {
            return true;
        }

        $user = auth()->user();

        return $user !== null && app(HomeEntryPolicy::class)->use($user, $event);
    }

    /**
     * The event of the station a station-mode browser is enrolled to, when it
     * runs alongside the active event at the same site. A shared station
     * computer always works its own station's call, whatever was last picked.
     */
    protected function stationModeEventId(): ?int
    {
        if (! app()->bound('session')) {
            return null;
        }

        // Only a station-mode session pins the event. Someone signed in
        // normally on an enrolled computer can still switch calls and browse.
        $device = StationMode::currentDevice();

        if ($device === null) {
            return null;
        }

        if (! array_key_exists($device->id, $this->stationModeEventIds)) {
            $this->stationModeEventIds[$device->id] = $this->siblingEventIdForStation($device->station?->event_configuration_id);
        }

        return $this->stationModeEventIds[$device->id];
    }

    /**
     * The event of the given configuration when it is the active event or
     * runs alongside it at the same site, or null.
     */
    private function siblingEventIdForStation(?int $eventConfigurationId): ?int
    {
        $active = $this->getActiveEvent();
        $event = $eventConfigurationId !== null
            ? EventConfiguration::query()->with('event')->find($eventConfigurationId)?->event
            : null;

        if ($event === null || $active === null) {
            return null;
        }

        return $event->id === $active->id || $event->isSiblingOf($active) ? $event->id : null;
    }

    /**
     * Keep this browser on a station's event after it leaves station mode,
     * when that event runs alongside the active event at the same site.
     * Otherwise the browser would fall back to the site's primary event.
     */
    public function followStationEvent(?int $eventConfigurationId): void
    {
        $eventId = $this->siblingEventIdForStation($eventConfigurationId);

        if ($eventId !== null && $eventId !== $this->getActiveEvent()?->id) {
            $this->setViewingEvent($eventId);
        }
    }

    /**
     * Switch this browser to the given event when it is running alongside the
     * context event at the same site, so the header matches where contacts go.
     */
    public function followEvent(?Event $event): void
    {
        $context = $this->getContextEvent();

        if ($event === null || $context === null || $context->id === $event->id) {
            return;
        }

        // A member's home entry and the calls at its club site run together.
        $anchor = $context->isHomeEntry() ? ($context->clubEvent ?? $context) : $context;
        $related = $event->isSiblingOf($anchor)
            || ($event->isHomeEntry() && $event->id === $this->homeEntryUnder($anchor)?->id);

        if ($event->status === 'active' && $related) {
            $this->setViewingEvent($event->id);
        }
    }

    /**
     * Get the nearest upcoming event (earliest future start_time).
     */
    protected function getNearestUpcomingEvent(): ?Event
    {
        return Event::upcoming()
            ->orderBy('start_time')
            ->with('eventConfiguration')
            ->first();
    }

    /**
     * Get the most recently completed event still within its grace period.
     */
    protected function getGracePeriodEvent(): ?Event
    {
        $graceDays = (int) Setting::get('post_event_grace_period_days', 30);

        return Event::completed()
            ->where('end_time', '>=', appNow()->subDays($graceDays))
            ->orderByDesc('end_time')
            ->with('eventConfiguration')
            ->first();
    }

    /**
     * Get the event configuration from the context event.
     *
     * Overrides the parent to use the context event rather than just
     * the active event.
     */
    public function getEventConfiguration(): ?EventConfiguration
    {
        return $this->getContextEvent()?->eventConfiguration;
    }

    /**
     * Get the context event ID, or 'no-event' for cache keys.
     */
    public function getContextEventId(): int|string
    {
        return $this->getContextEvent()?->id ?? 'no-event';
    }

    /**
     * Check if there is a context event available.
     */
    public function hasContextEvent(): bool
    {
        return $this->getContextEvent() !== null;
    }

    /**
     * Whether the user is viewing a past (non-active) event via session override.
     *
     * Returns true only when a session override is set AND it differs from
     * the currently active event. Another event at the default event's site
     * (a linked event running, or ending, alongside it) is not past either.
     */
    public function isViewingPastEvent(): bool
    {
        $overrideId = $this->stationModeEventId() ?? session($this::SESSION_KEY);

        $active = $overrideId !== null ? $this->getActiveEvent() : null;

        if ($overrideId === null || (int) $overrideId === $active?->id) {
            return false;
        }

        $default = $active ?? $this->getGracePeriodEvent() ?? $this->getNearestUpcomingEvent();
        $context = $default !== null ? $this->getContextEvent() : null;

        // A member's home entry and its club event run together.
        if ($context !== null && $default !== null
            && ($context->club_event_id === $default->siteEvent()->id || $context->id === $this->homeEntryUnder($default)?->id)) {
            return false;
        }

        if ($default === null || ! $context?->isSiblingOf($default)) {
            return true;
        }

        // A call that has ended while another at its site is still on the air
        // is a past event; while every call has ended, siblings are equals.
        return $context->status === 'completed' && $default->status !== 'completed';
    }

    /**
     * Set the viewing event override in the session.
     *
     * Stores the event ID and clears the context cache so the next
     * call to getContextEvent() will pick up the new override.
     */
    public function setViewingEvent(int $eventId): void
    {
        session([$this::SESSION_KEY => $eventId]);
        $this->clearContextCache();
    }

    /**
     * Clear the viewing event override from the session.
     *
     * Reverts to the date-based active event.
     */
    public function clearViewingEvent(): void
    {
        session()->forget($this::SESSION_KEY);
        $this->clearContextCache();
    }

    /**
     * Determine the grace period status for an event.
     *
     * Status tiers:
     *   - 'active'   — currently within start_time / end_time
     *   - 'grace'    — ended less than X days ago (configurable)
     *   - 'archived' — ended more than X days ago
     *   - 'upcoming' — start_time is in the future
     *
     * Uses appNow() for all time comparisons (dev mode time travel).
     *
     * @param  Event|null  $event  The event to check (defaults to context event)
     */
    public function getGracePeriodStatus(?Event $event = null): string
    {
        $event ??= $this->getContextEvent();

        if ($event === null) {
            return 'archived';
        }

        $now = appNow();

        return match (true) {
            $event->setup_allowed_from && $event->start_time && $event->setup_allowed_from->lte($now) && $event->start_time->gt($now) => 'setup',
            $event->start_time && $event->start_time->gt($now) => 'upcoming',
            $event->start_time && $event->end_time && $event->start_time->lte($now) && $event->end_time->gte($now) => 'active',
            $event->end_time && $event->end_time->lt($now) => $this->resolvePostEventStatus($event, $now),
            default => 'archived',
        };
    }

    /**
     * Determine whether a completed event is in grace period or archived.
     */
    protected function resolvePostEventStatus(Event $event, Carbon $now): string
    {
        $graceDays = (int) Setting::get('post_event_grace_period_days', 30);

        return $now->lte($event->end_time->copy()->addDays($graceDays)) ? 'grace' : 'archived';
    }

    /**
     * Clear both the context cache and the parent active-event cache.
     */
    public function clearCache(): void
    {
        parent::clearCache();
        $this->clearContextCache();
    }

    /**
     * Clear only the context-event cache (not the active-event cache).
     */
    public function clearContextCache(): void
    {
        $this->contextEvent = null;
        $this->contextLoaded = false;
        $this->contextPicked = false;
        $this->homeEntries = [];
    }
}
