<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Stations;

use App\Models\Equipment;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Station;
use App\Services\EventContextService;
use App\Services\StationCloneService;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

class StationClone extends Component
{
    use AuthorizesRequests;

    private const SELECT_STATION_MESSAGE = 'Please select at least one station to clone.';

    // Modal state
    public bool $showModal = false;

    // Step 1: Event selection
    public ?int $sourceEventId = null;

    // Step 2: Station selection
    public array $selectedStationIds = [];

    public bool $selectAll = false;

    // Step 3: Clone options
    public ?int $targetEventId = null;

    public bool $copyEquipmentAssignments = true;

    public ?string $nameSuffix = null;

    // Conflict preview
    public ?array $conflictPreview = null;

    public bool $showConflicts = false;

    public function mount(): void
    {
        $this->authorize('create', Station::class);

        // Default target to context event
        $contextEvent = app(EventContextService::class)->getContextEvent();
        if ($contextEvent) {
            $this->targetEventId = $contextEvent->eventConfiguration?->id;
        }
    }

    /**
     * Get events that have stations for cloning.
     */
    #[Computed]
    public function sourceEvents()
    {
        return Event::query()
            ->excludingHomeEntries()
            ->withoutTrashed()
            ->has('eventConfiguration.stations')
            ->with(['eventConfiguration', 'linkedEvents'])
            ->orderByDesc('start_time')
            ->get()
            ->map(fn ($event) => [
                'id' => $event->id,
                'name' => $event->pickerName().' ('.$event->start_time->format('M d, Y').')',
                'station_count' => $event->eventConfiguration?->stations()->count() ?? 0,
            ]);
    }

    /**
     * Get available events for target (excluding source event).
     */
    #[Computed]
    public function targetEvents()
    {
        return Event::query()
            ->excludingHomeEntries()
            ->withoutTrashed()
            ->whereHas('eventConfiguration')
            ->when($this->sourceEventId, fn ($q) => $q->where('id', '!=', $this->sourceEventId))
            ->where(function ($q) {
                // Only future or active events
                $q->where('start_time', '>=', now())
                    ->orWhere('is_active', true);
            })
            ->with(['eventConfiguration', 'linkedEvents'])
            ->orderBy('start_time')
            ->get()
            ->map(fn ($event) => [
                'id' => $event->eventConfiguration->id,
                'name' => $event->pickerName().' ('.$event->start_time->format('M d, Y').')',
            ]);
    }

    /**
     * Automatically load stations when source event changes.
     */
    public function updatedSourceEventId(): void
    {
        $this->loadStationsFromEvent();
    }

    /**
     * Stations of the selected source event, with how much other gear each
     * would bring along. Computed rather than a public property: Livewire
     * would re-query a public model collection by id on every request and
     * lose the counts.
     *
     * @return Collection<int, Station>
     */
    #[Computed]
    public function availableStations(): Collection
    {
        $eventConfigId = $this->sourceEventId
            ? Event::with('eventConfiguration')->find($this->sourceEventId)?->eventConfiguration?->id
            : null;

        if (! $eventConfigId) {
            return collect();
        }

        return Station::query()
            ->where('event_configuration_id', $eventConfigId)
            ->with('primaryRadio')
            // Gear the clone would bring along, apart from the primary radio
            ->withCount(['additionalEquipment as gear_count' => fn ($query) => $query
                ->whereIn('equipment_event.status', ['committed', 'delivered', 'returned'])
                ->where(fn ($radio) => $radio
                    ->whereNull('stations.radio_equipment_id')
                    ->orWhereColumn('equipment.id', '!=', 'stations.radio_equipment_id'))])
            ->orderBy('name')
            ->get();
    }

    /**
     * Load stations from the selected source event and select them all.
     */
    public function loadStationsFromEvent(): void
    {
        unset($this->availableStations);

        $this->selectAllStations();
    }

    /**
     * Toggle select all stations.
     */
    public function toggleSelectAll(): void
    {
        if ($this->selectAll) {
            $this->selectAllStations();
        } else {
            $this->selectNoStations();
        }
    }

    public function selectAllStations(): void
    {
        $this->selectedStationIds = $this->availableStations->pluck('id')->toArray();
        $this->selectAll = $this->selectedStationIds !== [];
    }

    public function selectNoStations(): void
    {
        $this->selectedStationIds = [];
        $this->selectAll = false;
    }

    /**
     * Update selectAll state when individual checkboxes change.
     */
    public function updatedSelectedStationIds(): void
    {
        $this->selectAll = $this->selectedStationIds !== []
            && count($this->selectedStationIds) === $this->availableStations->count();
    }

    /**
     * Check for conflicts before cloning.
     */
    public function checkForConflicts(): void
    {
        $this->authorize('create', Station::class);

        $this->resetValidation();

        $validated = $this->validate();

        if (empty($validated['selectedStationIds'])) {
            $this->addError('selectedStationIds', self::SELECT_STATION_MESSAGE);

            return;
        }

        // Validate target event is different from source
        $sourceEvent = Event::find($validated['sourceEventId']);
        $targetEventConfig = EventConfiguration::find($validated['targetEventId']);

        if ($sourceEvent->eventConfiguration->id === $targetEventConfig->id) {
            $this->addError('targetEventId', 'Target event must be different from source event.');

            return;
        }

        // Preview clone to detect conflicts
        $service = app(StationCloneService::class);
        $this->conflictPreview = $service->previewClone(
            $sourceEvent->eventConfiguration->id,
            $validated['targetEventId'],
            $validated['selectedStationIds'],
            $validated['copyEquipmentAssignments']
        );

        if (! empty($this->conflictPreview['errors'])) {
            $this->addError('general', implode(' ', $this->conflictPreview['errors']));

            return;
        }

        if (! empty($this->conflictPreview['conflicts'])) {
            $this->showConflicts = true;

            return;
        }

        // The preview found nothing in the way. Anything that changed since
        // is skipped and reported rather than failing the whole clone.
        $this->proceedWithClone(true);
    }

    /**
     * Continue cloning and skip equipment conflicts.
     */
    public function continueWithSkip(): void
    {
        $this->showConflicts = false;
        $this->proceedWithClone(true);
    }

    /**
     * Clone selected stations to target event.
     */
    public function proceedWithClone(bool $skipConflicts = false): void
    {
        $this->authorize('create', Station::class);

        $validated = $this->validate();

        // Get source event configuration
        $sourceEvent = Event::find($validated['sourceEventId']);

        // Use the StationCloneService
        $service = app(StationCloneService::class);
        $result = $service->cloneStations(
            $sourceEvent->eventConfiguration->id,
            $validated['targetEventId'],
            $validated['selectedStationIds'],
            [
                'copy_equipment' => $validated['copyEquipmentAssignments'],
                'name_suffix' => $validated['nameSuffix'],
                'skip_conflicts' => $skipConflicts,
            ]
        );

        $clonedWithWarnings = false;

        if ($result['success'] && $result['stations_cloned'] > 0) {
            $clonedWithWarnings = $this->announceClonedStations($result);
        }

        // Warnings already shown in the success toast aren't repeated
        $toasts = [
            ['Warning', 'phosphor-warning', 'alert-warning', $clonedWithWarnings ? [] : ($result['warnings'] ?? [])],
            ['Error', 'phosphor-x-circle', 'alert-error', $result['errors'] ?? []],
        ];

        foreach ($toasts as [$title, $icon, $css, $messages]) {
            foreach ($messages as $message) {
                $this->dispatch('toast', [
                    'title' => $title,
                    'description' => $message,
                    'icon' => $icon,
                    'css' => $css,
                ]);
            }
        }

        if (! $result['success']) {
            $this->addError('general', 'Unable to clone stations. Please review the errors and try again.');
        }
    }

    /**
     * Show the success toast with a summary of what was cloned, then close the
     * modal. Toasts show one at a time, so warnings go in the same toast
     * rather than replacing it. Returns whether the toast carried warnings.
     *
     * @param  array<string, mixed>  $result
     */
    private function announceClonedStations(array $result): bool
    {
        $description = sprintf(
            "Stations Created: %d\nEquipment Assigned: %d%s",
            $result['stations_cloned'],
            $result['equipment_assigned'],
            $result['equipment_skipped'] > 0 ? "\nEquipment Skipped: {$result['equipment_skipped']} (conflicts)" : ''
        );

        $withWarnings = ! empty($result['warnings']);

        $this->dispatch('toast', [
            'title' => 'Stations Cloned',
            'description' => $withWarnings
                ? $description."\n".implode("\n", $result['warnings'])
                : $description,
            'icon' => $withWarnings ? 'phosphor-warning' : 'phosphor-check-circle',
            'css' => $withWarnings ? 'alert-warning' : 'alert-success',
            'timeout' => $withWarnings ? 8000 : 3000,
        ]);

        // Emit event to parent component
        $this->dispatch('stations-cloned');

        $this->closeModal();

        return $withWarnings;
    }

    /**
     * Open the clone modal.
     */
    #[On('open-clone-modal')]
    public function openModal(): void
    {
        $this->resetForm();
        $this->showModal = true;
    }

    /**
     * Close the clone modal.
     */
    public function closeModal(): void
    {
        $this->showModal = false;
        $this->resetForm();
    }

    /**
     * Cancel conflict preview and return to clone options.
     */
    public function cancelConflictPreview(): void
    {
        $this->showConflicts = false;
        $this->conflictPreview = null;
    }

    /**
     * Get icon name for equipment type.
     */
    public function getEquipmentIcon(string $type): string
    {
        return Equipment::typeIcon($type);
    }

    /**
     * Reset form to initial state.
     */
    public function resetForm(): void
    {
        $this->reset([
            'sourceEventId',
            'selectedStationIds',
            'selectAll',
            'nameSuffix',
            'copyEquipmentAssignments',
            'conflictPreview',
            'showConflicts',
        ]);

        unset($this->availableStations);
        $this->copyEquipmentAssignments = true;

        // Reset to context event (session-overridden or active event)
        $activeEvent = app(EventContextService::class)->getContextEvent();
        if ($activeEvent) {
            $this->targetEventId = $activeEvent->eventConfiguration?->id;
        }
    }

    /**
     * Validation rules.
     */
    protected function rules(): array
    {
        return [
            'sourceEventId' => ['required', 'exists:events,id'],
            'selectedStationIds' => ['required', 'array', 'min:1'],
            'selectedStationIds.*' => ['exists:stations,id'],
            'targetEventId' => ['required', 'exists:event_configurations,id'],
            'copyEquipmentAssignments' => ['boolean'],
            'nameSuffix' => ['nullable', 'string', 'max:50'],
        ];
    }

    /**
     * Validation messages.
     */
    protected function messages(): array
    {
        return [
            'sourceEventId.required' => 'Please select a source event.',
            'selectedStationIds.required' => self::SELECT_STATION_MESSAGE,
            'selectedStationIds.min' => self::SELECT_STATION_MESSAGE,
            'targetEventId.required' => 'Please select a target event.',
            'nameSuffix.max' => 'Name suffix must not exceed 50 characters.',
        ];
    }

    /**
     * Render the component view.
     */
    public function render(): View
    {
        return view('livewire.stations.station-clone', [
            'sourceEvents' => $this->sourceEvents,
            'targetEvents' => $this->targetEvents,
            'availableStations' => $this->availableStations,
        ])->layout('layouts.app', ['title' => 'Clone Stations']);
    }

    /**
     * Get friendly field names for validation messages.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'sourceEventId' => 'source event',
            'selectedStationIds.*' => 'station',
            'targetEventId' => 'target event',
        ];
    }
}
