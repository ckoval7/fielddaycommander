<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\IcsPosition;
use App\Livewire\Schedule\ManageSchedule;
use App\Livewire\Schedule\MyShifts;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftRole;
use App\Models\User;
use App\Services\ReportingLineService;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Permission::firstOrCreate(['name' => 'manage-shifts']);
    Permission::firstOrCreate(['name' => 'sign-up-shifts']);

    $this->event = Event::factory()->create([
        'start_time' => appNow()->subHours(12),
        'end_time' => appNow()->addHours(12),
    ]);
    $this->eventConfig = EventConfiguration::factory()->create(['event_id' => $this->event->id]);
    Setting::set('active_event_id', $this->event->id);

    $this->admin = User::factory()->create();
    $this->admin->givePermissionTo('manage-shifts');

    $this->setupRole = ShiftRole::factory()->create(['event_configuration_id' => $this->eventConfig->id, 'name' => 'Setup Crew']);
    $this->leadRole = ShiftRole::factory()->create(['event_configuration_id' => $this->eventConfig->id, 'name' => 'Site Lead', 'tactical_callsign' => null]);
});

/**
 * A shift of a role from $from to $to hours from now, with its people.
 *
 * @param  array<int, User|array{0: User, 1: string}>  $people  a user, or [user, status]
 */
function rolesShift(ShiftRole $role, int $from, int $to, array $people = [], ?ShiftRole $reportsTo = null): Shift
{
    $shift = Shift::factory()->create([
        'event_configuration_id' => $role->event_configuration_id,
        'shift_role_id' => $role->id,
        'reports_to_shift_role_id' => $reportsTo?->id,
        'start_time' => appNow()->addHours($from),
        'end_time' => appNow()->addHours($to),
        'capacity' => max(1, count($people)),
    ]);

    foreach ($people as $person) {
        [$user, $status] = is_array($person) ? $person : [$person, ShiftAssignment::STATUS_SCHEDULED];
        ShiftAssignment::factory()->create(['shift_id' => $shift->id, 'user_id' => $user->id, 'status' => $status]);
    }

    return $shift;
}

describe('who to report to', function () {
    test('an upcoming shift reports to whoever holds the role when it starts', function () {
        $early = User::factory()->create(['first_name' => 'Early']);
        $late = User::factory()->create(['first_name' => 'Late']);
        rolesShift($this->leadRole, 0, 2, [$early]);
        rolesShift($this->leadRole, 2, 6, [$late]);
        $setup = rolesShift($this->setupRole, 3, 5, reportsTo: $this->leadRole);

        $supervisors = app(ReportingLineService::class)->supervisorsFor(collect([$setup]));

        expect($supervisors[$setup->id]->pluck('id')->all())->toBe([$late->id]);
    });

    test('a shift under way reports to whoever holds the role now, checked in first', function () {
        $earlier = User::factory()->create(['first_name' => 'Earlier']);
        $scheduled = User::factory()->create(['first_name' => 'Scheduled']);
        $checkedIn = User::factory()->create(['first_name' => 'Checked']);
        $noShow = User::factory()->create(['first_name' => 'Missing']);
        rolesShift($this->leadRole, -3, -1, [$earlier]);
        rolesShift($this->leadRole, -1, 3, [$scheduled, [$checkedIn, ShiftAssignment::STATUS_CHECKED_IN], [$noShow, ShiftAssignment::STATUS_NO_SHOW]]);
        $setup = rolesShift($this->setupRole, -2, 2, reportsTo: $this->leadRole);

        $supervisors = app(ReportingLineService::class)->supervisorsFor(collect([$setup]));

        expect($supervisors[$setup->id]->pluck('id')->all())->toBe([$checkedIn->id, $scheduled->id]);
    });

    test('a shift falls back to anyone who holds the role during it, and to nobody', function () {
        $later = User::factory()->create();
        rolesShift($this->leadRole, 4, 6, [$later]);
        $covered = rolesShift($this->setupRole, 3, 5, reportsTo: $this->leadRole);
        $uncovered = rolesShift($this->setupRole, 8, 9, reportsTo: $this->leadRole);
        $independent = rolesShift($this->setupRole, 3, 5);

        $supervisors = app(ReportingLineService::class)->supervisorsFor(collect([$covered, $uncovered, $independent]));

        expect($supervisors[$covered->id]->pluck('id')->all())->toBe([$later->id])
            ->and($supervisors[$uncovered->id])->toBeEmpty()
            ->and($supervisors)->not->toHaveKey($independent->id);
    });

    test('My Shifts shows who to report to on an upcoming shift', function () {
        $volunteer = User::factory()->create();
        $volunteer->givePermissionTo('sign-up-shifts');
        $lead = User::factory()->create(['first_name' => 'Jane', 'last_name' => 'Doe', 'call_sign' => 'K1JD']);
        rolesShift($this->leadRole, 1, 5, [$lead]);
        rolesShift($this->setupRole, 2, 4, [$volunteer], $this->leadRole);

        $this->actingAs($volunteer);

        Livewire::test(MyShifts::class)
            ->assertSee('Report to')
            ->assertSee('Site Lead')
            ->assertSee('Jane Doe, K1JD');
    });

    test('My Shifts says when nobody holds the role yet', function () {
        $volunteer = User::factory()->create();
        $volunteer->givePermissionTo('sign-up-shifts');
        rolesShift($this->setupRole, 2, 4, [$volunteer], $this->leadRole);

        $this->actingAs($volunteer);

        Livewire::test(MyShifts::class)->assertSee('nobody scheduled yet');
    });
});

describe('span of control', function () {
    test('warns at the busiest moment when more than seven people report to one holder', function () {
        rolesShift($this->leadRole, 0, 6, [User::factory()->create()]);
        rolesShift($this->setupRole, 0, 2, User::factory()->count(5)->create()->all(), $this->leadRole);
        $overlap = rolesShift($this->setupRole, 1, 3, User::factory()->count(3)->create()->all(), $this->leadRole);

        $warnings = app(ReportingLineService::class)->spanOfControlWarnings($this->eventConfig->id);

        expect($warnings)->toHaveCount(1)
            ->and($warnings[0]['role']->id)->toBe($this->leadRole->id)
            ->and($warnings[0]['reports'])->toBe(8)
            ->and($warnings[0]['supervisors'])->toBe(1)
            ->and($warnings[0]['at']->equalTo($overlap->start_time))->toBeTrue();
    });

    test('a second holder lifts the limit, and separate times don\'t add up', function () {
        rolesShift($this->leadRole, 0, 6, [User::factory()->create(), User::factory()->create()]);
        rolesShift($this->setupRole, 0, 2, User::factory()->count(10)->create()->all(), $this->leadRole);
        rolesShift($this->setupRole, 2, 4, User::factory()->count(7)->create()->all(), $this->leadRole);

        expect(app(ReportingLineService::class)->spanOfControlWarnings($this->eventConfig->id))->toBeEmpty();
    });

    test('warns when a supervisor\'s shift ends while too many are still reporting', function () {
        rolesShift($this->leadRole, 0, 4, [User::factory()->create(), User::factory()->create()]);
        $handover = rolesShift($this->leadRole, 0, 2, [User::factory()->create()]);
        rolesShift($this->setupRole, 0, 4, User::factory()->count(16)->create()->all(), $this->leadRole);

        $warnings = app(ReportingLineService::class)->spanOfControlWarnings($this->eventConfig->id);

        expect($warnings)->toHaveCount(1)
            ->and($warnings[0]['supervisors'])->toBe(2)
            ->and($warnings[0]['at']->equalTo($handover->end_time))->toBeTrue();
    });

    test('Manage Schedule shows the warning', function () {
        rolesShift($this->setupRole, 0, 2, User::factory()->count(8)->create()->all(), $this->leadRole);

        $this->actingAs($this->admin);

        Livewire::test(ManageSchedule::class)
            ->assertSee('Too many volunteers for Site Lead')
            ->assertSee('with nobody scheduled in that role');
    });
});

describe('setting reports-to', function () {
    test('Add Shift saves the role volunteers report to', function () {
        $this->actingAs($this->admin);

        Livewire::test(ManageSchedule::class)
            ->call('openShiftModal')
            ->set('shiftRoleId', $this->setupRole->id)
            ->set('shiftReportsToRoleId', $this->leadRole->id)
            ->set('shiftStartTime', appNow()->addHour()->format('Y-m-d\TH:i'))
            ->set('shiftEndTime', appNow()->addHours(3)->format('Y-m-d\TH:i'))
            ->call('saveShift')
            ->assertHasNoErrors();

        $shift = Shift::where('shift_role_id', $this->setupRole->id)->sole();

        expect($shift->reports_to_shift_role_id)->toBe($this->leadRole->id);

        Livewire::test(ManageSchedule::class)
            ->call('openShiftModal', $shift->id)
            ->assertSet('shiftReportsToRoleId', $this->leadRole->id)
            ->set('shiftReportsToRoleId', null)
            ->call('saveShift')
            ->assertHasNoErrors();

        expect($shift->fresh()->reports_to_shift_role_id)->toBeNull();
    });

    test('Create Multiple Shifts gives every shift the reports-to role', function () {
        $this->actingAs($this->admin);

        Livewire::test(ManageSchedule::class)
            ->call('openBulkModal')
            ->set('bulkRoleId', $this->setupRole->id)
            ->set('bulkReportsToRoleId', $this->leadRole->id)
            ->set('bulkStartTime', appNow()->addHour()->format('Y-m-d\TH:i'))
            ->set('bulkEndTime', appNow()->addHours(5)->format('Y-m-d\TH:i'))
            ->set('bulkDurationMinutes', 120)
            ->call('createBulkShifts')
            ->assertHasNoErrors();

        expect(Shift::where('shift_role_id', $this->setupRole->id)->pluck('reports_to_shift_role_id')->all())
            ->toBe([$this->leadRole->id, $this->leadRole->id]);
    });

    test('a shift can\'t report to its own role or to another event\'s role', function () {
        $otherRole = ShiftRole::factory()->create();

        $this->actingAs($this->admin);

        Livewire::test(ManageSchedule::class)
            ->call('openShiftModal')
            ->set('shiftRoleId', $this->setupRole->id)
            ->set('shiftStartTime', appNow()->addHour()->format('Y-m-d\TH:i'))
            ->set('shiftEndTime', appNow()->addHours(3)->format('Y-m-d\TH:i'))
            ->set('shiftReportsToRoleId', $this->setupRole->id)
            ->call('saveShift')
            ->assertHasErrors(['shiftReportsToRoleId' => 'different'])
            ->set('shiftReportsToRoleId', $otherRole->id)
            ->call('saveShift')
            ->assertHasErrors(['shiftReportsToRoleId' => 'exists']);

        expect(Shift::count())->toBe(0);
    });

    test('a role saves and clears its ICS-203 position', function () {
        $this->actingAs($this->admin);

        Livewire::test(ManageSchedule::class)
            ->call('openRoleModal', $this->leadRole->id)
            ->set('roleIcsPosition', IcsPosition::IncidentCommander->value)
            ->call('saveRole')
            ->assertHasNoErrors();

        expect($this->leadRole->fresh()->ics_position)->toBe(IcsPosition::IncidentCommander);

        Livewire::test(ManageSchedule::class)
            ->call('openRoleModal', $this->leadRole->id)
            ->assertSet('roleIcsPosition', 'incident_commander')
            ->set('roleIcsPosition', '')
            ->call('saveRole')
            ->assertHasNoErrors();

        expect($this->leadRole->fresh()->ics_position)->toBeNull();
    });

    test('an unknown ICS-203 position is rejected', function () {
        $this->actingAs($this->admin);

        Livewire::test(ManageSchedule::class)
            ->call('openRoleModal', $this->leadRole->id)
            ->set('roleIcsPosition', 'grand_poobah')
            ->call('saveRole')
            ->assertHasErrors('roleIcsPosition');
    });
});
