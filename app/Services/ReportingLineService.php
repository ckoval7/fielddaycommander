<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftRole;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Who a shift's volunteers report to, and where a role has more people
 * reporting to it than ICS's span of control allows.
 *
 * A shift names a role, not a person, so the answer follows the schedule:
 * the people on the reports-to role's shifts at the time.
 */
class ReportingLineService
{
    /**
     * ICS span of control: one supervisor for up to seven people.
     */
    public const SPAN_OF_CONTROL = 7;

    /**
     * The people to report to for each shift that names a reports-to role,
     * keyed by shift id.
     *
     * During a shift under way that's whoever holds the role now. Otherwise
     * it's whoever holds the role when the shift starts, or failing that
     * anyone who holds it at some point during the shift. People checked in
     * come first. A shift whose role has nobody scheduled maps to an empty
     * collection.
     *
     * @param  Collection<int, Shift>  $shifts
     * @return array<int, Collection<int, User>>
     */
    public function supervisorsFor(Collection $shifts): array
    {
        $shifts = $shifts->filter(fn (Shift $shift): bool => $shift->reports_to_shift_role_id !== null);

        if ($shifts->isEmpty()) {
            return [];
        }

        $candidates = $this->assignmentsForRoles(
            $shifts->pluck('reports_to_shift_role_id')->unique()->values(),
            $shifts->min('start_time'),
            $shifts->max('end_time'),
        )->groupBy(fn (ShiftAssignment $assignment): int => $assignment->shift->shift_role_id);

        $now = appNow();

        return $shifts->mapWithKeys(function (Shift $shift) use ($candidates, $now): array {
            $holders = ($candidates[$shift->reports_to_shift_role_id] ?? collect())
                ->filter(fn (ShiftAssignment $assignment): bool => $this->overlaps($assignment->shift, $shift->start_time, $shift->end_time));

            $moment = $now->between($shift->start_time, $shift->end_time) ? $now : $shift->start_time;
            $atMoment = $holders->filter(fn (ShiftAssignment $assignment): bool => $this->covers($assignment->shift, $moment));

            return [$shift->id => $this->people($atMoment->isNotEmpty() ? $atMoment : $holders)];
        })->all();
    }

    /**
     * Roles that have more people reporting to them at once than their
     * holders can supervise, seven each, within a time window. A null bound
     * leaves that side open, so the whole schedule is checked, setup and
     * teardown shifts included.
     *
     * Each role is listed once, at its busiest moment.
     *
     * @return Collection<int, array{role: ShiftRole, at: CarbonInterface, reports: int, supervisors: int}>
     */
    public function spanOfControlWarnings(int $scheduleConfigurationId, ?CarbonInterface $from = null, ?CarbonInterface $until = null): Collection
    {
        $reporting = ShiftAssignment::query()
            ->where('status', '!=', ShiftAssignment::STATUS_NO_SHOW)
            ->whereHas('shift', fn ($query) => $query
                ->forEvent($scheduleConfigurationId)
                ->whereNotNull('reports_to_shift_role_id')
                ->when($until, fn ($q) => $q->where('start_time', '<', $until))
                ->when($from, fn ($q) => $q->where('end_time', '>', $from)))
            ->with('shift')
            ->get()
            ->groupBy(fn (ShiftAssignment $assignment): int => $assignment->shift->reports_to_shift_role_id);

        if ($reporting->isEmpty()) {
            return collect();
        }

        $holders = $this->assignmentsForRoles($reporting->keys(), $from, $until)
            ->groupBy(fn (ShiftAssignment $assignment): int => $assignment->shift->shift_role_id);
        $roles = ShiftRole::query()->whereIn('id', $reporting->keys())->get()->keyBy('id');

        return $reporting
            ->map(function (Collection $reports, int $roleId) use ($holders, $roles, $from): ?array {
                $roleHolders = $holders[$roleId] ?? collect();
                $worst = null;

                // The ratio only worsens when a reporting shift starts or a supervisor's shift ends,
                // so checking those moments finds the peak.
                $moments = $reports->map(fn (ShiftAssignment $assignment) => $from ? $assignment->shift->start_time->max($from) : $assignment->shift->start_time)
                    ->concat($roleHolders->map(fn (ShiftAssignment $assignment) => $assignment->shift->end_time)
                        ->filter(fn (CarbonInterface $end): bool => $reports->contains(fn (ShiftAssignment $report): bool => $this->covers($report->shift, $end))));

                foreach ($moments->unique(fn (CarbonInterface $moment) => $moment->getTimestamp()) as $moment) {
                    $reportCount = $this->countAt($reports, $moment);
                    $supervisorCount = $this->countAt($roleHolders, $moment);
                    $excess = $reportCount - self::SPAN_OF_CONTROL * max(1, $supervisorCount);

                    if ($excess > 0 && ($worst === null || $excess > $worst['excess'])) {
                        $worst = ['at' => $moment, 'reports' => $reportCount, 'supervisors' => $supervisorCount, 'excess' => $excess];
                    }
                }

                if ($worst === null || ! $roles->has($roleId)) {
                    return null;
                }

                return ['role' => $roles[$roleId], 'at' => $worst['at'], 'reports' => $worst['reports'], 'supervisors' => $worst['supervisors']];
            })
            ->filter()
            ->sortBy(fn (array $warning) => $warning['role']->sort_order)
            ->values();
    }

    /**
     * Non-no-show assignments on shifts of the given roles that overlap a
     * window, with their shift and user.
     *
     * @param  Collection<int, int>  $roleIds
     * @return Collection<int, ShiftAssignment>
     */
    protected function assignmentsForRoles(Collection $roleIds, ?CarbonInterface $from, ?CarbonInterface $until): Collection
    {
        return ShiftAssignment::query()
            ->where('status', '!=', ShiftAssignment::STATUS_NO_SHOW)
            ->whereHas('user')
            ->whereHas('shift', fn ($query) => $query
                ->whereIn('shift_role_id', $roleIds)
                ->when($until, fn ($q) => $q->where('start_time', '<', $until))
                ->when($from, fn ($q) => $q->where('end_time', '>', $from)))
            ->with(['shift', 'user'])
            ->get();
    }

    /**
     * Distinct people, checked in first, then by when their shift starts.
     *
     * @param  Collection<int, ShiftAssignment>  $assignments
     * @return Collection<int, User>
     */
    protected function people(Collection $assignments): Collection
    {
        return $assignments
            ->sortBy([
                fn (ShiftAssignment $a, ShiftAssignment $b): int => (int) ($b->status === ShiftAssignment::STATUS_CHECKED_IN) <=> (int) ($a->status === ShiftAssignment::STATUS_CHECKED_IN),
                fn (ShiftAssignment $a, ShiftAssignment $b): int => $a->shift->start_time <=> $b->shift->start_time,
            ])
            ->map(fn (ShiftAssignment $assignment): User => $assignment->user)
            ->unique('id')
            ->values();
    }

    /**
     * Distinct people on duty at a moment.
     *
     * @param  Collection<int, ShiftAssignment>  $assignments
     */
    protected function countAt(Collection $assignments, CarbonInterface $moment): int
    {
        return $assignments
            ->filter(fn (ShiftAssignment $assignment): bool => $this->covers($assignment->shift, $moment))
            ->pluck('user_id')
            ->unique()
            ->count();
    }

    protected function covers(Shift $shift, CarbonInterface $moment): bool
    {
        return $shift->start_time->lte($moment) && $shift->end_time->gt($moment);
    }

    protected function overlaps(Shift $shift, CarbonInterface $from, CarbonInterface $until): bool
    {
        return $shift->start_time->lt($until) && $shift->end_time->gt($from);
    }
}
