<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BulletinScheduleEntry;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\GuestbookEntry;
use App\Models\OperatingClass;
use App\Models\Shift;
use App\Models\ShiftRole;
use App\Scoring\ClassPowerLimits;
use App\Scoring\RuleSetFactory;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the other callsigns at a site in step with the site's main event.
 *
 * Each extra callsign is its own linked event, with its own log, score and
 * stations. The main event's form sets its callsign, class, transmitters and
 * GOTA callsign, and everything the site shares (type, rules, dates, location,
 * public details and guestbook) is copied from the main event on every save.
 */
class SiteEntryService
{
    /**
     * Event columns every callsign at a site shares with the main event.
     *
     * @var list<string>
     */
    public const SHARED_EVENT_FIELDS = [
        'name', 'event_type_id', 'year', 'rules_version', 'start_time', 'end_time', 'setup_allowed_from',
    ];

    /**
     * Configuration columns every callsign at a site shares with the main event.
     *
     * @var list<string>
     */
    public const SHARED_CONFIGURATION_FIELDS = [
        'section_id', 'grid_square', 'latitude', 'longitude', 'city', 'state', 'talk_in_frequency', 'saved_location_id',
        'is_open_to_public', 'public_directions', 'public_visiting_hours', 'public_contact_email',
        'public_contact_phone', 'public_website_url', 'public_description',
        'guestbook_enabled', 'guestbook_detection_radius', 'guestbook_local_subnets',
    ];

    /**
     * Configuration columns a new callsign starts with from the main event,
     * then sets on its own form.
     *
     * @var list<string>
     */
    private const STARTING_CONFIGURATION_FIELDS = [
        'club_name', 'max_power_watts', 'uses_commercial_power', 'uses_generator', 'uses_battery', 'uses_solar',
        'uses_wind', 'uses_water', 'uses_methane', 'uses_other_power',
    ];

    /**
     * Copy the shared settings from the main event to every callsign linked to it.
     */
    public function syncShared(Event $primary): void
    {
        $primary->loadMissing('eventConfiguration');

        foreach ($primary->linkedEvents()->with('eventConfiguration.operatingClass')->get() as $entry) {
            $this->copySharedSettings($primary, $entry);
        }
    }

    /**
     * Add a callsign at the main event's site.
     *
     * @param  array{callsign: string, operating_class_id: int, transmitter_count: int, gota_callsign: ?string}  $row
     */
    public function createEntry(Event $primary, array $row): Event
    {
        $primaryConfig = $primary->eventConfiguration;

        $entry = Event::create([
            ...$primary->only(self::SHARED_EVENT_FIELDS),
            'linked_event_id' => $primary->id,
            'is_active' => true,
            'setup_started_early' => false,
        ]);

        $configuration = EventConfiguration::create([
            'event_id' => $entry->id,
            'created_by_user_id' => auth()->id(),
            ...$primaryConfig->only(self::SHARED_CONFIGURATION_FIELDS),
            ...$primaryConfig->only(self::STARTING_CONFIGURATION_FIELDS),
            ...$this->rowValues($row),
        ]);

        $class = OperatingClass::find($row['operating_class_id']);
        $limit = $this->powerLimit($primary, $class);
        $requiresEmergencyPower = (bool) $class?->requires_emergency_power;

        $configuration->fill([
            'max_power_watts' => $limit !== null ? min((int) $configuration->max_power_watts, $limit) : $configuration->max_power_watts,
            'uses_commercial_power' => $requiresEmergencyPower ? false : $configuration->uses_commercial_power,
        ]);
        $configuration->power_multiplier = $configuration->calculatePowerMultiplier();
        $configuration->save();

        $entry->update(['setup_started_early' => $primary->setup_started_early && in_array($class?->code, Event::FULL_PERIOD_CLASSES, true)]);

        AuditLog::log('event.created', newValues: [
            'name' => $entry->name,
            'year' => $entry->year,
            'callsign' => $configuration->callsign,
            'site_event_id' => $primary->id,
        ], auditable: $entry);

        return $entry;
    }

    /**
     * Change a callsign's own row. Once its entry has contacts or has started,
     * the row is locked the same way the event form locks those fields. Run
     * syncShared afterwards so the early-setup choice follows the new class.
     *
     * @param  array{callsign: string, operating_class_id: int, transmitter_count: int, gota_callsign: ?string}  $row
     */
    public function updateEntry(Event $entry, array $row): void
    {
        $configuration = $entry->eventConfiguration;

        if ($configuration === null || $configuration->isLocked()) {
            return;
        }

        $old = $configuration->only(['callsign', 'operating_class_id', 'transmitter_count', 'gota_callsign']);
        $configuration->fill($this->rowValues($row));

        if (! $configuration->isDirty()) {
            return;
        }

        $configuration->power_multiplier = $configuration->calculatePowerMultiplier();
        $configuration->save();

        AuditLog::log('event.updated', oldValues: $old, newValues: $configuration->only(array_keys($old)), auditable: $entry);
    }

    /**
     * Remove a callsign from its site: archived when it has contacts, deleted
     * outright otherwise, the same as deleting an event from the events list.
     */
    public function removeEntry(Event $entry): void
    {
        $hasContacts = $entry->eventConfiguration?->hasContacts() ?? false;

        AuditLog::log('event.deleted', auditable: $entry, oldValues: [
            'name' => $entry->name,
            'year' => $entry->year,
            'callsign' => $entry->eventConfiguration?->callsign,
            'has_contacts' => $hasContacts,
        ]);

        if ($hasContacts) {
            $entry->delete();

            return;
        }

        $entry->forceDelete();
    }

    /**
     * Make the next callsign at the site its main event, so the main event can
     * be deleted on its own. The new main event takes over the volunteer
     * schedule, the guestbook and the bulletin schedule, and the other
     * callsigns link to it.
     */
    public function promoteNextEntry(Event $primary): ?Event
    {
        $next = $primary->linkedEvents()->with('eventConfiguration')->orderBy('id')->first();

        if ($next === null) {
            return null;
        }

        DB::transaction(function () use ($primary, $next): void {
            $oldConfigId = $primary->eventConfiguration?->id;
            $newConfigId = $next->eventConfiguration?->id;

            $primary->linkedEvents()->whereKeyNot($next->id)->update(['linked_event_id' => $next->id]);
            $next->update(['linked_event_id' => null]);

            if ($oldConfigId !== null && $newConfigId !== null) {
                // The new main event had no schedule of its own while it was linked.
                Shift::where('event_configuration_id', $newConfigId)->delete();
                ShiftRole::where('event_configuration_id', $newConfigId)->delete();

                ShiftRole::where('event_configuration_id', $oldConfigId)->update(['event_configuration_id' => $newConfigId]);
                Shift::where('event_configuration_id', $oldConfigId)->update(['event_configuration_id' => $newConfigId]);
                GuestbookEntry::where('event_configuration_id', $oldConfigId)->update(['event_configuration_id' => $newConfigId]);
            }

            BulletinScheduleEntry::where('event_id', $primary->id)->update(['event_id' => $next->id]);

            AuditLog::log('event.site_moved', auditable: $next, oldValues: [
                'site_event_id' => $primary->id,
            ], newValues: [
                'site_event_id' => $next->id,
            ]);
        });

        return $next->fresh();
    }

    /**
     * Delete the main event and every callsign at its site.
     */
    public function deleteSite(Event $primary): void
    {
        DB::transaction(function () use ($primary): void {
            foreach ($primary->linkedEvents()->with('eventConfiguration')->get() as $entry) {
                $this->removeEntry($entry);
            }

            $this->removeEntry($primary->load('eventConfiguration'));
        });
    }

    private function copySharedSettings(Event $primary, Event $entry): void
    {
        $configuration = $entry->eventConfiguration;
        $locked = $configuration?->isLocked() ?? false;

        $eventFields = $primary->only(self::SHARED_EVENT_FIELDS);

        // The same fields the event form locks once an entry has contacts or has started.
        if ($locked) {
            unset($eventFields['event_type_id'], $eventFields['start_time'], $eventFields['setup_allowed_from']);
        }

        // Rules are pinned once an entry starts (see EventObserver).
        if ($entry->start_time !== null && $entry->start_time <= now()) {
            unset($eventFields['rules_version']);
        }

        $entry->update([
            ...$eventFields,
            'setup_started_early' => $primary->setup_started_early
                && in_array($configuration?->operatingClass?->code, Event::FULL_PERIOD_CLASSES, true),
        ]);

        $configuration?->update($primary->eventConfiguration->only(self::SHARED_CONFIGURATION_FIELDS));
    }

    /**
     * @param  array{callsign: string, operating_class_id: int, transmitter_count: int, gota_callsign: ?string}  $row
     * @return array<string, mixed>
     */
    private function rowValues(array $row): array
    {
        $gota = filled($row['gota_callsign'] ?? null) ? strtoupper(trim((string) $row['gota_callsign'])) : null;

        return [
            'callsign' => strtoupper(trim($row['callsign'])),
            'operating_class_id' => (int) $row['operating_class_id'],
            'transmitter_count' => (int) $row['transmitter_count'],
            'has_gota_station' => $gota !== null,
            'gota_callsign' => $gota,
        ];
    }

    private function powerLimit(Event $primary, ?OperatingClass $class): ?int
    {
        return $class === null ? null : ClassPowerLimits::for(app(RuleSetFactory::class)->forEvent($primary), $class->code);
    }
}
