{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div
    x-data="{
        async askConfirm({ message, confirmLabel, action, args = [], danger = true }) {
            if (await this.$confirm({ message, confirmLabel, danger })) {
                this.$wire[action](...args);
            }
        },
    }"
>
    <x-slot:title>Manage Schedule{{ $event ? ' - ' . $event->name : '' }}</x-slot:title>

    <div class="p-4 md:p-6 max-sm:px-0">
        {{-- Header --}}
        <div class="flex flex-col gap-4 md:flex-row md:items-start md:justify-between mb-6">
            <div>
                <div class="flex items-center gap-2 mb-2">
                    <x-button
                        icon="phosphor-arrow-left"
                        class="btn-ghost btn-sm btn-square"
                        link="{{ route('schedule.index') }}"
                        tooltip="Back to Shift Schedule"
                        aria-label="Back to Shift Schedule"
                    />
                    <h1 class="text-2xl md:text-3xl font-bold">Manage Schedule</h1>
                </div>
                <x-site-events :event="$event" />
            </div>
        </div>

        @if(!$scheduleConfig)
            <x-alert icon="phosphor-warning" class="alert-warning">
                Please select an event with a configuration to manage its schedule.
            </x-alert>
        @else
            {{-- Tabs --}}
            {{-- On a phone the tab row scrolls sideways; bring an opened-by-link tab into view --}}
            <x-tabs
                wire:model="activeTab"
                x-init="setTimeout(() => { const tab = $el.querySelector('.tab-active'); if (tab && tab.offsetLeft + tab.offsetWidth > $el.clientWidth) { $el.scrollLeft = tab.offsetLeft + tab.offsetWidth - $el.clientWidth; } })"
            >
                {{-- Tab 1: Shifts --}}
                <x-tab name="shifts" label="Shifts" icon="phosphor-clock">
                    <div class="mt-6 space-y-4">
                        {{-- Action buttons --}}
                        <div class="flex flex-wrap gap-2">
                            <x-button
                                label="Add Shift"
                                icon="phosphor-plus"
                                class="btn-primary btn-sm"
                                wire:click="openShiftModal"
                            />
                            <x-button
                                label="Create Multiple Shifts"
                                icon="phosphor-squares-four"
                                class="btn-outline btn-sm"
                                wire:click="openBulkModal"
                            />
                        </div>

                        {{-- Filter Bar --}}
                        @include('livewire.schedule.partials.filter-bar', [
                            'showSearch' => true,
                            'showTimeFilter' => true,
                            'showStatusFilter' => true,
                            'showAvailability' => true,
                            'statuses' => $this->getFilterStatuses(),
                        ])

                        {{-- Unresolved past assignments --}}
                        @if($this->unresolvedPastAssignmentCount > 0)
                            <x-alert
                                icon="phosphor-seal-question"
                                class="alert-info alert-vertical sm:alert-horizontal"
                                title="{{ $this->unresolvedPastAssignmentCount }} {{ Str::plural('assignment', $this->unresolvedPastAssignmentCount) }} on ended shifts {{ $this->unresolvedPastAssignmentCount === 1 ? 'needs' : 'need' }} to be marked worked or no-show"
                            >
                                <x-slot:actions class="flex-wrap max-sm:w-full">
                                    @if($timeFilter !== 'past')
                                        <x-button
                                            label="Show past shifts"
                                            class="btn-ghost btn-sm"
                                            wire:click="$set('timeFilter', 'past')"
                                        />
                                    @endif
                                    <x-button
                                        label="Mark all worked"
                                        icon="phosphor-seal-check"
                                        class="btn-success btn-sm"
                                        x-on:click="askConfirm({ message: {{ Js::from('Mark all ' . $this->unresolvedPastAssignmentCount . ' unresolved ' . Str::plural('assignment', $this->unresolvedPastAssignmentCount) . ' on ended shifts as fully worked? No-shows and existing check-outs are not changed.') }}, confirmLabel: 'Mark all worked', action: 'markAllPastWorked', danger: false })"
                                    />
                                </x-slot:actions>
                            </x-alert>
                        @endif

                        {{-- More people report to a role at once than it can supervise --}}
                        @foreach($this->spanOfControlWarnings as $warning)
                            <x-alert icon="phosphor-users-four" class="alert-warning" data-testid="span-of-control-warning">
                                <strong class="block">Too many volunteers for {{ $warning['role']->name }}</strong>
                                {{ $warning['reports'] }} people report to {{ $warning['role']->name }} at {{ toLocalTime($warning['at'])->format('M j, '.timeFormat().' T') }}, with {{ $warning['supervisors'] === 0 ? 'nobody' : $warning['supervisors'] }} scheduled in that role. ICS allows up to {{ \App\Services\ReportingLineService::SPAN_OF_CONTROL }} people per supervisor. Add supervisors or split the shifts across roles.
                            </x-alert>
                        @endforeach

                        {{-- Shifts list --}}
                        @if($this->shifts->isEmpty())
                            <x-card shadow>
                                <div class="text-center py-8 text-base-content/60">
                                    <x-icon name="phosphor-clock" class="w-12 h-12 mx-auto mb-3 opacity-30" />
                                    @if($this->activeFilterCount > 0)
                                        <p class="text-lg font-medium">No shifts match your filters</p>
                                        <p class="text-sm mb-3">Try adjusting your filters or clearing them.</p>
                                        <button wire:click="resetFilters" class="btn btn-sm btn-outline">Clear filters</button>
                                    @else
                                        <p class="text-lg font-medium">No current or upcoming shifts</p>
                                        <p class="text-sm">Add a shift, or change the Time filter to All to include past shifts.</p>
                                    @endif
                                </div>
                            </x-card>
                        @else
                            <div class="space-y-3" wire:loading.class="opacity-50">
                                @foreach($this->shifts as $shift)
                                    <x-card shadow class="overflow-visible">
                                        <div class="flex flex-col lg:flex-row lg:items-center gap-4">
                                            {{-- Role & Time --}}
                                            <div class="flex-1 min-w-0">
                                                <div class="flex items-center gap-2 mb-1">
                                                    @if($shift->shiftRole)
                                                        <span class="badge text-white" style="background-color: {{ $shift->shiftRole->color ?? '#64748b' }}">{{ $shift->shiftRole->name }}</span>
                                                    @endif
                                                    @if(!$shift->is_open)
                                                        <x-badge value="Closed" class="badge-warning badge-sm" />
                                                    @endif
                                                </div>
                                                <div class="text-sm text-base-content/70">
                                                    @php
                                                        $shiftStart = toLocalTime($shift->start_time);
                                                        $shiftEnd = toLocalTime($shift->end_time);
                                                    @endphp
                                                    {{ $shiftStart->format('M j, ' . timeFormat()) }} - {{ $shiftEnd->format(($shiftEnd->isSameDay($shiftStart) ? '' : 'M j, ') . timeFormat() . ' T') }}
                                                </div>
                                                <div class="text-sm text-base-content/70 mt-1">
                                                    Capacity: {{ $shift->slotsTaken() }}/{{ $shift->capacity }}
                                                    @if($shift->notes)
                                                        <span class="ml-2">| {{ $shift->notes }}</span>
                                                    @endif
                                                </div>
                                                <div class="mt-1">
                                                    @include('livewire.schedule.partials.reports-to', ['role' => $shift->reportsToRole, 'people' => $this->supervisors[$shift->id] ?? collect()])
                                                </div>
                                            </div>

                                            {{-- Assigned users --}}
                                            <div class="flex-1 min-w-0">
                                                @if($shift->assignments->isNotEmpty())
                                                    @php
                                                        $unresolvedOnShift = $shift->end_time->isPast()
                                                            ? $shift->assignments->whereIn('status', [\App\Models\ShiftAssignment::STATUS_SCHEDULED, \App\Models\ShiftAssignment::STATUS_CHECKED_IN])->count()
                                                            : 0;
                                                    @endphp
                                                    @if($unresolvedOnShift > 1)
                                                        <div class="flex justify-end mb-2">
                                                            <x-button
                                                                label="Mark {{ $unresolvedOnShift }} worked"
                                                                icon="phosphor-seal-check"
                                                                class="btn-outline btn-success btn-xs"
                                                                wire:click="markShiftWorked({{ $shift->id }})"
                                                                spinner="markShiftWorked({{ $shift->id }})"
                                                            />
                                                        </div>
                                                    @endif
                                                    <div class="space-y-2">
                                                        @foreach($shift->assignments as $assignment)
                                                            <div class="flex flex-col sm:flex-row sm:items-center gap-1 sm:gap-2 text-sm">
                                                                <div class="flex flex-wrap items-center gap-1.5">
                                                                    <span>{{ $assignment->user->first_name }} {{ $assignment->user->last_name }}</span>
                                                                    @if($assignment->user->call_sign)
                                                                        <span class="text-base-content/70">({{ $assignment->user->call_sign }})</span>
                                                                    @endif
                                                                    {{-- Status badge --}}
                                                                    @switch($assignment->status)
                                                                        @case('checked_in')
                                                                            <x-badge value="Checked In" class="badge-success badge-sm" />
                                                                            @break
                                                                        @case('checked_out')
                                                                            <x-badge value="Checked Out" class="badge-info badge-sm" />
                                                                            @break
                                                                        @case('no_show')
                                                                            <x-badge value="No Show" class="badge-error badge-sm" />
                                                                            @break
                                                                        @default
                                                                            <x-badge value="Scheduled" class="badge-neutral badge-sm" />
                                                                    @endswitch
                                                                    {{-- Confirmed badge --}}
                                                                    @if($assignment->confirmed_by_user_id)
                                                                        <x-badge value="Confirmed" class="badge-success badge-sm badge-outline" />
                                                                    @endif
                                                                </div>

                                                                {{-- Assignment action buttons --}}
                                                                <div class="flex items-center gap-1 sm:ml-auto">
                                                                    @if($assignment->status === 'scheduled')
                                                                        <x-button
                                                                            icon="phosphor-sign-in"
                                                                            class="btn-ghost btn-xs btn-square"
                                                                            wire:click="managerCheckIn({{ $assignment->id }})"
                                                                            tooltip="Check In"
                                                                            aria-label="Check In"
                                                                        />
                                                                    @endif
                                                                    @if($assignment->status === 'checked_in')
                                                                        <x-button
                                                                            icon="phosphor-sign-out"
                                                                            class="btn-ghost btn-xs btn-square"
                                                                            wire:click="managerCheckOut({{ $assignment->id }})"
                                                                            tooltip="Check Out"
                                                                            aria-label="Check Out"
                                                                        />
                                                                    @endif
                                                                    @if($assignment->status === 'scheduled' || $assignment->status === 'checked_in')
                                                                        <x-button
                                                                            icon="phosphor-x"
                                                                            class="btn-ghost btn-xs text-error btn-square"
                                                                            x-on:click="askConfirm({ message: {{ Js::from('Mark ' . $assignment->user->first_name . ' ' . $assignment->user->last_name . ' as a no-show?') }}, confirmLabel: 'Mark no-show', action: 'markNoShow', args: [{{ $assignment->id }}] })"
                                                                            tooltip="Mark No-Show"
                                                                            aria-label="Mark No-Show"
                                                                        />
                                                                    @endif
                                                                    @if($shift->end_time->isPast())
                                                                        @php
                                                                            $isMarkWorked = $assignment->checked_in_at?->equalTo($shift->start_time)
                                                                                && $assignment->checked_out_at?->equalTo($shift->end_time);
                                                                        @endphp
                                                                        @if($isMarkWorked)
                                                                            <x-button
                                                                                icon="phosphor-arrow-counter-clockwise"
                                                                                class="btn-ghost btn-xs text-warning btn-square"
                                                                                wire:click="unmarkWorked({{ $assignment->id }})"
                                                                                tooltip="Undo Mark Worked"
                                                                                aria-label="Undo Mark Worked"
                                                                            />
                                                                        @else
                                                                            <x-button
                                                                                icon="phosphor-seal-check"
                                                                                class="btn-ghost btn-xs text-success btn-square"
                                                                                wire:click="markWorked({{ $assignment->id }})"
                                                                                tooltip="Mark Worked"
                                                                                aria-label="Mark Worked"
                                                                            />
                                                                        @endif
                                                                    @endif
                                                                    <x-button
                                                                        icon="phosphor-user-minus"
                                                                        class="btn-ghost btn-xs text-error btn-square"
                                                                        x-on:click="askConfirm({ message: {{ Js::from('Remove ' . $assignment->user->first_name . ' ' . $assignment->user->last_name . ' from this shift?') }}, confirmLabel: 'Remove', action: 'removeAssignment', args: [{{ $assignment->id }}] })"
                                                                        tooltip="Remove Assignment"
                                                                        aria-label="Remove Assignment"
                                                                    />
                                                                </div>
                                                            </div>
                                                        @endforeach
                                                    </div>
                                                @else
                                                    <p class="text-sm text-base-content/70 italic">No assignments</p>
                                                @endif
                                            </div>

                                            {{-- Shift actions --}}
                                            <div class="flex items-center gap-1 shrink-0">
                                                @if($shift->slotsTaken() < $shift->capacity)
                                                    <x-button
                                                        icon="phosphor-user-plus"
                                                        class="btn-ghost btn-sm btn-square"
                                                        wire:click="openAssignModal({{ $shift->id }})"
                                                        tooltip="Assign Volunteer"
                                                        aria-label="Assign Volunteer"
                                                    />
                                                @endif
                                                <x-button
                                                    icon="phosphor-pencil-simple"
                                                    class="btn-ghost btn-sm btn-square"
                                                    wire:click="openShiftModal({{ $shift->id }})"
                                                    tooltip="Edit Shift"
                                                    aria-label="Edit Shift"
                                                />
                                                <x-button
                                                    icon="phosphor-trash"
                                                    class="btn-ghost btn-sm text-error btn-square"
                                                    x-on:click="askConfirm({ message: {{ Js::from('Delete this shift' . ($shift->assignments->count() > 0 ? ' and its ' . $shift->assignments->count() . ' ' . Str::plural('assignment', $shift->assignments->count()) : '') . '?') }}, confirmLabel: 'Delete', action: 'deleteShift', args: [{{ $shift->id }}] })"
                                                    tooltip="Delete Shift"
                                                    aria-label="Delete Shift"
                                                />
                                            </div>
                                        </div>
                                    </x-card>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </x-tab>

                {{-- Tab 2: Roles --}}
                <x-tab name="roles" label="Roles" icon="phosphor-tag">
                    <div class="mt-6 space-y-4">
                        <div class="flex flex-wrap gap-2">
                            <x-button
                                label="Add Custom Role"
                                icon="phosphor-plus"
                                class="btn-primary btn-sm"
                                wire:click="openRoleModal"
                            />
                        </div>

                        @if($this->roles->isEmpty())
                            <x-card shadow>
                                <div class="text-center py-8 text-base-content/60">
                                    <x-icon name="phosphor-tag" class="w-12 h-12 mx-auto mb-3 opacity-30" />
                                    <p class="text-lg font-medium">No roles configured</p>
                                    <p class="text-sm">Add a custom role to start building the schedule.</p>
                                </div>
                            </x-card>
                        @else
                            <div class="space-y-3">
                                @foreach($this->roles as $role)
                                    <x-card shadow>
                                        <div class="flex flex-col sm:flex-row sm:items-center gap-3">
                                            <div class="flex-1 min-w-0">
                                                <div class="flex items-center gap-2 mb-1">
                                                    @if($role->icon)
                                                        <x-icon :name="$role->icon" class="w-5 h-5" />
                                                    @endif
                                                    <span class="font-semibold">{{ $role->name }}</span>
                                                    @if($role->is_default)
                                                        <x-badge value="Default" class="badge-neutral badge-sm badge-outline" />
                                                    @endif
                                                </div>
                                                @if($role->description)
                                                    <p class="text-sm text-base-content/60">{{ $role->description }}</p>
                                                @endif
                                                <div class="flex flex-col gap-1 mt-1 text-sm text-base-content/70">
                                                    <div class="flex items-center gap-3">
                                                        @if($this->isScoredEvent && $role->bonus_points)
                                                            <span>Bonus: {{ $role->bonus_points }} <x-points-unit /></span>
                                                            @if($role->getBonusTypeCode())
                                                                <x-badge value="Auto-awarded on confirmation" class="badge-success badge-sm badge-outline" />
                                                            @endif
                                                        @endif
                                                        @if($role->requires_confirmation)
                                                            <x-badge value="Requires Confirmation" class="badge-info badge-sm badge-outline" />
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="flex items-center gap-1 shrink-0">
                                                <x-button
                                                    icon="phosphor-pencil-simple"
                                                    class="btn-ghost btn-sm btn-square"
                                                    wire:click="openRoleModal({{ $role->id }})"
                                                    tooltip="Edit Role"
                                                    aria-label="Edit Role"
                                                />
                                                {{-- A double-quoted string inside a component attribute stops Blade compiling the tag --}}
                                                @php $deleteMessage = "Delete '{$role->name}'? Its shifts will be deleted too. A role with assigned shifts can't be deleted."; @endphp
                                                <x-button
                                                    icon="phosphor-trash"
                                                    class="btn-ghost btn-sm text-error btn-square"
                                                    x-on:click="askConfirm({ message: {{ Js::from($deleteMessage) }}, confirmLabel: 'Delete Role', action: 'deleteRole', args: [{{ $role->id }}] })"
                                                    tooltip="Delete Role"
                                                    aria-label="Delete Role"
                                                />
                                            </div>
                                        </div>
                                    </x-card>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </x-tab>

                {{-- Tab: Operational periods --}}
                <x-tab name="periods" label="Periods" icon="phosphor-calendar-dots">
                    <div class="mt-6 space-y-4">
                        <p class="text-sm text-base-content/70">
                            Split the event into time blocks, such as "Day 1 AM", for ICS forms and checklists. Periods can't overlap. Without periods, the whole event counts as one.
                        </p>
                        <div class="flex flex-wrap gap-2">
                            <x-button
                                label="Add Period"
                                icon="phosphor-plus"
                                class="btn-primary btn-sm"
                                wire:click="openPeriodModal"
                            />
                        </div>

                        @if($this->operationalPeriods->isEmpty())
                            <x-card shadow>
                                <div class="text-center py-8 text-base-content/60">
                                    <x-icon name="phosphor-calendar-dots" class="w-12 h-12 mx-auto mb-3 opacity-30" />
                                    <p class="text-lg font-medium">No operational periods</p>
                                    <p class="text-sm">The whole event is one period.</p>
                                </div>
                            </x-card>
                        @else
                            <div class="space-y-3">
                                @foreach($this->operationalPeriods as $period)
                                    <x-card shadow wire:key="period-{{ $period->id }}" data-testid="period-row">
                                        <div class="flex items-center gap-3">
                                            <div class="flex-1 min-w-0">
                                                <p class="font-semibold break-words">{{ $period->name }}</p>
                                                <p class="text-sm text-base-content/60">{{ $period->timeRange() }}</p>
                                            </div>
                                            <div class="flex items-center gap-2 shrink-0">
                                                <x-button
                                                    icon="phosphor-pencil-simple"
                                                    class="btn-ghost btn-sm btn-square"
                                                    wire:click="openPeriodModal({{ $period->id }})"
                                                    tooltip="Edit Period"
                                                    aria-label="Edit Period"
                                                />
                                                {{-- A double-quoted string inside a component attribute stops Blade compiling the tag --}}
                                                @php $deleteMessage = "Delete '{$period->name}'? This also deletes its per-period checklist answers."; @endphp
                                                <x-button
                                                    icon="phosphor-trash"
                                                    class="btn-ghost btn-sm text-error btn-square"
                                                    x-on:click="askConfirm({ message: {{ Js::from($deleteMessage) }}, confirmLabel: 'Delete Period', action: 'deletePeriod', args: [{{ $period->id }}] })"
                                                    tooltip="Delete Period"
                                                    aria-label="Delete Period"
                                                />
                                            </div>
                                        </div>
                                    </x-card>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </x-tab>

                {{-- Tab 3: Confirmations --}}
                <x-tab name="confirmations" label="Confirmations" icon="phosphor-seal-check">
                    <div class="mt-6 space-y-4">
                        @if($this->pendingConfirmations->isEmpty())
                            <x-card shadow>
                                <div class="text-center py-8 text-base-content/60">
                                    <x-icon name="phosphor-seal-check" class="w-12 h-12 mx-auto mb-3 opacity-30" />
                                    <p class="text-lg font-medium">No pending confirmations</p>
                                    <p class="text-sm">Confirmations appear here when users check in to roles that require confirmation.</p>
                                </div>
                            </x-card>
                        @else
                            <div class="space-y-3">
                                @foreach($this->pendingConfirmations as $confirmation)
                                    <x-card shadow>
                                        <div class="flex flex-col sm:flex-row sm:items-center gap-3">
                                            <div class="flex-1 min-w-0">
                                                <div class="flex items-center gap-2 mb-1">
                                                    <span class="font-semibold">
                                                        {{ $confirmation->user->first_name }} {{ $confirmation->user->last_name }}
                                                    </span>
                                                    @if($confirmation->user->call_sign)
                                                        <span class="text-base-content/70">({{ $confirmation->user->call_sign }})</span>
                                                    @endif
                                                </div>
                                                <div class="flex flex-col gap-1 text-sm text-base-content/60">
                                                    <div class="flex items-center gap-2">
                                                        @if($confirmation->shift?->shiftRole)
                                                            <span class="badge badge-sm text-white" style="background-color: {{ $confirmation->shift->shiftRole->color ?? '#64748b' }}">{{ $confirmation->shift->shiftRole->name }}</span>
                                                        @endif
                                                        @if($confirmation->checked_in_at)
                                                            <span>Checked in: {{ toLocalTime($confirmation->checked_in_at)->format('M j, ' . timeFormat() . ' T') }}</span>
                                                        @endif
                                                    </div>
                                                    @if($this->isScoredEvent && $confirmation->shift?->shiftRole?->getBonusTypeCode())
                                                        <span class="text-xs text-success">Confirming will auto-award {{ $confirmation->shift->shiftRole->bonus_points }} bonus points</span>
                                                    @endif
                                                </div>
                                            </div>
                                            <div class="flex items-center gap-2 shrink-0">
                                                <x-button
                                                    label="Confirm"
                                                    icon="phosphor-check"
                                                    class="btn-success btn-sm"
                                                    wire:click="confirmCheckIn({{ $confirmation->id }})"
                                                />
                                                <x-button
                                                    label="Reject"
                                                    icon="phosphor-x"
                                                    class="btn-error btn-sm btn-outline"
                                                    x-on:click="askConfirm({ message: 'Reject this confirmation?', confirmLabel: 'Reject', action: 'revokeConfirmation', args: [{{ $confirmation->id }}] })"
                                                />
                                            </div>
                                        </div>
                                    </x-card>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </x-tab>

                {{-- Tab 4: Interest form responses, collected before sign-ups open --}}
                <x-tab name="interest" label="Interest" icon="phosphor-hand-waving">
                    <livewire:schedule.interest-responses :event-config-id="$scheduleConfig->id" />
                </x-tab>
            </x-tabs>
        @endif
    </div>

    {{-- Role Form Modal --}}
    <x-modal wire:model="showRoleModal" title="{{ $editingRoleId ? 'Edit Role' : 'Add Custom Role' }}">
        <div>
            <div class="space-y-4">
                <x-input
                    label="Role Name"
                    wire:model="roleName"
                    autocapitalize="words"
                    placeholder="e.g., Band Captain"
                    required
                />
                <x-textarea
                    label="Description"
                    wire:model="roleDescription"
                    placeholder="What does this role do?"
                    rows="2"
                />
                <x-input
                    label="Tactical Callsign"
                    wire:model="roleTacticalCallsign"
                    autocapitalize="words"
                    autocorrect="off"
                    spellcheck="false"
                    autocomplete="off"
                    placeholder="e.g., Net Control, Talk-in"
                    maxlength="50"
                    hint="Optional. The net log shows whoever is checked in to this role under this name."
                />
                <x-select
                    label="ICS-203 Position"
                    wire:model="roleIcsPosition"
                    :options="$this->icsPositionOptions()"
                    placeholder="Agency or organization rep"
                    hint="Optional. Pick where this role appears on the form."
                />
                @if($this->isScoredEvent)
                    <x-input
                        label="Bonus Points"
                        wire:model="roleBonusPoints"
                        type="number"
                        min="0"
                        placeholder="Leave empty for no bonus"
                        hint="Roles with bonus points always require manager confirmation"
                    />
                @endif
                <x-toggle
                    label="Requires Confirmation"
                    wire:model="roleRequiresConfirmation"
                    hint="Check-ins must be confirmed by a manager"
                />
                {{-- Icon Picker --}}
                <div x-data="{ selectedIcon: $wire.entangle('roleIcon') }">
                    <label for="role-icon" class="block py-1 text-sm font-semibold">Icon</label>
                    <div id="role-icon" class="grid grid-cols-6 gap-2 mt-1">
                        @php
                            $iconOptions = [
                                'phosphor-shield-check' => 'Shield',
                                'phosphor-users-three' => 'Group',
                                'phosphor-radio' => 'Radio',
                                'phosphor-graduation-cap' => 'Coach',
                                'phosphor-info' => 'Info',
                                'phosphor-hand' => 'Greet',
                                'phosphor-envelope' => 'Message',
                                'phosphor-clipboard-text' => 'Checklist',
                                'phosphor-wrench' => 'Tools',
                                'phosphor-lightning' => 'Power',
                                'phosphor-fire' => 'Fire',
                                'phosphor-megaphone' => 'Announce',
                                'phosphor-map-pin' => 'Location',
                                'phosphor-camera' => 'Photo',
                                'phosphor-truck' => 'Transport',
                                'phosphor-heart' => 'Medical',
                                'phosphor-eye' => 'Watch',
                                'phosphor-star' => 'Star',
                            ];
                        @endphp
                        @foreach($iconOptions as $iconValue => $iconLabel)
                            <button
                                type="button"
                                @click="selectedIcon = '{{ $iconValue }}'"
                                :aria-pressed="(selectedIcon === '{{ $iconValue }}').toString()"
                                :class="selectedIcon === '{{ $iconValue }}' ? 'border-primary bg-primary/10' : 'border-base-300 hover:border-base-content/30'"
                                class="flex flex-col items-center gap-1 p-2 rounded-lg border-2 transition-colors cursor-pointer pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                                title="{{ $iconLabel }}" aria-label="{{ $iconLabel }}"
                            >
                                <x-icon :name="$iconValue" class="w-5 h-5" />
                                <span class="text-xs text-base-content/60">{{ $iconLabel }}</span>
                            </button>
                        @endforeach
                    </div>
                </div>

                {{-- Color Picker --}}
                <div x-data="{ selectedColor: $wire.entangle('roleColor') }" class="flex items-center gap-3">
                    <label for="role-color" class="block py-1 text-sm font-semibold">Color</label>
                    <input
                        id="role-color"
                        type="color"
                        x-model="selectedColor"
                        class="w-10 h-10 rounded cursor-pointer border border-base-300"
                    />
                    <span class="badge badge-sm text-white" :style="'background-color: ' + selectedColor">Preview</span>
                </div>
            </div>

            <x-slot:actions class="flex-wrap max-sm:w-full">
                <x-button label="Cancel" @click="$wire.showRoleModal = false" />
                <x-button label="Save Role" wire:click="saveRole" class="btn-primary" spinner="saveRole" />
            </x-slot:actions>
        </div>
    </x-modal>

    {{-- Shift Form Modal --}}
    <x-modal wire:model="showShiftModal" title="{{ $editingShiftId ? 'Edit Shift' : 'Add Shift' }}">
        <div>
            <div class="space-y-4">
                <x-select
                    label="Role"
                    wire:model="shiftRoleId"
                    :options="$this->roles"
                    option-value="id"
                    option-label="name"
                    placeholder="Select a role"
                    required
                />
                <x-select
                    label="Reports To"
                    wire:model="shiftReportsToRoleId"
                    :options="$this->roles"
                    option-value="id"
                    option-label="name"
                    placeholder="No reporting role"
                    hint="Optional. Pick the role volunteers report to."
                />
                <x-flatpickr
                    label="Start Time"
                    wire:model="shiftStartTime"
                    required
                    hint="Times are in your local timezone"
                />
                <x-flatpickr
                    label="End Time"
                    wire:model="shiftEndTime"
                    required
                    hint="Times are in your local timezone"
                />
                <x-input
                    label="Capacity"
                    wire:model="shiftCapacity"
                    type="number"
                    min="1"
                    required
                />
                <x-toggle
                    label="Open for Sign-ups"
                    wire:model="shiftIsOpen"
                    hint="Let volunteers sign up for this shift"
                />
                <x-textarea
                    label="Notes"
                    wire:model="shiftNotes"
                    placeholder="Optional notes about this shift"
                    rows="2"
                />
            </div>

            <x-slot:actions class="flex-wrap max-sm:w-full">
                <x-button label="Cancel" @click="$wire.showShiftModal = false" />
                <x-button label="Save Shift" wire:click="saveShift" class="btn-primary" spinner="saveShift" />
            </x-slot:actions>
        </div>
    </x-modal>

    {{-- Operational Period Modal --}}
    <x-modal wire:model="showPeriodModal" title="{{ $editingPeriodId ? 'Edit Period' : 'Add Period' }}">
        <div>
            <div class="space-y-4">
                <x-input
                    label="Name"
                    wire:model="periodName"
                    autocapitalize="words"
                    placeholder="Day 1 AM"
                    required
                />
                <x-flatpickr
                    label="Start Time"
                    wire:model="periodStartTime"
                    required
                    hint="Times are in your local timezone"
                />
                <x-flatpickr
                    label="End Time"
                    wire:model="periodEndTime"
                    required
                    hint="Times are in your local timezone"
                />
            </div>
            <x-slot:actions class="flex-wrap max-sm:w-full">
                <x-button label="Cancel" @click="$wire.showPeriodModal = false" />
                <x-button label="Save Period" wire:click="savePeriod" class="btn-primary" spinner="savePeriod" />
            </x-slot:actions>
        </div>
    </x-modal>

    {{-- Bulk Creation Modal --}}
    <x-modal wire:model="showBulkModal" title="Create Multiple Shifts">
        <div>
            <div class="space-y-4">
                <x-select
                    label="Role"
                    wire:model="bulkRoleId"
                    :options="$this->roles"
                    option-value="id"
                    option-label="name"
                    placeholder="Select a role"
                    required
                />
                <x-select
                    label="Reports To"
                    wire:model="bulkReportsToRoleId"
                    :options="$this->roles"
                    option-value="id"
                    option-label="name"
                    placeholder="No reporting role"
                    hint="Optional. Pick the role volunteers report to."
                />
                <x-flatpickr
                    label="Start Time"
                    wire:model="bulkStartTime"
                    required
                    hint="Times are in your local timezone"
                />
                <x-flatpickr
                    label="End Time"
                    wire:model="bulkEndTime"
                    required
                    hint="Times are in your local timezone"
                />
                <x-input
                    label="Shift Duration (minutes)"
                    wire:model="bulkDurationMinutes"
                    type="number"
                    min="15"
                    max="1440"
                    required
                    hint="The last shift may be shorter to fit the end time"
                />
                <x-input
                    label="Capacity per Shift"
                    wire:model="bulkCapacity"
                    type="number"
                    min="1"
                    required
                />
                <x-toggle
                    label="Open for Sign-ups"
                    wire:model="bulkIsOpen"
                    hint="Let volunteers sign up for these shifts"
                />
            </div>

            <x-slot:actions class="flex-wrap max-sm:w-full">
                <x-button label="Cancel" @click="$wire.showBulkModal = false" />
                <x-button label="Create Shifts" wire:click="createBulkShifts" class="btn-primary" spinner="createBulkShifts" />
            </x-slot:actions>
        </div>
    </x-modal>

    @include('livewire.schedule.partials.assign-modal')
</div>
