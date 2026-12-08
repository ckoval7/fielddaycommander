<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Aggregate\Concerns;

use App\Enums\PowerSource;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\OperatingClass;
use App\Models\Section;
use App\Services\AggregateEntryService;
use App\Support\EventSections;
use Illuminate\Support\Collection;
use Illuminate\Validation\Validator;
use Livewire\Attributes\Computed;

/**
 * The entry half of the home-entry form, shared by the join page and the
 * member's own entry settings: callsign, where they operate (the class),
 * section, power and the few extra details some classes need.
 *
 * The component provides clubEvent() (the club event the entry scores for)
 * and editingConfiguration() (the entry being changed, or null when joining).
 */
trait EditsHomeEntry
{
    /**
     * Plain-language choices for where a member operates, in the order the
     * form shows them, keyed by class code. A and F sit under "other".
     *
     * @var array<string, array{label: string, hint: string, icon: string, other: bool}>
     */
    public const LOCATION_CHOICES = [
        'D' => ['label' => 'At home on commercial power', 'hint' => 'Your home station on utility power', 'icon' => 'phosphor-house-line', 'other' => false],
        'E' => ['label' => 'At home on emergency power', 'hint' => 'Battery, generator, or solar power at home', 'icon' => 'phosphor-battery-charging', 'other' => false],
        'B' => ['label' => 'Portable outdoors', 'hint' => 'One or two people at a park, campsite, or summit', 'icon' => 'phosphor-tent', 'other' => false],
        'C' => ['label' => 'Mobile', 'hint' => 'From a car, truck, or other vehicle', 'icon' => 'phosphor-car', 'other' => false],
        'A' => ['label' => 'Portable group', 'hint' => 'Three or more people at a temporary station', 'icon' => 'phosphor-users-three', 'other' => true],
        'F' => ['label' => 'Emergency Operations Center', 'hint' => 'At an EOC with the agency\'s permission', 'icon' => 'phosphor-buildings', 'other' => true],
    ];

    /**
     * Watts stored for each power choice. "high" uses the class limit.
     *
     * @var array<string, int>
     */
    public const POWER_WATTS = ['qrp' => 5, 'low' => 100];

    public string $entryCallsign = '';

    public string $classCode = 'D';

    public ?int $sectionId = null;

    public string $power = 'low';

    public string $powerSource = 'commercial_mains';

    public int $transmitters = 1;

    public int $participants = 1;

    public string $gotaCallsign = '';

    abstract protected function clubEvent(): ?Event;

    abstract protected function editingConfiguration(): ?EventConfiguration;

    /**
     * Fill the entry fields from an existing entry.
     */
    protected function fillFromEntry(EventConfiguration $configuration): void
    {
        $this->entryCallsign = $configuration->callsign;
        $this->classCode = $configuration->operatingClass?->code ?? 'D';
        $this->sectionId = $configuration->section_id;
        $this->power = match (true) {
            $configuration->max_power_watts <= self::POWER_WATTS['qrp'] => 'qrp',
            $configuration->max_power_watts <= self::POWER_WATTS['low'] => 'low',
            default => 'high',
        };
        $this->powerSource = $configuration->stations()->orderBy('id')->value('power_source')?->value
            ?? ($configuration->uses_commercial_power ? PowerSource::CommercialMains->value : PowerSource::Battery->value);
        $this->transmitters = $configuration->transmitter_count;
        $this->participants = $configuration->participant_count_override ?? 1;
        $this->gotaCallsign = $configuration->gota_callsign ?? '';
    }

    /**
     * The Field Day classes on offer, each with its plain-language choice.
     *
     * @return Collection<int, array{code: string, label: string, hint: string, icon: string, other: bool}>
     */
    #[Computed]
    public function locationChoices(): Collection
    {
        $codes = OperatingClass::query()
            ->where('event_type_id', $this->clubEvent()?->event_type_id)
            ->pluck('code')
            ->all();

        return collect(self::LOCATION_CHOICES)
            ->only($codes)
            ->map(fn (array $choice, string $code): array => ['code' => $code, ...$choice])
            ->values();
    }

    /**
     * @return Collection<int, Section>
     */
    #[Computed]
    public function sections(): Collection
    {
        return Section::query()
            ->where('is_active', true)
            ->whereNotIn('code', EventSections::foldedCodesForType('FD'))
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    #[Computed]
    public function powerSourceOptions(): array
    {
        return collect(PowerSource::cases())
            ->reject(fn (PowerSource $source): bool => $this->classCode === 'E' && $source === PowerSource::CommercialMains)
            ->map(fn (PowerSource $source): array => ['id' => $source->value, 'name' => $source->label()])
            ->values()
            ->all();
    }

    #[Computed]
    public function selectedClass(): ?OperatingClass
    {
        return OperatingClass::query()
            ->where('event_type_id', $this->clubEvent()?->event_type_id)
            ->where('code', $this->classCode)
            ->first();
    }

    /**
     * The class's power limit in watts, or null when the licence is the limit.
     */
    #[Computed]
    public function powerLimit(): ?int
    {
        $club = $this->clubEvent();

        return $club === null ? null : app(AggregateEntryService::class)->powerLimit($club, $this->selectedClass);
    }

    /**
     * Whether the class asks which power source the station runs on. Class D
     * is commercial power by definition.
     */
    public function asksPowerSource(): bool
    {
        return $this->classCode !== 'D';
    }

    public function updatedClassCode(): void
    {
        unset($this->selectedClass, $this->powerLimit, $this->powerSourceOptions);

        if ($this->classCode === 'E' && $this->powerSource === PowerSource::CommercialMains->value) {
            $this->powerSource = PowerSource::Battery->value;
        }

        if (! ($this->selectedClass?->allows_gota ?? false)) {
            $this->gotaCallsign = '';
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function entryRules(): array
    {
        return [
            'entryCallsign' => ['required', 'string', 'max:12', 'regex:/^[A-Za-z0-9\/]+$/'],
            'classCode' => ['required', 'string', 'in:'.implode(',', array_keys(self::LOCATION_CHOICES))],
            'sectionId' => ['required', 'integer', 'exists:sections,id'],
            'power' => ['required', 'in:qrp,low,high'],
            'powerSource' => ['required', 'in:'.implode(',', array_map(fn (PowerSource $source): string => $source->value, PowerSource::cases()))],
            'transmitters' => ['required', 'integer', 'min:1', 'max:99'],
            'participants' => ['required', 'integer', 'min:1', 'max:999'],
            'gotaCallsign' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9\/]*$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function entryMessages(): array
    {
        return [
            'entryCallsign.regex' => 'Use only letters, numbers, and slashes in your call sign.',
            'sectionId.required' => 'Choose the ARRL section where your station is located.',
        ];
    }

    /**
     * Checks that need the club event: the call must be the member's own,
     * the class must be one this event offers, and the power must fit it.
     */
    protected function validateEntryAgainstClub(Validator $validator): void
    {
        $club = $this->clubEvent();

        if ($club === null) {
            return;
        }

        $taken = app(AggregateEntryService::class)->takenCallsigns($club, $this->editingConfiguration());

        if (AggregateEntryService::collidesWith($this->entryCallsign, $taken)) {
            $validator->errors()->add('entryCallsign', 'That call or a variant is already in use for this event. Enter your own call sign.');
        }

        if ($this->selectedClass === null) {
            $validator->errors()->add('classCode', 'Choose where you\'ll operate.');
        }

        if ($this->power === 'high' && $this->powerLimit !== null && $this->powerLimit <= self::POWER_WATTS['low']) {
            $validator->errors()->add('power', 'Choose a power level of '.$this->powerLimit.' W or less for this class.');
        }

        if ($this->gotaCallsign !== '' && strcasecmp($this->gotaCallsign, $this->entryCallsign) === 0) {
            $validator->errors()->add('gotaCallsign', 'Enter a GOTA call sign different from your main call.');
        }
    }

    /**
     * Values for AggregateEntryService::createEntry() and updateEntry().
     *
     * @return array<string, mixed>
     */
    protected function entryValues(): array
    {
        return [
            'callsign' => $this->entryCallsign,
            'operating_class_id' => $this->selectedClass?->id,
            'transmitter_count' => $this->transmitters,
            'section_id' => $this->sectionId,
            'max_power_watts' => self::POWER_WATTS[$this->power] ?? ($this->powerLimit ?? 1500),
            'power_source' => $this->asksPowerSource() ? $this->powerSource : null,
            'gota_callsign' => $this->selectedClass?->allows_gota ? $this->gotaCallsign : null,
            'participant_count_override' => $this->participants,
        ];
    }
}
