<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Mode;
use App\Models\OperatingSession;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Advisory (never blocking) warnings shown while logging.
 *
 * Covers two rules shared by Field Day and Winter Field Day: contacts with
 * your own participants earn no credit, and only one transmitter may be on a
 * band-mode at a time.
 */
class LoggingWarningService
{
    private const PARTICIPANT_CACHE_SECONDS = 60;

    /**
     * Slash segments that are operating designators, not part of the identity.
     */
    private const DESIGNATOR_SEGMENTS = ['P', 'M', 'MM', 'AM', 'QRP', 'QRPP', 'A', 'B', 'R', 'T'];

    /**
     * Reduce a callsign to its base: uppercase, with portable/mobile/QRP-style
     * suffixes and single-digit area suffixes dropped, and for prefixed forms
     * (VE3/W1ABC) the longest remaining segment (the home call) kept.
     */
    public static function baseCallsign(string $callsign): string
    {
        $segments = array_values(array_filter(
            explode('/', strtoupper(trim($callsign))),
            fn (string $segment): bool => $segment !== ''
                && ! in_array($segment, self::DESIGNATOR_SEGMENTS, true)
                && ! ctype_digit($segment)
        ));

        if ($segments === []) {
            return strtoupper(trim($callsign));
        }

        usort($segments, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $segments[0];
    }

    /**
     * Base callsigns of everyone taking part in this event or a linked event at
     * the same site: the events' and GOTA callsigns, operators of their
     * sessions, scheduled (not no-show) shift signups, and guest GOTA operator
     * callsigns. Cached briefly so it is not
     * rebuilt on every keystroke.
     *
     * @return array<int, string>
     */
    public function participantCallsigns(int $eventConfigurationId): array
    {
        return Cache::remember(
            "logging-participants.{$eventConfigurationId}",
            self::PARTICIPANT_CACHE_SECONDS,
            fn (): array => $this->buildParticipantCallsigns($eventConfigurationId)
        );
    }

    public function participantWarning(?string $callsign, int $eventConfigurationId): ?string
    {
        if ($callsign === null || trim($callsign) === '') {
            return null;
        }

        $base = self::baseCallsign($callsign);

        if (! in_array($base, $this->participantCallsigns($eventConfigurationId), true)) {
            return null;
        }

        $situation = Cache::remember(
            "logging-shared-site.{$eventConfigurationId}",
            self::PARTICIPANT_CACHE_SECONDS,
            function () use ($eventConfigurationId): string {
                $event = EventConfiguration::query()->with('event')->find($eventConfigurationId)?->event;

                return match (true) {
                    $event?->isHomeEntry() === true => 'home',
                    count($event?->siblingEventIds() ?? []) > 1 => 'site',
                    default => 'single',
                };
            }
        );

        if ($situation === 'home' && ! in_array($base, $this->ownCallsigns($eventConfigurationId), true)) {
            return strtoupper(trim($callsign)).' is a club site call. Under rule 6.1, contacts with a station you take part in don\'t count for QSO credit.';
        }

        return $situation === 'site'
            ? strtoupper(trim($callsign)).' is taking part at your site. Under the rules, contacts with anyone at your site, including the other callsigns there, don\'t count for QSO credit.'
            : strtoupper(trim($callsign)).' is a participant in this event. Under the rules, contacts with your own participants don\'t count for QSO credit.';
    }

    /**
     * Warn when another active, non-GOTA station is on the same band and mode
     * group (CW/Phone/Digital).
     */
    public function bandModeConflictWarning(Station $station, ?int $bandId, ?int $modeId): ?string
    {
        if ($station->is_gota || ! $bandId || ! $modeId) {
            return null;
        }

        $category = Mode::query()->whereKey($modeId)->value('category');
        if ($category === null) {
            return null;
        }

        $conflict = OperatingSession::query()
            ->active()
            ->where('station_id', '!=', $station->id)
            ->where('band_id', $bandId)
            ->whereHas('mode', fn ($query) => $query->where('category', $category))
            ->whereHas('station', fn ($query) => $query
                ->where('event_configuration_id', $station->event_configuration_id)
                ->where('is_gota', false))
            ->with(['station', 'band'])
            ->first();

        if (! $conflict) {
            return null;
        }

        $stationName = $conflict->station?->name ?? 'Another station';
        $bandName = $conflict->band?->name ?? 'this band';

        return "{$stationName} is also on {$bandName} {$category}. Only one transmitter per band/mode is allowed at a time.";
    }

    /**
     * The home entry's own and GOTA callsigns, which keep the usual
     * "your own participants" wording.
     *
     * @return list<string>
     */
    private function ownCallsigns(int $eventConfigurationId): array
    {
        $config = EventConfiguration::query()->find($eventConfigurationId);

        return array_values(array_map(
            fn (string $call): string => self::baseCallsign($call),
            array_filter([$config?->callsign, $config?->gota_callsign]),
        ));
    }

    /**
     * For a member's home entry, the callsigns on the air at the club's site,
     * but only when someone operating this home entry also operates or
     * volunteers at the site (rule 6.1). Two members at home can always work
     * each other.
     *
     * @param  list<int>  $homeConfigIds
     * @return list<string>
     */
    private function clubSiteCallsignsFor(?Event $event, array $homeConfigIds): array
    {
        $club = $event?->isHomeEntry() ? $event->clubEvent : null;

        if ($club === null) {
            return [];
        }

        $homeOperatorIds = OperatingSession::query()
            ->whereHas('station', fn ($query) => $query->whereIn('event_configuration_id', $homeConfigIds))
            ->pluck('operator_user_id')
            ->push($event->eventConfiguration?->owner_user_id)
            ->filter()
            ->unique();

        $siteConfigs = EventConfiguration::query()->whereIn('event_id', $club->siblingEventIds())->get();

        $atSite = OperatingSession::query()
            ->whereIn('operator_user_id', $homeOperatorIds)
            ->whereHas('station', fn ($query) => $query->whereIn('event_configuration_id', $siteConfigs->pluck('id')))
            ->exists()
            || ShiftAssignment::query()
                ->whereIn('user_id', $homeOperatorIds)
                ->where('status', '!=', ShiftAssignment::STATUS_NO_SHOW)
                ->whereIn('shift_id', Shift::query()->where('event_configuration_id', $club->scheduleConfiguration()?->id)->select('id'))
                ->exists();

        if (! $atSite) {
            return [];
        }

        return $siteConfigs
            ->flatMap(fn (EventConfiguration $siteConfig): array => [$siteConfig->callsign, $siteConfig->gota_callsign])
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Every event at the site counts: a contact with the other call of a
     * linked event, or anyone operating or volunteering there, earns no credit
     * under either rule set. Shifts are read from the site's primary event,
     * which owns the shared schedule.
     *
     * @return array<int, string>
     */
    private function buildParticipantCallsigns(int $eventConfigurationId): array
    {
        $config = EventConfiguration::query()->with('event')->find($eventConfigurationId);
        $event = $config?->event;

        $siteConfigs = $event !== null
            ? EventConfiguration::query()->whereIn('event_id', $event->siblingEventIds())->get()
            : collect([$config])->filter();
        $siteConfigIds = $siteConfigs->pluck('id')->push($eventConfigurationId)->unique()->values()->all();
        $scheduleConfigId = $event?->scheduleConfiguration()?->id ?? $eventConfigurationId;

        $callsigns = [
            ...$this->clubSiteCallsignsFor($event, $siteConfigIds),
            ...$siteConfigs
                ->flatMap(fn (EventConfiguration $siteConfig): array => [$siteConfig->callsign, $siteConfig->gota_callsign])
                ->all(),
        ];

        $sessionOperatorIds = OperatingSession::query()
            ->whereHas('station', fn ($query) => $query->whereIn('event_configuration_id', $siteConfigIds))
            ->pluck('operator_user_id');

        $shiftUserIds = ShiftAssignment::query()
            ->where('status', '!=', ShiftAssignment::STATUS_NO_SHOW)
            ->whereIn('shift_id', Shift::query()->where('event_configuration_id', $scheduleConfigId)->select('id'))
            ->pluck('user_id');

        $userCallsigns = User::query()
            ->whereIn('id', $sessionOperatorIds->merge($shiftUserIds)->unique()->all())
            ->where('call_sign', '!=', User::SYSTEM_CALL_SIGN)
            ->pluck('call_sign')
            ->all();

        $gotaOperatorCallsigns = Contact::query()
            ->whereIn('event_configuration_id', $siteConfigIds)
            ->whereNotNull('gota_operator_callsign')
            ->distinct()
            ->pluck('gota_operator_callsign')
            ->all();

        return collect([...$callsigns, ...$userCallsigns, ...$gotaOperatorCallsigns])
            ->filter(fn (?string $callsign): bool => $callsign !== null && trim($callsign) !== '')
            ->map(fn (string $callsign): string => self::baseCallsign($callsign))
            ->unique()
            ->values()
            ->all();
    }
}
