<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Models\Contact;
use App\Models\EventConfiguration;
use App\Models\ShiftAssignment;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The one participant count shown everywhere: the ARRL submission sheet, the
 * events list and the event dashboard.
 *
 * A participant is anyone who logged a non-duplicate contact, operated GOTA
 * (by account or by free-text name) or worked a volunteer shift (no-shows are
 * left out, as the volunteer report counts them). The SYSTEM user never counts.
 *
 * A linked event shares its primary's schedule, so every event at a site
 * counts the primary's shift volunteers.
 */
class ParticipantCountService
{
    /**
     * Count participants for a single event configuration.
     */
    public function forConfiguration(EventConfiguration $config): int
    {
        return $this->forConfigurations([$config->id])[$config->id];
    }

    /**
     * Count participants for many event configurations in a fixed number of
     * queries, so list pages don't run one set of queries per event.
     *
     * @param  iterable<int>  $configIds
     * @return array<int, int> participant count keyed by event configuration id
     */
    public function forConfigurations(iterable $configIds): array
    {
        $configIds = collect($configIds)->filter()->map(fn ($id): int => (int) $id)->unique()->values();

        if ($configIds->isEmpty()) {
            return [];
        }

        $systemUserIds = User::where('call_sign', User::SYSTEM_CALL_SIGN)->pluck('id');

        $loggers = Contact::query()
            ->whereIn('event_configuration_id', $configIds)
            ->notDuplicate()
            ->whereNotNull('logger_user_id')
            ->whereNotIn('logger_user_id', $systemUserIds)
            ->distinct()
            ->get(['event_configuration_id', 'logger_user_id as user_id']);

        $gotaOperators = Contact::query()
            ->whereIn('event_configuration_id', $configIds)
            ->where('is_gota_contact', true)
            ->notDuplicate()
            ->whereNotNull('gota_operator_user_id')
            ->whereNotIn('gota_operator_user_id', $systemUserIds)
            ->distinct()
            ->get(['event_configuration_id', 'gota_operator_user_id as user_id']);

        $gotaFreeText = Contact::query()
            ->whereIn('event_configuration_id', $configIds)
            ->where('is_gota_contact', true)
            ->notDuplicate()
            ->whereNull('gota_operator_user_id')
            ->whereNotNull('gota_operator_first_name')
            ->distinct()
            ->get(['event_configuration_id', 'gota_operator_first_name', 'gota_operator_last_name']);

        $scheduleConfigIds = $this->scheduleConfigurationIds($configIds);

        $volunteers = ShiftAssignment::query()
            ->join('shifts', 'shifts.id', '=', 'shift_assignments.shift_id')
            ->whereNull('shifts.deleted_at')
            ->whereIn('shifts.event_configuration_id', array_values(array_unique($scheduleConfigIds)))
            ->where('shift_assignments.status', '!=', ShiftAssignment::STATUS_NO_SHOW)
            ->whereNotIn('shift_assignments.user_id', $systemUserIds)
            ->distinct()
            ->get(['shifts.event_configuration_id', 'shift_assignments.user_id'])
            ->groupBy('event_configuration_id');

        $volunteerRows = $configIds->flatMap(fn (int $id): Collection => $volunteers
            ->get($scheduleConfigIds[$id], collect())
            ->map(fn ($row): array => ['event_configuration_id' => $id, 'user_id' => $row->user_id]));

        $userIdsByConfig = $loggers->concat($gotaOperators)->concat($volunteerRows)
            ->groupBy('event_configuration_id')
            ->map(fn (Collection $rows): int => $rows->pluck('user_id')->map(fn ($id): int => (int) $id)->unique()->count());

        $freeTextByConfig = $gotaFreeText->countBy('event_configuration_id');

        // A member's home entry says how many took part, since a family
        // station's helpers may never log in. The log can only raise it.
        $overrides = EventConfiguration::query()
            ->whereIn('id', $configIds)
            ->whereNotNull('participant_count_override')
            ->pluck('participant_count_override', 'id');

        return $configIds
            ->mapWithKeys(fn (int $id): array => [
                $id => max(
                    (int) ($userIdsByConfig[$id] ?? 0) + (int) ($freeTextByConfig[$id] ?? 0),
                    (int) ($overrides[$id] ?? 0),
                ),
            ])
            ->all();
    }

    /**
     * The configuration that owns each configuration's schedule: its linked
     * primary event's, or its own when the event isn't linked.
     *
     * @param  Collection<int, int>  $configIds
     * @return array<int, int> schedule configuration id keyed by event configuration id
     */
    private function scheduleConfigurationIds(Collection $configIds): array
    {
        $siteConfigIds = EventConfiguration::query()
            ->join('events', 'events.id', '=', 'event_configurations.event_id')
            ->join('events as site_events', function ($join): void {
                $join->on('site_events.id', '=', 'events.linked_event_id')->whereNull('site_events.deleted_at');
            })
            ->join('event_configurations as site_configs', function ($join): void {
                $join->on('site_configs.event_id', '=', 'site_events.id')->whereNull('site_configs.deleted_at');
            })
            ->whereIn('event_configurations.id', $configIds)
            ->toBase()
            ->select(['event_configurations.id as config_id', 'site_configs.id as site_config_id'])
            ->pluck('site_config_id', 'config_id');

        return $configIds
            ->mapWithKeys(fn (int $id): array => [$id => (int) ($siteConfigIds[$id] ?? $id)])
            ->all();
    }
}
