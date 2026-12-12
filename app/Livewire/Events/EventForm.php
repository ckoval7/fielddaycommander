<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Events;

use App\Livewire\Concerns\SuggestsGridOrCoordinates;
use App\Livewire\Events\Concerns\HasSetupSteps;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\OperatingClass;
use App\Models\Organization;
use App\Models\SavedLocation;
use App\Models\Section;
use App\Models\Setting;
use App\Scoring\ClassPowerLimits;
use App\Scoring\Contracts\FieldDayRuleSet;
use App\Scoring\Contracts\RuleSet;
use App\Scoring\Dto\PowerContext;
use App\Scoring\PowerMultiplierTiers;
use App\Scoring\RuleSetFactory;
use App\Services\AggregateEntryService;
use App\Services\ClubAggregateService;
use App\Services\SiteEntryService;
use App\Support\AdvancedContactFields;
use App\Support\EventSections;
use App\Support\EventSetupHints;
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
    use HasSetupSteps;
    use SuggestsGridOrCoordinates;

    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * Fields that can't change once the event is locked, with the label shown to the user.
     *
     * @var array<string, string>
     */
    private const POWER_SOURCES = 'power sources';

    private const CALLSIGN_RULE = 'regex:/^[A-Z0-9\/]+$/i';

    private const OPERATING_CLASS_LABEL = 'operating class';

    private const GOTA_CALLSIGN_LABEL = 'GOTA callsign';

    private const REVIEW_NOT_SET = 'Not set';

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
        'operating_class_id' => self::OPERATING_CLASS_LABEL,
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
        'gota_callsign' => self::GOTA_CALLSIGN_LABEL,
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
     * The site's main event when this event is another callsign at its site.
     * Its shared settings come from that event and can't be edited here.
     */
    #[Locked]
    public ?int $linked_event_id = null;

    /**
     * Other callsigns at this event's site, one row each: the linked event's
     * id (null until saved), callsign, operating class, transmitters and GOTA
     * callsign.
     *
     * @var list<array{key: string, event_id: ?int, callsign: ?string, operating_class_id: int|string|null, transmitter_count: int|string|null, gota_callsign: ?string}>
     */
    public array $siteCallsigns = [];

    /**
     * Linked events whose rows are locked because they have contacts or
     * have started.
     *
     * @var list<int>
     */
    #[Locked]
    public array $lockedSiteEntryIds = [];

    /**
     * Contacts logged by each saved row's event, keyed by event id.
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $siteEntryContactCounts = [];

    /**
     * Saved rows removed in this form, deleted when it's saved.
     *
     * @var list<int>
     */
    #[Locked]
    public array $removedSiteEntryIds = [];

    /**
     * The row whose removal is waiting for confirmation because its entry has contacts.
     */
    #[Locked]
    public ?string $confirmingRemoveKey = null;

    public bool $showRemoveSiteCallsignModal = false;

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

    // Members operating from home (ARRL Field Day aggregate club scoring)
    public bool $aggregate_enabled = false;

    public bool $aggregate_requires_approval = false;

    /**
     * Whether the event being edited is a member's home entry, which never
     * takes home entries of its own.
     */
    #[Locked]
    public bool $isHomeEntry = false;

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
        $this->startSetupSteps();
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
        $this->public_contact_email ??= $organization->email ?: null;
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
        $this->isHomeEntry = $this->event->isHomeEntry();
        $this->aggregate_enabled = (bool) $this->event->aggregate_enabled;
        $this->aggregate_requires_approval = (bool) $this->event->aggregate_requires_approval;
        $this->loadSiteCallsigns();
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
        // Not locked for clone: the copy hasn't started, whatever the original did
        $this->isLocked = false;
        $this->rulesVersionLocked = false;

        // Increment year in name (e.g., "Field Day 2025" -> "Field Day 2026").
        // An original on its year's default rules moves to the new year's.
        if ($this->name && preg_match('/\d{4}/', $this->name, $matches)) {
            $oldYear = (int) $matches[0];
            $newYear = $oldYear + 1;
            $this->name = str_replace((string) $oldYear, (string) $newYear, $this->name);
            $this->changeYear($newYear, false);
        }

        // Reset event ID so we create a new one
        $this->eventId = null;

        // Next year's event brings this year's other callsigns along as new entries.
        $this->siteCallsigns = array_map(fn (array $row): array => [...$row, 'event_id' => null], $this->siteCallsigns);
        $this->lockedSiteEntryIds = [];
        $this->siteEntryContactCounts = [];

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
     * The active event types, each with a line of help for the type cards.
     *
     * @return list<array{id: int, name: string, hint: ?string}>
     */
    #[Computed]
    public function eventTypeChoices(): array
    {
        return $this->eventTypes
            ->map(fn (EventType $type): array => [
                'id' => $type->id,
                'name' => $type->name,
                'hint' => EventSetupHints::eventType($type->code),
            ])
            ->values()
            ->all();
    }

    /**
     * The selected event type's operating classes, each with a short title
     * and a "pick this if" line for the class cards.
     *
     * @return list<array{id: int, code: string, title: string, hint: ?string, allows_gota: bool}>
     */
    #[Computed]
    public function operatingClassChoices(): array
    {
        $typeCode = $this->selectedEventTypeCode();

        return $this->operatingClasses
            ->map(function (OperatingClass $class) use ($typeCode): array {
                $help = EventSetupHints::operatingClass($typeCode, $class->code);

                return [
                    'id' => $class->id,
                    'code' => $class->code,
                    'title' => $help['title'] ?? $class->name,
                    'hint' => $help['hint'] ?? $class->description,
                    'allows_gota' => (bool) $class->allows_gota,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * The class and section operators send in every contact, such as "3A CT",
     * or null until the class and section are chosen.
     */
    #[Computed]
    public function entryExchange(): ?string
    {
        $classCode = $this->selectedOperatingClass?->code;
        $sectionCode = $this->section_id ? Section::query()->whereKey($this->section_id)->value('code') : null;

        if ($classCode === null || $sectionCode === null || ! $this->transmitter_count) {
            return null;
        }

        return $this->transmitter_count.$classCode.' '.$sectionCode;
    }

    /**
     * One summary row per step for the Review step, in step order.
     *
     * @return list<array{key: string, step: string, label: string, lines: list<string>}>
     */
    #[Computed]
    public function setupReview(): array
    {
        $rows = [
            'event' => $this->eventReviewLines(),
            'station' => $this->reviewLines([
                trim($this->callsign.' '.$this->entryExchange),
                $this->club_name,
                $this->offersHomeEntries && $this->aggregate_enabled ? 'Members can score from home' : null,
            ]),
            'power' => $this->powerReviewLines(),
            'location' => $this->reviewLines([
                implode(', ', array_filter([$this->city, $this->state])),
                $this->gridSquare ? 'Grid '.AdvancedContactFields::formatGrid($this->gridSquare) : null,
                $this->talk_in_frequency ? 'Talk-in '.$this->talk_in_frequency : null,
            ]),
            'visitors' => [
                $this->is_open_to_public ? 'Open to the public' : 'Not open to the public',
                $this->guestbook_enabled ? 'Guestbook on' : 'Guestbook off',
            ],
        ];

        $review = [];

        foreach ($this->setupSteps as $step => $label) {
            if (isset($rows[$step])) {
                $review[] = ['key' => $step, 'step' => $step, 'label' => $label, 'lines' => $rows[$step]];
            }

            // The other callsigns at the site are set up on the Station step, so they follow it.
            if ($step === 'station' && ($siteLines = $this->siteCallsignReviewLines()) !== []) {
                $review[] = ['key' => 'site-callsigns', 'step' => 'station', 'label' => 'More callsigns', 'lines' => $siteLines];
            }
        }

        return $review;
    }

    /**
     * One line per other callsign at the site, such as "K1ABC 2A CT, GOTA K1GTA".
     *
     * @return list<string>
     */
    private function siteCallsignReviewLines(): array
    {
        $rows = collect($this->siteCallsigns)->filter(fn (array $row): bool => filled($row['callsign'] ?? null));

        if ($this->isSiteEntry || $rows->isEmpty()) {
            return [];
        }

        $classCodes = OperatingClass::query()->whereIn('id', $rows->pluck('operating_class_id')->filter())->pluck('code', 'id');
        $sectionCode = $this->section_id ? Section::query()->whereKey($this->section_id)->value('code') : null;

        return $rows->map(function (array $row) use ($classCodes, $sectionCode): string {
            $classCode = $classCodes[$row['operating_class_id']] ?? null;
            $exchange = $classCode !== null && $sectionCode !== null ? ' '.$row['transmitter_count'].$classCode.' '.$sectionCode : '';
            $gota = filled($row['gota_callsign'] ?? null) ? ', GOTA '.strtoupper($row['gota_callsign']) : '';

            return strtoupper($row['callsign']).$exchange.$gota;
        })->values()->all();
    }

    /**
     * The non-empty lines of a Review row, or "Not set" when there are none.
     *
     * @param  array<int, ?string>  $lines
     * @return list<string>
     */
    private function reviewLines(array $lines): array
    {
        return array_values(array_filter($lines)) ?: [self::REVIEW_NOT_SET];
    }

    /**
     * @return list<string>
     */
    private function eventReviewLines(): array
    {
        $lines = [
            $this->name,
            $this->event_type_id ? EventType::query()->whereKey($this->event_type_id)->value('name') : null,
        ];

        if ($this->start_time && $this->end_time) {
            $lines[] = Carbon::parse($this->start_time)->format('D M j, H:i').' to '.Carbon::parse($this->end_time)->format('D M j, H:i').' UTC';
        }

        return $this->reviewLines($lines);
    }

    /**
     * @return list<string>
     */
    private function powerReviewLines(): array
    {
        $lines = [];

        if ($this->max_power_watts) {
            $lines[] = $this->max_power_watts.' W'.($this->usesPowerMultiplier ? ', '.$this->powerMultiplier.'× multiplier' : '');
        }

        $sources = array_keys(array_filter([
            'commercial power' => $this->uses_commercial_power,
            'generator' => $this->uses_generator,
            'battery' => $this->uses_battery,
            'alternate power' => $this->uses_alternate_power || $this->uses_solar || $this->uses_wind || $this->uses_water || $this->uses_methane,
            (string) $this->uses_other_power => filled($this->uses_other_power),
        ]));

        if ($sources !== []) {
            $lines[] = ucfirst(implode(', ', $sources));
        }

        if ($this->has_gota_station && $this->gota_callsign) {
            $lines[] = 'GOTA station '.$this->gota_callsign;
        }

        return $lines ?: [self::REVIEW_NOT_SET];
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

        if ($this->siteLocked && in_array($property, ['event_type_id', 'start_time'], true) && $isRealChange) {
            $this->dispatch('notify', title: 'Field Locked', description: 'This field is locked because another callsign at this site has contacts or its event has started.');
            $this->skipRender();
        }

        // A submit resends untouched empty fields as "" over null; only a
        // real change to the location counts as editing it.
        $isLocationField = in_array($property, self::SAVED_LOCATION_PROPERTIES, true);

        if ($isLocationField && trim((string) $this->{$property}) !== trim((string) $value)) {
            $this->locationEdited = true;
        }
    }

    public function updatedEventTypeId($value): void
    {
        foreach ($this->siteCallsigns as $index => $row) {
            if (! $this->isRowLocked($row)) {
                $this->siteCallsigns[$index]['operating_class_id'] = null;
                $this->siteCallsigns[$index]['gota_callsign'] = null;
            }
        }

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

        if (preg_match('/^siteCallsigns\.(\d+)\.operating_class_id$/', $property, $matches) === 1) {
            $index = (int) $matches[1];

            if (! $this->rowAllowsGota($this->siteCallsigns[$index] ?? [])) {
                $this->siteCallsigns[$index]['gota_callsign'] = null;
            }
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

    protected function gridSquareProperty(): string
    {
        return 'gridSquare';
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
     * Whether the form shows the members-at-home settings: only on a club's
     * own ARRL Field Day event, and only to people who manage home entries.
     */
    #[Computed]
    public function offersHomeEntries(): bool
    {
        return $this->isFieldDay
            && $this->linked_event_id === null
            && ! $this->isHomeEntry
            && (auth()->user()?->can('manage-home-entries') ?? false);
    }

    /**
     * Whether this event is another callsign at a site, so its shared
     * settings are set on the site's main event.
     */
    #[Computed]
    public function isSiteEntry(): bool
    {
        return $this->linked_event_id !== null;
    }

    /**
     * The site's main event, for a callsign linked to it.
     */
    #[Computed]
    public function siteMainEvent(): ?Event
    {
        return $this->linked_event_id === null
            ? null
            : Event::withTrashed()->with('eventConfiguration')->find($this->linked_event_id);
    }

    /**
     * Whether another callsign at this site has contacts or has started,
     * which locks the event type and start date for the whole site.
     */
    #[Computed]
    public function siteLocked(): bool
    {
        return $this->lockedSiteEntryIds !== [];
    }

    /**
     * Load the other callsigns at this event's site into the form's rows.
     */
    private function loadSiteCallsigns(): void
    {
        if ($this->event === null || $this->event->linked_event_id !== null) {
            return;
        }

        $entries = $this->event->linkedEvents()
            ->with(['eventConfiguration' => fn ($query) => $query->withCount('contacts')])
            ->orderBy('id')
            ->get();

        $this->siteCallsigns = [];
        $this->lockedSiteEntryIds = [];
        $this->siteEntryContactCounts = [];

        foreach ($entries as $entry) {
            $configuration = $entry->eventConfiguration;

            $this->siteCallsigns[] = [
                'key' => 'entry-'.$entry->id,
                'event_id' => $entry->id,
                'callsign' => $configuration?->callsign,
                'operating_class_id' => $configuration?->operating_class_id,
                'transmitter_count' => $configuration?->transmitter_count ?? 1,
                'gota_callsign' => $configuration?->has_gota_station ? $configuration->gota_callsign : null,
            ];

            $this->siteEntryContactCounts[$entry->id] = (int) ($configuration?->contacts_count ?? 0);

            if ($configuration?->isLocked()) {
                $this->lockedSiteEntryIds[] = $entry->id;
            }
        }
    }

    /**
     * Add an empty row for another callsign at this site.
     */
    public function addSiteCallsign(): void
    {
        if ($this->linked_event_id !== null) {
            return;
        }

        $this->siteCallsigns[] = [
            'key' => 'new-'.str()->random(8),
            'event_id' => null,
            'callsign' => null,
            'operating_class_id' => null,
            'transmitter_count' => 1,
            'gota_callsign' => null,
        ];
    }

    /**
     * Remove a row. A saved callsign with contacts asks first, since removing
     * it archives its log.
     */
    public function removeSiteCallsign(string $key): void
    {
        $row = collect($this->siteCallsigns)->firstWhere('key', $key);

        if ($row === null) {
            return;
        }

        if ($row['event_id'] !== null && ($this->siteEntryContactCounts[$row['event_id']] ?? 0) > 0) {
            $this->confirmingRemoveKey = $key;
            $this->showRemoveSiteCallsignModal = true;

            return;
        }

        $this->dropSiteCallsign($key);
    }

    /**
     * Confirm button in the remove-callsign modal.
     */
    public function confirmRemoveSiteCallsign(): void
    {
        if ($this->confirmingRemoveKey !== null) {
            $this->dropSiteCallsign($this->confirmingRemoveKey);
        }

        $this->confirmingRemoveKey = null;
        $this->showRemoveSiteCallsignModal = false;
    }

    public function cancelRemoveSiteCallsign(): void
    {
        $this->confirmingRemoveKey = null;
        $this->showRemoveSiteCallsignModal = false;
    }

    /**
     * The row waiting in the remove-callsign modal, if any.
     *
     * @return array{callsign: ?string, contacts: int}|null
     */
    #[Computed]
    public function rowPendingRemoval(): ?array
    {
        $row = collect($this->siteCallsigns)->firstWhere('key', $this->confirmingRemoveKey);

        return $row === null ? null : [
            'callsign' => $row['callsign'],
            'contacts' => $this->siteEntryContactCounts[$row['event_id']] ?? 0,
        ];
    }

    private function dropSiteCallsign(string $key): void
    {
        $row = collect($this->siteCallsigns)->firstWhere('key', $key);

        if ($row === null) {
            return;
        }

        if ($row['event_id'] !== null) {
            $this->removedSiteEntryIds[] = (int) $row['event_id'];
        }

        $this->siteCallsigns = array_values(array_filter(
            $this->siteCallsigns,
            fn (array $candidate): bool => $candidate['key'] !== $key,
        ));
    }

    /**
     * Trim and upper-case the rows' callsigns before they're checked.
     */
    private function tidySiteCallsigns(): void
    {
        foreach ($this->siteCallsigns as $index => $row) {
            $this->siteCallsigns[$index]['callsign'] = strtoupper(trim((string) $row['callsign']));
            $this->siteCallsigns[$index]['gota_callsign'] = filled($row['gota_callsign'])
                ? strtoupper(trim((string) $row['gota_callsign']))
                : null;
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function isRowLocked(array $row): bool
    {
        return ($row['event_id'] ?? null) !== null && in_array((int) $row['event_id'], $this->lockedSiteEntryIds, true);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function rowAllowsGota(array $row): bool
    {
        $classId = $row['operating_class_id'] ?? null;

        return filled($classId) && (bool) $this->operatingClasses->firstWhere('id', (int) $classId)?->allows_gota;
    }

    /**
     * Copy the main event's shared settings into this form, so a linked
     * callsign always saves what its site's main event has.
     */
    private function loadSharedFromSiteMain(): void
    {
        $main = $this->siteMainEvent;

        if ($main === null) {
            return;
        }

        $mainConfig = $main->eventConfiguration;

        $this->name = $main->name;
        $this->event_type_id = $main->event_type_id;
        $this->year = $main->year;
        $this->rules_version = $main->rules_version;
        $this->start_time = $main->start_time?->format(self::DATETIME_FORMAT);
        $this->end_time = $main->end_time?->format(self::DATETIME_FORMAT);
        $this->setup_started_early = (bool) $main->setup_started_early;

        if ($mainConfig === null) {
            return;
        }

        $this->section_id = $mainConfig->section_id;
        $this->gridSquare = $mainConfig->grid_square;
        $this->latitude = $mainConfig->latitude;
        $this->longitude = $mainConfig->longitude;
        $this->city = $mainConfig->city;
        $this->state = $mainConfig->state;
        $this->talk_in_frequency = $mainConfig->talk_in_frequency;
        $this->saved_location_id = $mainConfig->saved_location_id;
        $this->locationEdited = false;
        $this->saveNewLocation = false;
        $this->changedLocationChoice = 'none';
        $this->is_open_to_public = (bool) $mainConfig->is_open_to_public;
        $this->public_directions = $mainConfig->public_directions;
        $this->public_visiting_hours = $mainConfig->public_visiting_hours;
        $this->public_contact_email = $mainConfig->public_contact_email;
        $this->public_contact_phone = $mainConfig->public_contact_phone;
        $this->public_website_url = $mainConfig->public_website_url;
        $this->public_description = $mainConfig->public_description;
        $this->guestbook_enabled = (bool) $mainConfig->guestbook_enabled;
        $this->guestbook_detection_radius = $mainConfig->guestbook_detection_radius ?? 500;
        $this->guestbook_local_subnets = is_array($mainConfig->guestbook_local_subnets)
            ? implode("\n", $mainConfig->guestbook_local_subnets)
            : $mainConfig->guestbook_local_subnets;
    }

    /**
     * Save the other callsigns' rows: add new ones, update changed ones,
     * delete removed ones, and copy the shared settings to all of them.
     */
    private function saveSiteCallsigns(Event $event): void
    {
        $service = app(SiteEntryService::class);
        $event->load('eventConfiguration', 'eventType');
        $entries = $event->linkedEvents()->with('eventConfiguration')->get()->keyBy('id');

        foreach (array_unique($this->removedSiteEntryIds) as $removedId) {
            if ($entries->has($removedId)) {
                $service->removeEntry($entries->get($removedId));
                $entries->forget($removedId);
            }
        }

        foreach ($this->siteCallsigns as $index => $row) {
            $values = [
                'callsign' => (string) $row['callsign'],
                'operating_class_id' => (int) $row['operating_class_id'],
                'transmitter_count' => (int) $row['transmitter_count'],
                'gota_callsign' => $this->rowAllowsGota($row) ? $row['gota_callsign'] : null,
            ];

            $entry = $row['event_id'] !== null ? $entries->get((int) $row['event_id']) : null;

            if ($entry !== null) {
                $service->updateEntry($entry, $values);
            } elseif ($row['event_id'] === null) {
                $this->siteCallsigns[$index]['event_id'] = $service->createEntry($event, $values)->id;
            }
        }

        $service->syncShared($event);
        app(AggregateEntryService::class)->syncFromClub($event);

        $this->removedSiteEntryIds = [];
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
    /**
     * Shows a typed grid the usual way, such as "FN31pr".
     */
    public function updatedGridSquare(): void
    {
        if (filled($this->gridSquare)) {
            $this->gridSquare = AdvancedContactFields::formatGrid(trim($this->gridSquare));
        }
    }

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
        $this->forgetLocationSuggestions();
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

        return match (true) {
            $selected !== null => $this->locationEdited && ! $this->matchesSavedLocation($selected) ? 'changed' : null,
            $this->hasUnsavedLocation() => 'new',
            default => null,
        };
    }

    /**
     * Whether the form holds a location that matches no saved location. A new
     * event offers once a location is typed; an existing or cloned event
     * already has one worth saving.
     */
    private function hasUnsavedLocation(): bool
    {
        if (! $this->locationEdited && $this->mode === 'create') {
            return false;
        }

        $typed = collect(self::LOCATION_PROPERTIES)->contains(fn (string $property): bool => filled($this->{$property}));

        return $typed && ! SavedLocation::query()->get()
            ->contains(fn (SavedLocation $location): bool => $this->matchesSavedLocation($location));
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
                $column === 'grid_square' => AdvancedContactFields::formatGrid(trim((string) $value)),
                $column === 'state' => strtoupper(trim((string) $value)),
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

    public function save(): void
    {
        if (! $this->persistFromAnyStep()) {
            return;
        }

        session()->flash('toast', ['title' => 'Success', 'description' => 'Event saved.', 'type' => 'success']);
        $this->redirect(route('events.index'), navigate: true);
    }

    /**
     * Power and Stations button on a site callsign row. A row that hasn't
     * been saved yet has no event to configure, so save the form first and
     * then open the new callsign's own settings.
     */
    public function configureSiteCallsign(string $key): void
    {
        if (collect($this->siteCallsigns)->firstWhere('key', $key) === null || ! $this->persistFromAnyStep()) {
            return;
        }

        $eventId = collect($this->siteCallsigns)->firstWhere('key', $key)['event_id'] ?? null;

        if ($eventId === null) {
            return;
        }

        session()->flash('toast', ['title' => 'Success', 'description' => 'Event saved.', 'type' => 'success']);
        $this->redirect(route('events.edit', $eventId), navigate: true);
    }

    /**
     * Validate and save the form. Returns false when it stays on the form,
     * either with an error or a warning about fields that locked mid-edit.
     */
    protected function persist(): bool
    {
        $this->authorizeMode();
        $this->normalizeFormInput();

        $validated = $this->validate();

        // STRICT VALIDATION: If editing currently active event, ensure end date doesn't exclude current time
        if ($this->mode === 'edit' && $this->eventId) {
            $isCurrentlyActive = Event::active()->where('id', $this->eventId)->exists();
            if ($isCurrentlyActive) {
                $newEndTime = Carbon::parse($validated['end_time']);

                if (appNow() > $newEndTime) {
                    $this->addError('end_time', 'Cannot set the end date before the current time on an active event.');

                    return false;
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

        if ($this->discardedLockedFields !== []) {
            $this->dispatch('toast',
                type: 'warning',
                title: 'Some changes weren\'t saved',
                description: 'Contacts were logged or the event started while you were editing, so these fields are now locked and weren\'t changed: '
                    .implode(', ', $this->discardedLockedFields).'. Your other changes were saved.',
                icon: 'phosphor-lock',
                timeout: 10000,
            );

            return false;
        }

        return true;
    }

    /**
     * Tidy typed values before they are validated, and pull the shared site
     * settings into a callsign that runs at another event's site.
     */
    private function normalizeFormInput(): void
    {
        if ($this->linked_event_id !== null) {
            $this->loadSharedFromSiteMain();
        }

        $this->callsign = strtoupper(trim((string) $this->callsign));
        $this->gota_callsign = filled($this->gota_callsign) ? strtoupper(trim($this->gota_callsign)) : null;
        $this->state = filled($this->state) ? strtoupper(trim($this->state)) : null;
        $this->gridSquare = filled($this->gridSquare) ? AdvancedContactFields::formatGrid(trim($this->gridSquare)) : null;
        $this->tidySiteCallsigns();
        $this->newLocationName = SavedLocation::tidyName($this->newLocationName);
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
        $this->saveSiteCallsigns($event);
        $this->saveHomeEntrySettings($event);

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

        // Contacts may have been logged at another callsign since the form opened.
        $siteLocked = $this->event->linkedEvents()->with('eventConfiguration')->get()
            ->contains(fn (Event $entry): bool => $entry->eventConfiguration?->isLocked() ?? false);

        if (! $this->isLocked && ! $siteLocked) {
            $eventData['event_type_id'] = $validated['event_type_id'];
            $eventData['start_time'] = $validated['start_time'];

            $eventType = EventType::find($validated['event_type_id']);
            $eventData['setup_allowed_from'] = $eventType?->setupAllowedFrom(Carbon::parse($validated['start_time']));
        }

        $eventData['setup_started_early'] = $this->setup_started_early && $this->offersEarlySetupChoice;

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

        $this->applySavedLocationChoice($this->configuration);

        if ($this->event->linked_event_id === null) {
            $this->saveSiteCallsigns($this->event);
            $this->saveHomeEntrySettings($this->event);
        }

        AuditLog::log('event.updated', oldValues: $oldValues, newValues: [
            'name' => $validated['name'],
            'callsign' => $validated['callsign'],
        ], auditable: $this->event);
    }

    /**
     * Save the members-at-home settings, the same ones Members at home sets.
     * An event that is no longer ARRL Field Day stops taking home entries.
     * People who can't manage home entries leave the settings as they were.
     */
    private function saveHomeEntrySettings(Event $event): void
    {
        if ($event->isHomeEntry() || ! (auth()->user()?->can('manage-home-entries') ?? false)) {
            return;
        }

        $isFieldDay = $event->fresh('eventType')?->eventType?->code === 'FD';

        app(AggregateEntryService::class)->configure(
            $event,
            $isFieldDay && $this->aggregate_enabled,
            $this->aggregate_requires_approval,
        );
        ClubAggregateService::forget($event->id);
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
            'callsign' => ['required', 'string', 'max:20', self::CALLSIGN_RULE, $this->siteCallsignRule()],
            'club_name' => [Rule::requiredIf(fn (): bool => $this->aggregate_enabled && $this->offersHomeEntries), 'nullable', 'string', 'max:255'],
            'aggregate_enabled' => ['boolean'],
            'aggregate_requires_approval' => ['boolean'],
            'section_id' => ['required', Rule::exists('sections', 'id')->whereNotIn('code', $this->foldedSectionCodes())],
            'operating_class_id' => ['required', 'exists:operating_classes,id'],
            'transmitter_count' => ['required', 'integer', 'min:1', 'max:99'],
            'year' => ['required', 'integer', 'between:2000,2099'],
            'rules_version' => ['nullable', 'string', 'max:16', 'regex:/^[A-Za-z0-9._-]+$/'],
            'event_type_id' => ['required', 'exists:event_types,id'],
            ...$this->siteCallsignRules(),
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
                self::CALLSIGN_RULE,
                $this->siteCallsignRule(),
            ],
        ];
    }

    /**
     * Validation rules for the other callsigns at this site.
     *
     * @return array<string, array<int, mixed>>
     */
    private function siteCallsignRules(): array
    {
        if ($this->linked_event_id !== null) {
            return [];
        }

        return [
            'siteCallsigns' => ['array', 'max:9'],
            'siteCallsigns.*.callsign' => ['required', 'string', 'max:20', self::CALLSIGN_RULE, $this->siteCallsignRule()],
            'siteCallsigns.*.operating_class_id' => [
                'required',
                Rule::exists('operating_classes', 'id')->where('event_type_id', $this->event_type_id),
            ],
            'siteCallsigns.*.transmitter_count' => ['required', 'integer', 'min:1', 'max:99'],
            'siteCallsigns.*.gota_callsign' => ['nullable', 'string', 'max:20', self::CALLSIGN_RULE, $this->siteCallsignRule()],
        ];
    }

    /**
     * A callsign can be used once at a site, as a callsign or a GOTA callsign.
     */
    private function siteCallsignRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            $taken = $this->siteCallsignOwner($attribute, is_string($value) ? $value : '');

            if ($taken !== null) {
                $fail("This callsign is already in use at this site ({$taken}).");
            }
        };
    }

    /**
     * Who else at this site uses the callsign, or null when nobody does. The
     * main event's form checks its own rows; a linked callsign's form checks
     * the other events saved at its site.
     */
    private function siteCallsignOwner(string $attribute, string $callsign): ?string
    {
        $callsign = strtoupper(trim($callsign));

        if ($callsign === '') {
            return null;
        }

        if ($this->linked_event_id !== null) {
            return $this->savedSiteCallsignOwner($callsign);
        }

        $match = collect($this->formSiteCallsigns())
            ->first(fn (array $entry, string $otherAttribute): bool => $otherAttribute !== $attribute && $entry[0] === $callsign);

        return $match[1] ?? null;
    }

    /**
     * Every callsign typed on the main event's form, keyed by its field.
     *
     * @return array<string, array{string, string}> callsign and the station using it
     */
    private function formSiteCallsigns(): array
    {
        $callsigns = [];
        $main = strtoupper(trim((string) $this->callsign));

        if ($main !== '') {
            $callsigns['callsign'] = [$main, $main];
        }

        if ($this->has_gota_station && filled($this->gota_callsign)) {
            $callsigns['gota_callsign'] = [strtoupper(trim($this->gota_callsign)), "{$main}'s GOTA station"];
        }

        foreach ($this->siteCallsigns as $index => $row) {
            $rowCallsign = strtoupper(trim((string) $row['callsign']));

            if ($rowCallsign !== '') {
                $callsigns["siteCallsigns.{$index}.callsign"] = [$rowCallsign, $rowCallsign];
            }

            if (filled($row['gota_callsign'])) {
                $callsigns["siteCallsigns.{$index}.gota_callsign"] = [strtoupper(trim((string) $row['gota_callsign'])), "{$rowCallsign}'s GOTA station"];
            }
        }

        return $callsigns;
    }

    /**
     * The other saved event at this linked callsign's site that uses the
     * callsign, or null when none does.
     */
    private function savedSiteCallsignOwner(string $callsign): ?string
    {
        $owner = Event::query()
            ->with('eventConfiguration:id,event_id,callsign,gota_callsign')
            ->where(fn ($query) => $query->whereKey($this->linked_event_id)->orWhere('linked_event_id', $this->linked_event_id))
            ->when($this->eventId !== null, fn ($query) => $query->whereKeyNot($this->eventId))
            ->get()
            ->first(fn (Event $event): bool => $event->eventConfiguration !== null && in_array($callsign, [
                strtoupper((string) $event->eventConfiguration->callsign),
                strtoupper((string) $event->eventConfiguration->gota_callsign),
            ], true));

        return $owner?->eventConfiguration?->callsign;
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
     * Validate the guestbook's local subnets, one network per line.
     */
    private function validateSubnets(?string $value, \Closure $fail): void
    {
        $error = SavedLocation::invalidSubnetMessage($value);

        if ($error !== null) {
            $fail($error);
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
            'club_name.required' => 'Enter a club name. Members operating from home use this exact name on their ARRL entries.',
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
            'operating_class_id' => self::OPERATING_CLASS_LABEL,
            'max_power_watts' => 'maximum power',
            'gota_callsign' => self::GOTA_CALLSIGN_LABEL,
            'uses_other_power' => 'other power source',
            'talk_in_frequency' => 'talk-in frequency',
            'public_directions' => 'directions',
            'public_visiting_hours' => 'visiting hours',
            'public_contact_email' => 'contact email',
            'public_contact_phone' => 'contact phone',
            'public_website_url' => 'website',
            'public_description' => 'public description',
            'guestbook_detection_radius' => 'detection radius',
            'siteCallsigns.*.callsign' => 'callsign',
            'siteCallsigns.*.operating_class_id' => self::OPERATING_CLASS_LABEL,
            'siteCallsigns.*.transmitter_count' => 'number of transmitters',
            'siteCallsigns.*.gota_callsign' => self::GOTA_CALLSIGN_LABEL,
            'newLocationName' => 'location name',
        ];
    }
}
