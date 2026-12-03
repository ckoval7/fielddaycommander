<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Schedule\ManageSchedule;
use App\Livewire\Schedule\MyShifts;
use App\Livewire\Schedule\ScheduleTimeline;
use App\Livewire\Schedule\ShiftDashboard;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\OperatingSession;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftRole;
use App\Models\Station;
use App\Models\User;
use App\Services\EventContextService;
use App\Services\LoggingWarningService;
use App\Services\ParticipantCountService;
use App\Services\Reminders\ShiftReminderSource;
use Database\Seeders\EventTypeSeeder;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/**
 * A primary Winter Field Day event and a second call linked to it, running
 * over the same weekend. The schedule lives on the primary.
 */
beforeEach(function () {
    Cache::flush();
    $this->seed(EventTypeSeeder::class);
    $wfd = EventType::where('code', 'WFD')->firstOrFail();
    $window = ['event_type_id' => $wfd->id, 'start_time' => appNow()->subHours(2), 'end_time' => appNow()->addHours(22)];

    $this->primary = Event::factory()->create(['name' => 'Club WFD'] + $window);
    $this->linked = Event::factory()->create(['name' => 'Second Call WFD', 'linked_event_id' => $this->primary->id] + $window);

    $this->primaryConfig = EventConfiguration::factory()->create(['event_id' => $this->primary->id, 'callsign' => 'W1AW']);
    $this->linkedConfig = EventConfiguration::factory()->create(['event_id' => $this->linked->id, 'callsign' => 'K1ABC']);

    $this->role = ShiftRole::factory()->create(['event_configuration_id' => $this->primaryConfig->id, 'name' => 'Safety Officer']);
    $this->shift = Shift::factory()->open()->withCapacity(3)->create([
        'event_configuration_id' => $this->primaryConfig->id,
        'shift_role_id' => $this->role->id,
        'start_time' => appNow()->addHours(2),
        'end_time' => appNow()->addHours(4),
    ]);

    Permission::firstOrCreate(['name' => 'sign-up-shifts']);
    Permission::firstOrCreate(['name' => 'manage-shifts']);

    $this->user = User::factory()->create(['call_sign' => 'N0VOL']);
    $this->user->givePermissionTo(['sign-up-shifts', 'manage-shifts']);
});

/**
 * Sign in and browse the linked event.
 */
function viewLinkedEvent(object $test): void
{
    $test->actingAs($test->user);
    app(EventContextService::class)->setViewingEvent($test->linked->id);
}

test('a shift created from the linked event lands on the primary and shows from both', function () {
    viewLinkedEvent($this);

    Livewire::test(ManageSchedule::class)
        ->assertSet('scheduleConfig.id', $this->primaryConfig->id)
        ->call('openShiftModal')
        ->set('shiftRoleId', $this->role->id)
        ->set('shiftStartTime', appNow()->addHours(5)->format('Y-m-d\TH:i'))
        ->set('shiftEndTime', appNow()->addHours(7)->format('Y-m-d\TH:i'))
        ->set('shiftCapacity', 2)
        ->call('saveShift')
        ->assertHasNoErrors();

    expect(Shift::where('event_configuration_id', $this->primaryConfig->id)->count())->toBe(2)
        ->and(Shift::where('event_configuration_id', $this->linkedConfig->id)->count())->toBe(0);

    $fromLinked = Livewire::test(ScheduleTimeline::class)->get('filteredShifts');

    app(EventContextService::class)->clearViewingEvent();
    $fromPrimary = Livewire::test(ScheduleTimeline::class)->get('filteredShifts');

    expect($fromLinked->pluck('id')->all())->toBe($fromPrimary->pluck('id')->all())
        ->and($fromLinked)->toHaveCount(2);
});

test('the shift dashboard from the linked event covers the primary schedule', function () {
    viewLinkedEvent($this);

    $coverage = Livewire::test(ShiftDashboard::class)
        ->assertSet('scheduleConfig.id', $this->primaryConfig->id)
        ->get('coverage');

    expect($coverage)->not->toBeNull();
});

test('signing up, My Shifts and check-in from the linked event use the primary shifts', function () {
    viewLinkedEvent($this);

    Livewire::test(ScheduleTimeline::class)->call('signUp', $this->shift->id);

    $assignment = ShiftAssignment::where('shift_id', $this->shift->id)->where('user_id', $this->user->id)->sole();

    $myShifts = Livewire::test(MyShifts::class);
    expect($myShifts->get('upcomingShifts')->pluck('id')->all())->toBe([$assignment->id]);

    $this->shift->update(['start_time' => appNow()->subMinutes(5)]);
    $myShifts->call('checkIn', $assignment->id);

    expect($assignment->fresh()->status)->toBe(ShiftAssignment::STATUS_CHECKED_IN);
});

test('participant counts for both events include the shared volunteers', function () {
    $volunteers = User::factory()->count(2)->create();
    foreach ($volunteers as $volunteer) {
        ShiftAssignment::factory()->create(['shift_id' => $this->shift->id, 'user_id' => $volunteer->id]);
    }

    $counts = app(ParticipantCountService::class)->forConfigurations([$this->primaryConfig->id, $this->linkedConfig->id]);

    expect($counts)->toBe([$this->primaryConfig->id => 2, $this->linkedConfig->id => 2])
        ->and(app(ParticipantCountService::class)->forConfiguration($this->linkedConfig))->toBe(2);
});

test('participant callsigns include the sibling call, its operators and the shared volunteers', function () {
    $volunteer = User::factory()->create(['call_sign' => 'KD2VOL']);
    ShiftAssignment::factory()->create(['shift_id' => $this->shift->id, 'user_id' => $volunteer->id]);

    $primaryOperator = User::factory()->create(['call_sign' => 'W2OPR']);
    OperatingSession::factory()->create([
        'station_id' => Station::factory()->create(['event_configuration_id' => $this->primaryConfig->id])->id,
        'operator_user_id' => $primaryOperator->id,
    ]);

    $service = app(LoggingWarningService::class);

    expect($service->participantCallsigns($this->linkedConfig->id))->toContain('K1ABC', 'W1AW', 'KD2VOL', 'W2OPR')
        ->and($service->participantCallsigns($this->primaryConfig->id))->toContain('K1ABC', 'W1AW', 'KD2VOL', 'W2OPR')
        ->and($service->participantWarning('W1AW/P', $this->linkedConfig->id))->not->toBeNull();
});

test('default shift roles are not seeded for a linked event', function () {
    $this->role->delete();
    viewLinkedEvent($this);

    Livewire::test(ManageSchedule::class);
    Livewire::test(ScheduleTimeline::class);

    expect(ShiftRole::where('event_configuration_id', $this->primaryConfig->id)->count())->toBe(0)
        ->and(ShiftRole::where('event_configuration_id', $this->linkedConfig->id)->count())->toBe(0);
});

test('shift reminders come from the primary schedule once', function () {
    expect((new ShiftReminderSource)->getUpcomingRemindables())->toHaveCount(0);

    $this->shift->update(['start_time' => appNow()->addMinutes(30)]);

    expect((new ShiftReminderSource)->getUpcomingRemindables()->pluck('id')->all())->toBe([$this->shift->id]);
});

test('an unlinked event keeps its own schedule, counts and callsigns', function () {
    $solo = Event::factory()->create(['start_time' => appNow()->subDays(10), 'end_time' => appNow()->subDays(9)]);
    $soloConfig = EventConfiguration::factory()->create(['event_id' => $solo->id, 'callsign' => 'N5SOL']);
    $soloShift = Shift::factory()->forEventConfiguration($soloConfig)->create();
    ShiftAssignment::factory()->create(['shift_id' => $soloShift->id]);
    ShiftAssignment::factory()->create(['shift_id' => $this->shift->id]);

    $this->actingAs($this->user);
    app(EventContextService::class)->setViewingEvent($solo->id);

    Livewire::test(ManageSchedule::class)->assertSet('scheduleConfig.id', $soloConfig->id);

    expect(app(ParticipantCountService::class)->forConfiguration($soloConfig))->toBe(1)
        ->and(app(LoggingWarningService::class)->participantCallsigns($soloConfig->id))->not->toContain('W1AW', 'K1ABC');
});

test('default shift roles are still seeded for an unlinked event', function () {
    $solo = Event::factory()->create(['start_time' => appNow()->subDays(10), 'end_time' => appNow()->subDays(9)]);
    $soloConfig = EventConfiguration::factory()->create(['event_id' => $solo->id]);

    $this->actingAs($this->user);
    app(EventContextService::class)->setViewingEvent($solo->id);

    Livewire::test(ManageSchedule::class);

    expect(ShiftRole::where('event_configuration_id', $soloConfig->id)->count())->toBeGreaterThan(0);
});
