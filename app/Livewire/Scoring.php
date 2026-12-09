<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire;

use App\Livewire\Concerns\HasBandModeGrid;
use App\Livewire\Concerns\ResolvesBonusRule;
use App\Models\Band;
use App\Models\BonusType;
use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Mode;
use App\Models\Station;
use App\Scoring\Contracts\ImpliesObjectives;
use App\Scoring\Dto\Nomenclature;
use App\Scoring\Dto\ScoreBreakdown;
use App\Scoring\Dto\ScoreSnapshot;
use App\Scoring\Dto\ScoreTerm;
use App\Scoring\RuleSetFactory;
use App\Services\ClubAggregateService;
use App\Services\EventContextService;
use App\Services\ScoreCache;
use App\Support\BroadcastChannels;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;

class Scoring extends Component
{
    use HasBandModeGrid;
    use ResolvesBonusRule;

    public ?Event $event = null;

    public function mount(): void
    {
        $this->event = app(EventContextService::class)->getContextEvent();

        // The context event already carries its configuration, so only the
        // relations it lacks are loaded.
        $this->event?->loadMissing([
            'eventConfiguration.section',
            'eventConfiguration.operatingClass',
            'eventConfiguration.bonuses',
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        if (! $this->event) {
            return [];
        }

        return BroadcastChannels::contactChangeListeners($this->event->id, 'handleContactLogged');
    }

    /**
     * Handle real-time ContactLogged broadcast.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleContactLogged(array $payload): void
    {
        $this->clearComputedCache();
    }

    /**
     * Get the active event configuration.
     */
    protected function config(): ?EventConfiguration
    {
        $config = $this->event?->eventConfiguration;

        // Point the configuration back at the event in hand, so resolving its
        // rule set doesn't load the event and its type a second time.
        if ($config !== null && ! $config->relationLoaded('event')) {
            $config->setRelation('event', $this->event);
        }

        return $config;
    }

    // ========================================================================
    // SCORE TOTALS
    // ========================================================================

    /**
     * QSO points as the event's ruleset counts them.
     *
     * Delegating to the breakdown keeps this figure identical to the one in the
     * headline equation — Winter Field Day excludes satellite QSOs from QSO
     * credit, so a raw sum over contacts would disagree with the score shown.
     */
    /**
     * The club aggregate (site plus members at home), shown apart from this
     * entry's own score. Null when the event takes no home entries.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function clubAggregate(): ?array
    {
        return $this->event === null ? null : app(ClubAggregateService::class)->forClub($this->event);
    }

    #[Computed]
    public function qsoBasePoints(): int
    {
        return $this->breakdown?->value('qso_points') ?? 0;
    }

    #[Computed]
    public function powerMultiplier(): int
    {
        return $this->snapshot?->powerMultiplier ?? 1;
    }

    #[Computed]
    public function qsoScore(): int
    {
        return $this->snapshot?->qsoScore ?? 0;
    }

    #[Computed]
    public function gotaBonus(): int
    {
        return $this->snapshot?->gotaBonus ?? 0;
    }

    #[Computed]
    public function gotaCoachBonus(): int
    {
        return $this->snapshot?->gotaCoachBonus ?? 0;
    }

    #[Computed]
    public function gotaTotalBonus(): int
    {
        return $this->gotaBonus + $this->gotaCoachBonus;
    }

    #[Computed]
    public function gotaSupervisedCount(): int
    {
        if (! $this->config()) {
            return 0;
        }

        return $this->config()->contacts()
            ->where('is_duplicate', false)
            ->where('is_gota_contact', true)
            ->whereHas('operatingSession', fn ($q) => $q->where('is_supervised', true))
            ->count();
    }

    #[Computed]
    public function bonusScore(): int
    {
        return $this->snapshot?->bonusScore ?? 0;
    }

    #[Computed]
    public function finalScore(): int
    {
        return $this->snapshot?->total() ?? 0;
    }

    /**
     * The score worked out once and shared with the dashboard widgets and My
     * Field Day, or null with no config.
     */
    #[Computed]
    public function snapshot(): ?ScoreSnapshot
    {
        $config = $this->config();

        return $config === null ? null : app(ScoreCache::class)->forConfiguration($config);
    }

    /**
     * The pinned ruleset's own score composition, or null with no config.
     */
    #[Computed]
    public function breakdown(): ?ScoreBreakdown
    {
        return $this->snapshot?->breakdown;
    }

    /**
     * Ordered headline equation parts supplied by the ruleset.
     *
     * @return array<int, ScoreTerm|string>
     */
    #[Computed]
    public function headline(): array
    {
        return $this->breakdown?->headline ?? [];
    }

    /**
     * The award wording this event's rulebook uses ("Bonus" vs "Objective").
     */
    #[Computed]
    public function terms(): Nomenclature
    {
        return $this->config()?->nomenclature() ?? new Nomenclature;
    }

    /**
     * Whether this rulebook scores with a power multiplier at all.
     *
     * Winter Field Day caps every station at 100 W PEP and has no multiplier,
     * so the power column and its explainer are hidden for those events.
     */
    #[Computed]
    public function usesPowerMultiplier(): bool
    {
        return $this->config()?->usesPowerMultiplier() ?? true;
    }

    /**
     * Objective completion for rulebooks that track it, as {achieved, available, percent}.
     *
     * WFDA records the percentage of objectives completed year over year, so
     * it belongs next to the score rather than only in the multiplier.
     *
     * @return array{achieved: int, available: int, percent: int}|null
     */
    #[Computed]
    public function objectiveProgress(): ?array
    {
        $breakdown = $this->breakdown;
        $achieved = $breakdown?->line('objectives_achieved');

        if (! $breakdown || ! $achieved) {
            return null;
        }

        $available = $breakdown->value('objectives_available');

        return [
            'achieved' => $achieved->value,
            'available' => $available,
            'percent' => $available > 0 ? (int) round($achieved->value / $available * 100) : 0,
        ];
    }

    /**
     * Whether this rulebook's awards are multipliers rather than point values.
     */
    #[Computed]
    public function awardsAreMultipliers(): bool
    {
        return $this->terms->awardsAreMultipliers;
    }

    // ========================================================================
    // QSO BREAKDOWN
    // ========================================================================

    /**
     * Every contact logged for the event, GOTA and dupes included: the
     * logbook's unfiltered row count.
     */
    #[Computed]
    public function totalContacts(): int
    {
        return $this->contactCounts['total'];
    }

    /**
     * The page's contact counts from one pass over the log.
     *
     * @return array{total: int, valid: int, duplicate: int, gota: int}
     */
    #[Computed]
    public function contactCounts(): array
    {
        $config = $this->config();

        if (! $config) {
            return ['total' => 0, 'valid' => 0, 'duplicate' => 0, 'gota' => 0];
        }

        $row = $config->contacts()
            ->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw('sum(case when is_duplicate = 0 then 1 else 0 end) as valid')
            ->selectRaw('sum(case when is_duplicate = 1 then 1 else 0 end) as duplicate')
            ->selectRaw('sum(case when is_duplicate = 0 and is_gota_contact = 1 then 1 else 0 end) as gota')
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'valid' => (int) ($row->valid ?? 0),
            'duplicate' => (int) ($row->duplicate ?? 0),
            'gota' => (int) ($row->gota ?? 0),
        ];
    }

    /**
     * Non-duplicate contacts, GOTA included: the QSO count the dashboard and
     * logbook show.
     */
    #[Computed]
    public function validContacts(): int
    {
        return $this->contactCounts['valid'];
    }

    #[Computed]
    public function duplicateCount(): int
    {
        return $this->contactCounts['duplicate'];
    }

    /**
     * Non-duplicate contacts the rulebook logs but gives no credit (e.g. WFD
     * 2027 WSJT-mode and satellite contacts). Zero for rulebooks without such rules.
     */
    #[Computed]
    public function noCreditContactCount(): int
    {
        return $this->breakdown?->value('no_credit_contacts') ?? 0;
    }

    #[Computed]
    public function duplicateRate(): float
    {
        $total = $this->totalContacts;

        if ($total === 0) {
            return 0.0;
        }

        return round(($this->duplicateCount / $total) * 100, 1);
    }

    #[Computed]
    public function gotaContactCount(): int
    {
        return $this->contactCounts['gota'];
    }

    /**
     * Non-duplicate contacts with 0 points for a reason other than the power
     * limit, which has its own notice.
     */
    #[Computed]
    public function zeroPointContactCount(): int
    {
        $config = $this->config();

        if (! $config) {
            return 0;
        }

        $cap = $config->powerCapWatts();

        return $config->contacts()
            ->where('is_duplicate', false)
            ->where('points', 0)
            ->when($cap !== null, fn ($query) => $query->where(fn ($q) => $q
                ->whereNull('power_watts')
                ->orWhere('power_watts', '<=', $cap)))
            ->count();
    }

    /**
     * Non-duplicate contacts made above the operating class's power limit.
     */
    #[Computed]
    public function overPowerCapContactCount(): int
    {
        return $this->config()?->overPowerCapContactCount() ?? 0;
    }

    // ========================================================================
    // BAND/MODE GRID (via HasBandModeGrid trait)
    // ========================================================================

    protected function bandModeGridQuery(): Builder
    {
        return Contact::where('event_configuration_id', $this->config()->id)
            ->notDuplicate();
    }

    // ========================================================================
    // BONUS LIST
    // ========================================================================

    #[Computed]
    public function bonusList(): array
    {
        $eventTypeId = $this->event?->event_type_id;

        $classCode = $this->config()?->operatingClass?->code;

        $rulesVersion = $this->event?->resolved_rules_version;

        $query = BonusType::where('is_active', true);
        if ($eventTypeId) {
            $query->where('event_type_id', $eventTypeId);
        }
        if ($rulesVersion !== null) {
            $query->where('rules_version', $rulesVersion);
        }
        $bonusTypes = $query->orderByDesc('objective_multiplier')->orderByDesc('base_points')->get()
            ->filter(fn (BonusType $bt) => $bt->eligible_classes === null
                || ($classCode !== null && in_array($classCode, $bt->eligible_classes, true)));

        $claimedBonuses = $this->config()
            ? $this->config()->bonuses->keyBy('bonus_type_id')
            : collect();

        $youthPoints = $this->snapshot?->youthBonus ?? 0;
        $emergencyPowerPoints = $this->snapshot?->emergencyPowerBonus ?? 0;
        $satellitePoints = $this->snapshot?->satelliteBonus ?? 0;

        $list = [];

        $computedPoints = [
            'youth_participation' => $youthPoints,
            'emergency_power' => $emergencyPowerPoints,
            'satellite_qso' => $satellitePoints,
        ];

        foreach ($bonusTypes as $bonusType) {
            if (isset($computedPoints[$bonusType->code])) {
                $pts = $computedPoints[$bonusType->code];
                $list[] = [
                    'type' => $bonusType,
                    'bonus' => null,
                    'status' => $pts > 0 ? 'verified' : 'unclaimed',
                    'points' => $pts,
                ];

                continue;
            }

            $eventBonus = $claimedBonuses->get($bonusType->id)?->setRelation('bonusType', $bonusType);
            $list[] = $this->buildBonusEntry($bonusType, $eventBonus);
        }

        return $this->withImpliedObjectivesVerified($list);
    }

    /**
     * Mark objectives the rulebook implies from another verified objective as verified.
     *
     * Keeps the checklist and its summed multiplier in step with the score,
     * which already counts the implied objective (e.g. WFD 2027's 100%
     * alternative power earning the station-equipment objective).
     *
     * @param  array<int, array{type: BonusType, bonus: mixed, status: string, points: int}>  $list
     * @return array<int, array{type: BonusType, bonus: mixed, status: string, points: int}>
     */
    private function withImpliedObjectivesVerified(array $list): array
    {
        $rules = $this->event ? app(RuleSetFactory::class)->forEvent($this->event) : null;

        if (! $rules instanceof ImpliesObjectives) {
            return $list;
        }

        $verifiedCodes = collect($list)
            ->where('status', 'verified')
            ->map(fn (array $item) => $item['type']->code);

        $impliedCodes = collect($rules->impliedObjectives())
            ->only($verifiedCodes->all())
            ->flatten()
            ->all();

        foreach ($list as $index => $item) {
            if ($item['status'] !== 'verified' && in_array($item['type']->code, $impliedCodes, true)) {
                $list[$index]['status'] = 'verified';
            }
        }

        return $list;
    }

    private function buildBonusEntry(mixed $bonusType, mixed $eventBonus): array
    {
        if ($eventBonus && $eventBonus->is_verified) {
            $status = 'verified';
            $points = (int) $eventBonus->calculated_points;
        } elseif ($eventBonus) {
            $status = 'claimed';
            $points = $eventBonus->claimedPoints();
        } else {
            $status = 'unclaimed';
            $points = 0;
        }

        return [
            'type' => $bonusType,
            'bonus' => $eventBonus,
            'status' => $status,
            'points' => $points,
        ];
    }

    /**
     * Aggregated bonus point totals for the summary row.
     * Depends on the bonusList computed property.
     *
     * @return array{verified_pts: int, claimed_pts: int, verified_count: int, claimed_count: int, unclaimed_count: int, verified_multiplier: int, claimed_multiplier: int}
     */
    #[Computed]
    public function bonusSummary(): array
    {
        $list = collect($this->bonusList);

        return [
            'verified_pts' => (int) $list->where('status', 'verified')->sum('points'),
            'claimed_pts' => (int) $list->where('status', 'claimed')->sum('points'),
            'verified_count' => $list->where('status', 'verified')->count(),
            'claimed_count' => $list->where('status', 'claimed')->count(),
            'unclaimed_count' => $list->where('status', 'unclaimed')->count(),
            // Objective rulebooks award multipliers rather than points, so the
            // same tiles show summed OM instead of summed points.
            'verified_multiplier' => (int) $list->where('status', 'verified')
                ->sum(fn (array $item) => (int) $item['type']->objective_multiplier),
            'claimed_multiplier' => (int) $list->where('status', 'claimed')
                ->sum(fn (array $item) => (int) $item['type']->objective_multiplier),
        ];
    }

    // ========================================================================
    // POWER SOURCES
    // ========================================================================

    /**
     * @return array<string, array{label: string, active: bool}>
     */
    #[Computed]
    public function powerSources(): array
    {
        $config = $this->config();

        return [
            'commercial' => ['label' => 'Commercial Power', 'active' => (bool) $config?->uses_commercial_power],
            'generator' => ['label' => 'Generator', 'active' => (bool) $config?->uses_generator],
            'battery' => ['label' => 'Battery', 'active' => (bool) $config?->uses_battery],
            'solar' => ['label' => 'Solar', 'active' => (bool) $config?->uses_solar],
            'wind' => ['label' => 'Wind', 'active' => (bool) $config?->uses_wind],
            'water' => ['label' => 'Water', 'active' => (bool) $config?->uses_water],
            'methane' => ['label' => 'Methane', 'active' => (bool) $config?->uses_methane],
        ];
    }

    // ========================================================================
    // POWER MULTIPLIER REASON
    // ========================================================================

    /**
     * Highest power on any contact, read once for the page's power figures.
     */
    #[Computed]
    public function highestContactPowerWatts(): ?int
    {
        return $this->config()?->highestContactPowerWatts();
    }

    /**
     * The power the entry is scored at, as EventConfiguration::effectiveMaxPowerWatts()
     * works it out, without reading the highest contact power again.
     */
    #[Computed]
    public function effectiveMaxPowerWatts(): int
    {
        $config = $this->config();

        if (! $config) {
            return 0;
        }

        return $this->highestContactPowerWatts ?? $config->plannedMaxPowerWatts();
    }

    #[Computed]
    public function powerMultiplierReason(): string
    {
        $config = $this->config();

        if (! $config) {
            return 'No active event configuration.';
        }

        $effectiveWatts = $this->effectiveMaxPowerWatts;

        // The multiplier follows the highest power on any contact; before the
        // first contact, the planned event and station power stands in.
        $subject = $this->highestContactPowerWatts !== null
            ? "Your highest-power contact was made at {$effectiveWatts}W"
            : "With no contacts yet, the planned power is {$effectiveWatts}W";

        $multiplier = $this->powerMultiplier;

        if ($multiplier === 1) {
            return "{$subject} (over 100W), which gives a 1\u{00d7} multiplier.";
        }

        if ($multiplier === 5) {
            return "{$subject} on natural power only, which qualifies for a 5\u{00d7} multiplier.";
        }

        if ($effectiveWatts > 5) {
            return "{$subject} (over 5W, up to 100W), which gives a 2\u{00d7} multiplier.";
        }

        // QRP (5W or less) but not 5x: explain which power setting rules it out.
        $hasNaturalPower = $config->uses_battery || $config->uses_solar || $config->uses_wind || $config->uses_water;
        $hasDisqualifyingPower = $config->uses_commercial_power || $config->uses_generator;

        return match (true) {
            $hasDisqualifyingPower => "{$subject} (QRP), which gives a 2\u{00d7} multiplier. Switch to natural power only to qualify for 5\u{00d7}.",
            $hasNaturalPower => "{$subject} (QRP), which gives a 2\u{00d7} multiplier. A station is set to commercial or generator power, so the event doesn't qualify for 5\u{00d7}.",
            default => "{$subject} (QRP), which gives a 2\u{00d7} multiplier.",
        };
    }

    // ========================================================================
    // POWER MULTIPLIER RULES TABLE
    // ========================================================================

    /**
     * Rules table for the power multiplier, with the active row flagged.
     * Depends on the powerMultiplier computed property, and uses the same
     * effective power (highest contact power, or planned power before any
     * contact) that drives it.
     *
     * @return array<int, array{condition: string, multiplier: string, active: bool}>
     */
    #[Computed]
    public function powerMultiplierRules(): array
    {
        $watts = $this->effectiveMaxPowerWatts;
        $multi = $this->powerMultiplier;

        return [
            [
                'condition' => '≤ 5W, natural power at event and stations only',
                'multiplier' => '5×',
                'active' => $multi === 5,
            ],
            [
                'condition' => '≤ 5W, other power settings',
                'multiplier' => '2×',
                'active' => $multi === 2 && $watts <= 5,
            ],
            [
                'condition' => 'Over 5W, up to 100W (any power source)',
                'multiplier' => '2×',
                'active' => $multi === 2 && $watts > 5 && $watts <= 100,
            ],
            [
                'condition' => 'Over 100W',
                'multiplier' => '1×',
                'active' => $multi === 1,
            ],
        ];
    }

    // ========================================================================
    // NOTICES
    // ========================================================================

    /**
     * @return array<int, array{severity: string, section: string, message: string}>
     */
    #[Computed]
    public function notices(): array
    {
        if (! $this->config()) {
            return [];
        }

        $notices = [];

        // High duplicate rate warning
        $rate = $this->duplicateRate;
        if ($rate > 5) {
            $notices[] = [
                'severity' => 'warning',
                'section' => 'qso',
                'message' => "High dupe rate ({$rate}%). Review the log for callsign entry errors.",
            ];
        }

        // Zero-point contacts error
        $zeroCount = $this->zeroPointContactCount;
        if ($zeroCount > 0) {
            $notices[] = [
                'severity' => 'error',
                'section' => 'qso',
                'message' => "{$zeroCount} ".str('contact')->plural($zeroCount).' logged with 0 points. Check their band and mode.',
            ];
        }

        // Contacts above the operating class's power limit
        $overCapCount = $this->overPowerCapContactCount;
        if ($overCapCount > 0) {
            $cap = $this->config()->powerCapWatts();
            $className = $this->config()->operatingClass?->name ?? 'this class';
            $notices[] = [
                'severity' => 'error',
                'section' => 'power',
                'message' => "{$overCapCount} ".str('contact')->plural($overCapCount)." logged above the {$cap}W limit for {$className}. ".($overCapCount === 1 ? 'It scores' : 'They score').' 0 points.',
            ];
        }

        // GOTA contacts without GOTA station
        $gotaCount = $this->gotaContactCount;
        if ($gotaCount > 0 && ! $this->config()->has_gota_station) {
            $notices[] = [
                'severity' => 'error',
                'section' => 'qso',
                'message' => "{$gotaCount} GOTA ".str('contact')->plural($gotaCount).' logged, but no GOTA station is configured.',
            ];
        }

        // Unverified claimed bonuses
        $unverifiedCount = collect($this->bonusList)
            ->filter(fn ($b) => $b['status'] === 'claimed')
            ->count();
        if ($unverifiedCount > 0) {
            $notices[] = [
                'severity' => 'warning',
                'section' => 'bonus',
                'message' => "{$unverifiedCount} bonus ".str('claim')->plural($unverifiedCount).' not yet verified.',
            ];
        }

        // QRP power opportunity: <=5W but only 2x because no natural power
        $watts = $this->effectiveMaxPowerWatts;
        $multiplier = $this->powerMultiplier;
        if ($watts <= 5 && $multiplier === 2) {
            $hasAnyNaturalPower = $this->config()->uses_battery
                || $this->config()->uses_solar
                || $this->config()->uses_wind
                || $this->config()->uses_water;
            if (! $hasAnyNaturalPower) {
                $notices[] = [
                    'severity' => 'opportunity',
                    'section' => 'power',
                    'message' => "For the 5\u{00d7} multiplier, all stations must use 5W or less and natural power only (battery, solar, wind, or water). Commercial and generator power disqualify the event.",
                ];
            }
        }

        return $notices;
    }

    // ========================================================================
    // REFERENCE DATA
    // ========================================================================

    #[Computed]
    public function bands(): Collection
    {
        $all = Band::allowedForFieldDay()->ordered()->get();

        if (! $this->config()) {
            return $all;
        }

        $bandIdsWithQsos = Contact::where('event_configuration_id', $this->config()->id)
            ->notDuplicate()
            ->distinct()
            ->pluck('band_id')
            ->all();

        return $all->filter(fn (Band $band) => ! $band->isShownOnlyWithContacts() || in_array($band->id, $bandIdsWithQsos))
            ->values();
    }

    /**
     * Points a single contact in this mode is worth under the event's ruleset.
     *
     * Field Day reads modes.points_fd and Winter Field Day modes.points_wfd, so
     * the scoring key asks the ruleset rather than picking a column.
     */
    public function pointsForMode(Mode $mode): int
    {
        $config = $this->config();

        if (! $config) {
            return (int) ($mode->points_fd ?? 1);
        }

        return $config->pointsForContact($mode, Station::make(['is_gota' => false]));
    }

    #[Computed]
    public function modes(): Collection
    {
        return Mode::orderBy('name')->get();
    }

    // ========================================================================
    // CACHE MANAGEMENT
    // ========================================================================

    /**
     * Clear all computed property caches.
     */
    protected function clearComputedCache(): void
    {
        unset(
            $this->snapshot,
            $this->breakdown,
            $this->qsoBasePoints,
            $this->powerMultiplier,
            $this->qsoScore,
            $this->bonusScore,
            $this->finalScore,
            $this->contactCounts,
            $this->totalContacts,
            $this->validContacts,
            $this->duplicateCount,
            $this->duplicateRate,
            $this->gotaContactCount,
            $this->zeroPointContactCount,
            $this->gotaBonus,
            $this->gotaCoachBonus,
            $this->gotaTotalBonus,
            $this->gotaSupervisedCount,
            $this->bandModeGrid,
            $this->bandColumnTotals,
            $this->bonusList,
            $this->bonusSummary,
            $this->powerSources,
            $this->highestContactPowerWatts,
            $this->effectiveMaxPowerWatts,
            $this->powerMultiplierReason,
            $this->powerMultiplierRules,
            $this->notices,
            $this->bands,
            $this->modes,
        );
    }

    public function render(): View
    {
        return view('livewire.scoring');
    }
}
