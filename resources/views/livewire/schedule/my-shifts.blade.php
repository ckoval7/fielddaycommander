{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div>
    <x-slot:title>My Shifts{{ $event ? ' - ' . $event->name : '' }}</x-slot:title>

    <div class="p-4 md:p-6 max-sm:px-0">
        {{-- Header --}}
        <div class="flex flex-col gap-4 md:flex-row md:items-start md:justify-between mb-6">
            <div>
                <h1 class="text-2xl md:text-3xl font-bold">My Shifts</h1>
                <x-site-events :event="$event" />
            </div>
            <div class="flex flex-wrap gap-2">
                <x-button
                    label="Shift Schedule"
                    icon="phosphor-calendar"
                    class="btn-outline"
                    link="{{ route('schedule.index') }}"
                />
            </div>
        </div>

        @if($scheduleConfig)
            @include('livewire.schedule.partials.filter-bar', [
                'showSearch' => false,
                'showTimeFilter' => false,
                'showStatusFilter' => true,
                'showAvailability' => false,
                'statuses' => $this->getFilterStatuses(),
            ])
        @endif

        @if(!$scheduleConfig)
            <x-alert icon="phosphor-info" class="alert-info">
                Please select an event to view your shifts.
            </x-alert>
        @else
            {{-- Event hours summary --}}
            @php $hours = $this->eventHoursSummary; @endphp
            @if($hours['signed_up_sum'] > 0 || $hours['worked_sum'] > 0)
                <div class="mb-6 rounded-lg bg-base-200 px-4 py-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
                    <x-icon name="phosphor-clock-countdown" class="w-5 h-5 text-primary" />

                    @if($hours['worked_wall_clock'] !== $hours['worked_sum'])
                        <span class="font-semibold">{{ number_format($hours['worked_sum'], 1) }} shift hours, {{ number_format($hours['worked_wall_clock'], 1) }} actual hours worked</span>
                    @else
                        <span class="font-semibold">{{ number_format($hours['worked_sum'], 1) }} hours worked</span>
                    @endif

                    <span class="text-base-content/70">·</span>

                    @if($hours['signed_up_wall_clock'] !== $hours['signed_up_sum'])
                        <span class="text-base-content/70">{{ number_format($hours['signed_up_sum'], 1) }} shift hours, {{ number_format($hours['signed_up_wall_clock'], 1) }} actual hours signed up</span>
                    @else
                        <span class="text-base-content/70">{{ number_format($hours['signed_up_sum'], 1) }} hours signed up</span>
                    @endif
                </div>
            @endif
            @php
                $currentShifts = $this->currentShifts;
                $upcomingShifts = $this->upcomingShifts;
                $pastShifts = $this->pastShifts;
            @endphp

            <div class="space-y-8">
                {{-- Current Shifts --}}
                <section>
                    <h2 class="text-xl font-semibold mb-4 flex items-center gap-2">
                        <x-icon name="phosphor-cell-signal-high" class="w-5 h-5 text-success" />
                        Current Shifts
                    </h2>

                    @if($currentShifts->isEmpty())
                        <x-card>
                            <div class="text-center py-6">
                                <x-icon name="phosphor-clock" class="w-12 h-12 mx-auto mb-3 text-base-content/30" />
                                <p class="text-base-content/60">
                                    @if($this->activeFilterCount > 0)
                                        No current shifts match your filters.
                                    @else
                                        You have no shifts happening right now.
                                    @endif
                                </p>
                            </div>
                        </x-card>
                    @else
                        <div class="space-y-3">
                            @foreach($currentShifts as $assignment)
                                @php
                                    $shift = $assignment->shift;
                                    $role = $shift->shiftRole;
                                    $startLocal = toLocalTime($shift->start_time);
                                    $endLocal = toLocalTime($shift->end_time);
                                    $spansDays = $startLocal->format('Y-m-d') !== $endLocal->format('Y-m-d');
                                @endphp
                                <x-card>
                                    <div class="flex flex-col md:flex-row md:items-center gap-4">
                                        {{-- Role Info --}}
                                        <div class="flex items-center gap-2 flex-1">
                                            @if($role->icon)
                                                <x-icon :name="$role->icon" class="w-5 h-5" />
                                            @endif
                                            <span class="font-semibold">{{ $role->name }}</span>
                                            @if($role->color)
                                                <span class="badge badge-sm text-white" style="background-color: {{ $role->color }}">{{ $role->name }}</span>
                                            @endif
                                        </div>
                                        @if($shift->reportsToRole)
                                            <div class="md:flex-1 min-w-0">
                                                @include('livewire.schedule.partials.reports-to', ['role' => $shift->reportsToRole, 'people' => $this->supervisors[$shift->id] ?? collect()])
                                            </div>
                                        @endif

                                        {{-- Time Range --}}
                                        <div class="text-sm text-base-content/70">
                                            @if($spansDays)
                                                {{ $startLocal->format('M j, ' . timeFormat()) }} - {{ $endLocal->format('M j, ' . timeFormat() . ' T') }}
                                            @else
                                                {{ $startLocal->format(timeFormat()) }} - {{ $endLocal->format(timeFormat() . ' T') }}
                                            @endif
                                        </div>

                                        {{-- Status & Confirmation --}}
                                        <div class="flex items-center gap-2">
                                            @switch($assignment->status)
                                                @case(\App\Models\ShiftAssignment::STATUS_SCHEDULED)
                                                    <x-badge value="Scheduled" class="badge-warning badge-sm" />
                                                    @break
                                                @case(\App\Models\ShiftAssignment::STATUS_CHECKED_IN)
                                                    <x-badge value="Checked In" class="badge-success badge-sm" />
                                                    @break
                                                @case(\App\Models\ShiftAssignment::STATUS_CHECKED_OUT)
                                                    <x-badge value="Checked Out" class="badge-neutral badge-sm" />
                                                    @break
                                                @case(\App\Models\ShiftAssignment::STATUS_NO_SHOW)
                                                    <x-badge value="No Show" class="badge-error badge-sm" />
                                                    @break
                                            @endswitch

                                            @if($role->requires_confirmation)
                                                @if($assignment->confirmed_by_user_id)
                                                    <x-badge value="Confirmed" class="badge-info badge-sm" />
                                                @else
                                                    <x-badge value="Pending Confirmation" class="badge-warning badge-outline badge-sm" />
                                                @endif
                                            @endif
                                        </div>

                                        {{-- Actions --}}
                                        @include('livewire.schedule.partials.shift-action-buttons', [
                                            'shift' => $shift,
                                            'myAssignment' => $assignment,
                                            'isMyShift' => true,
                                            'isFull' => false,
                                        ])
                                    </div>
                                </x-card>
                            @endforeach
                        </div>
                    @endif
                </section>

                {{-- Upcoming Shifts --}}
                <section>
                    <h2 class="text-xl font-semibold mb-4 flex items-center gap-2">
                        <x-icon name="phosphor-arrow-right" class="w-5 h-5 text-info" />
                        Upcoming Shifts
                    </h2>

                    @if($upcomingShifts->isEmpty())
                        <x-card>
                            <div class="text-center py-6">
                                <x-icon name="phosphor-calendar" class="w-12 h-12 mx-auto mb-3 text-base-content/30" />
                                <p class="text-base-content/60">
                                    @if($this->activeFilterCount > 0)
                                        No upcoming shifts match your filters.
                                    @else
                                        You have no upcoming shifts. Open Shift Schedule to sign up.
                                    @endif
                                </p>
                            </div>
                        </x-card>
                    @else
                        <div class="space-y-3">
                            @foreach($upcomingShifts as $assignment)
                                @php
                                    $shift = $assignment->shift;
                                    $role = $shift->shiftRole;
                                    $startLocal = toLocalTime($shift->start_time);
                                    $endLocal = toLocalTime($shift->end_time);
                                    $spansDays = $startLocal->format('Y-m-d') !== $endLocal->format('Y-m-d');
                                @endphp
                                <x-card>
                                    <div class="flex flex-col md:flex-row md:items-center gap-4">
                                        {{-- Role Info --}}
                                        <div class="flex items-center gap-2 flex-1">
                                            @if($role->icon)
                                                <x-icon :name="$role->icon" class="w-5 h-5" />
                                            @endif
                                            <span class="font-semibold">{{ $role->name }}</span>
                                            @if($role->color)
                                                <span class="badge badge-sm text-white" style="background-color: {{ $role->color }}">{{ $role->name }}</span>
                                            @endif
                                        </div>
                                        @if($shift->reportsToRole)
                                            <div class="md:flex-1 min-w-0">
                                                @include('livewire.schedule.partials.reports-to', ['role' => $shift->reportsToRole, 'people' => $this->supervisors[$shift->id] ?? collect()])
                                            </div>
                                        @endif

                                        {{-- Time Range --}}
                                        <div class="text-sm text-base-content/70">
                                            {{ $startLocal->format('M j, ' . timeFormat()) }} - {{ $spansDays ? $endLocal->format('M j, ' . timeFormat() . ' T') : $endLocal->format(timeFormat() . ' T') }}
                                        </div>

                                        {{-- Actions --}}
                                        @include('livewire.schedule.partials.shift-action-buttons', [
                                            'shift' => $shift,
                                            'myAssignment' => $assignment,
                                            'isMyShift' => true,
                                            'isFull' => false,
                                        ])
                                    </div>
                                </x-card>
                            @endforeach
                        </div>
                    @endif
                </section>

                {{-- Past Shifts --}}
                <section>
                    <h2 class="text-xl font-semibold mb-4 flex items-center gap-2">
                        <x-icon name="phosphor-clock" class="w-5 h-5 text-base-content/50" />
                        Past Shifts
                    </h2>

                    @if($pastShifts->isEmpty())
                        <x-card>
                            <div class="text-center py-6">
                                <x-icon name="phosphor-archive" class="w-12 h-12 mx-auto mb-3 text-base-content/30" />
                                <p class="text-base-content/60">
                                    @if($this->activeFilterCount > 0)
                                        No past shifts match your filters.
                                    @else
                                        You have no past shifts for this event.
                                    @endif
                                </p>
                            </div>
                        </x-card>
                    @else
                        <div class="space-y-3">
                            @foreach($pastShifts as $assignment)
                                @php
                                    $shift = $assignment->shift;
                                    $role = $shift->shiftRole;
                                    $startLocal = toLocalTime($shift->start_time);
                                    $endLocal = toLocalTime($shift->end_time);
                                    $spansDays = $startLocal->format('Y-m-d') !== $endLocal->format('Y-m-d');
                                @endphp
                                <x-card>
                                    <div class="flex flex-col md:flex-row md:items-center gap-4">
                                        {{-- Role Info --}}
                                        <div class="flex items-center gap-2 flex-1">
                                            @if($role->icon)
                                                <x-icon :name="$role->icon" class="w-5 h-5" />
                                            @endif
                                            <span class="font-semibold">{{ $role->name }}</span>
                                            @if($role->color)
                                                <span class="badge badge-sm text-white" style="background-color: {{ $role->color }}">{{ $role->name }}</span>
                                            @endif
                                        </div>

                                        {{-- Time Range --}}
                                        <div class="text-sm text-base-content/70">
                                            {{ $startLocal->format('M j, ' . timeFormat()) }} - {{ $spansDays ? $endLocal->format('M j, ' . timeFormat() . ' T') : $endLocal->format(timeFormat() . ' T') }}
                                        </div>

                                        {{-- Status --}}
                                        <div class="flex items-center gap-2">
                                            @switch($assignment->status)
                                                @case(\App\Models\ShiftAssignment::STATUS_CHECKED_OUT)
                                                    <x-badge value="Checked Out" class="badge-neutral badge-sm" />
                                                    @break
                                                @case(\App\Models\ShiftAssignment::STATUS_CHECKED_IN)
                                                    <x-badge value="Checked In" class="badge-success badge-sm" />
                                                    @break
                                                @case(\App\Models\ShiftAssignment::STATUS_NO_SHOW)
                                                    <x-badge value="No Show" class="badge-error badge-sm" />
                                                    @break
                                                @default
                                                    <x-badge value="Scheduled" class="badge-warning badge-sm" />
                                            @endswitch

                                            @if($role->requires_confirmation)
                                                @if($assignment->confirmed_by_user_id)
                                                    <x-badge value="Confirmed" class="badge-info badge-sm" />
                                                @else
                                                    <x-badge value="Pending Confirmation" class="badge-warning badge-outline badge-sm" />
                                                @endif
                                            @endif
                                        </div>

                                        {{-- Actions --}}
                                        @include('livewire.schedule.partials.shift-action-buttons', [
                                            'shift' => $shift,
                                            'myAssignment' => $assignment,
                                            'isMyShift' => true,
                                            'isFull' => false,
                                        ])
                                    </div>
                                </x-card>
                            @endforeach
                        </div>
                    @endif
                </section>
            </div>
        @endif
    </div>
</div>
