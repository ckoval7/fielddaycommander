<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Schedule;

use App\Livewire\Schedule\Concerns\WithScheduleFilters;
use App\Livewire\Schedule\Concerns\WithShiftCheckIn;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftRole;
use App\Services\EventContextService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

class ScheduleTimeline extends Component
{
    use WithScheduleFilters;
    use WithShiftCheckIn;

    public ?Event $event = null;

    /**
     * The configuration that owns the schedule: the site's primary event, so a
     * linked event shows and edits the shifts it shares with its primary.
     */
    public ?EventConfiguration $scheduleConfig = null;

    public function mount(): void
    {
        $this->event = $this->getDefaultEvent();
        $this->scheduleConfig = $this->event?->scheduleConfiguration();

        // Seed default roles if none exist; a linked event shares its primary's roles
        if ($this->scheduleConfig && $this->event->linked_event_id === null && $this->scheduleConfig->shiftRoles()->count() === 0) {
            ShiftRole::seedDefaults($this->scheduleConfig);
        }
    }

    /**
     * Whether /interest is taking responses for this schedule's event, so the
     * banner only points at a form that belongs to it.
     */
    #[Computed]
    public function interestFormOpen(): bool
    {
        return $this->scheduleConfig !== null
            && ($this->event?->isSiblingOf(app(EventContextService::class)->getOpenInterestEvent()) ?? false)
            && ! $this->scheduleConfig->shifts()->where('is_open', true)->exists();
    }

    /**
     * Get filtered shifts as a flat collection.
     *
     * @return Collection<int, Shift>
     */
    #[Computed]
    public function filteredShifts(): Collection
    {
        if (! $this->scheduleConfig) {
            return collect();
        }

        $query = Shift::query()
            ->forEvent($this->scheduleConfig->id)
            ->with(['shiftRole', 'assignments.user']);

        $this->applyShiftFilters($query);
        $this->applyShiftSorting($query);

        return $query->get();
    }

    /**
     * Whether the current sort should flatten the role grouping.
     */
    #[Computed]
    public function isFlattened(): bool
    {
        return $this->sortBy !== 'role';
    }

    public function getFilterStatuses(): array
    {
        return [];
    }

    /**
     * Get shifts grouped by role for timeline display.
     *
     * @return array<int, array{role: ShiftRole, shifts: Collection<int, Shift>}>
     */
    #[Computed]
    public function shiftsByRole(): array
    {
        if (! $this->scheduleConfig) {
            return [];
        }

        $shifts = $this->filteredShifts;

        $roles = ShiftRole::query()
            ->forEvent($this->scheduleConfig->id)
            ->ordered()
            ->get();

        if ($this->role !== '') {
            $roles = $roles->where('id', (int) $this->role);
        }

        $shiftsByRoleId = $shifts->groupBy('shift_role_id');

        return $roles
            ->map(fn (ShiftRole $role) => [
                'role' => $role,
                'shifts' => $shiftsByRoleId->get($role->id, collect()),
            ])
            ->filter(fn (array $group) => $group['shifts']->isNotEmpty())
            ->values()
            ->toArray();
    }

    /**
     * Get current user's assignments for this event.
     *
     * @return Collection<int, ShiftAssignment>
     */
    #[Computed]
    public function myAssignments(): Collection
    {
        if (! $this->scheduleConfig) {
            return collect();
        }

        return ShiftAssignment::query()
            ->forUser(auth()->id())
            ->whereHas('shift', function ($query) {
                $query->where('event_configuration_id', $this->scheduleConfig->id);
            })
            ->with(['shift.shiftRole'])
            ->get();
    }

    /**
     * Sign up for an open shift.
     */
    public function signUp(int $shiftId): void
    {
        $this->authorize('sign-up-shifts');

        $shift = Shift::findOrFail($shiftId);

        $error = match (true) {
            $shift->is_past => 'This shift has already ended.',
            ! $shift->is_open => 'This shift is not open for sign-ups.',
            ! $shift->has_capacity => 'This shift is full.',
            ShiftAssignment::where('shift_id', $shiftId)
                ->where('user_id', auth()->id())
                ->exists() => 'You are already signed up for this shift.',
            default => null,
        };

        if ($error !== null) {
            $this->dispatch('toast', title: 'Error', description: $error, icon: 'phosphor-x-circle', css: 'alert-error');

            return;
        }

        $assignment = ShiftAssignment::createOrRestore($shiftId, auth()->id(), ShiftAssignment::SIGNUP_TYPE_SELF_SIGNUP);

        AuditLog::log(
            action: 'shift.signup',
            auditable: $assignment,
            newValues: [
                'role' => $shift->shiftRole->name,
                'start_time' => $shift->start_time->toIso8601String(),
                'end_time' => $shift->end_time->toIso8601String(),
            ]
        );

        unset($this->filteredShifts);
        unset($this->shiftsByRole);
        unset($this->myAssignments);

        $this->dispatch('toast', title: 'Success', description: 'You have been signed up for the shift.', icon: 'phosphor-check-circle', css: 'alert-success');

        $overlapping = $shift->overlappingAssignmentsFor(auth()->id());
        if ($overlapping->isNotEmpty()) {
            $this->dispatch('toast', title: 'Overlapping shifts', description: 'This overlaps another shift you signed up for: '.Shift::describeAssignments($overlapping).'.', icon: 'phosphor-warning', css: 'alert-warning');
        }
    }

    /**
     * Cancel a self-signup assignment.
     */
    public function cancelSignUp(int $assignmentId): void
    {
        $this->authorize('sign-up-shifts');

        $assignment = ShiftAssignment::where('id', $assignmentId)
            ->where('user_id', auth()->id())
            ->where('signup_type', ShiftAssignment::SIGNUP_TYPE_SELF_SIGNUP)
            ->where('status', ShiftAssignment::STATUS_SCHEDULED)
            ->firstOrFail();

        $assignment->load('shift.shiftRole');

        AuditLog::log(
            action: 'shift.signup.cancelled',
            auditable: $assignment,
            oldValues: [
                'role' => $assignment->shift->shiftRole->name,
                'start_time' => $assignment->shift->start_time->toIso8601String(),
                'end_time' => $assignment->shift->end_time->toIso8601String(),
            ]
        );

        $assignment->delete();

        unset($this->filteredShifts);
        unset($this->shiftsByRole);
        unset($this->myAssignments);

        $this->dispatch('toast', title: 'Success', description: 'Shift has been dropped.', icon: 'phosphor-check-circle', css: 'alert-success');
    }

    protected function forgetShiftLists(): void
    {
        unset($this->filteredShifts);
        unset($this->shiftsByRole);
        unset($this->myAssignments);
    }

    /**
     * Get the default event to display (active, upcoming, or most recent).
     */
    private function getDefaultEvent(): ?Event
    {
        // 1. Try context event (session-overridden or active event)
        $contextEvent = app(EventContextService::class)->getContextEvent();
        if ($contextEvent) {
            return $contextEvent;
        }

        // 2. Try the event marked as current (for pre-event planning)
        $currentEvent = Event::where('is_current', true)->first();
        if ($currentEvent) {
            return $currentEvent;
        }

        // 3. Try next upcoming event
        $upcomingEvent = Event::upcoming()
            ->orderBy('start_time', 'asc')
            ->first();
        if ($upcomingEvent) {
            return $upcomingEvent;
        }

        // 4. Fall back to most recent past event
        return Event::completed()
            ->orderBy('end_time', 'desc')
            ->first();
    }

    public function render(): View
    {
        return view('livewire.schedule.schedule-timeline')->layout('layouts.app', ['title' => 'Shift Schedule']);
    }
}
