<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Models;

use App\Enums\VisitorCategory;
use App\Observers\EventObserver;
use App\Scoring\Dto\Nomenclature;
use App\Scoring\RuleSetFactory;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;

class Event extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Seconds the first-contact time stays cached. Contact writes clear it
     * (see ContactObserver); the TTL only covers bulk deletes that skip it.
     */
    private const FIRST_CONTACT_CACHE_SECONDS = 600;

    /**
     * Seconds this instance reuses its looked-up first-contact time, so a bulk
     * rescore asks the cache once rather than per contact, while a model held
     * by a long-running listener still sees a first contact logged later.
     */
    private const FIRST_CONTACT_MEMO_SECONDS = 5;

    /**
     * @var array{value: ?Carbon, at: int}|null
     */
    private ?array $firstContactMemo = null;

    protected $fillable = [
        'name',
        'event_type_id',
        'linked_event_id',
        'club_event_id',
        'year',
        'rules_version',
        'start_time',
        'end_time',
        'setup_allowed_from',
        'max_setup_hours',
        'setup_started_early',
        'is_active',
        'is_current',
        'aggregate_enabled',
        'aggregate_requires_approval',
        'aggregate_join_token',
    ];

    protected function casts(): array
    {
        return [
            'start_time' => 'datetime',
            'end_time' => 'datetime',
            'setup_allowed_from' => 'datetime',
            'setup_started_early' => 'boolean',
            'is_active' => 'boolean',
            'is_current' => 'boolean',
            'aggregate_enabled' => 'boolean',
            'aggregate_requires_approval' => 'boolean',
        ];
    }

    // Relationships
    public function eventType(): BelongsTo
    {
        return $this->belongsTo(EventType::class);
    }

    public function eventConfiguration(): HasOne
    {
        return $this->hasOne(EventConfiguration::class);
    }

    /**
     * The primary event this one shares a site with, when it is a linked event.
     */
    public function linkedTo(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'linked_event_id');
    }

    /**
     * Events linked to this one as the primary event of their site.
     */
    public function linkedEvents(): HasMany
    {
        return $this->hasMany(Event::class, 'linked_event_id');
    }

    /**
     * The club event a member's home entry scores for (ARRL aggregate club
     * scoring). Unlike linkedTo, this is not the same site: nothing about
     * the site is shared, only the club name and the event's dates and rules.
     */
    public function clubEvent(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'club_event_id');
    }

    /**
     * Members' home entries scoring for this club event.
     */
    public function homeEntries(): HasMany
    {
        return $this->hasMany(Event::class, 'club_event_id');
    }

    /**
     * Whether this event is a member's home entry under a club event.
     */
    public function isHomeEntry(): bool
    {
        return $this->club_event_id !== null;
    }

    /**
     * Whether members can join this event from home right now: an ARRL Field
     * Day site event with home entries turned on, a club name to score for,
     * and an end still ahead. Winter Field Day has no aggregate scoring.
     */
    public function acceptsHomeEntries(): bool
    {
        if (! $this->aggregate_enabled || $this->isHomeEntry() || $this->linked_event_id !== null) {
            return false;
        }

        if ($this->end_time === null || $this->end_time->lt(appNow())) {
            return false;
        }

        return $this->loadMissing('eventType')->eventType?->code === 'FD'
            && filled($this->loadMissing('eventConfiguration')->eventConfiguration?->club_name);
    }

    /**
     * The event whose W1AW bulletin schedule this event shows. Linked calls
     * at one site share the primary event's schedule, and a member's home
     * entry reads its club site's, since the transmission times are the same
     * for everyone and members can't import a schedule themselves.
     */
    public function bulletinScheduleEvent(): Event
    {
        if ($this->isHomeEntry() && $this->clubEvent !== null) {
            return $this->clubEvent->siteEvent();
        }

        return $this->siteEvent();
    }

    /**
     * The primary event of this event's site: the event it is linked to,
     * or itself when it isn't linked. The primary owns the shared schedule.
     */
    public function siteEvent(): Event
    {
        if ($this->linked_event_id === null) {
            return $this;
        }

        return $this->linkedTo ?? $this;
    }

    /**
     * Whether other events run at this event's site: it is linked to a
     * primary, or other events are linked to it.
     */
    public function hasSiteSiblings(): bool
    {
        if ($this->linked_event_id !== null) {
            return true;
        }

        return $this->relationLoaded('linkedEvents')
            ? $this->linkedEvents->isNotEmpty()
            : $this->linkedEvents()->exists();
    }

    /**
     * The name headers show for this event: the site's primary event's name,
     * so every callsign at a site shows the same one. Stored names don't
     * change. With $withCallsign, a linked event's callsign is added so the
     * calls can still be told apart where the callsign isn't shown nearby.
     */
    public function siteDisplayName(bool $withCallsign = false): string
    {
        $name = $this->siteEvent()->name;
        $callsign = $withCallsign ? $this->siteDisplayCallsign() : null;

        return $callsign === null ? $name : "{$name} · {$callsign}";
    }

    /**
     * The label event pickers show: the event's own name, plus its callsign
     * when other events share the site, since linked events usually share a
     * name. Eager-load eventConfiguration and linkedEvents for lists.
     */
    public function pickerName(): string
    {
        $callsign = $this->siteDisplayCallsign();

        return $callsign === null ? $this->name : "{$this->name} · {$callsign}";
    }

    /**
     * The callsign siteDisplayName(withCallsign: true) adds after the site
     * name, for headers that show it separately so it's never cut off: set
     * only when other events share the site.
     */
    public function siteDisplayCallsign(): ?string
    {
        $callsign = $this->eventConfiguration?->callsign;

        return filled($callsign) && $this->hasSiteSiblings() ? $callsign : null;
    }

    /**
     * The configuration that owns this event's volunteer schedule: the site's
     * primary event's, falling back to this event's own.
     */
    public function scheduleConfiguration(): ?EventConfiguration
    {
        return $this->siteEvent()->eventConfiguration ?? $this->eventConfiguration;
    }

    /**
     * Whether the site's volunteer schedule has a shift open for sign-ups.
     */
    public function hasOpenShifts(): bool
    {
        return $this->scheduleConfiguration()?->shifts()->where('is_open', true)->exists() ?? false;
    }

    /**
     * Every event at this event's site, this one included, primary first.
     *
     * @return Collection<int, Event>
     */
    public function siblingEvents(): Collection
    {
        $siteId = $this->siteEvent()->id;

        return Event::query()
            ->where(fn ($query) => $query->where('id', $siteId)->orWhere('linked_event_id', $siteId))
            ->with('eventConfiguration')
            ->orderByRaw('linked_event_id is not null')
            ->orderBy('id')
            ->get();
    }

    /**
     * Ids of every event at this event's site, this one included.
     *
     * @return list<int>
     */
    public function siblingEventIds(): array
    {
        if ($this->linked_event_id === null && ! $this->relationLoaded('linkedEvents') && ! $this->linkedEvents()->exists()) {
            return [$this->id];
        }

        return $this->siblingEvents()->pluck('id')->all();
    }

    /**
     * The callsign a page header names after its title, with "(home)" after
     * a member's home call: "K3CPK (home)". Null without a callsign.
     */
    public function headerCallsign(): ?string
    {
        $callsign = $this->eventConfiguration?->callsign;

        if (blank($callsign)) {
            return null;
        }

        return $this->isHomeEntry() ? "{$callsign} (home)" : $callsign;
    }

    /**
     * Every log under this event's club: the calls at the club site, then
     * members' home entries by callsign. A home entry finds its club's
     * family through the club event. For pickers that let anyone look at
     * everyone else's log and map.
     *
     * @return Collection<int, Event>
     */
    public function clubFamily(): Collection
    {
        $site = ($this->isHomeEntry() ? ($this->clubEvent ?? $this) : $this)->siteEvent();

        $homeEntries = $site->homeEntries()
            ->with('eventConfiguration')
            ->get()
            ->sortBy(fn (Event $entry): string => (string) $entry->eventConfiguration?->callsign)
            ->values();

        return $site->siblingEvents()
            ->concat($homeEntries)
            ->filter(fn (Event $event): bool => $event->eventConfiguration !== null)
            ->values();
    }

    /**
     * A sample exchange valid for the given event type code. Winter Field Day
     * classes are H, I, O and M; ARRL Field Day uses A through F.
     */
    public static function exchangeExampleFor(?string $eventTypeCode): string
    {
        return $eventTypeCode === 'WFD' ? 'W1AW 1H CT' : 'W1AW 3A CT';
    }

    /**
     * Whether the given event runs at the same site as this one (or is this one).
     */
    public function isSiblingOf(?Event $other): bool
    {
        if ($other === null) {
            return false;
        }

        return $this->siteEvent()->id === $other->siteEvent()->id;
    }

    public function contacts(): HasManyThrough
    {
        return $this->hasManyThrough(
            Contact::class,
            EventConfiguration::class,
            'event_id',
            'event_configuration_id'
        );
    }

    // Scopes
    //
    // The lifecycle scopes below (active, upcoming, notEnded, completed,
    // inSetupWindow) leave out members' home entries. Those run on the club
    // event's dates, and are reached through their owner, never as "the
    // event that is on now", a list of events or an equipment target.

    public function scopeActive($query)
    {
        return $query->whereNull('club_event_id')
            ->where('start_time', '<=', appNow())
            ->where('end_time', '>=', appNow());
    }

    public function scopeUpcoming($query)
    {
        return $query->whereNull('club_event_id')->where('start_time', '>', appNow());
    }

    /**
     * Events that are in progress or still to come: anything equipment can
     * be committed to.
     */
    public function scopeNotEnded($query)
    {
        return $query->whereNull('club_event_id')->where('end_time', '>=', appNow());
    }

    public function scopeCompleted($query)
    {
        return $query->whereNull('club_event_id')->where('end_time', '<', appNow());
    }

    /**
     * Events run by the club itself: everything but members' home entries.
     */
    public function scopeExcludingHomeEntries($query)
    {
        return $query->whereNull('club_event_id');
    }

    public function scopeInProgress($query)
    {
        return $this->scopeActive($query);
    }

    public function scopeInSetupWindow($query)
    {
        return $query->whereNull('club_event_id')
            ->whereNotNull('setup_allowed_from')
            ->where('setup_allowed_from', '<=', appNow())
            ->where('start_time', '>', appNow());
    }

    /**
     * Calculate setup_allowed_from by subtracting the given offset from the event start time.
     */
    public static function calculateSetupAllowedFrom(Carbon $startTime, int $offsetHours): Carbon
    {
        return $startTime->copy()->subHours($offsetHours);
    }

    /**
     * Field Day classes that may operate the whole 27-hour period when they
     * wait for the start to begin setting up. Rule 3.1 names A and B; Class F
     * (an EOC activated by a group) is treated like A, as the rulebook ties
     * F to A's rules without saying so for the operating period.
     *
     * @var list<string>
     */
    public const FULL_PERIOD_CLASSES = ['A', 'B', 'F'];

    /**
     * Whether this Field Day station may operate only 24 consecutive hours
     * from its first contact: it started setup before the contest (rule 3.2),
     * or its class is not one that rule 3.1 allows the full 27 hours.
     */
    public function isLimitedToTwentyFourHours(): bool
    {
        if ($this->setup_started_early) {
            return true;
        }

        if ($this->eventType?->code !== 'FD') {
            return false;
        }

        $classCode = $this->eventConfiguration?->operatingClass?->code;

        return $classCode !== null && ! in_array($classCode, self::FULL_PERIOD_CLASSES, true);
    }

    /**
     * When contacts stop counting: the end of the operating period.
     *
     * Normally the event end. A Field Day station limited to 24 consecutive
     * hours (see isLimitedToTwentyFourHours()) stops at the earlier of the
     * event end and 24 hours after its first contact, once that contact
     * exists. Event lifecycle (active, grace, archived) always follows the
     * real end_time.
     */
    public function operatingEndsAt(): ?Carbon
    {
        if ($this->end_time === null || ! $this->isLimitedToTwentyFourHours()) {
            return $this->end_time;
        }

        $firstContactAt = $this->firstContactAt();

        if ($firstContactAt === null) {
            return $this->end_time;
        }

        return $firstContactAt->copy()->addHours(24)->min($this->end_time);
    }

    /**
     * Whether a QSO time falls inside the start time and operating end,
     * inclusive. An event with no window set accepts every time.
     */
    public function isWithinOperatingPeriod(Carbon $time): bool
    {
        $end = $this->operatingEndsAt();

        if ($this->start_time === null || $end === null) {
            return true;
        }

        return $time->between($this->start_time, $end);
    }

    /**
     * Time of the event's earliest live contact at or after the start, from
     * any station including GOTA. Null before the first contact.
     *
     * Cached per event configuration and cleared whenever a contact is
     * written, so hot paths don't run the MIN query on every request.
     */
    public function firstContactAt(): ?Carbon
    {
        if ($this->start_time === null) {
            return null;
        }

        if ($this->firstContactMemo !== null && time() - $this->firstContactMemo['at'] < self::FIRST_CONTACT_MEMO_SECONDS) {
            return $this->firstContactMemo['value'];
        }

        $configurationId = $this->eventConfiguration?->id;
        $value = null;

        if ($configurationId !== null) {
            $timestamp = Cache::remember(
                self::firstContactCacheKey($configurationId),
                self::FIRST_CONTACT_CACHE_SECONDS,
                fn (): int => ($first = Contact::query()
                    ->where('event_configuration_id', $configurationId)
                    ->where('qso_time', '>=', $this->start_time)
                    ->min('qso_time')) === null ? 0 : Carbon::parse($first)->getTimestamp(),
            );

            $value = $timestamp > 0 ? Carbon::createFromTimestamp($timestamp, 'UTC') : null;
        }

        $this->firstContactMemo = ['value' => $value, 'at' => time()];

        return $value;
    }

    /**
     * Drop the cached first-contact time after a contact for this
     * configuration is added, moved, deleted or restored.
     */
    public static function forgetFirstContactAt(int $eventConfigurationId): void
    {
        Cache::forget(self::firstContactCacheKey($eventConfigurationId));
    }

    /**
     * Drop this instance's few-second memo of the first-contact time, so the
     * next firstContactAt() reads the shared cache, which a contact write
     * clears. Cheaper than fresh() when only that time may have moved.
     */
    public function forgetMemoizedFirstContactAt(): static
    {
        $this->firstContactMemo = null;

        return $this;
    }

    private static function firstContactCacheKey(int $eventConfigurationId): string
    {
        return "event-configuration:{$eventConfigurationId}:first-contact-at";
    }

    // Accessors

    /**
     * Resolved rules_version, falling back to the event year for legacy rows.
     */
    public function getEffectiveRulesVersionAttribute(): string
    {
        return $this->rules_version ?? (string) $this->year;
    }

    /**
     * Version of the ruleset the factory actually resolves for this event.
     *
     * Differs from effective_rules_version when the requested version is not
     * yet registered — the factory falls back to the newest shipped ruleset,
     * and this accessor reflects what is really scoring the event.
     */
    public function getResolvedRulesVersionAttribute(): string
    {
        return app(RuleSetFactory::class)->forEvent($this)->version();
    }

    /**
     * The terminology of the rulebook this event is scored under.
     *
     * Falls back to Field Day wording for an event with no type yet, so
     * labels render before the event is fully configured.
     */
    public function nomenclature(): Nomenclature
    {
        if (! $this->loadMissing('eventType')->eventType) {
            return new Nomenclature;
        }

        return app(RuleSetFactory::class)->forEvent($this)->nomenclature();
    }

    /**
     * Whether this event's rulebook awards points for message traffic.
     *
     * ARRL Field Day scores the SM/SEC message and NTS traffic; Winter Field
     * Day does not, so message handling is tracked there without points.
     * Assumes Field Day for an event with no type yet.
     */
    public function scoresMessageBonuses(): bool
    {
        if (! $this->loadMissing('eventType')->eventType) {
            return true;
        }

        return app(RuleSetFactory::class)->forEvent($this)->bonusRuleReference('sm_sec_message') !== null;
    }

    /**
     * Visitor categories whose verified visits earn a bonus under this event's rulebook.
     *
     * ARRL Field Day awards elected official and served agency visits; Winter
     * Field Day does not, so the guestbook tracks those visitors without points.
     * Assumes Field Day for an event with no type yet.
     *
     * @return list<VisitorCategory>
     */
    public function guestbookBonusCategories(): array
    {
        if (! $this->loadMissing('eventType')->eventType) {
            return VisitorCategory::bonusEligible();
        }

        $rules = app(RuleSetFactory::class)->forEvent($this);

        return array_values(array_filter(
            VisitorCategory::bonusEligible(),
            fn (VisitorCategory $category) => $rules->bonusRuleReference($category->bonusCode()) !== null,
        ));
    }

    public function getStatusAttribute(): string
    {
        $now = appNow();

        return match (true) {
            $this->setup_allowed_from && $this->start_time && $this->setup_allowed_from <= $now && $this->start_time > $now => 'setup',
            $this->start_time && $this->start_time > $now => 'upcoming',
            $this->start_time && $this->end_time && $this->start_time <= $now && $this->end_time >= $now => 'active',
            $this->end_time && $this->end_time < $now => 'completed',
            default => 'upcoming',
        };
    }

    public function getStatusBadgeColorAttribute(): string
    {
        return match ($this->status) {
            'active' => 'success',
            'setup' => 'warning',
            'upcoming' => 'info',
            'completed' => 'neutral',
        };
    }

    public function getContactsCountAttribute(): int
    {
        return $this->eventConfiguration?->contacts()->count() ?? 0;
    }

    public function getFinalScoreAttribute(): int
    {
        return $this->eventConfiguration?->calculateFinalScore() ?? 0;
    }

    /**
     * Run the given callback with the rules_version lock disabled.
     *
     * Used by admin-initiated rescore flows that need to change the pinned
     * version on an event that has already started.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withoutRulesVersionLock(callable $callback): mixed
    {
        return EventObserver::withoutRulesVersionLock($callback);
    }
}
