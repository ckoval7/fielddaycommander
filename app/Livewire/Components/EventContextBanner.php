<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Components;

use App\Models\Event;
use App\Models\OperatingSession;
use App\Models\Setting;
use App\Services\EventContextService;
use App\Support\StationMode;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Mary\Traits\Toast;

class EventContextBanner extends Component
{
    use Toast;

    public function returnToActive(): void
    {
        $service = app(EventContextService::class);
        $service->clearViewingEvent();

        $this->redirect(request()->header('Referer', '/'), navigate: true);
    }

    /**
     * Work the member's own home entry.
     */
    public function switchToHome(): void
    {
        $modes = $this->homeAndSite();

        if ($modes !== null) {
            if ($this->blockedByOpenSession($modes['home'])) {
                return;
            }

            app(EventContextService::class)->setViewingEvent($modes['home']->id);
        }

        $this->redirect(request()->header('Referer', '/'), navigate: true);
    }

    /**
     * Work the club site's main call instead of the member's home entry.
     */
    public function switchToSite(): void
    {
        $modes = $this->homeAndSite();

        if ($modes !== null) {
            if ($this->blockedByOpenSession($modes['site'])) {
                return;
            }

            app(EventContextService::class)->setViewingEvent($modes['site']->id);
        }

        $this->redirect(request()->header('Referer', '/'), navigate: true);
    }

    /**
     * Opening the logging page follows the open session back to its own
     * call, so switching while one is open would quietly undo itself. Say
     * so instead, and leave the browser where it is.
     */
    private function blockedByOpenSession(Event $target): bool
    {
        $session = OperatingSession::query()
            ->active()
            ->where('operator_user_id', auth()->id())
            ->whereNull('external_source')
            ->with('station.eventConfiguration')
            ->first();

        $configuration = $session?->station?->eventConfiguration;

        if ($configuration === null || $configuration->event_id === $target->id) {
            return false;
        }

        $this->warning(
            "You're still logging as {$configuration->callsign}.",
            "End your session at {$session->station->name} to switch.",
            icon: 'phosphor-warning',
            timeout: 8000,
        );

        return true;
    }

    /**
     * For a member with a home entry under the running club event: their
     * home entry, the club site's main event, and which one this browser
     * is working. Null for everyone else.
     *
     * @return array{home: Event, site: Event, mode: 'home'|'site'}|null
     */
    private function homeAndSite(): ?array
    {
        if (StationMode::isActive()) {
            return null;
        }

        $service = app(EventContextService::class);
        $context = $service->getContextEvent();

        if ($context === null || $service->isViewingPastEvent()) {
            return null;
        }

        if ($context->isHomeEntry()) {
            $site = $context->clubEvent?->siteEvent();

            return $site !== null && $context->eventConfiguration?->isOwnedBy(auth()->user())
                ? ['home' => $context, 'site' => $site, 'mode' => 'home']
                : null;
        }

        $home = $service->homeEntryAwayFrom();

        return $home !== null ? ['home' => $home, 'site' => $context->siteEvent(), 'mode' => 'site'] : null;
    }

    public function render(): View
    {
        $service = app(EventContextService::class);
        $contextEvent = $service->getContextEvent();
        $activeEvent = $service->getActiveEvent();
        $isViewingPast = $service->isViewingPastEvent();
        $gracePeriodStatus = $contextEvent ? $service->getGracePeriodStatus($contextEvent) : null;

        // Calculate grace days remaining if in grace period
        $graceDaysRemaining = null;
        if ($gracePeriodStatus === 'grace' && $contextEvent?->end_time) {
            $graceDays = (int) Setting::get('post_event_grace_period_days', 30);
            $graceEnd = $contextEvent->end_time->copy()->addDays($graceDays);
            $graceDaysRemaining = (int) appNow()->diffInDays($graceEnd, false);
        }

        return view('livewire.components.event-context-banner', [
            'contextEvent' => $contextEvent,
            'activeEvent' => $activeEvent,
            'isViewingPast' => $isViewingPast,
            'gracePeriodStatus' => $gracePeriodStatus,
            'graceDaysRemaining' => $graceDaysRemaining,
            'homeAndSite' => $this->homeAndSite(),
        ]);
    }
}
