<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Exceptions\StationCloneException;
use App\Models\Equipment;
use App\Models\EquipmentEvent;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Service class for cloning stations between events.
 *
 * Handles station cloning with optional equipment assignment copying,
 * conflict detection, and transaction management.
 */
class StationCloneService
{
    /**
     * Statuses of a source station's gear that are copied to the clone.
     */
    private const COPIED_STATUSES = ['committed', 'delivered', 'returned'];

    /**
     * Statuses of a source station's gear that is reported, not copied.
     */
    private const MISSING_STATUSES = ['lost', 'damaged'];

    /**
     * Clone stations from one event to another.
     *
     * @param  int  $sourceEventId  The source event configuration ID
     * @param  int  $targetEventId  The target event configuration ID
     * @param  array<int>  $stationIds  Array of station IDs to clone
     * @param  array{
     *     copy_equipment?: bool,
     *     name_suffix?: string|null,
     *     skip_conflicts?: bool
     * }  $options  Cloning options
     * @return array{
     *     success: bool,
     *     stations_cloned: int,
     *     equipment_assigned: int,
     *     equipment_skipped: int,
     *     conflicts: array<array{equipment_id: int, equipment_type: string, make_model: string, reason: string, station_name: string}>,
     *     errors: array<string>,
     *     warnings: array<string>,
     *     cloned_station_ids: array<int>
     * }
     */
    public function cloneStations(
        int $sourceEventId,
        int $targetEventId,
        array $stationIds,
        array $options = []
    ): array {
        $result = [
            'success' => false,
            'stations_cloned' => 0,
            'equipment_assigned' => 0,
            'equipment_skipped' => 0,
            'conflicts' => [],
            'errors' => [],
            'warnings' => [],
            'cloned_station_ids' => [],
        ];

        // Set default options
        $copyEquipment = $options['copy_equipment'] ?? false;
        $nameSuffix = $options['name_suffix'] ?? null;
        $skipConflicts = $options['skip_conflicts'] ?? true;

        // Validate inputs
        $validationErrors = $this->validateInputs(
            $sourceEventId,
            $targetEventId,
            $stationIds
        );

        if (! empty($validationErrors)) {
            $result['errors'] = $validationErrors;

            return $result;
        }

        // Check user permission
        $user = Auth::user();
        if (! $user || ! $user->can('manage-stations')) {
            $result['errors'][] = 'Permission denied: You do not have permission to manage stations.';
            Log::warning('Station clone attempted without manage-stations permission', [
                'user_id' => $user?->id,
                'source_event_id' => $sourceEventId,
                'target_event_id' => $targetEventId,
            ]);

            return $result;
        }

        try {
            $context = [
                'sourceEventId' => $sourceEventId,
                'targetEventId' => $targetEventId,
                'stationIds' => $stationIds,
                'copyEquipment' => $copyEquipment,
                'nameSuffix' => $nameSuffix,
                'skipConflicts' => $skipConflicts,
                'user' => $user,
            ];

            DB::transaction(function () use ($context, &$result) {
                $this->executeCloneTransaction($context, $result);
            });
        } catch (StationCloneException $e) {
            $result['errors'][] = $e->getMessage();
            Log::warning('Station clone failed with runtime exception', [
                'error' => $e->getMessage(),
                'source_event_id' => $sourceEventId,
                'target_event_id' => $targetEventId,
            ]);
        } catch (\Exception $e) {
            $result['errors'][] = 'An unexpected error occurred while cloning stations.';
            Log::error('Station clone failed with unexpected error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'source_event_id' => $sourceEventId,
                'target_event_id' => $targetEventId,
            ]);
        }

        return $result;
    }

    /**
     * Execute the station cloning within a database transaction.
     *
     * @param  array{sourceEventId: int, targetEventId: int, stationIds: array, copyEquipment: bool, nameSuffix: ?string, skipConflicts: bool, user: User}  $context
     * @param  array<string, mixed>  $result  Result array (passed by reference)
     */
    protected function executeCloneTransaction(array $context, array &$result): void
    {
        $sourceEventId = $context['sourceEventId'];
        $targetEventId = $context['targetEventId'];
        $copyEquipment = $context['copyEquipment'];
        $skipConflicts = $context['skipConflicts'];
        $user = $context['user'];

        $sourceStations = Station::query()
            ->whereIn('id', $context['stationIds'])
            ->where('event_configuration_id', $sourceEventId)
            ->with(['primaryRadio', 'eventConfiguration.event'])
            ->orderBy('name')
            ->get();

        if ($sourceStations->isEmpty()) {
            throw new StationCloneException('No valid stations found to clone.');
        }

        $targetEventConfig = EventConfiguration::with('event')->findOrFail($targetEventId);
        $targetEvent = $targetEventConfig->event;

        $targetHasGota = Station::query()
            ->where('event_configuration_id', $targetEventId)
            ->where('is_gota', true)
            ->exists();

        $takenNames = $this->takenStationNames($targetEventId);

        foreach ($sourceStations as $sourceStation) {
            $plan = $this->planStation($sourceStation, $targetEventConfig, $copyEquipment);

            if (! $skipConflicts && $plan['conflicts'] !== []) {
                $first = $plan['conflicts'][0];

                throw new StationCloneException(sprintf('Equipment "%s" is not available: %s', $first['make_model'], $first['reason']));
            }

            $clonedStation = $this->cloneStation(
                $sourceStation,
                $targetEventId,
                $context['nameSuffix'],
                $targetHasGota,
                $plan['radio_id'],
                $takenNames,
                $result
            );

            if (! $clonedStation) {
                continue;
            }

            $targetHasGota = $targetHasGota || $sourceStation->is_gota;

            $this->recordClonedStation($clonedStation, $plan, $targetEvent->id, $user, $result);
        }

        $result['success'] = true;

        Log::info('Stations cloned successfully', [
            'user_id' => $user->id,
            'source_event_id' => $sourceEventId,
            'target_event_id' => $targetEventId,
            'stations_cloned' => $result['stations_cloned'],
            'equipment_assigned' => $result['equipment_assigned'],
            'equipment_skipped' => $result['equipment_skipped'],
        ]);
    }

    /**
     * Assign a cloned station's planned gear and add it to the result totals.
     *
     * @param  array{radio_id: ?int, equipment: array, conflicts: array}  $plan
     * @param  array<string, mixed>  $result  Result array (passed by reference)
     */
    protected function recordClonedStation(Station $clonedStation, array $plan, int $targetEventId, User $user, array &$result): void
    {
        $result['stations_cloned']++;
        $result['cloned_station_ids'][] = $clonedStation->id;
        $result['conflicts'] = [...$result['conflicts'], ...$plan['conflicts']];
        $result['equipment_skipped'] += count($plan['conflicts']);

        // StationObserver commits the primary radio (or claims its
        // unassigned commitment) when the station is created.
        if ($plan['radio_id'] !== null) {
            $result['equipment_assigned']++;
        }

        foreach ($plan['equipment'] as $item) {
            if ($this->assignEquipment($item, $targetEventId, $clonedStation->id, $user)) {
                $result['equipment_assigned']++;
            }
        }
    }

    /**
     * Validate input parameters for station cloning.
     *
     * @param  int  $sourceEventId  The source event configuration ID
     * @param  int  $targetEventId  The target event configuration ID
     * @param  array<int>  $stationIds  Array of station IDs to validate
     * @return array<string> Array of validation error messages
     */
    protected function validateInputs(
        int $sourceEventId,
        int $targetEventId,
        array $stationIds
    ): array {
        $errors = [];

        // Check source event exists
        $sourceEvent = EventConfiguration::find($sourceEventId);
        if (! $sourceEvent) {
            $errors[] = 'Source event configuration not found.';

            return $errors;
        }

        // Check source event has stations
        $sourceStationCount = Station::where('event_configuration_id', $sourceEventId)->count();
        if ($sourceStationCount === 0) {
            $errors[] = 'Source event has no stations to clone.';
        }

        // Check target event exists
        $targetEvent = EventConfiguration::find($targetEventId);
        if (! $targetEvent) {
            $errors[] = 'Target event configuration not found.';

            return $errors;
        }

        // Ensure source and target are different
        if ($sourceEventId === $targetEventId) {
            $errors[] = 'Source and target events must be different.';
        }

        // Validate station IDs
        if (empty($stationIds)) {
            $errors[] = 'No station IDs provided for cloning.';
        } else {
            // Verify all station IDs exist in source event
            $validStationCount = Station::query()
                ->whereIn('id', $stationIds)
                ->where('event_configuration_id', $sourceEventId)
                ->count();

            if ($validStationCount !== count($stationIds)) {
                $errors[] = 'One or more station IDs do not exist in the source event.';
            }
        }

        return $errors;
    }

    /**
     * Clone a single station to the target event.
     *
     * @param  Station  $sourceStation  The station to clone
     * @param  int  $targetEventId  The target event configuration ID
     * @param  string|null  $nameSuffix  Optional suffix to append to station name
     * @param  bool  $targetHasGota  Whether target event already has a GOTA station
     * @param  int|null  $radioId  The primary radio to give the clone, already checked as available
     * @param  array<string, true>  $takenNames  Lowercased station names in use at the target, updated in place
     * @param  array  $result  Reference to result array for adding warnings
     * @return Station|null The cloned station or null on failure
     */
    protected function cloneStation(
        Station $sourceStation,
        int $targetEventId,
        ?string $nameSuffix,
        bool $targetHasGota,
        ?int $radioId,
        array &$takenNames,
        array &$result
    ): ?Station {
        try {
            $newName = $this->uniqueStationName($sourceStation->name, $nameSuffix, $takenNames, $result);

            // Handle GOTA conflict
            $isGota = $sourceStation->is_gota;
            if ($isGota && $targetHasGota) {
                $isGota = false;
                $result['warnings'][] = sprintf(
                    'The target event already has a GOTA station, so the copy of "%s" is a non-GOTA station.',
                    $sourceStation->name
                );
            }

            // A past event's primary radio may have been deleted since; don't carry it over
            if ($sourceStation->radio_equipment_id && ! $sourceStation->primaryRadio) {
                $result['warnings'][] = sprintf(
                    'The primary radio for station "%s" was deleted. Assign a radio to the cloned station before logging.',
                    $sourceStation->name
                );
            }

            $clonedStation = Station::create([
                'event_configuration_id' => $targetEventId,
                'name' => $newName,
                'hostname' => $sourceStation->hostname,
                'radio_equipment_id' => $radioId,
                'is_gota' => $isGota,
                'is_vhf_only' => $sourceStation->is_vhf_only,
                'is_satellite' => $sourceStation->is_satellite,
                'max_power_watts' => $sourceStation->max_power_watts,
                'power_source' => $sourceStation->power_source,
                'power_source_description' => $sourceStation->power_source_description,
            ]);

            Log::debug('Station cloned', [
                'source_station_id' => $sourceStation->id,
                'cloned_station_id' => $clonedStation->id,
                'target_event_id' => $targetEventId,
            ]);

            return $clonedStation;
        } catch (\Exception $e) {
            Log::error('Failed to clone station', [
                'source_station_id' => $sourceStation->id,
                'target_event_id' => $targetEventId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Lowercased names of the target event's stations.
     *
     * @return array<string, true>
     */
    private function takenStationNames(int $targetEventId): array
    {
        return Station::query()
            ->where('event_configuration_id', $targetEventId)
            ->pluck('name')
            ->mapWithKeys(fn (string $name) => [mb_strtolower($name) => true])
            ->all();
    }

    /**
     * The clone's name: the source name plus any suffix, numbered when the
     * target event already has a station by that name.
     *
     * @param  array<string, true>  $takenNames
     * @param  array<string, mixed>  $result
     */
    private function uniqueStationName(string $sourceName, ?string $nameSuffix, array &$takenNames, array &$result): string
    {
        $name = trim($sourceName.' '.trim((string) $nameSuffix));
        $candidate = $name;

        for ($n = 2; isset($takenNames[mb_strtolower($candidate)]); $n++) {
            $candidate = "{$name} ({$n})";
        }

        if ($candidate !== $name) {
            $result['warnings'][] = sprintf('A station named "%s" already exists in the target event. The copy is named "%s".', $name, $candidate);
        }

        $takenNames[mb_strtolower($candidate)] = true;

        return $candidate;
    }

    /**
     * Work out what cloning a station would do with its gear: which primary
     * radio the clone keeps, which other equipment it gets, and what can't
     * come along. Preview and clone both use this, so they always agree.
     *
     * Gear the station had at the source event comes along whether it was
     * committed, delivered or already returned, since a past event's gear
     * is normally all returned by the time anyone clones it.
     *
     * @return array{
     *     radio_id: int|null,
     *     equipment: list<array{equipment: Equipment, existing: EquipmentEvent|null}>,
     *     conflicts: list<array{equipment_id: int, equipment_type: string, make_model: string, reason: string, station_name: string}>
     * }
     */
    protected function planStation(Station $sourceStation, EventConfiguration $targetConfig, bool $copyEquipment): array
    {
        $plan = ['radio_id' => null, 'equipment' => [], 'conflicts' => []];
        $targetEvent = $targetConfig->event;
        $radio = $sourceStation->primaryRadio;

        if ($radio) {
            $availability = $this->checkEquipmentAvailability($radio->id, $targetEvent->id, $targetConfig->id);

            if ($availability['available']) {
                $plan['radio_id'] = $radio->id;
            } else {
                $plan['conflicts'][] = $this->conflict($radio, $availability['reason'].' The copy will have no primary radio.', $sourceStation);
            }
        }

        if (! $copyEquipment) {
            return $plan;
        }

        $sourceCommitments = EquipmentEvent::query()
            ->where('station_id', $sourceStation->id)
            ->whereIn('status', [...self::COPIED_STATUSES, ...self::MISSING_STATUSES])
            ->when($sourceStation->radio_equipment_id, fn ($query, $radioId) => $query->where('equipment_id', '!=', $radioId))
            ->with('equipment')
            ->orderBy('id')
            ->get();

        foreach ($sourceCommitments as $commitment) {
            $equipment = $commitment->equipment;

            if (! $equipment) {
                continue;
            }

            if (in_array($commitment->status, self::MISSING_STATUSES, true)) {
                $plan['conflicts'][] = $this->conflict($equipment, "Marked {$commitment->status} at the original event.", $sourceStation);

                continue;
            }

            $availability = $this->checkEquipmentAvailability($equipment->id, $targetEvent->id, $targetConfig->id);

            if ($availability['available']) {
                $plan['equipment'][] = ['equipment' => $equipment, 'existing' => $availability['existing']];
            } else {
                $plan['conflicts'][] = $this->conflict($equipment, $availability['reason'], $sourceStation);
            }
        }

        return $plan;
    }

    /**
     * @return array{equipment_id: int, equipment_type: string, make_model: string, reason: string, station_name: string}
     */
    private function conflict(Equipment $equipment, string $reason, Station $sourceStation): array
    {
        $makeModel = trim("{$equipment->make} {$equipment->model}");

        return [
            'equipment_id' => $equipment->id,
            'equipment_type' => $equipment->type,
            'make_model' => $makeModel !== '' ? $makeModel : ucfirst($equipment->type),
            'reason' => $reason,
            'station_name' => $sourceStation->name,
        ];
    }

    /**
     * Commit the equipment to the target event at the cloned station, or
     * claim its existing unassigned commitment there.
     *
     * @param  array{equipment: Equipment, existing: EquipmentEvent|null}  $item
     */
    private function assignEquipment(array $item, int $eventId, int $stationId, User $user): bool
    {
        if ($item['existing']) {
            $item['existing']->update([
                'station_id' => $stationId,
                'assigned_by_user_id' => $user->id,
            ]);

            return true;
        }

        // EquipmentEventObserver emails the owner and managers.
        return $this->createEquipmentAssignment($item['equipment'], $eventId, $stationId, $user) !== null;
    }

    /**
     * Check if equipment can be given to a station cloned into the target event.
     *
     * Equipment already committed to the target event but not yet at any
     * station is available: the clone takes that commitment over.
     *
     * @param  int  $equipmentId  The equipment ID to check
     * @param  int  $targetEventId  The target event ID
     * @param  int|null  $targetConfigId  The target event configuration, to find stations already using it as their primary radio
     * @return array{available: bool, reason: string|null, existing: EquipmentEvent|null}
     */
    protected function checkEquipmentAvailability(int $equipmentId, int $targetEventId, ?int $targetConfigId = null): array
    {
        $equipment = Equipment::withTrashed()->find($equipmentId);
        $targetEvent = Event::find($targetEventId);

        $reason = match (true) {
            $equipment === null => 'Equipment not found.',
            $equipment->trashed() => 'Equipment has been deleted.',
            $targetEvent === null => 'Target event not found.',
            default => $this->primaryRadioReason($equipmentId, $targetConfigId ?? $targetEvent->eventConfiguration?->id),
        };

        $existing = null;

        if ($reason === null) {
            $existing = EquipmentEvent::query()
                ->where('equipment_id', $equipmentId)
                ->where('event_id', $targetEventId)
                ->with('station')
                ->first();

            $reason = $existing !== null
                ? $this->existingCommitmentReason($existing)
                : $this->overlappingCommitmentReason($equipmentId, $targetEvent);
        }

        return $reason === null
            ? ['available' => true, 'reason' => null, 'existing' => $existing]
            : ['available' => false, 'reason' => $reason, 'existing' => null];
    }

    /**
     * Why the gear can't be added because it's already a station's primary
     * radio in the target event, or null if it isn't.
     */
    private function primaryRadioReason(int $equipmentId, ?int $targetConfigId): ?string
    {
        $primaryAt = $targetConfigId === null ? null : Station::query()
            ->where('event_configuration_id', $targetConfigId)
            ->where('radio_equipment_id', $equipmentId)
            ->value('name');

        return $primaryAt === null ? null : "Already the primary radio at {$primaryAt} in the target event.";
    }

    /**
     * Why the gear's existing commitment to the target event rules it out, or
     * null if the clone can reuse that commitment.
     */
    private function existingCommitmentReason(EquipmentEvent $existing): ?string
    {
        if (in_array($existing->status, ['cancelled', 'returned', ...self::MISSING_STATUSES], true)) {
            return "Marked {$existing->status} for the target event.";
        }

        if ($existing->station_id !== null) {
            return 'This gear is already committed to the target event at '.($existing->station?->name ?? 'another station').'.';
        }

        return null;
    }

    /**
     * Why the gear can't be committed because another event that overlaps the
     * target already has it, or null if none does.
     */
    private function overlappingCommitmentReason(int $equipmentId, Event $targetEvent): ?string
    {
        if (! app(EquipmentCommitmentGuard::class)->hasOverlappingCommitment($equipmentId, $targetEvent)) {
            return null;
        }

        $conflictingEvent = EquipmentEvent::query()
            ->where('equipment_id', $equipmentId)
            ->where('event_id', '!=', $targetEvent->id)
            ->whereNotIn('status', ['cancelled', 'returned'])
            ->whereHas('event', fn ($query) => $query
                ->where('start_time', '<=', $targetEvent->end_time)
                ->where('end_time', '>=', $targetEvent->start_time))
            ->with('event')
            ->first()?->event;

        return 'Already committed to an overlapping event ('.($conflictingEvent->name ?? 'another event').').';
    }

    /**
     * Detect all equipment conflicts for a source station against target event.
     *
     * @param  Station  $sourceStation  The source station to check
     * @param  int  $targetEventId  The target event configuration ID
     * @return array<array{equipment_id: int, equipment_type: string, make_model: string, reason: string}>
     */
    public function detectEquipmentConflicts(Station $sourceStation, int $targetEventId): array
    {
        $targetConfig = EventConfiguration::with('event')->find($targetEventId);

        if (! $targetConfig?->event) {
            return [[
                'equipment_id' => 0,
                'make_model' => 'N/A',
                'reason' => 'Target event not found.',
            ]];
        }

        return array_map(
            fn (array $conflict): array => array_diff_key($conflict, ['station_name' => true]),
            $this->planStation($sourceStation, $targetConfig, true)['conflicts']
        );
    }

    /**
     * Create a new equipment event assignment.
     *
     * @param  Equipment  $equipment  The equipment to assign
     * @param  int  $eventId  The event ID
     * @param  int  $stationId  The station ID
     * @param  User  $user  The user making the assignment
     * @return EquipmentEvent|null The created assignment or null on failure
     */
    protected function createEquipmentAssignment(
        Equipment $equipment,
        int $eventId,
        int $stationId,
        User $user
    ): ?EquipmentEvent {
        try {
            $equipmentEvent = EquipmentEvent::create([
                'equipment_id' => $equipment->id,
                'event_id' => $eventId,
                'station_id' => $stationId,
                'status' => 'committed',
                'committed_at' => now(),
                'assigned_by_user_id' => $user->id,
                'status_changed_at' => now(),
                'status_changed_by_user_id' => $user->id,
            ]);

            Log::debug('Equipment assignment created', [
                'equipment_id' => $equipment->id,
                'event_id' => $eventId,
                'station_id' => $stationId,
                'equipment_event_id' => $equipmentEvent->id,
            ]);

            return $equipmentEvent;
        } catch (\Exception $e) {
            Log::error('Failed to create equipment assignment', [
                'equipment_id' => $equipment->id,
                'event_id' => $eventId,
                'station_id' => $stationId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Preview what would happen when cloning stations.
     *
     * This method does NOT create any records - it only returns
     * information about what would be cloned and any conflicts.
     *
     * @param  int  $sourceEventId  The source event configuration ID
     * @param  int  $targetEventId  The target event configuration ID
     * @param  array<int>  $stationIds  Array of station IDs to preview
     * @param  bool  $includeEquipment  Whether to include equipment analysis
     * @return array{
     *     valid: bool,
     *     stations: array<array{id: int, name: string, is_gota: bool, equipment_count: int}>,
     *     conflicts: array<array{equipment_id: int, equipment_type: string, make_model: string, reason: string, station_name: string}>,
     *     warnings: array<string>,
     *     errors: array<string>
     * }
     */
    public function previewClone(
        int $sourceEventId,
        int $targetEventId,
        array $stationIds,
        bool $includeEquipment = true
    ): array {
        $preview = [
            'valid' => false,
            'stations' => [],
            'conflicts' => [],
            'warnings' => [],
            'errors' => [],
        ];

        // Validate inputs
        $validationErrors = $this->validateInputs($sourceEventId, $targetEventId, $stationIds);

        if (! empty($validationErrors)) {
            $preview['errors'] = $validationErrors;

            return $preview;
        }

        $stations = Station::query()
            ->whereIn('id', $stationIds)
            ->where('event_configuration_id', $sourceEventId)
            ->with('primaryRadio')
            ->orderBy('name')
            ->get();

        // Check for GOTA conflict
        $targetHasGota = Station::query()
            ->where('event_configuration_id', $targetEventId)
            ->where('is_gota', true)
            ->exists();

        $sourceHasGota = $stations->where('is_gota', true)->isNotEmpty();

        if ($targetHasGota && $sourceHasGota) {
            $preview['warnings'][] = 'The target event already has a GOTA station. Any GOTA stations you copy will be non-GOTA.';
        }

        $targetEventConfig = EventConfiguration::with('event')->find($targetEventId);

        foreach ($stations as $station) {
            $plan = $targetEventConfig?->event
                ? $this->planStation($station, $targetEventConfig, $includeEquipment)
                : ['radio_id' => null, 'equipment' => [], 'conflicts' => []];

            $preview['stations'][] = [
                'id' => $station->id,
                'name' => $station->name,
                'is_gota' => $station->is_gota,
                'equipment_count' => count($plan['equipment']) + ($plan['radio_id'] !== null ? 1 : 0),
            ];

            $preview['conflicts'] = [...$preview['conflicts'], ...$plan['conflicts']];
        }

        $preview['valid'] = true;

        return $preview;
    }
}
