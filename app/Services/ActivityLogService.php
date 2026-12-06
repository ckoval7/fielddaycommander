<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Enums\ChecklistScope;
use App\Enums\NetPriority;
use App\Models\ActivityLogNote;
use App\Models\ChecklistRun;
use App\Models\EventConfiguration;
use App\Models\NetLogEntry;
use App\Models\OperatingSession;
use App\Models\OperationalPeriod;
use App\Models\ShiftAssignment;
use App\Models\Station;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Builds the ICS-214 activity log for one person or one station during an
 * operational period, from data the app already has.
 *
 * A person's log has their shift check-ins and check-outs, their time on
 * duty at stations, net log entries to or from their callsign, checklist
 * runs they completed or answered, and notes added by hand. A station's log
 * has who was on duty there, net log entries to or from it (its tactical
 * callsign, or its name when it has none), its completed checklist runs and
 * notes. A saved period limits the log to what happened during it; the
 * whole-event period limits nothing.
 *
 * @phpstan-type ActivityEntry array{at: CarbonInterface, text: string, note: ?ActivityLogNote}
 */
class ActivityLogService
{
    /**
     * People who have an activity log at the event: anyone with a shift,
     * an operating session at one of its stations, or a note.
     *
     * @return Collection<int, User>
     */
    public function people(EventConfiguration $config): Collection
    {
        return User::query()
            ->where(fn (Builder $query) => $query
                ->whereHas('shiftAssignments', fn (Builder $q) => $q
                    ->where('status', '!=', ShiftAssignment::STATUS_NO_SHOW)
                    ->whereHas('shift', fn (Builder $shift) => $shift->forEvent($config->scheduleConfiguration()->id)))
                ->orWhereIn('id', OperatingSession::query()
                    ->whereIn('station_id', $config->stations()->select('id'))
                    ->where('is_transcription', false)
                    ->select('operator_user_id'))
                ->orWhereIn('id', ActivityLogNote::query()
                    ->where('event_configuration_id', $config->id)
                    ->whereNotNull('user_id')
                    ->select('user_id')))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('call_sign')
            ->get();
    }

    /**
     * @return Collection<int, Station>
     */
    public function stations(EventConfiguration $config): Collection
    {
        return $config->stations()->orderBy('name')->get();
    }

    /**
     * A person's or station's activity during the period, oldest first.
     *
     * @return Collection<int, ActivityEntry>
     */
    public function entries(EventConfiguration $config, User|Station $subject, OperationalPeriod $period): Collection
    {
        $entries = $subject instanceof User
            ? $this->personEntries($config, $subject, $period)
            : $this->stationEntries($config, $subject, $period);

        return $entries
            ->concat($this->notes($config, $subject, $period))
            ->filter(fn (array $entry) => $this->inPeriod($entry['at'], $period))
            ->sortBy(fn (array $entry) => $entry['at']->getTimestamp())
            ->values();
    }

    /**
     * The ICS positions a person held during the period: the roles of
     * their shifts, in the order they started.
     */
    public function position(EventConfiguration $config, User $user, OperationalPeriod $period): string
    {
        return $this->assignments($config, $user)
            ->filter(fn (ShiftAssignment $assignment) => ! $period->exists
                || ($assignment->shift->start_time->lt($period->end_time) && $assignment->shift->end_time->gt($period->start_time)))
            ->sortBy(fn (ShiftAssignment $assignment) => $assignment->shift->start_time)
            ->map(fn (ShiftAssignment $assignment) => $assignment->shift->shiftRole?->name)
            ->filter()
            ->unique()
            ->implode(', ');
    }

    /**
     * Everyone on duty at a station during the period, for the form's
     * "Resources Assigned" table, in the order they first came on duty.
     *
     * @return Collection<int, User>
     */
    public function stationOperators(Station $station, OperationalPeriod $period): Collection
    {
        return $this->sessions(fn (Builder $query) => $query->where('station_id', $station->id), $period)
            ->map(fn (OperatingSession $session) => $session->operator)
            ->filter()
            ->unique('id')
            ->values();
    }

    /**
     * @return Collection<int, ActivityEntry>
     */
    protected function personEntries(EventConfiguration $config, User $user, OperationalPeriod $period): Collection
    {
        $entries = collect();

        foreach ($this->assignments($config, $user) as $assignment) {
            $role = $assignment->shift->shiftRole?->name ?? 'Shift';

            if ($assignment->checked_in_at !== null) {
                $entries->push($this->entry($assignment->checked_in_at, "Checked in: {$role} shift"));
            }

            if ($assignment->checked_out_at !== null) {
                $entries->push($this->entry($assignment->checked_out_at, "Checked out: {$role} shift"));
            }
        }

        $sessions = $this->sessions(fn (Builder $query) => $query
            ->where('operator_user_id', $user->id)
            ->whereIn('station_id', $config->stations()->select('id')), $period);

        foreach ($sessions as $session) {
            $station = $this->stationLabel($session->station);
            $entries->push($this->entry($session->start_time, "On duty at {$station}"));

            if ($session->end_time !== null) {
                $entries->push($this->entry($session->end_time, "Off duty at {$station}"));
            }
        }

        if (filled($user->call_sign)) {
            $callsign = mb_strtolower($user->call_sign);

            $traffic = $this->netEntries($config, $period, fn (Builder $query) => $query
                ->whereRaw('LOWER(from_callsign) = ?', [$callsign])
                ->orWhereRaw('LOWER(to_callsign) = ?', [$callsign])
                ->orWhereRaw('LOWER(from_station) = ?', [$callsign])
                ->orWhereRaw('LOWER(to_station) = ?', [$callsign]));

            $entries = $entries->concat($traffic);
        }

        $runs = $this->completedRuns($config, $period, fn (Builder $query) => $query
            ->where('user_id', $user->id)
            ->orWhereHas('answers', fn (Builder $answers) => $answers->where('answered_by_user_id', $user->id)));

        return $entries->concat($runs);
    }

    /**
     * @return Collection<int, ActivityEntry>
     */
    protected function stationEntries(EventConfiguration $config, Station $station, OperationalPeriod $period): Collection
    {
        $entries = collect();

        foreach ($this->sessions(fn (Builder $query) => $query->where('station_id', $station->id), $period) as $session) {
            $operator = $session->operator?->call_sign ?? 'Operator';
            $entries->push($this->entry($session->start_time, "{$operator} on duty"));

            if ($session->end_time !== null) {
                $entries->push($this->entry($session->end_time, "{$operator} off duty"));
            }
        }

        $name = mb_strtolower(trim($this->stationLabel($station)));

        $traffic = $this->netEntries($config, $period, fn (Builder $query) => $query
            ->whereRaw('LOWER(from_station) = ?', [$name])
            ->orWhereRaw('LOWER(to_station) = ?', [$name]));

        $runs = $this->completedRuns($config, $period, fn (Builder $query) => $query->where('station_id', $station->id));

        return $entries->concat($traffic)->concat($runs);
    }

    /**
     * @return Collection<int, ActivityEntry>
     */
    protected function notes(EventConfiguration $config, User|Station $subject, OperationalPeriod $period): Collection
    {
        return ActivityLogNote::query()
            ->where('event_configuration_id', $config->id)
            ->where($subject instanceof User ? 'user_id' : 'station_id', $subject->id)
            ->when($period->exists, fn (Builder $query) => $this->betweenPeriod($query, 'logged_at', $period))
            ->get()
            ->map(fn (ActivityLogNote $note) => [...$this->entry($note->logged_at, $note->note), 'note' => $note]);
    }

    /**
     * A person's shift assignments at the event, skipping no-shows.
     *
     * @return Collection<int, ShiftAssignment>
     */
    protected function assignments(EventConfiguration $config, User $user): Collection
    {
        return ShiftAssignment::query()
            ->where('user_id', $user->id)
            ->where('status', '!=', ShiftAssignment::STATUS_NO_SHOW)
            ->whereHas('shift', fn (Builder $query) => $query->forEvent($config->scheduleConfiguration()->id))
            ->with('shift.shiftRole')
            ->get();
    }

    /**
     * Live (not transcription) operating sessions that overlap the period.
     *
     * @param  callable(Builder<OperatingSession>): mixed  $scope
     * @return Collection<int, OperatingSession>
     */
    protected function sessions(callable $scope, OperationalPeriod $period): Collection
    {
        return OperatingSession::query()
            ->where('is_transcription', false)
            ->where(fn (Builder $query) => $scope($query))
            ->when($period->exists, fn (Builder $query) => $query
                ->where('start_time', '<', $period->end_time)
                ->where(fn (Builder $q) => $q->whereNull('end_time')->orWhere('end_time', '>', $period->start_time)))
            ->with(['station', 'operator'])
            ->orderBy('start_time')
            ->get();
    }

    /**
     * Net log entries during the period that match $scope, as log lines
     * like "Aid 7 (W1ABC) to NCS: WATER LOW".
     *
     * @param  callable(Builder<NetLogEntry>): mixed  $scope
     * @return Collection<int, ActivityEntry>
     */
    protected function netEntries(EventConfiguration $config, OperationalPeriod $period, callable $scope): Collection
    {
        return NetLogEntry::forEvent($config->id)
            ->where(fn (Builder $query) => $scope($query))
            ->when($period->exists, fn (Builder $query) => $this->betweenPeriod($query, 'logged_at', $period))
            ->orderBy('logged_at')
            ->get()
            ->map(function (NetLogEntry $entry): array {
                $priority = $entry->priority === NetPriority::Routine ? '' : strtoupper($entry->priority->value).' ';
                $line = trim("{$entry->fromLabel()} to {$entry->toLabel()}: {$priority}{$entry->message}");

                return $this->entry($entry->logged_at, $line);
            });
    }

    /**
     * Checklist runs at the event completed during the period that match
     * $scope.
     *
     * @param  callable(Builder<ChecklistRun>): mixed  $scope
     * @return Collection<int, ActivityEntry>
     */
    protected function completedRuns(EventConfiguration $config, OperationalPeriod $period, callable $scope): Collection
    {
        return ChecklistRun::query()
            ->whereNotNull('completed_at')
            ->whereHas('checklist', fn (Builder $query) => $query->where('event_configuration_id', $config->id))
            ->where(fn (Builder $query) => $scope($query))
            ->when($period->exists, fn (Builder $query) => $this->betweenPeriod($query, 'completed_at', $period))
            ->with(['checklist', 'station', 'user', 'operationalPeriod'])
            ->get()
            ->map(fn (ChecklistRun $run) => $this->entry(
                $run->completed_at,
                $run->checklist->scope === ChecklistScope::Event
                    ? "Completed checklist: {$run->checklist->name}"
                    : "Completed checklist: {$run->checklist->name} ({$run->subjectName()})",
            ));
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected function betweenPeriod(Builder $query, string $column, OperationalPeriod $period): Builder
    {
        return $query->where($column, '>=', $period->start_time)->where($column, '<', $period->end_time);
    }

    protected function inPeriod(CarbonInterface $at, OperationalPeriod $period): bool
    {
        return ! $period->exists || $period->contains($at);
    }

    /**
     * What the net log calls a station: its tactical callsign, or its name.
     */
    public function stationLabel(?Station $station): string
    {
        return $station?->tactical_callsign ?: ($station?->name ?? 'a station');
    }

    /**
     * @return ActivityEntry
     */
    protected function entry(CarbonInterface $at, string $text): array
    {
        return ['at' => $at, 'text' => $text, 'note' => null];
    }
}
