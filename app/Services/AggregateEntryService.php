<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Enums\ClubMemberStatus;
use App\Enums\PowerSource;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\OperatingClass;
use App\Models\Station;
use App\Models\User;
use App\Scoring\ClassPowerLimits;
use App\Scoring\RuleSetFactory;
use App\Support\StationMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Members' home entries for ARRL Field Day aggregate club scoring.
 *
 * Each member who operates away from the club site gets their own event under
 * their own callsign, tied to the club event by club_event_id. It has its own
 * class, section, power, stations, log, dupe checks, bonuses, score and
 * exports. Only the event's dates and rules and the club name come from the
 * club event: the club name is what ARRL adds entries up by, so every member
 * must send exactly the same one.
 */
class AggregateEntryService
{
    /**
     * Event columns a home entry always takes from its club event.
     *
     * @var list<string>
     */
    public const SHARED_EVENT_FIELDS = [
        'name', 'event_type_id', 'year', 'rules_version', 'start_time', 'end_time', 'setup_allowed_from',
    ];

    /**
     * Configuration columns set from the member's join form.
     *
     * @var list<string>
     */
    public const MEMBER_FIELDS = [
        'callsign', 'operating_class_id', 'transmitter_count', 'section_id', 'max_power_watts', 'gota_callsign',
        'participant_count_override',
    ];

    /**
     * Turn home entries on or off for a club event, keeping its join link.
     */
    public function configure(Event $club, bool $enabled, bool $requiresApproval): void
    {
        $club->fill([
            'aggregate_enabled' => $enabled,
            'aggregate_requires_approval' => $requiresApproval,
        ]);

        if ($enabled && $club->aggregate_join_token === null) {
            $club->aggregate_join_token = $this->newToken();
        }

        if ($club->isDirty()) {
            $club->save();
        }
    }

    /**
     * Replace the club event's join link, so an old shared link stops working.
     */
    public function rotateJoinToken(Event $club): string
    {
        $club->update(['aggregate_join_token' => $this->newToken()]);

        return $club->aggregate_join_token;
    }

    /**
     * The club event a join token belongs to, while it takes home entries.
     */
    public function clubForToken(?string $token): ?Event
    {
        if (blank($token)) {
            return null;
        }

        $club = Event::query()
            ->with(['eventConfiguration', 'eventType'])
            ->where('aggregate_join_token', $token)
            ->first();

        return $club?->acceptsHomeEntries() ? $club : null;
    }

    /**
     * The member's home entry under the given club event, if they have one.
     */
    public function entryFor(Event $club, User $user): ?Event
    {
        return $club->homeEntries()
            ->whereHas('eventConfiguration', fn ($query) => $query->where('owner_user_id', $user->id))
            ->with('eventConfiguration')
            ->first();
    }

    /**
     * Club events taking home entries that the user hasn't joined yet, so a
     * signed-in operator can add themselves without the join link. None in
     * station mode, where the browser belongs to the club site.
     *
     * @return Collection<int, Event>
     */
    public function joinableClubsFor(?User $user): Collection
    {
        if ($user === null || StationMode::isActive()) {
            return new Collection;
        }

        return Event::query()
            ->excludingHomeEntries()
            ->whereNull('linked_event_id')
            ->where('aggregate_enabled', true)
            ->where('end_time', '>=', appNow())
            ->whereDoesntHave('homeEntries.eventConfiguration', fn ($query) => $query->where('owner_user_id', $user->id))
            ->with(['eventConfiguration', 'eventType'])
            ->orderBy('start_time')
            ->get()
            ->filter(fn (Event $club): bool => $club->acceptsHomeEntries())
            ->values();
    }

    /**
     * Callsigns a member may not use for a home entry: every call already on
     * the air at the club site (main, linked and GOTA calls) and every other
     * member's home entry. ARRL requires members to use their own call.
     *
     * @return list<string>
     */
    public function takenCallsigns(Event $club, ?EventConfiguration $except = null): array
    {
        $calls = [];

        foreach ($club->siblingEvents() as $siteEvent) {
            $calls[] = $siteEvent->eventConfiguration?->callsign;
            $calls[] = $siteEvent->eventConfiguration?->gota_callsign;
        }

        $memberCalls = EventConfiguration::query()
            ->whereIn('event_id', $club->homeEntries()->select('id'))
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except->id))
            ->pluck('callsign')
            ->all();

        return array_values(array_unique(array_filter(array_map(
            fn (?string $call): ?string => filled($call) ? strtoupper($call) : null,
            [...$calls, ...$memberCalls],
        ))));
    }

    /**
     * Whether the callsign is, or is a portable or numbered form of, one of
     * the given calls: W1AW, W1AW/3 and W1AW-2 all count as W1AW.
     *
     * @param  list<string>  $takenCalls
     */
    public static function collidesWith(string $callsign, array $takenCalls): bool
    {
        $base = fn (string $call): string => preg_replace('/[\/-].*$/', '', strtoupper(trim($call))) ?? '';
        $wanted = $base($callsign);

        foreach ($takenCalls as $taken) {
            if ($base($taken) === $wanted) {
                return true;
            }
        }

        return false;
    }

    /**
     * Create a member's home entry under a club event, with one station ready
     * to log on. Pending when the club approves members first.
     *
     * @param  array<string, mixed>  $values  MEMBER_FIELDS plus power_source (a PowerSource value)
     */
    public function createEntry(Event $club, User $owner, array $values): Event
    {
        return DB::transaction(function () use ($club, $owner, $values): Event {
            $clubConfig = $club->eventConfiguration;

            $entry = Event::create([
                ...$club->only(self::SHARED_EVENT_FIELDS),
                'club_event_id' => $club->id,
                'is_active' => true,
                'is_current' => false,
                'setup_started_early' => false,
            ]);

            $configuration = new EventConfiguration([
                'event_id' => $entry->id,
                'created_by_user_id' => $owner->id,
                'owner_user_id' => $owner->id,
                'club_status' => $club->aggregate_requires_approval ? ClubMemberStatus::Pending : ClubMemberStatus::Approved,
                'club_name' => $clubConfig->club_name,
                'is_active' => true,
                'has_gota_station' => false,
                'guestbook_enabled' => false,
                'interest_form_enabled' => false,
                'is_open_to_public' => false,
            ]);

            $this->applyMemberValues($configuration, $entry, $values);
            $configuration->save();

            Station::create([
                'event_configuration_id' => $configuration->id,
                'name' => $this->stationName($configuration),
                'power_source' => $this->classPowerSource($configuration->operatingClass, $this->powerSource($values)),
                'max_power_watts' => $configuration->max_power_watts,
                'is_gota' => false,
            ]);

            AuditLog::log('event.home_entry_created', newValues: [
                'callsign' => $configuration->callsign,
                'club_event_id' => $club->id,
                'owner_user_id' => $owner->id,
                'club_status' => $configuration->club_status->value,
            ], auditable: $entry);

            ClubAggregateService::forget($club->id);

            return $entry->load('eventConfiguration');
        });
    }

    /**
     * Change a member's own entry details. Callsign, class and transmitters
     * lock once the entry has contacts, like any other entry; section, power
     * and participants stay editable.
     *
     * @param  array<string, mixed>  $values  MEMBER_FIELDS plus power_source (a PowerSource value)
     */
    public function updateEntry(Event $entry, array $values): void
    {
        $configuration = $entry->eventConfiguration;

        if ($configuration === null) {
            return;
        }

        if ($configuration->hasContacts()) {
            unset($values['callsign'], $values['operating_class_id'], $values['transmitter_count']);
            $values['callsign'] = $configuration->callsign;
            $values['operating_class_id'] = $configuration->operating_class_id;
            $values['transmitter_count'] = $configuration->transmitter_count;
        }

        $old = $configuration->only(self::MEMBER_FIELDS);
        $oldStationName = $this->stationName($configuration);
        $this->applyMemberValues($configuration, $entry, $values);

        if (! $configuration->isDirty()) {
            return;
        }

        $configuration->save();

        $station = $configuration->stations()->orderBy('id')->first();
        $station?->update([
            'max_power_watts' => $configuration->max_power_watts,
            'power_source' => $this->classPowerSource($configuration->operatingClass, $this->powerSource($values)) ?? $station->power_source,
            // Follow a new callsign or class, unless the member renamed the station themselves.
            'name' => $station->name === $oldStationName ? $this->stationName($configuration) : $station->name,
        ]);

        AuditLog::log('event.home_entry_updated', oldValues: $old, newValues: $configuration->only(self::MEMBER_FIELDS), auditable: $entry);
    }

    /**
     * Set whether a member's entry counts toward the club total.
     */
    public function setStatus(Event $entry, ClubMemberStatus $status): void
    {
        $configuration = $entry->eventConfiguration;

        if ($configuration === null || $configuration->club_status === $status) {
            return;
        }

        $old = $configuration->club_status?->value;
        $configuration->update(['club_status' => $status]);
        ClubAggregateService::forget((int) $entry->club_event_id);

        AuditLog::log('event.home_entry_status', oldValues: ['club_status' => $old], newValues: ['club_status' => $status->value], auditable: $entry);
    }

    /**
     * Delete a member's entry: archived when it has contacts, deleted outright
     * otherwise, the same as deleting any event.
     */
    public function removeEntry(Event $entry): void
    {
        $hasContacts = $entry->eventConfiguration?->hasContacts() ?? false;

        AuditLog::log('event.deleted', auditable: $entry, oldValues: [
            'name' => $entry->name,
            'callsign' => $entry->eventConfiguration?->callsign,
            'club_event_id' => $entry->club_event_id,
            'has_contacts' => $hasContacts,
        ]);

        if ($entry->club_event_id !== null) {
            ClubAggregateService::forget($entry->club_event_id);
        }

        if ($hasContacts) {
            $entry->delete();

            return;
        }

        $entry->forceDelete();
    }

    /**
     * Copy the club event's dates, rules and club name to every home entry
     * under it. Run whenever the club event is saved.
     */
    public function syncFromClub(Event $club): void
    {
        $club->loadMissing('eventConfiguration');

        foreach ($club->homeEntries()->with('eventConfiguration')->get() as $entry) {
            $eventFields = $club->only(self::SHARED_EVENT_FIELDS);

            // Rules are pinned once an entry starts (see EventObserver).
            if ($entry->start_time !== null && $entry->start_time <= now()) {
                unset($eventFields['rules_version']);
            }

            if ($entry->eventConfiguration?->hasContacts()) {
                unset($eventFields['event_type_id'], $eventFields['start_time'], $eventFields['setup_allowed_from']);
            }

            $entry->update($eventFields);

            if ($entry->eventConfiguration !== null && $club->eventConfiguration !== null) {
                $entry->eventConfiguration->update(['club_name' => $club->eventConfiguration->club_name]);
            }
        }
    }

    /**
     * Most power the class allows under the club event's rules, or null.
     */
    public function powerLimit(Event $event, ?OperatingClass $class): ?int
    {
        if ($class === null || $event->eventType === null) {
            return null;
        }

        return ClassPowerLimits::for(app(RuleSetFactory::class)->forEvent($event), $class->code);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function applyMemberValues(EventConfiguration $configuration, Event $entry, array $values): void
    {
        $class = OperatingClass::find((int) $values['operating_class_id']);
        $limit = $this->powerLimit($entry->loadMissing('eventType'), $class);
        $power = max(1, (int) $values['max_power_watts']);
        $gota = $class?->allows_gota && filled($values['gota_callsign'] ?? null)
            ? strtoupper(trim((string) $values['gota_callsign']))
            : null;

        $configuration->fill([
            'callsign' => strtoupper(trim((string) $values['callsign'])),
            'operating_class_id' => $class?->id,
            'transmitter_count' => max(1, (int) ($values['transmitter_count'] ?? 1)),
            'section_id' => (int) $values['section_id'],
            'max_power_watts' => $limit !== null ? min($power, $limit) : $power,
            'has_gota_station' => $gota !== null,
            'gota_callsign' => $gota,
            'participant_count_override' => max(1, (int) ($values['participant_count_override'] ?? 1)),
        ]);

        $source = $this->classPowerSource($class, $this->powerSource($values));

        if ($source !== null) {
            $commercial = $source === PowerSource::CommercialMains;

            $configuration->fill([
                'uses_commercial_power' => $commercial,
                'uses_generator' => $source === PowerSource::Generator,
                'uses_battery' => $source === PowerSource::Battery,
                'uses_solar' => $source === PowerSource::Solar,
                'uses_wind' => false,
                'uses_water' => false,
                'uses_methane' => false,
                'uses_other_power' => $source === PowerSource::Other ? 'Other' : null,
            ]);
        }

        $configuration->setRelation('event', $entry);
        $configuration->setRelation('operatingClass', $class);
        $configuration->power_multiplier = $configuration->calculatePowerMultiplier();
    }

    /**
     * The power source a class allows: Class D is a home station on
     * commercial power and Class E the same station on emergency power
     * (rules 4.4 and 4.5), so for those the class wins over the pick.
     */
    private function classPowerSource(?OperatingClass $class, ?PowerSource $source): ?PowerSource
    {
        return match ($class?->code) {
            'D' => PowerSource::CommercialMains,
            'E' => $source === null || $source === PowerSource::CommercialMains ? PowerSource::Battery : $source,
            default => $source,
        };
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function powerSource(array $values): ?PowerSource
    {
        $value = $values['power_source'] ?? null;

        return $value instanceof PowerSource ? $value : PowerSource::tryFrom((string) $value);
    }

    /**
     * The name a home entry's station starts with, led by the member's
     * callsign so it can't be mistaken for a club site station: "K3CPK's
     * Home Station".
     */
    public function stationName(EventConfiguration $configuration): string
    {
        $kind = match ($configuration->operatingClass?->code) {
            'C' => 'Mobile Station',
            'B' => 'Portable Station',
            'D', 'E' => 'Home Station',
            default => 'Station',
        };

        return filled($configuration->callsign) ? strtoupper($configuration->callsign)."'s {$kind}" : $kind;
    }

    private function newToken(): string
    {
        return Str::random(32);
    }
}
