<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Observers;

use App\Enums\NotificationCategory;
use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\OperatingSession;
use App\Models\User;
use App\Scoring\DomainEvents\QsoLogged;
use App\Scoring\Exceptions\UnknownRuleSet;
use App\Services\NotificationService;
use App\Services\ScoreCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ContactObserver
{
    public function __construct(protected NotificationService $notificationService) {}

    /**
     * Store zero points on a contact its rulebook gives no credit.
     *
     * Every ingest path prices a contact by mode before it is saved; this is the
     * one place that sees the finished contact (sub-mode, satellite flag, band),
     * so a WFD 2027 FT8 or satellite contact is zeroed here whichever way it
     * arrived. Anything summing `contacts.points` then agrees with the score.
     *
     * A contact made above the operating class's power limit is logged too,
     * but scores 0 points.
     */
    public function saving(Contact $contact): void
    {
        $this->recordStationPowerSource($contact);

        if ($contact->is_duplicate || (int) $contact->points === 0 || $contact->event_configuration_id === null) {
            return;
        }

        $config = $contact->relationLoaded('eventConfiguration')
            ? $contact->eventConfiguration
            : EventConfiguration::query()->find($contact->event_configuration_id);

        if ($config?->exceedsPowerCap($contact)) {
            $contact->points = 0;

            return;
        }

        try {
            if ($config?->contactNoCreditReason($contact) !== null) {
                $contact->points = 0;
            }
        } catch (UnknownRuleSet) {
            // No rulebook to judge by: leave the points as priced.
        }
    }

    /**
     * Copy the station's power source onto a new contact, so the source in
     * use when it was made still counts after the station is switched.
     */
    protected function recordStationPowerSource(Contact $contact): void
    {
        if ($contact->exists || $contact->power_source !== null || $contact->operating_session_id === null) {
            return;
        }

        $source = DB::table('operating_sessions')
            ->join('stations', 'stations.id', '=', 'operating_sessions.station_id')
            ->where('operating_sessions.id', $contact->operating_session_id)
            ->value('stations.power_source');

        if ($source !== null) {
            $contact->power_source = $source;
        }
    }

    /**
     * Handle the Contact "created" event.
     *
     * Notifications go out once the surrounding transaction (the event lock
     * held while a contact is dupe-checked and inserted) commits, so the lock
     * is not held while they are sent and a rolled-back contact sends none.
     */
    public function created(Contact $contact): void
    {
        DB::afterCommit(function () use ($contact): void {
            try {
                $this->checkNewSection($contact);
                $this->checkQsoMilestone($contact);
            } catch (\Exception $e) {
                Log::error('Failed to process contact notifications', [
                    'contact_id' => $contact->id,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    /**
     * QsoLogged dispatches after commit, so bonuses reconcile once the event
     * lock is released.
     */
    public function saved(Contact $contact): void
    {
        if ($contact->wasRecentlyCreated || $contact->wasChanged(['qso_time', 'event_configuration_id', 'deleted_at'])) {
            $this->forgetFirstContactAt($contact);
        }

        $this->forgetScore($contact);

        event(new QsoLogged($contact, $contact->event_configuration_id));
    }

    public function deleted(Contact $contact): void
    {
        $this->forgetFirstContactAt($contact);
        $this->forgetScore($contact);

        event(new QsoLogged($contact, $contact->event_configuration_id));
    }

    /**
     * Clear the cached score for the contact's configuration and, when it
     * moved, the one it left.
     */
    protected function forgetScore(Contact $contact): void
    {
        $previousId = $contact->getPrevious()['event_configuration_id'] ?? null;

        ScoreCache::forget(
            $contact->event_configuration_id,
            $contact->relationLoaded('eventConfiguration') ? $contact->eventConfiguration?->event_id : null,
        );

        if ($previousId !== null && (int) $previousId !== (int) $contact->event_configuration_id) {
            ScoreCache::forget((int) $previousId);
        }
    }

    /**
     * Clear the cached first-contact time behind a Field Day station's
     * 24-hour operating period (Event::operatingEndsAt), for the contact's
     * configuration and, when it moved, the one it left.
     *
     * Cleared again once the transaction commits, so a reader that cached
     * the old value before the commit doesn't keep it.
     */
    protected function forgetFirstContactAt(Contact $contact): void
    {
        $configurationIds = array_unique(array_filter([
            $contact->event_configuration_id,
            $contact->getPrevious()['event_configuration_id'] ?? null,
        ]));

        $forget = function () use ($configurationIds): void {
            foreach ($configurationIds as $configurationId) {
                Event::forgetFirstContactAt((int) $configurationId);
            }
        };

        $forget();
        DB::afterCommit($forget);
    }

    /**
     * Check if this contact's section is new for the event.
     */
    protected function checkNewSection(Contact $contact): void
    {
        if (! $contact->section_id) {
            return;
        }

        $eventConfigId = $contact->event_configuration_id;

        $previouslySeen = Contact::where('event_configuration_id', $eventConfigId)
            ->where('section_id', $contact->section_id)
            ->where('id', '!=', $contact->id)
            ->exists();

        if ($previouslySeen) {
            return;
        }

        $section = $contact->section;
        $sectionName = $section?->code ?? 'Unknown';
        $band = $contact->band?->name ?? '';
        $mode = $contact->mode?->name ?? '';
        $opCall = $contact->operatingSession?->operator?->call_sign ?? 'Unknown';
        $siteCallsign = $this->callsignForMessage($contact);
        $forCallsign = $siteCallsign ? " for {$siteCallsign}" : '';

        $this->notifyAbout(
            $contact,
            category: NotificationCategory::NewSection,
            title: 'New Section Worked!',
            message: "{$opCall} worked {$sectionName} on {$band} {$mode}{$forCallsign}",
            url: '/logbook',
            groupKey: "new_section_event_{$eventConfigId}",
            eventId: $contact->eventConfiguration?->event_id,
        );
    }

    /**
     * Check if the total QSO count has reached a milestone (every 50).
     */
    protected function checkQsoMilestone(Contact $contact): void
    {
        $eventConfigId = $contact->event_configuration_id;

        $totalQsos = Contact::where('event_configuration_id', $eventConfigId)
            ->where('is_duplicate', false)
            ->count();

        if ($totalQsos > 0 && $totalQsos % 50 === 0) {
            $siteCallsign = $this->callsignForMessage($contact);

            $this->notifyAbout(
                $contact,
                category: NotificationCategory::QsoMilestone,
                title: 'QSO Milestone!',
                message: "Congratulations! {$totalQsos} QSOs logged for ".($siteCallsign ?? 'this event').'.',
                url: '/logbook',
                groupKey: "qso_milestone_{$eventConfigId}_{$totalQsos}",
                eventId: $contact->eventConfiguration?->event_id,
            );
        }
    }

    /**
     * The callsign a notification names: a site call when several share the
     * site, or a member's home call.
     */
    protected function callsignForMessage(Contact $contact): ?string
    {
        $configuration = $contact->eventConfiguration;

        if ($configuration?->isHomeEntry()) {
            return $configuration->callsign;
        }

        return $configuration?->sharedSiteCallsign();
    }

    /**
     * Tell everyone about the club's own contacts. A member's home log is
     * their own business: only the member and whoever has operated in that
     * entry hear about it, so a club's members at home don't flood everyone.
     */
    protected function notifyAbout(
        Contact $contact,
        NotificationCategory $category,
        string $title,
        string $message,
        string $url,
        string $groupKey,
        ?int $eventId,
    ): void {
        $configuration = $contact->eventConfiguration;

        if (! $configuration?->isHomeEntry()) {
            $this->notificationService->notifyAll($category, $title, $message, $url, $groupKey, $eventId);

            return;
        }

        $operatorIds = OperatingSession::query()
            ->whereHas('station', fn ($query) => $query->where('event_configuration_id', $configuration->id))
            ->whereNotNull('operator_user_id')
            ->distinct()
            ->pluck('operator_user_id');

        User::query()
            ->whereIn('id', $operatorIds->push($configuration->owner_user_id)->filter()->unique())
            ->get()
            ->each(fn (User $user) => $this->notificationService->notify($user, $category, $title, $message, $url, $groupKey, $eventId));
    }
}
