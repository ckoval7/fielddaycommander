<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Stations;

use App\Enums\PowerSource;
use App\Models\Equipment;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\OperatingSession;
use App\Models\Station;
use App\Scoring\Dto\Nomenclature;
use App\Services\EquipmentCommitmentGuard;
use App\Services\EventContextService;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

class StationForm extends Component
{
    use AuthorizesRequests;

    private const STATION_TYPE_ERROR = 'A station can only be one type: GOTA, VHF/UHF Only, or Satellite.';

    // Modal state
    // Station being edited (null for create mode)
    public ?int $stationId = null;

    // Active tab for edit mode
    public string $activeTab = 'configuration';

    // Form fields
    public string $name = '';

    public ?string $hostname = null;

    public ?string $tactical_callsign = null;

    public ?string $location = null;

    public ?string $rx_frequency = null;

    public ?string $tx_frequency = null;

    public ?string $tone = null;

    public ?string $comms_mode = null;

    public ?int $event_configuration_id = null;

    public ?int $radio_equipment_id = null;

    public bool $is_gota = false;

    public bool $is_vhf_only = false;

    public bool $is_satellite = false;

    public ?int $max_power_watts = null;

    public ?string $power_source_description = null;

    public ?string $power_source = null;

    // Available radios for searchable select
    public Collection $availableRadios;

    public function mount(?Station $station = null): void
    {
        // Convert Station model to ID if provided (from route parameter)
        $this->stationId = $station?->id;

        if ($this->stationId) {
            $this->loadStation();
            $this->authorize('update', $station);

            // Open specific tab if requested via query parameter
            $requestedTab = request()->query('tab');
            if ($requestedTab && in_array($requestedTab, ['configuration', 'equipment', 'activity'])) {
                $this->activeTab = $requestedTab;
            }
        } else {
            $this->authorize('create', Station::class);
            // Default to context event (session-overridden or active event)
            $activeEvent = app(EventContextService::class)->getContextEvent();
            if ($activeEvent) {
                $this->event_configuration_id = $activeEvent->eventConfiguration?->id;
            }
        }

        // Initialize available radios
        $this->searchRadios();
    }

    private function loadStation(): void
    {
        $station = Station::with('eventConfiguration', 'primaryRadio')->findOrFail($this->stationId);

        $this->name = $station->name;
        $this->hostname = $station->hostname;
        $this->tactical_callsign = $station->tactical_callsign;
        $this->location = $station->location;
        $this->rx_frequency = $station->rx_frequency;
        $this->tx_frequency = $station->tx_frequency;
        $this->tone = $station->tone;
        $this->comms_mode = $station->comms_mode;
        $this->event_configuration_id = $station->event_configuration_id;
        $this->radio_equipment_id = $station->radio_equipment_id;
        $this->is_gota = $station->is_gota;
        $this->is_vhf_only = $station->is_vhf_only;
        $this->is_satellite = $station->is_satellite;
        $this->max_power_watts = $station->max_power_watts;
        $this->power_source_description = $station->power_source_description;
        $this->power_source = $station->power_source?->value;
    }

    #[Computed]
    public function events()
    {
        return Event::with('eventConfiguration')
            ->whereHas('eventConfiguration')
            ->where('is_active', true)
            ->orderBy('start_time', 'desc')
            ->get()
            ->map(fn ($event) => [
                'id' => $event->eventConfiguration->id,
                'name' => $event->name.' ('.$event->start_time->format('M d, Y').')',
            ]);
    }

    #[Computed]
    public function selectedEvent(): ?EventConfiguration
    {
        if (! $this->event_configuration_id) {
            return null;
        }

        return EventConfiguration::with('operatingClass')->find($this->event_configuration_id);
    }

    /**
     * Whether the selected event is a scored contest. Unscored events have no
     * station types, power limits or power bonuses, so the form hides them.
     */
    #[Computed]
    public function isScoredEvent(): bool
    {
        return $this->selectedEvent?->isScored() ?? true;
    }

    /**
     * The words the selected event uses for a station ("Position" for
     * public service events).
     */
    #[Computed]
    public function terms(): Nomenclature
    {
        return $this->selectedEvent?->event?->nomenclature()
            ?? app(EventContextService::class)->getContextEvent()?->nomenclature()
            ?? new Nomenclature;
    }

    /**
     * The event's planned maximum power, held to the operating class limit of
     * the event's rulebook when that is lower, or null with no event chosen
     * or an unscored event.
     */
    #[Computed]
    public function maxPowerLimit(): ?int
    {
        $config = $this->selectedEvent;

        if ($config === null || ! $this->isScoredEvent) {
            return null;
        }

        $limits = array_map('intval', array_filter(
            [$config->max_power_watts, $config->powerCapWatts()],
            fn (mixed $watts): bool => $watts !== null,
        ));

        return $limits === [] ? null : min($limits);
    }

    #[Computed]
    public function allowsGota(): bool
    {
        return $this->selectedEvent?->operatingClass?->allows_gota ?? false;
    }

    #[Computed]
    public function sessions(): \Illuminate\Database\Eloquent\Collection
    {
        if (! $this->stationId) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        return OperatingSession::forStation($this->stationId)
            ->with(['operator', 'band', 'mode'])
            ->orderByDesc('start_time')
            ->get();
    }

    /**
     * Where "Add a radio" goes: the equipment form, which comes back here
     * after saving.
     */
    #[Computed]
    public function addRadioUrl(): string
    {
        $here = $this->stationId
            ? route('stations.edit', $this->stationId, absolute: false)
            : route('stations.create', absolute: false);

        return route('equipment.create', ['return' => $here]);
    }

    /**
     * Whether any radio exists yet, so a new install is told to add one
     * rather than that every radio is taken.
     */
    #[Computed]
    public function hasAnyRadio(): bool
    {
        return Equipment::query()->where('type', 'radio')->exists();
    }

    /**
     * Whether any radio is left to pick, so the form can say to add one
     * rather than show an empty picker.
     */
    #[Computed]
    public function hasUnassignedRadio(): bool
    {
        if ($this->radio_equipment_id) {
            return true;
        }

        $assignedRadioIds = $this->event_configuration_id
            ? Station::where('event_configuration_id', $this->event_configuration_id)
                ->whereNotNull('radio_equipment_id')
                ->when($this->stationId, fn ($q) => $q->where('id', '!=', $this->stationId))
                ->pluck('radio_equipment_id')
            : collect();

        return Equipment::query()
            ->where('type', 'radio')
            ->whereNotIn('id', $assignedRadioIds)
            ->exists();
    }

    /**
     * The warning to show when the chosen radio is already the primary radio
     * at a station of another event at the same site, or null.
     */
    #[Computed]
    public function radioSiblingWarning(): ?string
    {
        $event = $this->selectedEvent?->event;

        if (! $this->radio_equipment_id || ! $event) {
            return null;
        }

        return app(EquipmentCommitmentGuard::class)->siblingPrimaryRadioWarning($this->radio_equipment_id, $event);
    }

    /**
     * Callsigns of the other events at the same site, keyed by the ID of each
     * radio that is a primary radio at one of their stations.
     *
     * @return array<int, string>
     */
    private function siblingPrimaryRadioCallsigns(): array
    {
        $event = $this->selectedEvent?->event;

        if (! $event) {
            return [];
        }

        $siblingIds = array_values(array_diff($event->siblingEventIds(), [$event->id]));

        if ($siblingIds === []) {
            return [];
        }

        return Station::query()
            ->with('eventConfiguration')
            ->whereNotNull('radio_equipment_id')
            ->whereHas('eventConfiguration', fn ($q) => $q->whereIn('event_id', $siblingIds))
            ->get()
            ->mapWithKeys(fn (Station $station) => [
                $station->radio_equipment_id => $station->eventConfiguration?->callsign ?: $station->name,
            ])
            ->all();
    }

    /**
     * Search for available radio equipment.
     * Called on mount and when user types in the searchable select.
     */
    public function searchRadios(string $value = ''): void
    {
        // Get IDs of radios already assigned as primary to other stations in this event
        $assignedRadioIds = collect();
        if ($this->event_configuration_id) {
            $assignedRadioIds = Station::where('event_configuration_id', $this->event_configuration_id)
                ->whereNotNull('radio_equipment_id')
                ->when($this->stationId, fn ($q) => $q->where('id', '!=', $this->stationId))
                ->pluck('radio_equipment_id');
        }

        $query = Equipment::query()
            ->where('type', 'radio')
            ->whereNotIn('id', $assignedRadioIds)
            ->where(function ($q) use ($value) {
                $q->where('make', 'like', "%{$value}%")
                    ->orWhere('model', 'like', "%{$value}%");
            })
            ->orderBy('make')
            ->orderBy('model')
            ->take(50);

        // Include selected radio if editing
        $selectedRadio = $this->radio_equipment_id
            ? Equipment::where('id', $this->radio_equipment_id)->get()
            : collect();

        $siblingRadioCallsigns = $this->siblingPrimaryRadioCallsigns();

        $this->availableRadios = $query->get()
            ->merge($selectedRadio)
            ->unique('id')
            ->map(function ($equipment) use ($siblingRadioCallsigns) {
                $label = "{$equipment->make} {$equipment->model}";

                // Show power output if available
                if ($equipment->power_output_watts) {
                    $label .= " ({$equipment->power_output_watts}W)";
                }

                // Show owner info
                $label .= ' - '.$equipment->owner_name;

                // Flag radios already in use at a station of a linked event
                if (isset($siblingRadioCallsigns[$equipment->id])) {
                    $label .= ' [Primary radio at '.$siblingRadioCallsigns[$equipment->id].']';
                } elseif ($this->event_configuration_id && $equipment->current_commitment) {
                    // Show current commitment status if assigned to event
                    $commitment = $equipment->current_commitment;
                    if ($commitment->event_id !== $this->selectedEvent?->event_id) {
                        $label .= ' [Committed to '.$commitment->event->name.']';
                    }
                }

                return [
                    'id' => $equipment->id,
                    'name' => $label,
                    'power_output_watts' => $equipment->power_output_watts,
                ];
            });
    }

    public function updated($property): void
    {
        // Clear GOTA flag if event doesn't allow GOTA
        if ($property === 'event_configuration_id' && ! $this->allowsGota) {
            $this->is_gota = false;
        }

        // Mutual exclusivity: only one of GOTA, VHF-only, Satellite can be set
        if ($property === 'is_gota' && $this->is_gota) {
            $this->is_vhf_only = false;
            $this->is_satellite = false;
        }
        if ($property === 'is_vhf_only' && $this->is_vhf_only) {
            $this->is_gota = false;
            $this->is_satellite = false;
        }
        if ($property === 'is_satellite' && $this->is_satellite) {
            $this->is_gota = false;
            $this->is_vhf_only = false;
        }

        // Auto-populate max power from selected radio
        if ($property === 'radio_equipment_id' && $this->radio_equipment_id) {
            $radio = Equipment::find($this->radio_equipment_id);
            if ($radio && $radio->power_output_watts && ! $this->max_power_watts) {
                $this->max_power_watts = $radio->power_output_watts;
            }
        }
    }

    public function save(): void
    {
        try {
            $validated = $this->validate();
        } catch (ValidationException $e) {
            $this->activeTab = 'configuration';

            throw $e;
        }

        $stationData = [
            'name' => $validated['name'],
            'hostname' => $validated['hostname'],
            'tactical_callsign' => $validated['tactical_callsign'] ?: null,
            'location' => $validated['location'] ?: null,
            'rx_frequency' => $validated['rx_frequency'] ?: null,
            'tx_frequency' => $validated['tx_frequency'] ?: null,
            'tone' => $validated['tone'] ?: null,
            'comms_mode' => $validated['comms_mode'] ?: null,
            'event_configuration_id' => $validated['event_configuration_id'],
            'radio_equipment_id' => $validated['radio_equipment_id'],
            'is_gota' => $validated['is_gota'],
            'is_vhf_only' => $validated['is_vhf_only'],
            'is_satellite' => $validated['is_satellite'],
            'max_power_watts' => $validated['max_power_watts']
                ?? Equipment::find($validated['radio_equipment_id'])?->power_output_watts
                ?? 100,
            'power_source_description' => $validated['power_source_description'],
            'power_source' => $validated['power_source'],
        ];

        // Station types only affect contest scoring.
        if (! $this->isScoredEvent) {
            $stationData = array_merge($stationData, ['is_gota' => false, 'is_vhf_only' => false, 'is_satellite' => false]);
        }

        if ($this->stationId) {
            // Update existing station
            $station = Station::findOrFail($this->stationId);
            $station->update($stationData);
            $successMessage = 'Station updated.';
        } else {
            // Create new station
            $station = Station::create($stationData);
            $successMessage = 'Station created.';
        }

        // Emit event to refresh parent list
        $this->dispatch('station-saved');

        unset($this->selectedEvent, $this->radioSiblingWarning);
        $siblingWarning = $this->radioSiblingWarning;

        $toastData = $siblingWarning === null
            ? [
                'title' => 'Success',
                'description' => $successMessage,
                'icon' => 'phosphor-check-circle',
                'css' => 'alert-success',
            ]
            : [
                'title' => $successMessage,
                'description' => $siblingWarning,
                'icon' => 'phosphor-warning',
                'css' => 'alert-warning',
            ];

        if ($this->stationId) {
            // Update: stay on edit page, show toast
            $this->dispatch('toast', $toastData);
        } else {
            // Create: redirect to edit page on Equipment tab
            session()->flash('toast', $toastData);
            $this->redirect(route('stations.edit', $station).'?tab=equipment', navigate: true);
        }
    }

    private function validateGota(mixed $value, \Closure $fail): void
    {
        if (! $value) {
            return;
        }

        if (! $this->allowsGota) {
            $fail('GOTA is not available for the selected event and operating class.');
        }

        if ($this->is_vhf_only || $this->is_satellite) {
            $fail(self::STATION_TYPE_ERROR);
        }

        if ($this->event_configuration_id) {
            $exists = Station::where('event_configuration_id', $this->event_configuration_id)
                ->where('is_gota', true)
                ->when($this->stationId, fn ($q) => $q->where('id', '!=', $this->stationId))
                ->exists();
            if ($exists) {
                $fail('This event already has a GOTA station. Only one GOTA station is allowed per event.');
            }
        }
    }

    protected function rules(): array
    {
        /** VHF-only, satellite and GOTA are mutually exclusive station types. */
        $exclusiveStationType = fn (bool $hasConflict): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($hasConflict): void {
            if ($value && $hasConflict) {
                $fail(self::STATION_TYPE_ERROR);
            }
        };

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('stations', 'name')
                    ->where('event_configuration_id', $this->event_configuration_id)
                    ->whereNull('deleted_at')
                    ->ignore($this->stationId),
            ],
            'hostname' => ['nullable', 'string', 'max:50'],
            'tactical_callsign' => ['nullable', 'string', 'max:50'],
            'location' => ['nullable', 'string', 'max:150'],
            'rx_frequency' => ['nullable', 'string', 'max:20', 'regex:/^[0-9]+(\.[0-9]+)?$/'],
            'tx_frequency' => ['nullable', 'string', 'max:20', 'regex:/^[0-9]+(\.[0-9]+)?$/'],
            'tone' => ['nullable', 'string', 'max:20'],
            'comms_mode' => ['nullable', 'string', 'max:20'],
            'event_configuration_id' => ['required', 'exists:event_configurations,id'],
            'radio_equipment_id' => [
                'required',
                'exists:equipment,id',
                Rule::unique('stations', 'radio_equipment_id')
                    ->where('event_configuration_id', $this->event_configuration_id)
                    ->whereNull('deleted_at')
                    ->ignore($this->stationId),
            ],
            'is_gota' => ['boolean', fn ($attribute, $value, $fail) => $this->validateGota($value, $fail)],
            'is_vhf_only' => ['boolean', $exclusiveStationType($this->is_gota || $this->is_satellite)],
            'is_satellite' => ['boolean', $exclusiveStationType($this->is_gota || $this->is_vhf_only)],
            'max_power_watts' => [
                'nullable',
                'integer',
                'min:1',
                'max:5000',
            ],
            'power_source_description' => ['nullable', 'string', 'max:1000'],
            'power_source' => ['nullable', Rule::in(array_column(PowerSource::cases(), 'value'))],
        ];
    }

    protected function messages(): array
    {
        return [
            'name.required' => 'Please enter a station name.',
            'name.unique' => 'A station with this name already exists for this event.',
            'event_configuration_id.required' => 'Please select an event.',
            'radio_equipment_id.required' => 'Please select a primary radio.',
            'radio_equipment_id.unique' => 'This radio is already assigned as the primary radio for another station in this event.',
            'max_power_watts.min' => 'Power output must be at least 1 watt.',
            'max_power_watts.max' => 'Power output cannot exceed 5000 watts.',
            'rx_frequency.regex' => 'Enter the receive frequency in MHz, e.g. 146.520.',
            'tx_frequency.regex' => 'Enter the transmit frequency in MHz, e.g. 146.520.',
        ];
    }

    public function render(): View
    {
        return view('livewire.stations.station-form')->layout('layouts.app', ['title' => 'Station']);
    }

    /**
     * Get friendly field names for validation messages.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'event_configuration_id' => 'event',
            'radio_equipment_id' => 'primary radio',
            'max_power_watts' => 'max power output',
        ];
    }
}
