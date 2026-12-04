<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Events;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\OperatingClass;
use App\Models\Organization;
use App\Models\SavedLocation;
use App\Models\Section;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftRole;
use App\Scoring\ClassPowerLimits;
use App\Scoring\Contracts\FieldDayRuleSet;
use App\Scoring\Contracts\RuleSet;
use App\Scoring\Dto\PowerContext;
use App\Scoring\PowerMultiplierTiers;
use App\Scoring\RuleSetFactory;
use App\Support\EventSections;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class EventForm extends Component
{
    use AuthorizesRequests;

    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * Fields that can't change once the event is locked, with the label shown to the user.
     *
     * @var array<string, string>
     */
    private const POWER_SOURCES = 'power sources';

    /**
     * Form properties copied from and to a saved location, keyed by the
     * saved location's column name.
     *
     * @var array<string, string>
     */
    private const SAVED_LOCATION_PROPERTIES = [
        'grid_square' => 'gridSquare',
        'latitude' => 'latitude',
        'longitude' => 'longitude',
        'city' => 'city',
        'state' => 'state',
        'section_id' => 'section_id',
        'talk_in_frequency' => 'talk_in_frequency',
        'public_directions' => 'public_directions',
        'guestbook_detection_radius' => 'guestbook_detection_radius',
        'guestbook_local_subnets' => 'guestbook_local_subnets',
    ];

    /**
     * Fields that count as "a location was typed" for the save offer.
     *
     * @var list<string>
     */
    private const LOCATION_PROPERTIES = ['gridSquare', 'latitude', 'longitude', 'city', 'state'];

    private const LOCKED_FIELDS = [
        'event_type_id' => 'event type',
        'start_time' => 'start date',
        'callsign' => 'callsign',
        'operating_class_id' => 'operating class',
        'transmitter_count' => 'transmitter count',
        'max_power_watts' => 'maximum power',
        'uses_commercial_power' => self::POWER_SOURCES,
        'uses_generator' => self::POWER_SOURCES,
        'uses_battery' => self::POWER_SOURCES,
        'uses_solar' => self::POWER_SOURCES,
        'uses_wind' => self::POWER_SOURCES,
        'uses_water' => self::POWER_SOURCES,
        'uses_methane' => self::POWER_SOURCES,
        'uses_alternate_power' => self::POWER_SOURCES,
        'uses_other_power' => self::POWER_SOURCES,
        'has_gota_station' => 'GOTA station',
        'gota_callsign' => 'GOTA callsign',
    ];

    // Form mode: 'create', 'edit', or 'clone'
    #[Locked]
    public string $mode = 'create';

    #[Locked]
    public ?int $eventId = null;

    // Section 1: Event Information
    public ?string $name = null;

    public ?int $event_type_id = null;

    public ?string $start_time = null;

    public ?string $end_time = null;

    public ?int $year = null;

    public ?string $rules_version = null;

    /**
     * The year was typed by hand, so the event name and start date no longer
     * set it.
     */
    public bool $yearEdited = false;

    /**
     * A rules version was picked by hand, so a new year keeps it instead of
     * switching to that year's default.
     */
    public bool $rulesVersionPicked = false;

    /**
     * The year before the field's current update, kept between the updating
     * and updated hooks of one request.
     */
    private ?int $previousYear = null;

    /**
     * Field Day Class A, B or F only: setup began before the contest started, so
     * the station may operate just 24 consecutive hours from its first
     * contact (rule 3.2). Other classes always have that limit.
     */
    public bool $setup_started_early = false;

    /**
     * The primary event this one runs at the same site as, or null.
     */
    public int|string|null $linked_event_id = null;

    /**
     * Whether other events are linked to this one, which stops it being
     * linked itself (one level only).
     */
    #[Locked]
    public bool $hasLinkedEvents = false;

    /**
     * Shown when linking would delete this event's own (empty) shifts.
     */
    public bool $showDeleteShiftsModal = false;

    /**
     * Set by the confirm button in the delete-shifts modal.
     */
    #[Locked]
    public bool $deleteShiftsConfirmed = false;

    /**
     * How many shifts the delete-shifts modal asked about.
     */
    #[Locked]
    public int $shiftsToDelete = 0;

    // Section 2: Station Configuration
    public ?string $callsign = null;

    public ?string $club_name = null;

    public ?int $section_id = null;

    public ?int $operating_class_id = null;

    public ?int $transmitter_count = 1;

    // Section 3: Power Configuration
    public ?int $max_power_watts = null;

    public bool $uses_commercial_power = false;

    public bool $uses_generator = false;

    public bool $uses_battery = false;

    public bool $uses_solar = false;

    public bool $uses_wind = false;

    public bool $uses_water = false;

    public bool $uses_methane = false;

    public bool $uses_alternate_power = false;

    public ?string $uses_other_power = null;

    // Section 4: GOTA Station
    public bool $has_gota_station = false;

    public ?string $gota_callsign = null;

    // Section 2: Event Location (all optional)
    public ?string $gridSquare = null;

    public ?float $latitude = null;

    public ?float $longitude = null;

    public ?string $city = null;

    public ?string $state = null;

    public ?string $talk_in_frequency = null;

    /**
     * The saved location the location fields were copied from, if any.
     */
    public ?int $saved_location_id = null;

    /**
     * Typed location matching no saved location: save it as a new one.
     */
    public bool $saveNewLocation = false;

    /**
     * Location changed after picking a saved one: 'none', 'update' or 'new'.
     */
    public string $changedLocationChoice = 'none';

    /**
     * Name for a new saved location, prefilled from the city.
     */
    public ?string $newLocationName = null;

    /**
     * Whether the location fields were changed in this form, so the save
     * offer only appears after someone actually edits the location.
     */
    public bool $locationEdited = false;

    /**
     * Whether the location name was typed, so it stops following the city.
     */
    public bool $locationNameEdited = false;

    // Public visitor details (all optional)
    public bool $is_open_to_public = false;

    public ?string $public_directions = null;

    public ?string $public_visiting_hours = null;

    public ?string $public_contact_email = null;

    public ?string $public_contact_phone = null;

    public ?string $public_website_url = null;

    public ?string $public_description = null;

    // Section 5: Guestbook Settings
    public bool $guestbook_enabled = false;

    public ?int $guestbook_detection_radius = 500;

    public ?string $guestbook_local_subnets = null;

    // State tracking
    #[Locked]
    public bool $isLocked = false;

    #[Locked]
    public bool $rulesVersionLocked = false;

    /**
     * Labels of locked fields whose edits were discarded during this save.
     *
     * @var list<string>
     */
    private array $discardedLockedFields = [];

    private ?Event $event = null;

    private ?EventConfiguration $configuration = null;

    public function mount(?int $eventId = null, ?string $mode = null): void
    {
        $this->resolveMode($eventId, $mode);
        $this->authorizeMode();
        $this->initializeEventData();
    }

    /**
     * Detect mode from parameter, route name, or default to create.
     */
    private function resolveMode(?int $eventId, ?string $mode): void
    {
        if ($eventId) {
            $this->eventId = $eventId;
        }

        if ($mode) {
            $this->mode = $mode;
        } elseif ($eventId) {
            $routeName = request()->route()?->getName();
            $this->mode = $routeName === 'events.clone' ? 'clone' : 'edit';
        } else {
            $this->mode = 'create';
        }
    }

    /**
     * Authorize the current mode.
     */
    private function authorizeMode(): void
    {
        match ($this->mode) {
            'create', 'clone' => $this->authorize('create-events'),
            'edit' => $this->authorize('edit-events'),
            default => null,
        };
    }

    /**
     * Load event data or set defaults based on the current mode.
     */
    private function initializeEventData(): void
    {
        if ($this->eventId && ($this->mode === 'edit' || $this->mode === 'clone')) {
            $this->loadEvent();

            if ($this->mode === 'clone') {
                $this->prepareClone();
            }

            // A stored year that the name and start date don't point to was
            // typed by hand, so renaming the event keeps it.
            $this->yearEdited = $this->year !== null && $this->year !== $this->detectedYear();
        }

        if ($this->mode === 'create') {
            $this->year = now()->year;
            $this->prefillFromOrganization();
        }

        $this->defaultRulesVersionIfUnset();
    }

    /**
     * The year the name or start date points to, name first.
     */
    private function detectedYear(): ?int
    {
        return $this->yearInName() ?? $this->startTimeYear();
    }

    private function yearInName(): ?int
    {
        return $this->name !== null && preg_match('/(?<!\d)(20\d{2})(?!\d)/', $this->name, $matches)
            ? (int) $matches[1]
            : null;
    }

    private function startTimeYear(): ?int
    {
        if (blank($this->start_time)) {
            return null;
        }

        try {
            return Carbon::parse($this->start_time)->year;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Set the event year. Unless a rules version was picked by hand, an event
     * still on the old year's default rules moves to the new year's default.
     */
    private function changeYear(?int $year, bool $autofillDates): void
    {
        if ($year === null || $year === $this->year) {
            return;
        }

        $previousDefault = $this->defaultRuleSet()?->version();
        $this->year = $year;

        $onDefaultRules = $this->rules_version === null || $this->rules_version === $previousDefault;

        if (! $this->rulesVersionLocked && ! $this->rulesVersionPicked && $onDefaultRules) {
            $this->rules_version = null;
            $this->defaultRulesVersionIfUnset();
        }

        if ($autofillDates && $this->mode !== 'edit') {
            $this->autofillEventDates();
        }
    }

    private function defaultRulesVersionIfUnset(): void
    {
        if ($this->rules_version !== null || $this->year === null) {
            return;
        }

        $this->rules_version = $this->defaultRuleSet()?->version();
    }

    /**
     * Registered rules versions for the selected event type.
     *
     * @return array<int, string>
     */
    protected function availableRulesVersions(): array
    {
        if (! $this->event_type_id) {
            return [];
        }

        $code = EventType::query()->whereKey($this->event_type_id)->value('code');

        return $code ? app(RuleSetFactory::class)->versionsFor($code) : [];
    }

    #[Computed]
    public function rulesVersionOptions(): array
    {
        $versions = $this->availableRulesVersions();

        $options = array_map(fn (string $v) => ['id' => $v, 'name' => $v], $versions);

        if ($this->rules_version !== null && ! in_array($this->rules_version, $versions, true)) {
            array_unshift($options, ['id' => $this->rules_version, 'name' => $this->rules_version.' (not registered)']);
        }

        return $options;
    }

    private function prefillFromOrganization(): void
    {
        $organizationId = Setting::get('default_organization_id');

        if (! $organizationId) {
            return;
        }

        $organization = Organization::find($organizationId);

        if (! $organization) {
            return;
        }

        $this->callsign = $organization->callsign;
        $this->club_name = $organization->name;
    }

    private function loadEvent(): void
    {
        $this->event = Event::with('eventConfiguration', 'eventType')->findOrFail($this->eventId);
        $this->configuration = $this->event->eventConfiguration;

        // Load event fields
        $this->name = $this->event->name;
        $this->event_type_id = $this->event->event_type_id;
        $this->start_time = $this->event->start_time?->format(self::DATETIME_FORMAT);
        $this->end_time = $this->event->end_time?->format(self::DATETIME_FORMAT);
        $this->year = $this->event->year;
        $this->rules_version = $this->event->rules_version;
        $this->setup_started_early = (bool) $this->event->setup_started_early;
        $this->linked_event_id = $this->event->linked_event_id;
        $this->hasLinkedEvents = $this->event->linkedEvents()->exists();
        $this->rulesVersionLocked = $this->event->start_time !== null
            && $this->event->start_time <= appNow();

        // Load configuration fields if they exist
        if ($this->configuration) {
            $this->callsign = $this->configuration->callsign;
            $this->club_name = $this->configuration->club_name;
            $this->section_id = $this->configuration->section_id;
            $this->operating_class_id = $this->configuration->operating_class_id;
            $this->transmitter_count = $this->configuration->transmitter_count;
            $this->max_power_watts = $this->configuration->max_power_watts;
            $this->uses_commercial_power = $this->configuration->uses_commercial_power;
            $this->uses_generator = $this->configuration->uses_generator;
            $this->uses_battery = $this->configuration->uses_battery;
            $this->uses_solar = $this->configuration->uses_solar;
            $this->uses_wind = $this->configuration->uses_wind;
            $this->uses_water = $this->configuration->uses_water;
            $this->uses_methane = $this->configuration->uses_methane;
            $this->uses_alternate_power = $this->configuration->uses_solar
                || $this->configuration->uses_wind
                || $this->configuration->uses_water
                || $this->configuration->uses_methane;
            $this->uses_other_power = $this->configuration->uses_other_power;
            $this->has_gota_station = $this->configuration->has_gota_station;
            $this->gota_callsign = $this->configuration->gota_callsign;

            // Load location fields
            $this->gridSquare = $this->configuration->grid_square;
            $this->latitude = $this->configuration->latitude;
            $this->longitude = $this->configuration->longitude;
            $this->city = $this->configuration->city;
            $this->state = $this->configuration->state;
            $this->talk_in_frequency = $this->configuration->talk_in_frequency;
            $this->saved_location_id = $this->configuration->saved_location_id !== null
                && SavedLocation::whereKey($this->configuration->saved_location_id)->exists()
                    ? $this->configuration->saved_location_id
                    : null;

            $this->is_open_to_public = (bool) $this->configuration->is_open_to_public;
            $this->public_directions = $this->configuration->public_directions;
            $this->public_visiting_hours = $this->configuration->public_visiting_hours;
            $this->public_contact_email = $this->configuration->public_contact_email;
            $this->public_contact_phone = $this->configuration->public_contact_phone;
            $this->public_website_url = $this->configuration->public_website_url;
            $this->public_description = $this->configuration->public_description;

            // Load guestbook settings
            $this->guestbook_enabled = $this->configuration->guestbook_enabled;
            $this->guestbook_detection_radius = $this->configuration->guestbook_detection_radius ?? 500;
            // Convert array to string for textarea (one CIDR per line)
            $this->guestbook_local_subnets = is_array($this->configuration->guestbook_local_subnets)
                ? implode("\n", $this->configuration->guestbook_local_subnets)
                : $this->configuration->guestbook_local_subnets;

            // Check if locked
            $this->isLocked = $this->configuration->isLocked();
        }
    }

    private function prepareClone(): void
    {
        // Increment year in name (e.g., "Field Day 2025" -> "Field Day 2026")
        if ($this->name && preg_match('/\d{4}/', $this->name, $matches)) {
            $oldYear = (int) $matches[0];
            $newYear = $oldYear + 1;
            $this->name = str_replace((string) $oldYear, (string) $newYear, $this->name);
            $this->year = $newYear;
        }

        // Reset event ID so we create a new one
        $this->eventId = null;

        // Not locked for clone
        $this->isLocked = false;

        // Next year's event doesn't share this year's site link.
        $this->linked_event_id = null;
        $this->hasLinkedEvents = false;

        // Each year's setup is its own: the clone starts with the full period.
        $this->setup_started_early = false;

        // Clear dates, then autofill if Field Day
        $this->start_time = null;
        $this->end_time = null;
        $this->autofillEventDates();
    }

    /**
     * Published operating window for each event type we can prefill.
     *
     * Keyed by event type code. Each entry gives the month whose 4th full
     * weekend the event falls on, the UTC start time on the Saturday, and the
     * UTC end time on the Sunday.
     *
     *  - FD:  ARRL Field Day, 4th full weekend of June, 1800Z Sat to 2059Z Sun.
     *  - WFD: Winter Field Day, 4th full weekend of January, 1600Z Sat to
     *         2159Z Sun (the WFDA SOP's 30-hour operational period).
     *
     * @var array<string, array{month: int, start: array{int, int}, end: array{int, int}}>
     */
    private const OPERATING_WINDOWS = [
        'FD' => ['month' => 6, 'start' => [18, 0], 'end' => [20, 59]],
        'WFD' => ['month' => 1, 'start' => [16, 0], 'end' => [21, 59]],
    ];

    /**
     * Autofill start/end times from the selected event type's published window.
     *
     * No-op for event types with no published window of their own.
     */
    private function autofillEventDates(): void
    {
        if (! $this->event_type_id) {
            return;
        }

        $eventType = EventType::find($this->event_type_id);
        $window = self::OPERATING_WINDOWS[$eventType?->code] ?? null;

        if (! $window) {
            return;
        }

        $year = $this->year ?? (int) now()->year;
        $saturday = $this->fourthFullWeekendSaturday($year, $window['month']);

        $this->start_time = $saturday->copy()
            ->setTime($window['start'][0], $window['start'][1], 0)
            ->format(self::DATETIME_FORMAT);

        $this->end_time = $saturday->copy()
            ->addDay()
            ->setTime($window['end'][0], $window['end'][1], 0)
            ->format(self::DATETIME_FORMAT);
    }

    /**
     * The Saturday of the 4th full weekend in the given month.
     */
    private function fourthFullWeekendSaturday(int $year, int $month): Carbon
    {
        $firstOfMonth = Carbon::create($year, $month, 1);

        $firstSaturday = $firstOfMonth->isSaturday()
            ? $firstOfMonth->copy()
            : $firstOfMonth->copy()->next(Carbon::SATURDAY);

        return $firstSaturday->copy()->addWeeks(3);
    }

    /**
     * Computed setup window start time for display in the form.
     * Only applies to Field Day events with a start time set.
     */
    #[Computed]
    public function setupAllowedFrom(): ?string
    {
        if (! $this->start_time || ! $this->event_type_id) {
            return null;
        }

        $eventType = EventType::find($this->event_type_id);

        return $eventType?->setupAllowedFrom(Carbon::parse($this->start_time))
            ?->format('l, F j, Y \a\t Hi\z');
    }

    /**
     * Whether the selected event type's rulebook scores with a power multiplier.
     *
     * Winter Field Day caps every station at 100 W PEP and has no multiplier,
     * so showing one on the form would misstate how the event is scored.
     */
    #[Computed]
    public function usesPowerMultiplier(): bool
    {
        $rules = $this->selectedRuleSet();

        return $rules === null || $rules instanceof FieldDayRuleSet;
    }

    /**
     * The ruleset the event would be scored under with the form's current
     * event type and rules version, or null when neither resolves one.
     */
    protected function selectedRuleSet(): ?RuleSet
    {
        if ($this->rules_version === null) {
            return $this->defaultRuleSet();
        }

        $code = $this->selectedEventTypeCode();

        return $code === null ? null : app(RuleSetFactory::class)->resolve($code, $this->rules_version);
    }

    /**
     * The ruleset an event of the selected type gets with no rules version
     * set ("Default" on the form): the one for its year, or the newest year
     * registered, the same as RuleSetFactory picks when scoring it. Never a
     * synthetic version like TEST.
     */
    protected function defaultRuleSet(): ?RuleSet
    {
        $code = $this->selectedEventTypeCode();

        if ($code === null || app(RuleSetFactory::class)->versionsFor($code) === []) {
            return null;
        }

        return app(RuleSetFactory::class)->resolve($code, (string) $this->year);
    }

    protected function selectedEventTypeCode(): ?string
    {
        return $this->event_type_id
            ? EventType::query()->whereKey($this->event_type_id)->value('code')
            : null;
    }

    /**
     * Power multiplier preview, computed by the selected rules version.
     *
     * Uses the same effective power and natural-power checks as scoring. When
     * editing a saved event, its stations count too. A new or cloned event has
     * no stations yet, so the preview reflects the event-level settings only.
     */
    #[Computed]
    public function powerMultiplier(): string
    {
        $rules = $this->previewFieldDayRules();

        if ($rules === null) {
            return '1';
        }

        $config = $this->previewConfiguration();

        return $rules->powerMultiplier(new PowerContext(
            effectivePowerWatts: $config->effectiveMaxPowerWatts(),
            qualifiesForQrpNaturalBonus: $config->hasQrpNaturalPowerBonus(),
        ));
    }

    /**
     * The selected rules version's power multiplier tiers, for the rules box.
     *
     * @return list<array{multiplier: string, minWatts: int, maxWatts: ?int, naturalPowerOnly: bool}>
     */
    #[Computed]
    public function powerMultiplierTiers(): array
    {
        $rules = $this->previewFieldDayRules();

        return $rules === null ? [] : PowerMultiplierTiers::for($rules);
    }

    /**
     * The Field Day rules the power preview uses, or null when the selected
     * rulebook has no power multiplier (Winter Field Day).
     */
    protected function previewFieldDayRules(): ?FieldDayRuleSet
    {
        // Before an event type is picked, preview with the newest Field Day rules.
        $rules = $this->selectedRuleSet() ?? app(RuleSetFactory::class)->resolve('FD', (string) $this->year);

        return $rules instanceof FieldDayRuleSet ? $rules : null;
    }

    /**
     * An unsaved configuration carrying the form's power settings.
     *
     * When editing, it is the saved configuration with the form's values laid
     * over it in memory, so its existing stations are included in the checks.
     */
    protected function previewConfiguration(): EventConfiguration
    {
        $config = $this->mode === 'edit' && $this->eventId
            ? EventConfiguration::query()->where('event_id', $this->eventId)->first()
            : null;

        return ($config ?? new EventConfiguration)->fill([
            'max_power_watts' => (int) $this->max_power_watts,
            'uses_commercial_power' => $this->uses_commercial_power,
            'uses_generator' => $this->uses_generator,
            'uses_battery' => $this->uses_battery,
            'uses_solar' => $this->uses_solar,
            'uses_wind' => $this->uses_wind,
            'uses_water' => $this->uses_water,
            'uses_methane' => $this->uses_methane,
        ]);
    }

    #[Computed]
    public function powerMultiplierColor(): string
    {
        return match ($this->powerMultiplier) {
            '5' => 'success',
            '2' => 'warning',
            '1' => 'error',
            default => 'neutral',
        };
    }

    #[Computed]
    public function eventTypes()
    {
        return EventType::where('is_active', true)->get();
    }

    #[Computed]
    public function sections()
    {
        return Section::where('is_active', true)
            ->whereNotIn('code', $this->foldedSectionCodes())
            ->orderBy('code')
            ->get();
    }

    /**
     * WFD-only section codes the selected event type can't use as its own.
     *
     * @return list<string>
     */
    private function foldedSectionCodes(): array
    {
        $typeCode = $this->event_type_id ? EventType::find($this->event_type_id)?->code : null;

        return EventSections::foldedCodesForType($typeCode);
    }

    #[Computed]
    public function operatingClasses()
    {
        if (! $this->event_type_id) {
            return collect();
        }

        return OperatingClass::where('event_type_id', $this->event_type_id)->get();
    }

    /**
     * Whether the selected event type is Winter Field Day.
     */
    #[Computed]
    public function isWinterFieldDay(): bool
    {
        if (! $this->event_type_id) {
            return false;
        }

        return EventType::query()->whereKey($this->event_type_id)->value('code') === 'WFD';
    }

    /**
     * Whether the selected event type is ARRL Field Day, the only rulebook
     * that shortens the operating period when setup starts early.
     */
    #[Computed]
    public function isFieldDay(): bool
    {
        if (! $this->event_type_id) {
            return false;
        }

        return EventType::query()->whereKey($this->event_type_id)->value('code') === 'FD';
    }

    /**
     * Whether the form asks about early setup: only Field Day Class A, B and F
     * stations can earn the full 27 hours by waiting for the start (rule 3.1).
     */
    #[Computed]
    public function offersEarlySetupChoice(): bool
    {
        return $this->isFieldDay
            && in_array($this->selectedOperatingClass?->code, Event::FULL_PERIOD_CLASSES, true);
    }

    /**
     * Whether a Field Day station of the selected class is always held to 24
     * consecutive hours, whenever it started setting up.
     */
    #[Computed]
    public function hasFixedTwentyFourHourLimit(): bool
    {
        return $this->isFieldDay && $this->selectedOperatingClass !== null && ! $this->offersEarlySetupChoice;
    }

    #[Computed]
    public function selectedOperatingClass(): ?OperatingClass
    {
        if (! $this->operating_class_id) {
            return null;
        }

        return OperatingClass::find($this->operating_class_id);
    }

    #[Computed]
    public function allowsGota(): bool
    {
        return $this->selectedOperatingClass?->allows_gota ?? false;
    }

    /**
     * Most power the selected operating class allows under the rulebook the
     * form's event type and rules version resolve to, or null when the class
     * has no limit or no class or rulebook is chosen yet.
     */
    #[Computed]
    public function maxPowerLimit(): ?int
    {
        $classCode = $this->selectedOperatingClass?->code;
        $rules = $this->selectedRuleSet();

        if ($classCode === null || $rules === null) {
            return null;
        }

        return ClassPowerLimits::for($rules, $classCode);
    }

    public function updating($property, $value): void
    {
        if ($property === 'year') {
            $this->previousYear = $this->year;
        }

        // Prevent updates to locked fields BEFORE the value changes
        // A submit resends unchanged fields (100 as "100"); only a real change counts.
        $isRealChange = trim((string) data_get($this, $property)) !== trim((string) (is_array($value) ? json_encode($value) : $value));

        if ($this->isLocked && array_key_exists($property, self::LOCKED_FIELDS) && $isRealChange) {
            $this->dispatch('notify', title: 'Field Locked', description: 'This field is locked because the event has contacts or has started.');

            // Cancel the update by not allowing it to proceed
            $this->skipRender();
        }

        // A submit resends untouched empty fields as "" over null; only a
        // real change to the location counts as editing it.
        $isLocationField = in_array($property, self::SAVED_LOCATION_PROPERTIES, true);

        if ($isLocationField && trim((string) $this->{$property}) !== trim((string) $value)) {
            $this->locationEdited = true;
        }
    }

    /**
     * The select sends an empty string for "No other event".
     */
    public function updatedLinkedEventId(mixed $value): void
    {
        $this->linked_event_id = $this->normalizedLinkedEventId();
    }

    private function normalizedLinkedEventId(): ?int
    {
        return is_numeric($this->linked_event_id) && (int) $this->linked_event_id > 0
            ? (int) $this->linked_event_id
            : null;
    }

    /**
     * The link saved on this event, which stays selectable and saveable even
     * after its target ends, moves or is archived, so editing the event never
     * forces the admin to unlink it first.
     */
    private function storedLinkedEventId(): ?int
    {
        if (! $this->eventId) {
            return null;
        }

        $stored = Event::withTrashed()->whereKey($this->eventId)->value('linked_event_id');

        return $stored === null ? null : (int) $stored;
    }

    public function updatedEventTypeId($value): void
    {
        if (! $value || $this->mode === 'edit') {
            return;
        }

        $this->autofillEventDates();
        $this->rules_version = null;
        $this->defaultRulesVersionIfUnset();
    }

    public function updatedRulesVersion(): void
    {
        $this->rules_version = filled($this->rules_version) ? $this->rules_version : null;
        $this->rulesVersionPicked = $this->rules_version !== null;
        $this->defaultRulesVersionIfUnset();
    }

    /**
     * A typed year wins over the name and start date. Clearing the field hands
     * the year back to them.
     */
    public function updatedYear(): void
    {
        $typedYear = $this->year;
        $this->year = $this->previousYear;
        $this->yearEdited = $typedYear !== null;

        $this->changeYear($typedYear ?? $this->detectedYear(), autofillDates: true);
    }

    public function updatedStartTime(): void
    {
        if (! $this->yearEdited && $this->yearInName() === null) {
            $this->changeYear($this->startTimeYear(), autofillDates: false);
        }
    }

    public function updated($property): void
    {
        if ($property === 'name' && ! $this->yearEdited) {
            $this->changeYear($this->detectedYear(), autofillDates: true);
        }

        // Clear GOTA fields if class doesn't allow GOTA
        if ($property === 'operating_class_id' && ! $this->allowsGota) {
            $this->has_gota_station = false;
            $this->gota_callsign = null;
        }

        // Reset power sources when changing operating class if requires emergency power
        if ($property === 'operating_class_id') {
            $operatingClass = $this->selectedOperatingClass;
            if ($operatingClass && $operatingClass->requires_emergency_power) {
                $this->uses_commercial_power = false;
            }
        }

        $this->syncNewLocationName($property);

        // Sync alternate power checkbox with individual fields
        if ($property === 'uses_alternate_power') {
            $this->uses_solar = $this->uses_alternate_power;
            $this->uses_wind = $this->uses_alternate_power;
            $this->uses_water = $this->uses_alternate_power;
            $this->uses_methane = $this->uses_alternate_power;
        }
    }

    /**
     * Suggest the city as the saved location's name until the user types
     * their own name.
     */
    private function syncNewLocationName(string $property): void
    {
        if ($property === 'newLocationName') {
            $this->locationNameEdited = true;
        }

        if (in_array($property, ['city', 'saveNewLocation', 'changedLocationChoice'], true) && ! $this->locationNameEdited) {
            $this->newLocationName = filled($this->city) ? trim($this->city) : null;
        }
    }

    /**
     * Events this one can be linked to: the same event type, dates that
     * overlap this event's, not linked themselves, and not this event.
     *
     * @return list<array{id: int, name: string}>
     */
    #[Computed]
    public function linkableEvents(): array
    {
        if (! $this->event_type_id || ! $this->start_time || ! $this->end_time) {
            return [];
        }

        $options = Event::query()
            ->with('eventConfiguration:id,event_id,callsign')
            ->where('event_type_id', $this->event_type_id)
            ->whereNull('linked_event_id')
            ->where('start_time', '<', Carbon::parse($this->end_time)->format(self::DATETIME_FORMAT))
            ->where('end_time', '>', Carbon::parse($this->start_time)->format(self::DATETIME_FORMAT))
            ->when($this->eventId, fn ($query) => $query->whereKeyNot($this->eventId))
            ->orderBy('start_time')
            ->orderBy('id')
            ->get()
            ->map(fn (Event $event): array => [
                'id' => $event->id,
                'name' => $this->linkOptionLabel($event),
            ])
            ->all();

        // Keep the saved link and the current pick in the list even when they
        // no longer qualify, so the select never hides a value the form still
        // holds and "No other event" can always clear it.
        $heldIds = array_unique(array_filter([$this->storedLinkedEventId(), $this->normalizedLinkedEventId()]));

        foreach ($heldIds as $heldId) {
            if (in_array($heldId, array_column($options, 'id'), true) || $heldId === $this->eventId) {
                continue;
            }

            $held = Event::withTrashed()->with('eventConfiguration:id,event_id,callsign')->find($heldId);

            if ($held !== null) {
                array_unshift($options, [
                    'id' => $held->id,
                    'name' => $this->linkOptionLabel($held).($held->trashed() ? ' (archived)' : ' (no longer matches)'),
                ]);
            }
        }

        return $options;
    }

    /**
     * Callsigns of the events linked to this one, for the form's note.
     *
     * @return list<string>
     */
    #[Computed]
    public function linkedEventCallsigns(): array
    {
        if (! $this->eventId || ! $this->hasLinkedEvents) {
            return [];
        }

        return Event::query()
            ->with('eventConfiguration:id,event_id,callsign')
            ->where('linked_event_id', $this->eventId)
            ->orderBy('id')
            ->get()
            ->map(fn (Event $event): string => $event->eventConfiguration->callsign ?? $event->name)
            ->all();
    }

    /**
     * The event whose guestbook this one shares when it's linked, as
     * "CALLSIGN · Name", or null when it keeps its own guestbook.
     */
    #[Computed]
    public function sharedGuestbookSource(): ?string
    {
        $targetId = $this->normalizedLinkedEventId();

        if ($targetId === null) {
            return null;
        }

        $target = Event::withTrashed()->with('eventConfiguration:id,event_id,callsign')->find($targetId);

        return $target ? $this->linkOptionLabel($target) : null;
    }

    private function linkOptionLabel(Event $event): string
    {
        $callsign = $event->eventConfiguration?->callsign;

        return $callsign ? "{$callsign} · {$event->name}" : $event->name;
    }

    /**
     * Why this event can't be linked to the given one, or null when it can.
     * Checked on every save, so changed dates or a changed type are caught.
     */
    private function linkProblem(int $targetId): ?string
    {
        if ($this->eventId !== null && $targetId === $this->eventId) {
            return 'An event can\'t run at the same site as itself.';
        }

        if ($this->eventId !== null && Event::where('linked_event_id', $this->eventId)->exists()) {
            return 'Other events already run at the same site as this one, so it can\'t be linked to another event.';
        }

        $target = Event::withTrashed()->with('eventConfiguration:id,event_id,callsign')->find($targetId);

        if ($target === null) {
            return 'That event no longer exists. Pick "No other event" to unlink.';
        }

        if ($target->trashed()) {
            return "{$this->linkOptionLabel($target)} was archived. Pick \"No other event\" to unlink.";
        }

        $label = $this->linkOptionLabel($target);

        if ($target->linked_event_id !== null) {
            return "{$label} is linked to another event itself. Pick the event it's linked to instead.";
        }

        if ((int) $target->event_type_id !== (int) $this->event_type_id) {
            return "{$label} is a different type of event. Both events need the same type.";
        }

        if ($this->start_time && $this->end_time && $target->start_time && $target->end_time) {
            $overlaps = $target->start_time->lt(Carbon::parse($this->end_time))
                && $target->end_time->gt(Carbon::parse($this->start_time));

            if (! $overlaps) {
                return "{$label} runs on different dates. The two events' dates need to overlap.";
            }
        }

        return null;
    }

    /**
     * Why this event's type or dates can't change while other events are
     * linked to it, or null when every linked event still matches.
     */
    private function linkedEventsProblem(): ?string
    {
        if (! $this->eventId || ! $this->start_time || ! $this->end_time) {
            return null;
        }

        $start = Carbon::parse($this->start_time);
        $end = Carbon::parse($this->end_time);

        $broken = Event::query()
            ->with('eventConfiguration:id,event_id,callsign')
            ->where('linked_event_id', $this->eventId)
            ->get()
            ->reject(fn (Event $linked): bool => (int) $linked->event_type_id === (int) $this->event_type_id
                && $linked->start_time?->lt($end)
                && $linked->end_time?->gt($start))
            ->map(fn (Event $linked): string => $linked->eventConfiguration->callsign ?? $linked->name);

        if ($broken->isEmpty()) {
            return null;
        }

        return "{$broken->implode(', ')} runs at the same site as this event, so the two need the same event type and overlapping dates. Change that event too, or unlink it first.";
    }

    /**
     * Saved locations for the picker, or none when the user can't use them.
     *
     * @return Collection<int, SavedLocation>
     */
    #[Computed]
    public function savedLocations(): Collection
    {
        if (! auth()->user()?->can('viewAny', SavedLocation::class)) {
            return collect();
        }

        return SavedLocation::query()->orderBy('name')->get();
    }

    /**
     * Copy the picked saved location into the form. The values stay editable
     * and are copied, not referenced, so the event keeps them if the saved
     * location changes later.
     */
    public function updatedSavedLocationId(mixed $value): void
    {
        $this->saveNewLocation = false;
        $this->changedLocationChoice = 'none';

        $location = $value ? SavedLocation::find($value) : null;

        if ($location === null) {
            $this->saved_location_id = null;

            return;
        }

        $this->gridSquare = $location->grid_square;
        $this->latitude = $location->latitude !== null ? (float) $location->latitude : null;
        $this->longitude = $location->longitude !== null ? (float) $location->longitude : null;
        $this->city = $location->city;
        $this->state = $location->state;
        $this->talk_in_frequency = $location->talk_in_frequency;
        $this->public_directions = $location->public_directions;
        $this->guestbook_detection_radius = $location->guestbook_detection_radius ?? 500;
        $this->guestbook_local_subnets = $location->guestbook_local_subnets
            ? implode("\n", $location->guestbook_local_subnets)
            : null;

        if ($location->section_id !== null && $this->sections->contains('id', $location->section_id)) {
            $this->section_id = $location->section_id;
        }

        $this->newLocationName = null;
    }

    /**
     * What the form offers to do with the location on save: 'new' when a
     * location was typed, or an existing event's location matches no saved
     * location, 'changed' when it
     * started from a saved location and was edited, or null.
     */
    #[Computed]
    public function locationOffer(): ?string
    {
        if (! auth()->user()?->can('create', SavedLocation::class)) {
            return null;
        }

        $selected = $this->saved_location_id ? SavedLocation::find($this->saved_location_id) : null;

        if ($selected !== null) {
            return $this->locationEdited && ! $this->matchesSavedLocation($selected) ? 'changed' : null;
        }

        // A new event offers once a location is typed; an existing or cloned
        // event already has one worth saving.
        if (! $this->locationEdited && $this->mode === 'create') {
            return null;
        }

        $typed = collect(self::LOCATION_PROPERTIES)->contains(fn (string $property): bool => filled($this->{$property}));

        if (! $typed) {
            return null;
        }

        $matchesExisting = SavedLocation::query()->get()
            ->contains(fn (SavedLocation $location): bool => $this->matchesSavedLocation($location));

        return $matchesExisting ? null : 'new';
    }

    /**
     * The saved location the form started from, for the offer's wording.
     */
    #[Computed]
    public function selectedSavedLocation(): ?SavedLocation
    {
        return $this->saved_location_id ? SavedLocation::find($this->saved_location_id) : null;
    }

    private function matchesSavedLocation(SavedLocation $location): bool
    {
        $form = $this->normalizedFormLocation();

        foreach ($this->normalizedSavedLocation($location) as $column => $value) {
            // A saved location without a section doesn't pin the event's section.
            if ($column === 'section_id' && $value === null) {
                continue;
            }

            if ($form[$column] !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * The form's location values in the shape a saved location stores them.
     *
     * @return array<string, mixed>
     */
    private function normalizedFormLocation(): array
    {
        $values = [];

        foreach (self::SAVED_LOCATION_PROPERTIES as $column => $property) {
            $values[$column] = $this->{$property};
        }

        $values['guestbook_local_subnets'] = SavedLocation::subnetsFromText($values['guestbook_local_subnets']);

        return $this->normalizeLocationValues($values);
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizedSavedLocation(SavedLocation $location): array
    {
        return $this->normalizeLocationValues($location->only(SavedLocation::LOCATION_FIELDS));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function normalizeLocationValues(array $values): array
    {
        foreach ($values as $column => $value) {
            $values[$column] = match (true) {
                $value === null, $value === '', $value === [] => null,
                in_array($column, ['latitude', 'longitude'], true) => round((float) $value, 7),
                in_array($column, ['section_id', 'guestbook_detection_radius'], true) => (int) $value,
                $column === 'grid_square', $column === 'state' => strtoupper(trim((string) $value)),
                is_string($value) => trim($value),
                default => $value,
            };
        }

        return $values;
    }

    /**
     * Whether the save will create a new saved location from the form.
     */
    private function wantsNewSavedLocation(): bool
    {
        return match ($this->locationOffer) {
            'new' => $this->saveNewLocation,
            'changed' => $this->changedLocationChoice === 'new',
            default => false,
        };
    }

    /**
     * Save or update the saved location as the user chose, and record which
     * one the event's configuration came from. Declining changes nothing.
     */
    private function applySavedLocationChoice(EventConfiguration $configuration): void
    {
        $offer = $this->locationOffer;
        $values = $this->savedLocationValues();

        if ($this->wantsNewSavedLocation()) {
            $this->authorize('create', SavedLocation::class);

            $location = SavedLocation::create([
                'name' => trim((string) $this->newLocationName),
                ...$values,
            ]);
            $this->saved_location_id = $location->id;
        } elseif ($offer === 'changed' && $this->changedLocationChoice === 'update') {
            $location = SavedLocation::findOrFail($this->saved_location_id);
            $this->authorize('update', $location);

            $location->update($values);
        }

        $savedLocationId = $this->saved_location_id !== null && SavedLocation::whereKey($this->saved_location_id)->exists()
            ? $this->saved_location_id
            : null;

        $configuration->update(['saved_location_id' => $savedLocationId]);
    }

    /**
     * The form's location values, ready to store on a saved location.
     *
     * @return array<string, mixed>
     */
    private function savedLocationValues(): array
    {
        return [
            'grid_square' => $this->gridSquare ?: null,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'city' => $this->city ?: null,
            'state' => $this->state ?: null,
            'section_id' => $this->section_id,
            'talk_in_frequency' => $this->talk_in_frequency ?: null,
            'public_directions' => $this->public_directions ?: null,
            'guestbook_detection_radius' => $this->guestbook_detection_radius ?? 500,
            'guestbook_local_subnets' => SavedLocation::subnetsFromText($this->guestbook_local_subnets),
        ];
    }

    /**
     * The event's own shifts, which linking would leave unused because a
     * linked event uses the primary event's schedule.
     */
    private function ownShiftCount(): int
    {
        if (! $this->eventId || ! $this->linked_event_id) {
            return 0;
        }

        $configId = EventConfiguration::where('event_id', $this->eventId)->value('id');

        return $configId ? Shift::where('event_configuration_id', $configId)->count() : 0;
    }

    /**
     * Remove this event's own shift roles when it becomes linked and has no
     * shifts, so roles seeded while it ran its own schedule don't linger.
     */
    private function deleteUnusedOwnRoles(EventConfiguration $configuration): void
    {
        if (! Shift::where('event_configuration_id', $configuration->id)->exists()) {
            ShiftRole::where('event_configuration_id', $configuration->id)->delete();
        }
    }

    /**
     * Confirm button in the delete-shifts modal: link and delete the shifts.
     */
    public function confirmLinkAndDeleteShifts(): void
    {
        $this->deleteShiftsConfirmed = true;
        $this->showDeleteShiftsModal = false;

        // The confirmation covers this save only: if it fails, the next save asks again.
        try {
            $this->save();
        } finally {
            $this->deleteShiftsConfirmed = false;
        }
    }

    /**
     * Stop a link that would orphan this event's shifts. Refuses when anyone
     * is signed up, and otherwise asks before the shifts are deleted.
     */
    private function linkBlockedByShifts(): bool
    {
        $shiftCount = $this->ownShiftCount();

        if ($shiftCount === 0) {
            return false;
        }

        $configId = EventConfiguration::where('event_id', $this->eventId)->value('id');
        $hasSignUps = ShiftAssignment::query()
            ->whereHas('shift', fn ($query) => $query->where('event_configuration_id', $configId))
            ->exists();

        if ($hasSignUps) {
            $this->addError('linked_event_id', 'People are signed up for this event\'s shifts. A linked event uses the other event\'s volunteer schedule, so move or remove those sign-ups before linking.');

            return true;
        }

        // Ask again if shifts were added since the admin confirmed.
        if (! $this->deleteShiftsConfirmed || $shiftCount !== $this->shiftsToDelete) {
            $this->deleteShiftsConfirmed = false;
            $this->shiftsToDelete = $shiftCount;
            $this->showDeleteShiftsModal = true;

            return true;
        }

        return false;
    }

    /**
     * Delete the event's own shifts and shift roles once it's linked: the
     * primary event's schedule replaces them.
     */
    private function deleteOwnSchedule(EventConfiguration $configuration): void
    {
        Shift::where('event_configuration_id', $configuration->id)->delete();
        ShiftRole::where('event_configuration_id', $configuration->id)->delete();
    }

    public function save(): void
    {
        $this->authorizeMode();

        $this->linked_event_id = $this->normalizedLinkedEventId();
        $this->callsign = strtoupper(trim((string) $this->callsign));
        $this->newLocationName = SavedLocation::tidyName($this->newLocationName);

        $validated = $this->validate();

        if ($this->linked_event_id !== null && $this->linkBlockedByShifts()) {
            return;
        }

        // STRICT VALIDATION: If editing currently active event, ensure end date doesn't exclude current time
        if ($this->mode === 'edit' && $this->eventId) {
            $isCurrentlyActive = Event::active()->where('id', $this->eventId)->exists();
            if ($isCurrentlyActive) {
                $newEndTime = Carbon::parse($validated['end_time']);

                if (appNow() > $newEndTime) {
                    $this->addError('end_time', 'Cannot set the end date before the current time on an active event.');

                    return;
                }
            }
        }

        DB::transaction(function () use ($validated) {
            if ($this->mode === 'edit' && $this->eventId) {
                $this->updateEvent($validated);
            } else {
                $this->createEvent($validated);
            }
        });

        $this->deleteShiftsConfirmed = false;

        if ($this->discardedLockedFields !== []) {
            $this->dispatch('toast',
                type: 'warning',
                title: 'Some changes weren\'t saved',
                description: 'Contacts were logged or the event started while you were editing, so these fields are now locked and weren\'t changed: '
                    .implode(', ', $this->discardedLockedFields).'. Your other changes were saved.',
                icon: 'phosphor-lock',
                timeout: 10000,
            );

            return;
        }

        session()->flash('toast', ['title' => 'Success', 'description' => 'Event saved.', 'type' => 'success']);
        $this->redirect(route('events.index'), navigate: true);
    }

    private function createEvent(array $validated): void
    {
        $startTime = Carbon::parse($validated['start_time']);
        $eventType = EventType::find($validated['event_type_id']);

        $event = Event::create([
            'name' => $validated['name'],
            'event_type_id' => $validated['event_type_id'],
            'year' => $this->year,
            'rules_version' => $validated['rules_version'] ?? $this->rules_version,
            'start_time' => $validated['start_time'],
            'end_time' => $validated['end_time'],
            'setup_allowed_from' => $eventType?->setupAllowedFrom($startTime),
            'setup_started_early' => $this->offersEarlySetupChoice && $this->setup_started_early,
            'linked_event_id' => $validated['linked_event_id'] ?? null,
            'is_active' => true,
        ]);

        // Convert subnets string to array
        $subnets = null;
        if (! empty($validated['guestbook_local_subnets'])) {
            $subnets = array_values(array_filter(
                array_map('trim', explode("\n", $validated['guestbook_local_subnets'])),
                fn ($line) => ! empty($line)
            ));
        }

        $configuration = EventConfiguration::create([
            'event_id' => $event->id,
            'created_by_user_id' => auth()->id(),
            'callsign' => $validated['callsign'],
            'club_name' => $validated['club_name'] ?? null,
            'section_id' => $validated['section_id'],
            'operating_class_id' => $validated['operating_class_id'],
            'transmitter_count' => $validated['transmitter_count'],
            'has_gota_station' => $validated['has_gota_station'] ?? false,
            'gota_callsign' => $validated['gota_callsign'] ?? null,
            'max_power_watts' => $validated['max_power_watts'],
            'power_multiplier' => $this->powerMultiplier,
            'uses_commercial_power' => $validated['uses_commercial_power'] ?? false,
            'uses_generator' => $validated['uses_generator'] ?? false,
            'uses_battery' => $validated['uses_battery'] ?? false,
            'uses_solar' => $validated['uses_solar'] ?? false,
            'uses_wind' => $validated['uses_wind'] ?? false,
            'uses_water' => $validated['uses_water'] ?? false,
            'uses_methane' => $validated['uses_methane'] ?? false,
            'uses_other_power' => $validated['uses_other_power'] ?? null,
            'grid_square' => $validated['gridSquare'] ?? null,
            'latitude' => $validated['latitude'] ?? null,
            'longitude' => $validated['longitude'] ?? null,
            'city' => $validated['city'] ?? null,
            'state' => $validated['state'] ?? null,
            'talk_in_frequency' => $validated['talk_in_frequency'] ?? null,
            'is_open_to_public' => $validated['is_open_to_public'] ?? false,
            'public_directions' => $validated['public_directions'] ?? null,
            'public_visiting_hours' => $validated['public_visiting_hours'] ?? null,
            'public_contact_email' => $validated['public_contact_email'] ?? null,
            'public_contact_phone' => $validated['public_contact_phone'] ?? null,
            'public_website_url' => $validated['public_website_url'] ?? null,
            'public_description' => $validated['public_description'] ?? null,
            'guestbook_enabled' => $validated['guestbook_enabled'] ?? false,
            'guestbook_detection_radius' => $validated['guestbook_detection_radius'] ?? 500,
            'guestbook_local_subnets' => $subnets,
        ]);

        $this->applySavedLocationChoice($configuration);

        AuditLog::log('event.created', newValues: [
            'name' => $event->name,
            'year' => $event->year,
            'callsign' => $validated['callsign'],
        ], auditable: $event);
    }

    private function updateEvent(array $validated): void
    {
        // Reload event and configuration if not already loaded
        if (! $this->event || ! $this->configuration) {
            $this->event = Event::with('eventConfiguration')->findOrFail($this->eventId);
            $this->configuration = $this->event->eventConfiguration;
        }

        // Recompute lock state from the database; contacts may have been
        // logged since the form was opened.
        $wasLocked = $this->isLocked;
        $this->isLocked = $this->configuration?->isLocked() ?? false;
        $this->rulesVersionLocked = $this->event->start_time !== null
            && $this->event->start_time <= appNow();

        if ($this->isLocked && ! $wasLocked) {
            $this->discardedLockedFields = $this->restoreLockedFields();
        }

        $oldValues = [
            'name' => $this->event->name,
            'callsign' => $this->configuration->callsign,
        ];

        $eventData = [
            'name' => $validated['name'],
            'year' => $this->year,
            'end_time' => $validated['end_time'],
        ];

        if (! $this->rulesVersionLocked && ! empty($validated['rules_version'])) {
            $eventData['rules_version'] = $validated['rules_version'];
        }

        if (! $this->isLocked) {
            $eventData['event_type_id'] = $validated['event_type_id'];
            $eventData['start_time'] = $validated['start_time'];

            $eventType = EventType::find($validated['event_type_id']);
            $eventData['setup_allowed_from'] = $eventType?->setupAllowedFrom(Carbon::parse($validated['start_time']));
        }

        $eventData['setup_started_early'] = $this->setup_started_early && $this->offersEarlySetupChoice;
        $eventData['linked_event_id'] = $validated['linked_event_id'] ?? null;

        $this->event->update($eventData);

        // Convert subnets string to array
        $subnets = null;
        if (! empty($validated['guestbook_local_subnets'])) {
            $subnets = array_values(array_filter(
                array_map('trim', explode("\n", $validated['guestbook_local_subnets'])),
                fn ($line) => ! empty($line)
            ));
        }

        $configData = [
            'club_name' => $validated['club_name'] ?? null,
            'section_id' => $validated['section_id'],
            'power_multiplier' => $this->powerMultiplier,
            'grid_square' => $validated['gridSquare'] ?? null,
            'latitude' => $validated['latitude'] ?? null,
            'longitude' => $validated['longitude'] ?? null,
            'city' => $validated['city'] ?? null,
            'state' => $validated['state'] ?? null,
            'talk_in_frequency' => $validated['talk_in_frequency'] ?? null,
            'is_open_to_public' => $validated['is_open_to_public'] ?? false,
            'public_directions' => $validated['public_directions'] ?? null,
            'public_visiting_hours' => $validated['public_visiting_hours'] ?? null,
            'public_contact_email' => $validated['public_contact_email'] ?? null,
            'public_contact_phone' => $validated['public_contact_phone'] ?? null,
            'public_website_url' => $validated['public_website_url'] ?? null,
            'public_description' => $validated['public_description'] ?? null,
            'guestbook_enabled' => $validated['guestbook_enabled'] ?? false,
            'guestbook_detection_radius' => $validated['guestbook_detection_radius'] ?? 500,
            'guestbook_local_subnets' => $subnets,
        ];

        // Only update locked fields if not locked
        if (! $this->isLocked) {
            $configData = array_merge($configData, [
                'callsign' => $validated['callsign'],
                'operating_class_id' => $validated['operating_class_id'],
                'transmitter_count' => $validated['transmitter_count'],
                'has_gota_station' => $validated['has_gota_station'] ?? false,
                'gota_callsign' => $validated['gota_callsign'] ?? null,
                'max_power_watts' => $validated['max_power_watts'],
                'uses_commercial_power' => $validated['uses_commercial_power'] ?? false,
                'uses_generator' => $validated['uses_generator'] ?? false,
                'uses_battery' => $validated['uses_battery'] ?? false,
                'uses_solar' => $validated['uses_solar'] ?? false,
                'uses_wind' => $validated['uses_wind'] ?? false,
                'uses_water' => $validated['uses_water'] ?? false,
                'uses_methane' => $validated['uses_methane'] ?? false,
                'uses_other_power' => $validated['uses_other_power'] ?? null,
            ]);
        }

        $this->configuration->update($configData);

        if ($eventData['linked_event_id'] !== null && $this->deleteShiftsConfirmed) {
            $this->deleteOwnSchedule($this->configuration);
        }

        if ($eventData['linked_event_id'] !== null) {
            $this->deleteUnusedOwnRoles($this->configuration);
        }

        $this->applySavedLocationChoice($this->configuration);

        AuditLog::log('event.updated', oldValues: $oldValues, newValues: [
            'name' => $validated['name'],
            'callsign' => $validated['callsign'],
        ], auditable: $this->event);
    }

    /**
     * Put the stored values back into the locked fields so the form shows what
     * was actually saved (and the power multiplier is computed from it).
     *
     * @return list<string> labels of the fields whose edits were discarded
     */
    private function restoreLockedFields(): array
    {
        $stored = [
            'event_type_id' => $this->event->event_type_id,
            'start_time' => $this->event->start_time?->format(self::DATETIME_FORMAT),
            'callsign' => $this->configuration->callsign,
            'operating_class_id' => $this->configuration->operating_class_id,
            'transmitter_count' => $this->configuration->transmitter_count,
            'max_power_watts' => $this->configuration->max_power_watts,
            'uses_commercial_power' => $this->configuration->uses_commercial_power,
            'uses_generator' => $this->configuration->uses_generator,
            'uses_battery' => $this->configuration->uses_battery,
            'uses_solar' => $this->configuration->uses_solar,
            'uses_wind' => $this->configuration->uses_wind,
            'uses_water' => $this->configuration->uses_water,
            'uses_methane' => $this->configuration->uses_methane,
            'uses_other_power' => $this->configuration->uses_other_power,
            'has_gota_station' => $this->configuration->has_gota_station,
            'gota_callsign' => $this->configuration->gota_callsign,
        ];

        $discarded = [];

        foreach ($stored as $property => $value) {
            // Loose comparison on purpose: form values arrive as strings, stored ones are cast.
            if ($this->{$property} != $value) {
                $discarded[] = self::LOCKED_FIELDS[$property];
            }

            $this->{$property} = $value;
        }

        $this->uses_alternate_power = $this->uses_solar || $this->uses_wind || $this->uses_water || $this->uses_methane;

        return array_values(array_unique($discarded));
    }

    protected function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'start_time' => ['required', 'date'],
            'end_time' => ['required', 'date', 'after:start_time'],
            'setup_started_early' => ['boolean'],
            'callsign' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9\/]+$/i', $this->siteCallsignRule()],
            'club_name' => ['nullable', 'string', 'max:255'],
            'section_id' => ['required', Rule::exists('sections', 'id')->whereNotIn('code', $this->foldedSectionCodes())],
            'operating_class_id' => ['required', 'exists:operating_classes,id'],
            'transmitter_count' => ['required', 'integer', 'min:1', 'max:99'],
            'year' => ['required', 'integer', 'between:2000,2099'],
            'rules_version' => ['nullable', 'string', 'max:16', 'regex:/^[A-Za-z0-9._-]+$/'],
            'event_type_id' => ['required', 'exists:event_types,id', function (string $attribute, mixed $value, \Closure $fail): void {
                $problem = $this->linkedEventsProblem();

                if ($problem !== null) {
                    $fail($problem);
                }
            }],
            'linked_event_id' => [
                'nullable',
                'integer',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $problem = $this->linkProblem((int) $value);

                    if ($problem !== null) {
                        $fail($problem);
                    }
                },
            ],
            ...$this->savedLocationRules(),
            ...$this->powerRules(),
            ...$this->gotaRules(),
            ...$this->locationRules(),
            ...$this->publicVisitorRules(),
            ...$this->guestbookRules(),
        ];
    }

    /**
     * Validation rules for power-related fields.
     *
     * @return array<string, array<int, mixed>>
     */
    private function powerRules(): array
    {
        return [
            'max_power_watts' => [
                'required',
                'integer',
                'min:1',
                function ($attribute, $value, $fail) {
                    $maxLimit = $this->maxPowerLimit;
                    if ($maxLimit && $value > $maxLimit) {
                        $fail("The power cannot exceed {$maxLimit}W for the selected operating class.");
                    }
                },
            ],
            'uses_commercial_power' => [
                'boolean',
                function ($attribute, $value, $fail) {
                    if (! $this->hasAnyPowerSourceSelected()) {
                        $fail('Select at least one power source.');
                    }
                },
            ],
            'uses_generator' => ['boolean'],
            'uses_battery' => ['boolean'],
            'uses_solar' => ['boolean'],
            'uses_wind' => ['boolean'],
            'uses_water' => ['boolean'],
            'uses_methane' => ['boolean'],
            'uses_alternate_power' => ['boolean'],
            'uses_other_power' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Check if any power source is currently selected.
     */
    private function hasAnyPowerSourceSelected(): bool
    {
        return $this->uses_commercial_power
            || $this->uses_generator
            || $this->uses_battery
            || $this->uses_solar
            || $this->uses_wind
            || $this->uses_water
            || $this->uses_methane
            || $this->uses_other_power;
    }

    /**
     * Validation rules for GOTA-related fields.
     *
     * @return array<string, array<int, mixed>>
     */
    private function gotaRules(): array
    {
        return [
            'has_gota_station' => [
                'boolean',
                function ($attribute, $value, $fail) {
                    if ($value && ! $this->allowsGota) {
                        $fail('The selected operating class does not allow a GOTA station.');
                    }
                },
            ],
            'gota_callsign' => [
                Rule::requiredIf($this->has_gota_station),
                'nullable',
                'string',
                'max:20',
                'regex:/^[A-Z0-9\/]+$/i',
                $this->siteCallsignRule(),
            ],
        ];
    }

    /**
     * A callsign used by another event at the same site, as its callsign or
     * its GOTA callsign, can't be used again here.
     */
    private function siteCallsignRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            $taken = $this->siteCallsignOwner(is_string($value) ? $value : '');

            if ($taken !== null) {
                $fail("This callsign is already used at this site by {$taken}.");
            }
        };
    }

    /**
     * The other event at this form's site that already uses the callsign, as
     * its option label, or null when none does.
     */
    private function siteCallsignOwner(string $callsign): ?string
    {
        $callsign = strtoupper(trim($callsign));

        if ($callsign === '') {
            return null;
        }

        $owner = $this->otherSiteEvents()->first(function (Event $event) use ($callsign): bool {
            $configuration = $event->eventConfiguration;

            return $configuration !== null && in_array($callsign, [
                strtoupper((string) $configuration->callsign),
                strtoupper((string) $configuration->gota_callsign),
            ], true);
        });

        return $owner === null ? null : $this->linkOptionLabel($owner);
    }

    /**
     * The other events at the site this form's event would run at: the
     * picked primary and its other linked events, or the events linked to
     * this one.
     *
     * @return Collection<int, Event>
     */
    private function otherSiteEvents(): Collection
    {
        $siteId = $this->normalizedLinkedEventId() ?? $this->eventId;

        if ($siteId === null) {
            return new Collection;
        }

        return Event::query()
            ->with('eventConfiguration:id,event_id,callsign,gota_callsign')
            ->where(fn ($query) => $query->where('id', $siteId)->orWhere('linked_event_id', $siteId))
            ->when($this->eventId !== null, fn ($query) => $query->whereKeyNot($this->eventId))
            ->get();
    }

    /**
     * Validation rules for location fields.
     *
     * @return array<string, array<int, mixed>>
     */
    private function locationRules(): array
    {
        return [
            'gridSquare' => ['nullable', 'string', 'max:6', 'regex:/^[A-R]{2}[0-9]{2}([A-X]{2})?$/i'],
            'latitude' => ['nullable', 'numeric', 'min:-90', 'max:90'],
            'longitude' => ['nullable', 'numeric', 'min:-180', 'max:180'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'size:2', 'alpha'],
            'talk_in_frequency' => ['nullable', 'string', 'max:50'],
        ];
    }

    /**
     * Validation rules for the saved location offer.
     *
     * @return array<string, array<int, mixed>>
     */
    private function savedLocationRules(): array
    {
        return [
            'saved_location_id' => ['nullable', 'integer'],
            'saveNewLocation' => ['boolean'],
            'changedLocationChoice' => ['string', Rule::in(['none', 'update', 'new'])],
            'newLocationName' => [
                Rule::requiredIf(fn (): bool => $this->wantsNewSavedLocation()),
                'nullable',
                'string',
                'max:100',
                ...($this->wantsNewSavedLocation() ? [SavedLocation::uniqueNameRule()] : []),
            ],
        ];
    }

    /**
     * Validation rules for the optional public visitor details.
     *
     * @return array<string, array<int, mixed>>
     */
    private function publicVisitorRules(): array
    {
        return [
            'is_open_to_public' => ['boolean'],
            'public_directions' => ['nullable', 'string', 'max:1000'],
            'public_visiting_hours' => ['nullable', 'string', 'max:500'],
            'public_contact_email' => ['nullable', 'email', 'max:255'],
            'public_contact_phone' => ['nullable', 'string', 'max:50', 'regex:/^[0-9\s+\-().]*(?:ext\.?\s*[0-9]+)?$/i'],
            'public_website_url' => ['nullable', 'url:http,https', 'max:255'],
            'public_description' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * Validation rules for guestbook-related fields.
     *
     * @return array<string, array<int, mixed>>
     */
    private function guestbookRules(): array
    {
        return [
            'guestbook_enabled' => ['boolean'],
            'guestbook_detection_radius' => ['nullable', 'integer', 'min:100', 'max:2000'],
            'guestbook_local_subnets' => [
                'nullable',
                'string',
                fn ($attribute, $value, $fail) => $this->validateSubnets($value, $fail),
            ],
        ];
    }

    /**
     * Validate CIDR subnet notation lines.
     */
    private function validateSubnets(?string $value, \Closure $fail): void
    {
        if (empty($value)) {
            return;
        }

        $lines = array_filter(
            array_map('trim', explode("\n", $value)),
            fn ($line) => ! empty($line)
        );

        foreach ($lines as $line) {
            if (! preg_match('/^(\d{1,3}\.){3}\d{1,3}\/\d{1,2}$/', $line)) {
                $fail("The line '{$line}' is not a valid CIDR notation. Expected format: 192.168.1.0/24");

                return;
            }

            [$ip, $prefix] = explode('/', $line);

            foreach (explode('.', $ip) as $octet) {
                if ((int) $octet > 255) {
                    $fail("The line '{$line}' contains an invalid IP address.");

                    return;
                }
            }

            if ((int) $prefix > 32) {
                $fail("The line '{$line}' contains an invalid prefix length. Must be 0-32.");

                return;
            }
        }
    }

    protected function messages(): array
    {
        return [
            'name.required' => 'Please enter an event name.',
            'event_type_id.required' => 'Please select an event type.',
            'start_time.required' => 'Please enter a start time.',
            'end_time.required' => 'Please enter an end time.',
            'end_time.after' => 'The end time must be after the start time.',
            'callsign.required' => 'Please enter a callsign.',
            'callsign.regex' => 'The callsign format is invalid. Use only letters, numbers, and forward slashes.',
            'section_id.required' => 'Please select an ARRL/RAC section.',
            'operating_class_id.required' => 'Please select an operating class.',
            'transmitter_count.required' => 'Please enter the number of transmitters.',
            'max_power_watts.required' => 'Please enter the maximum power.',
            'gota_callsign.regex' => 'The GOTA callsign format is invalid. Use only letters, numbers, and forward slashes.',
            'gridSquare.regex' => 'Grid square must be a valid Maidenhead locator (e.g. DM79 or DM79ab).',
            'latitude.min' => 'Latitude must be between -90 and 90 degrees.',
            'latitude.max' => 'Latitude must be between -90 and 90 degrees.',
            'longitude.min' => 'Longitude must be between -180 and 180 degrees.',
            'longitude.max' => 'Longitude must be between -180 and 180 degrees.',
            'state.size' => 'State / Province must be a 2-letter abbreviation (e.g. MD, CA).',
            'state.alpha' => 'State / Province must be a 2-letter abbreviation (e.g. MD, CA).',
            'guestbook_detection_radius.min' => 'Detection radius must be at least 100 meters.',
            'guestbook_detection_radius.max' => 'Detection radius cannot exceed 2000 meters.',
            'newLocationName.required' => 'Give the location a name so you can find it next time.',
        ];
    }

    public function render(): View
    {
        return view('livewire.events.event-form')->layout('layouts.app', ['title' => 'Event']);
    }

    /**
     * Get friendly field names for validation messages.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'event_type_id' => 'event type',
            'section_id' => 'section',
            'operating_class_id' => 'operating class',
            'max_power_watts' => 'maximum power',
            'gota_callsign' => 'GOTA callsign',
            'uses_other_power' => 'other power source',
            'talk_in_frequency' => 'talk-in frequency',
            'public_directions' => 'directions',
            'public_visiting_hours' => 'visiting hours',
            'public_contact_email' => 'contact email',
            'public_contact_phone' => 'contact phone',
            'public_website_url' => 'website',
            'public_description' => 'public description',
            'guestbook_detection_radius' => 'detection radius',
            'linked_event_id' => 'site link',
            'newLocationName' => 'location name',
        ];
    }
}
