<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Models;

use App\Enums\ClubMemberStatus;
use App\Enums\PowerSource;
use App\Scoring\ClassPowerLimits;
use App\Scoring\Contracts\DeterminesContactCredit;
use App\Scoring\Contracts\FieldDayRuleSet;
use App\Scoring\Contracts\RuleSet;
use App\Scoring\Dto\Nomenclature;
use App\Scoring\Dto\PowerContext;
use App\Scoring\Dto\ScoreBreakdown;
use App\Scoring\Exceptions\UnknownRuleSet;
use App\Scoring\RuleSetFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Symfony\Component\HttpFoundation\IpUtils;

class EventConfiguration extends Model
{
    use HasFactory, SoftDeletes;

    /** Memoized RuleSet — resolved once per instance. */
    protected ?RuleSet $resolvedRuleSet = null;

    /**
     * Computed bonus points kept while withBonusesWorkedOutOnce() runs, by
     * bonus code. Null outside it, so nothing is kept between scorings.
     *
     * @var array<string, int>|null
     */
    private ?array $bonusMemo = null;

    protected $fillable = [
        'event_id',
        'created_by_user_id',
        'owner_user_id',
        'club_status',
        'participant_count_override',
        'callsign',
        'club_name',
        'logo_path',
        'tagline',
        'is_active',
        'section_id',
        'operating_class_id',
        'transmitter_count',
        'has_gota_station',
        'gota_callsign',
        'max_power_watts',
        'power_multiplier',
        'uses_commercial_power',
        'uses_generator',
        'uses_battery',
        'uses_solar',
        'uses_wind',
        'uses_water',
        'uses_methane',
        'uses_other_power',
        'guestbook_enabled',
        'interest_form_enabled',
        'grid_square',
        'latitude',
        'longitude',
        'city',
        'state',
        'talk_in_frequency',
        'saved_location_id',
        'guestbook_detection_radius',
        'guestbook_local_subnets',
        'is_open_to_public',
        'public_directions',
        'public_visiting_hours',
        'public_contact_email',
        'public_contact_phone',
        'public_website_url',
        'public_description',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'has_gota_station' => 'boolean',
            'uses_commercial_power' => 'boolean',
            'uses_generator' => 'boolean',
            'uses_battery' => 'boolean',
            'uses_solar' => 'boolean',
            'uses_wind' => 'boolean',
            'uses_water' => 'boolean',
            'uses_methane' => 'boolean',
            'guestbook_enabled' => 'boolean',
            'interest_form_enabled' => 'boolean',
            'is_open_to_public' => 'boolean',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'guestbook_detection_radius' => 'integer',
            'guestbook_local_subnets' => 'array',
            'club_status' => ClubMemberStatus::class,
            'participant_count_override' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * The member who owns this home entry. Null for the club's own entries.
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * Whether this is a member's home entry under a club event.
     */
    public function isHomeEntry(): bool
    {
        return $this->owner_user_id !== null || $this->club_status !== null;
    }

    /**
     * Whether the given user owns this home entry.
     */
    public function isOwnedBy(?User $user): bool
    {
        return $user !== null && $this->owner_user_id !== null && $this->owner_user_id === $user->id;
    }

    /**
     * Whether this home entry counts toward its club's aggregate score.
     */
    public function countsForClub(): bool
    {
        return $this->club_status === ClubMemberStatus::Approved;
    }

    /**
     * Resolve the RuleSet for this event configuration, memoized per instance.
     */
    protected function ruleSet(): RuleSet
    {
        if ($this->resolvedRuleSet !== null) {
            return $this->resolvedRuleSet;
        }

        $event = $this->event ?? $this->event()->first();

        return $this->resolvedRuleSet = app(RuleSetFactory::class)->forEvent($event);
    }

    /**
     * Drop the memoized RuleSet so the next resolution re-reads the event's
     * current rules_version. Call after persisting a rules_version change.
     */
    public function forgetResolvedRuleSet(): void
    {
        $this->resolvedRuleSet = null;
    }

    /**
     * The pinned ruleset, but only when it is an ARRL Field Day rulebook.
     *
     * Returns null for rulebooks built on a different model (e.g. Winter Field
     * Day), so the Field-Day-only calculators below degrade to a neutral value
     * instead of calling methods that rulebook does not implement.
     */
    protected function fieldDayRules(): ?FieldDayRuleSet
    {
        $rules = $this->ruleSet();

        return $rules instanceof FieldDayRuleSet ? $rules : null;
    }

    /**
     * Compose this configuration's score under its pinned ruleset.
     */
    public function scoreBreakdown(): ScoreBreakdown
    {
        return $this->ruleSet()->score($this);
    }

    /**
     * The award terminology used by this configuration's rulebook.
     */
    public function nomenclature(): Nomenclature
    {
        return $this->ruleSet()->nomenclature();
    }

    /**
     * Cabrillo CONTEST: identifier for this configuration's rulebook.
     */
    public function cabrilloContestName(): string
    {
        return $this->ruleSet()->cabrilloContestName();
    }

    /**
     * Slug this configuration's rulebook uses in exported log filenames.
     */
    public function logFilenameSlug(): string
    {
        return $this->ruleSet()->logFilenameSlug();
    }

    /**
     * This event's callsign when other events run at the same site, so a
     * notification can say which callsign it's about, or null when the event
     * runs alone or has no callsign.
     */
    public function sharedSiteCallsign(): ?string
    {
        if (! $this->callsign) {
            return null;
        }

        // Query rather than load the relation, so observers calling this
        // don't leave a cached event on the model for later code to trust.
        $event = $this->relationLoaded('event') ? $this->event : $this->event()->first();

        if ($event === null || count($event->siblingEventIds()) < 2) {
            return null;
        }

        return $this->callsign;
    }

    /**
     * Whether this event's rulebook submits on ARRL's Field Day entry form.
     */
    public function usesArrlSubmissionSheet(): bool
    {
        return $this->fieldDayRules() !== null;
    }

    /**
     * Whether this configuration's rulebook scores with a power multiplier.
     */
    public function usesPowerMultiplier(): bool
    {
        return $this->fieldDayRules() !== null;
    }

    /**
     * Sum of points on non-duplicate contacts, before any multiplier. GOTA
     * station contacts count here too; their GOTA bonus is separate.
     */
    public function qsoBasePoints(): int
    {
        if (! class_exists(Contact::class)) {
            return 0;
        }

        return (int) $this->contacts()
            ->where('is_duplicate', false)
            ->sum('points');
    }

    /**
     * Resolve points for a single contact via the event's pinned RuleSet.
     *
     * Handles mode_rule_points overrides internally.
     */
    public function pointsForContact(Mode $mode, Station $station): int
    {
        return $this->ruleSet()->pointsForContact($mode, $station);
    }

    /**
     * Non-duplicate contacts that earn credit under this configuration's rulebook.
     *
     * The single entry point for "which contacts count": QSO points, objectives,
     * and submitted logs (Cabrillo, ADIF, summary sheets) should all start here.
     * Contacts a rulebook gives no credit (e.g. WFD 2027 WSJT-mode or satellite
     * contacts) are left out; rulebooks without such rules return every
     * non-duplicate contact. GOTA contacts are included.
     *
     * @return HasMany<Contact, EventConfiguration>
     */
    public function creditableContacts(): HasMany
    {
        $query = $this->contacts()->where('is_duplicate', false);

        $this->contactCreditRules()?->constrainToCreditable($query);

        return $query;
    }

    /**
     * Why a contact earns no credit under this rulebook, or null when it does.
     *
     * Duplicates are a separate concern and are not reported here. Reads the
     * contact's `band` relation; eager-load it when checking many contacts.
     */
    public function contactNoCreditReason(Contact $contact): ?string
    {
        return $this->contactCreditRules()?->noCreditReason($contact);
    }

    /**
     * The rulebook's contact-credit rules, or null when every contact earns credit.
     *
     * Exposed so callers checking a page of contacts can resolve the rules once.
     */
    public function contactCreditRules(): ?DeterminesContactCredit
    {
        $rules = $this->ruleSet();

        return $rules instanceof DeterminesContactCredit ? $rules : null;
    }

    /**
     * Build a PowerContext from this configuration's effective power state.
     */
    protected function powerContext(): PowerContext
    {
        return new PowerContext(
            effectivePowerWatts: $this->effectiveMaxPowerWatts(),
            qualifiesForQrpNaturalBonus: $this->hasQrpNaturalPowerBonus(),
        );
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /**
     * The saved location the event form started from, if any. The location
     * values themselves are copied onto this configuration.
     */
    public function savedLocation(): BelongsTo
    {
        return $this->belongsTo(SavedLocation::class);
    }

    public function operatingClass(): BelongsTo
    {
        return $this->belongsTo(OperatingClass::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    public function bonuses(): HasMany
    {
        return $this->hasMany(EventBonus::class);
    }

    public function stations(): HasMany
    {
        return $this->hasMany(Station::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(Image::class);
    }

    /**
     * The album this entry's photos go in: the club site's main event, shared
     * by every call at the site and every member operating from home.
     */
    public function galleryConfiguration(): EventConfiguration
    {
        $event = $this->relationLoaded('event') ? $this->event : $this->event()->first();

        if ($event === null) {
            return $this;
        }

        $site = ($event->isHomeEntry() ? ($event->clubEvent ?? $event) : $event)->siteEvent();

        return $site->eventConfiguration ?? $this;
    }

    /**
     * Every configuration whose photos show in this album: the site's calls
     * and its members' home entries, including photos uploaded to them
     * before the album was shared.
     *
     * @return list<int>
     */
    public function galleryConfigurationIds(): array
    {
        $event = $this->relationLoaded('event') ? $this->event : $this->event()->first();

        if ($event === null) {
            return [$this->id];
        }

        return $event->clubFamily()
            ->map(fn (Event $member): ?int => $member->eventConfiguration?->id)
            ->push($this->id)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The photos in this entry's shared album (see galleryConfigurationIds).
     *
     * @return Builder<Image>
     */
    public function galleryImages(): Builder
    {
        return Image::query()->whereIn('event_configuration_id', $this->galleryConfigurationIds());
    }

    public function guestbookEntries(): HasMany
    {
        return $this->hasMany(GuestbookEntry::class);
    }

    /**
     * The configuration that owns the guestbook this event shares with its
     * site: the site's primary event's, or this one when it isn't linked.
     * Its guestbook switch and location settings apply to every event at
     * the site.
     */
    public function guestbookConfiguration(): EventConfiguration
    {
        return $this->event?->scheduleConfiguration() ?? $this;
    }

    /**
     * Ids of every configuration at this configuration's site, this one
     * included.
     *
     * @return list<int>
     */
    public function siteConfigurationIds(): array
    {
        $eventIds = $this->event?->siblingEventIds() ?? [];

        if (count($eventIds) <= 1) {
            return [$this->id];
        }

        return EventConfiguration::query()->whereIn('event_id', $eventIds)->pluck('id')->all();
    }

    /**
     * Guestbook entries signed at this configuration's site. Linked events
     * share one guestbook, so a visit counts for every event there.
     *
     * @return Builder<GuestbookEntry>
     */
    public function siteGuestbookEntries(): Builder
    {
        return GuestbookEntry::query()->whereIn('event_configuration_id', $this->siteConfigurationIds());
    }

    public function interests(): HasMany
    {
        return $this->hasMany(EventInterest::class);
    }

    public function shiftRoles(): HasMany
    {
        return $this->hasMany(ShiftRole::class);
    }

    public function safetyChecklistItems(): HasMany
    {
        return $this->hasMany(SafetyChecklistItem::class);
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function w1awBulletin(): HasOne
    {
        return $this->hasOne(W1awBulletin::class);
    }

    /**
     * Call signs are always capitals, including GOTA call signs saved in
     * lower case before the event form uppercased them.
     *
     * @return Attribute<?string, ?string>
     */
    protected function gotaCallsign(): Attribute
    {
        $upper = fn (?string $value): ?string => $value === null ? null : mb_strtoupper(trim($value));

        return Attribute::make(get: $upper, set: $upper);
    }

    public function getHasLocationAttribute(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }

    /**
     * The guestbook's local subnets that parse as networks. Blank or invalid
     * lines saved before validation covered them are skipped, never matched.
     *
     * @return list<string>
     */
    public function guestbookSubnets(): array
    {
        $subnets = array_map(
            fn (mixed $line): string => is_string($line) ? trim($line) : '',
            (array) $this->guestbook_local_subnets,
        );

        return array_values(array_filter($subnets, fn (string $line): bool => $line !== '' && SavedLocation::isValidSubnet($line)));
    }

    /**
     * Whether a visitor's address is on one of the guestbook's local subnets.
     * Pass the client address as Laravel resolves it ($request->ip()), which
     * honors only the configured trusted proxies.
     */
    public function guestbookSubnetsInclude(?string $ip): bool
    {
        $subnets = $this->guestbookSubnets();

        if ($ip === null || $ip === '' || $subnets === []) {
            return false;
        }

        return IpUtils::checkIp($ip, $subnets);
    }

    /**
     * Distance in meters from a point to the event location, or null when the
     * event has no coordinates.
     */
    public function distanceToEventInMeters(float $latitude, float $longitude): ?float
    {
        if (! $this->has_location) {
            return null;
        }

        $earthRadius = 6371000;
        $dLat = deg2rad((float) $this->latitude - $latitude);
        $dLon = deg2rad((float) $this->longitude - $longitude);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($latitude)) * cos(deg2rad((float) $this->latitude)) * sin($dLon / 2) ** 2;

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * Calculate power multiplier via the event's pinned RuleSet.
     */
    public function calculatePowerMultiplier(): string
    {
        return $this->fieldDayRules()?->powerMultiplier($this->powerContext()) ?? '1';
    }

    /**
     * The power the entry is scored at: the highest power on any contact.
     *
     * Per ARRL Field Day rules, the power multiplier applies to the entire
     * entry and follows the most power any transmitter actually used. Until a
     * contact with a power is logged, the planned power (the higher of the
     * event setting and any station's maximum) stands in, so the Scoring page,
     * submission sheet and Cabrillo header show what the entry is set up for.
     */
    public function effectiveMaxPowerWatts(): int
    {
        return $this->highestContactPowerWatts() ?? $this->plannedMaxPowerWatts();
    }

    /**
     * Highest power logged on any contact, or null when none records a power.
     * Duplicates count: they were still transmitted at that power.
     */
    public function highestContactPowerWatts(): ?int
    {
        $watts = $this->contacts()->max('power_watts');

        return $watts === null ? null : (int) $watts;
    }

    /**
     * The higher of the event's power setting and any station's maximum power.
     */
    public function plannedMaxPowerWatts(): int
    {
        $stationMaxPower = $this->stations()->max('max_power_watts') ?? 0;

        return max((int) $this->max_power_watts, (int) $stationMaxPower);
    }

    /**
     * Most power a contact may be made at under the event's rulebook for the
     * operating class, or null when the class has no limit (ARRL Field Day
     * Classes A, B and C are limited to 500 W PEP; Winter Field Day caps every
     * class at 100 W PEP). The limit is a rule of the event's rules version;
     * with no rulebook to judge by, there is no limit.
     */
    public function powerCapWatts(): ?int
    {
        $classCode = $this->operatingClass?->code;

        if ($classCode === null) {
            return null;
        }

        try {
            return ClassPowerLimits::for($this->ruleSet(), $classCode);
        } catch (UnknownRuleSet) {
            return null;
        }
    }

    /**
     * Whether a contact was made above the operating class's power limit.
     * Such contacts are logged but score 0 points.
     */
    public function exceedsPowerCap(Contact $contact): bool
    {
        $cap = $this->powerCapWatts();

        return $cap !== null
            && $contact->power_watts !== null
            && (int) $contact->power_watts > $cap;
    }

    /**
     * Number of non-duplicate contacts made above the operating class's power limit.
     */
    public function overPowerCapContactCount(): int
    {
        $cap = $this->powerCapWatts();

        if ($cap === null) {
            return 0;
        }

        return $this->contacts()
            ->where('is_duplicate', false)
            ->where('power_watts', '>', $cap)
            ->count();
    }

    /**
     * Station power sources the entry has used: the source recorded on each
     * contact when it was made, plus every station's current source.
     *
     * Contacts keep the source their station had at the time, so switching a
     * station back from commercial mains doesn't erase the contacts made on
     * mains. Event-level power flags are separate; see usesPowerSource().
     *
     * @return list<PowerSource>
     */
    public function stationPowerSourcesUsed(): array
    {
        $values = $this->contacts()
            ->whereNotNull('power_source')
            ->distinct()
            ->toBase()
            ->pluck('power_source')
            ->merge($this->stations()->whereNotNull('power_source')->distinct()->toBase()->pluck('power_source'));

        return $values
            ->map(fn (string $value): ?PowerSource => PowerSource::tryFrom($value))
            ->filter()
            ->unique(fn (PowerSource $source): string => $source->value)
            ->values()
            ->all();
    }

    /**
     * Whether the entry used a power source, from the event's power flags or
     * any station's power source (current, or recorded on a contact).
     *
     * @param  list<PowerSource>|null  $stationSources  Pass stationPowerSourcesUsed() to reuse it.
     */
    public function usesPowerSource(PowerSource $source, ?array $stationSources = null): bool
    {
        $eventFlag = match ($source) {
            PowerSource::CommercialMains => (bool) $this->uses_commercial_power,
            PowerSource::Generator => (bool) $this->uses_generator,
            PowerSource::Battery => (bool) $this->uses_battery,
            PowerSource::Solar => (bool) $this->uses_solar,
            PowerSource::Other => filled($this->uses_other_power),
        };

        return $eventFlag || in_array($source, $stationSources ?? $this->stationPowerSourcesUsed(), true);
    }

    /**
     * Whether any contact or setting puts the entry on commercial mains.
     * A Class A entry on mains is listed as A-Commercial and loses the
     * emergency power bonus.
     */
    public function usesCommercialMains(): bool
    {
        return $this->usesPowerSource(PowerSource::CommercialMains);
    }

    /**
     * Check if station qualifies for QRP natural power bonus (5x multiplier).
     *
     * Requires natural power sources at event level and no commercial/generator power.
     * Every station power source used, current or recorded on a contact, must
     * also be natural power.
     */
    public function hasQrpNaturalPowerBonus(): bool
    {
        $hasNaturalPower = $this->uses_battery
            || $this->uses_solar
            || $this->uses_wind
            || $this->uses_water;

        $hasDisqualifyingPower = $this->uses_commercial_power || $this->uses_generator;

        if (! $hasNaturalPower || $hasDisqualifyingPower) {
            return false;
        }

        foreach ($this->stationPowerSourcesUsed() as $source) {
            if (! $source->isNaturalPower()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Calculate total QSO score (points × power multiplier).
     */
    public function calculateQsoScore(): int
    {
        if (! class_exists(Contact::class)) {
            return 0;
        }

        return $this->qsoBasePoints() * (int) $this->calculatePowerMultiplier();
    }

    /**
     * Calculate GOTA bonus: points per non-duplicate GOTA contact, per the event's RuleSet.
     * Not multiplied by power multiplier.
     */
    public function calculateGotaBonus(): int
    {
        $perContact = $this->gotaBonusPointsPerContact();

        if ($perContact === 0) {
            return 0;
        }

        return $this->scoredGotaContacts()->count() * $perContact;
    }

    /**
     * GOTA bonus points each GOTA contact earns, or 0 without a GOTA station
     * or under a rulebook that has none.
     */
    public function gotaBonusPointsPerContact(): int
    {
        if (! $this->has_gota_station) {
            return 0;
        }

        return $this->fieldDayRules()?->gotaPointsPerContact() ?? 0;
    }

    /**
     * Non-duplicate GOTA contacts logged within the event period: the same
     * contacts DuplicateCheckService prices, since anything outside the
     * window earns 0 points. With no event window set, every contact counts.
     *
     * @return HasMany<Contact, $this>
     */
    protected function scoredGotaContacts(): HasMany
    {
        $event = $this->event;

        return $this->contacts()
            ->where('is_duplicate', false)
            ->where('is_gota_contact', true)
            ->when($event?->start_time !== null && $event?->end_time !== null, fn ($query) => $query
                ->where(fn ($inPeriod) => $inPeriod
                    ->whereBetween('qso_time', [$event->start_time, $event->operatingEndsAt()])
                    ->orWhereNull('qso_time')));
    }

    /**
     * Calculate GOTA coach bonus via the event's RuleSet threshold and bonus amount.
     */
    public function calculateGotaCoachBonus(): int
    {
        if (! $this->has_gota_station) {
            return 0;
        }

        $rules = $this->fieldDayRules();

        if (! $rules) {
            return 0;
        }

        $supervisedGotaCount = $this->scoredGotaContacts()
            ->whereHas('operatingSession', fn ($q) => $q->where('is_supervised', true))
            ->count();

        return $supervisedGotaCount >= $rules->gotaCoachThreshold() ? $rules->gotaCoachBonus() : 0;
    }

    /**
     * Count distinct registered youth users who completed at least one non-duplicate QSO.
     */
    public function countYouthWithQsos(): int
    {
        $youthUserIds = User::where('is_youth', true)->pluck('id');

        if ($youthUserIds->isEmpty()) {
            return 0;
        }

        $loggerIds = $this->contacts()
            ->notDuplicate()
            ->whereIn('logger_user_id', $youthUserIds)
            ->distinct()
            ->pluck('logger_user_id');

        $gotaOperatorIds = $this->contacts()
            ->notDuplicate()
            ->where('is_gota_contact', true)
            ->whereIn('gota_operator_user_id', $youthUserIds)
            ->distinct()
            ->pluck('gota_operator_user_id');

        return $loggerIds->merge($gotaOperatorIds)->unique()->count();
    }

    /**
     * Calculate youth participation bonus via the event's RuleSet.
     *
     * Combines auto-counted registered youth with QSOs and the youth with no
     * account entered on the event's Youth Participation card.
     */
    public function calculateYouthBonus(): int
    {
        return $this->rememberBonus('youth_participation', fn (): int => $this->workOutYouthBonus());
    }

    private function workOutYouthBonus(): int
    {
        $rules = $this->fieldDayRules();

        if (! $rules) {
            return 0;
        }

        $autoCount = $this->countYouthWithQsos();

        $bonusType = $rules->bonus('youth_participation');
        $maxOccurrences = $bonusType->max_occurrences ?? $rules->youthMaxCount();
        $basePoints = $bonusType->base_points ?? $rules->youthPointsPerYouth();

        $additional = 0;
        if ($bonusType) {
            $bonus = $this->bonuses()
                ->where('bonus_type_id', $bonusType->id)
                ->first();
            $additional = (int) ($bonus?->manual_quantity_adjustment ?? 0);
        }

        $total = min($autoCount + $additional, $maxOccurrences);

        return $total * $basePoints;
    }

    /**
     * Calculate emergency power bonus via the event's RuleSet.
     *
     * Awarded when running 100% on emergency power (no commercial power)
     * and the operating class is eligible for the bonus.
     * Disqualified if the event config uses commercial power, any station is
     * set to CommercialMains, or any contact was made while its station was.
     */
    public function calculateEmergencyPowerBonus(): int
    {
        return $this->rememberBonus('emergency_power', fn (): int => $this->workOutEmergencyPowerBonus());
    }

    private function workOutEmergencyPowerBonus(): int
    {
        $rules = $this->fieldDayRules();
        $bonusType = $rules?->bonus('emergency_power');

        $disqualified = ! $rules
            || ! $bonusType
            || ! $bonusType->is_active
            || ! $this->isClassEligibleForBonus($bonusType)
            || $this->usesCommercialMains();

        if ($disqualified) {
            return 0;
        }

        return min($this->transmitter_count, $rules->emergencyPowerMaxTransmitters()) * $bonusType->base_points;
    }

    /**
     * Determine whether this event's operating class may claim the given bonus.
     *
     * A bonus with no `eligible_classes` restriction is open to every class.
     * The column is decoded defensively because older rows store the list as a
     * JSON string rather than an array.
     */
    public function isClassEligibleForBonus(BonusType $bonusType): bool
    {
        $eligibleClasses = $bonusType->eligible_classes;

        if ($eligibleClasses === null) {
            return true;
        }

        if (is_string($eligibleClasses)) {
            $eligibleClasses = json_decode($eligibleClasses, true) ?? [];
        }

        return in_array($this->operatingClass?->code, $eligibleClasses);
    }

    /**
     * Calculate satellite QSO bonus via the event's RuleSet.
     *
     * Only eligible for classes A, B, F (per bonus type eligible_classes).
     */
    public function calculateSatelliteBonus(): int
    {
        return $this->rememberBonus('satellite_qso', fn (): int => $this->workOutSatelliteBonus());
    }

    private function workOutSatelliteBonus(): int
    {
        $bonusType = $this->ruleSet()->bonus('satellite_qso');

        if (! $bonusType || ! $bonusType->is_active) {
            return 0;
        }

        $classCode = $this->operatingClass?->code;
        $eligibleClasses = $bonusType->eligible_classes;

        if ($eligibleClasses !== null) {
            if (is_string($eligibleClasses)) {
                $eligibleClasses = json_decode($eligibleClasses, true) ?? [];
            }
            if (! in_array($classCode, $eligibleClasses)) {
                return 0;
            }
        }

        $hasSatelliteContact = $this->contacts()
            ->notDuplicate()
            ->where('is_satellite', true)
            ->exists();

        return $hasSatelliteContact ? (int) $bonusType->base_points : 0;
    }

    /**
     * Run a scoring that asks for the computed bonuses more than once (the
     * breakdown, then the snapshot's own figures) and work each out only
     * once. The kept values are dropped when the callback returns, so a
     * contact logged afterwards is always counted.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withBonusesWorkedOutOnce(callable $callback): mixed
    {
        $outer = $this->bonusMemo;
        $this->bonusMemo ??= [];

        try {
            return $callback();
        } finally {
            $this->bonusMemo = $outer;
        }
    }

    /**
     * @param  callable(): int  $workOut
     */
    private function rememberBonus(string $code, callable $workOut): int
    {
        if ($this->bonusMemo === null) {
            return $workOut();
        }

        return $this->bonusMemo[$code] ??= $workOut();
    }

    /**
     * Calculate total bonus points (verified event_bonuses + computed bonuses).
     */
    public function calculateBonusScore(): int
    {
        if (! class_exists(EventBonus::class)) {
            return 0;
        }

        $storedBonuses = (int) $this->bonuses()
            ->where('is_verified', true)
            ->whereHas('bonusType', fn ($q) => $q->whereNotIn('code', ['youth_participation', 'emergency_power', 'satellite_qso']))
            ->with('bonusType')
            ->get()
            ->filter(fn (EventBonus $bonus): bool => $this->isClassEligibleForBonus($bonus->bonusType))
            ->sum('calculated_points');

        return $storedBonuses + $this->calculateYouthBonus() + $this->calculateEmergencyPowerBonus() + $this->calculateSatelliteBonus();
    }

    /**
     * Calculate final score, as composed by the event's pinned RuleSet.
     */
    public function calculateFinalScore(): int
    {
        return $this->scoreBreakdown()->total;
    }

    /**
     * Check if configuration has any contacts.
     */
    public function hasContacts(): bool
    {
        if (! class_exists(Contact::class)) {
            return false;
        }

        return $this->contacts()->exists();
    }

    /**
     * Check if configuration has any GOTA contacts.
     */
    public function hasGotaContacts(): bool
    {
        if (! class_exists(Contact::class)) {
            return false;
        }

        return $this->contacts()
            ->where('is_gota_contact', true)
            ->exists();
    }

    /**
     * Check if configuration is locked: it has contacts, or it's a site's main
     * callsign whose event has started. A callsign added to a site partway
     * through stays editable until it logs its first contact; its start time
     * and event type come from the main callsign, which keeps its own lock.
     */
    public function isLocked(): bool
    {
        if ($this->hasContacts()) {
            return true;
        }

        $event = $this->event;

        // Linked callsigns and members' home entries stay editable until their first contact.
        return $event !== null && $event->linked_event_id === null && $event->club_event_id === null
            && $event->start_time <= appNow();
    }
}
