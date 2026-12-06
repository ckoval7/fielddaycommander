<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Models\EquipmentEvent;
use App\Models\Event;
use App\Models\Station;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Overlap checks and sibling warnings for committing equipment to events.
 *
 * Equipment can't be committed to events that overlap in time, except
 * events at the same site (linked events), which only produce a warning.
 */
class EquipmentCommitmentGuard
{
    private const RULE_6_2 = "ARRL rule 6.2 doesn't allow a radio to be used under more than one callsign.";

    /**
     * Whether the equipment has an active commitment to another event that
     * overlaps the given one. Commitments to sibling events don't count.
     */
    public function hasOverlappingCommitment(int $equipmentId, Event $event): bool
    {
        $siblingIds = $this->otherSiblingIds($event);

        return EquipmentEvent::query()
            ->where('equipment_id', $equipmentId)
            ->whereNotIn('status', ['cancelled', 'returned'])
            ->when($siblingIds !== [], fn (Builder $query) => $query->whereNotIn('event_id', $siblingIds))
            ->whereHas('event', function (Builder $query) use ($event) {
                $query->where(function (Builder $q) use ($event) {
                    $q->whereBetween('start_time', [$event->start_time, $event->end_time])
                        ->orWhereBetween('end_time', [$event->start_time, $event->end_time])
                        ->orWhere(function (Builder $q2) use ($event) {
                            $q2->where('start_time', '<=', $event->start_time)
                                ->where('end_time', '>=', $event->end_time);
                        });
                });
            })
            ->exists();
    }

    /**
     * Whether the equipment already has an active commitment to this event.
     */
    public function isCommittedTo(int $equipmentId, Event $event): bool
    {
        return EquipmentEvent::query()
            ->where('equipment_id', $equipmentId)
            ->where('event_id', $event->id)
            ->whereNotIn('status', ['cancelled', 'returned'])
            ->exists();
    }

    /**
     * Why the equipment can't be committed to the event, for an error
     * message, or null when nothing overlaps.
     */
    public function overlapMessage(int $equipmentId, Event $event): ?string
    {
        if (! $this->hasOverlappingCommitment($equipmentId, $event)) {
            return null;
        }

        return $this->isCommittedTo($equipmentId, $event)
            ? 'This equipment is already committed to this event.'
            : 'This equipment is already committed to another event at the same time.';
    }

    /**
     * The warning to show when any of the equipment is also committed to a
     * sibling event, or null when none is.
     *
     * @param  array<int, int>  $equipmentIds
     */
    public function siblingCommitmentWarning(array $equipmentIds, Event $event): ?string
    {
        $siblingIds = $this->otherSiblingIds($event);

        if ($siblingIds === [] || $equipmentIds === []) {
            return null;
        }

        $siblingEventIds = EquipmentEvent::query()
            ->whereIn('equipment_id', $equipmentIds)
            ->whereIn('event_id', $siblingIds)
            ->whereNotIn('status', ['cancelled', 'returned'])
            ->pluck('event_id')
            ->unique();

        if ($siblingEventIds->isEmpty()) {
            return null;
        }

        $callsigns = Event::query()
            ->with('eventConfiguration')
            ->whereIn('id', $siblingEventIds)
            ->get()
            ->map(fn (Event $sibling) => $sibling->eventConfiguration?->callsign ?: $sibling->name);

        $message = $callsigns->count() === 1
            ? "Also committed to {$callsigns->first()}'s event."
            : "Also committed to the events for {$callsigns->join(', ', ' and ')}.";

        if ($event->eventType?->code === 'FD') {
            $message .= ' '.self::RULE_6_2.' Site gear like generators and tents is fine.';
        }

        return $message;
    }

    /**
     * Stations of the other events at the same site that use the radio as
     * their primary radio.
     *
     * @return Collection<int, Station>
     */
    public function siblingPrimaryRadioStations(int $radioId, Event $event): Collection
    {
        $siblingIds = $this->otherSiblingIds($event);

        if ($siblingIds === []) {
            return collect();
        }

        return Station::query()
            ->with('eventConfiguration')
            ->where('radio_equipment_id', $radioId)
            ->whereHas('eventConfiguration', fn (Builder $query) => $query->whereIn('event_id', $siblingIds))
            ->orderBy('name')
            ->get();
    }

    /**
     * The warning to show when the radio is already the primary radio at a
     * station of another event at the same site, or null when it isn't.
     */
    public function siblingPrimaryRadioWarning(int $radioId, Event $event): ?string
    {
        $stations = $this->siblingPrimaryRadioStations($radioId, $event);

        if ($stations->isEmpty()) {
            return null;
        }

        $where = $stations
            ->map(fn (Station $station) => $station->eventConfiguration?->callsign
                ? "{$station->name} ({$station->eventConfiguration->callsign})"
                : $station->name)
            ->implode(', ');

        $message = "This radio is also the primary radio at {$where}.";

        if ($event->eventType?->code === 'FD') {
            $message .= ' '.self::RULE_6_2;
        }

        return $message;
    }

    /**
     * The label for an event in a commit picker: callsign, name and start date,
     * so two events at one site with similar names can be told apart.
     */
    public function eventLabel(Event $event): string
    {
        $callsign = $event->eventConfiguration?->callsign;
        $label = $event->name.' ('.$event->start_time->format('M j, Y').')';

        return $callsign ? "{$callsign} · {$label}" : $label;
    }

    /**
     * IDs of the other events at the same site.
     *
     * @return array<int, int>
     */
    private function otherSiblingIds(Event $event): array
    {
        return array_values(array_diff($event->siblingEventIds(), [$event->id]));
    }
}
