<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\ChecklistScope;
use App\Enums\NetPriority;
use App\Livewire\Reports\ActivityLog;
use App\Livewire\Reports\ReportsIndex;
use App\Models\ActivityLogNote;
use App\Models\AuditLog;
use App\Models\Checklist;
use App\Models\ChecklistRun;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\NetLogEntry;
use App\Models\OperatingSession;
use App\Models\OperationalPeriod;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftRole;
use App\Models\Station;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Services\IcsFormBuilder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    DB::table('system_config')->insert([
        'key' => 'setup_completed',
        'value' => 'true',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Permission::firstOrCreate(['name' => 'view-reports']);

    $this->user = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Lee', 'call_sign' => 'W1PAT']);
    $this->user->givePermissionTo('view-reports');

    $this->event = Event::factory()->publicService()->create([
        'name' => 'City Marathon',
        'start_time' => now()->subHours(6),
        'end_time' => now()->addHours(6),
    ]);
    $this->config = EventConfiguration::factory()->publicService()->create([
        'event_id' => $this->event->id,
        'club_name' => 'Anytown ARES',
    ]);

    $this->sam = User::factory()->create(['first_name' => 'Sam', 'last_name' => 'Ray', 'call_sign' => 'K1SAM']);
    $this->aid7 = Station::factory()->create([
        'event_configuration_id' => $this->config->id,
        'name' => 'Aid Station 7',
        'tactical_callsign' => 'Aid 7',
    ]);
});

/**
 * Every field name a payload uses must exist in FEMA's ICS-214, or the
 * browser silently skips it.
 *
 * @param  array{pages: list<array<string, string>>}  $form
 */
function expectFieldsExistInFemaActivityLog(array $form): void
{
    $known = json_decode(file_get_contents(base_path('tests/fixtures/ics-form-fields.json')), true)['ics-214'];

    foreach ($form['pages'] as $page) {
        expect(array_diff(array_keys($page), $known))->toBe([]);
    }
}

/**
 * A net log entry at the test event.
 *
 * @param  array<string, mixed>  $attributes
 */
function activityNetEntry(EventConfiguration $config, array $attributes): NetLogEntry
{
    return NetLogEntry::factory()->create([
        'event_configuration_id' => $config->id,
        'from_callsign' => null,
        'to_callsign' => null,
        'priority' => NetPriority::Routine,
        ...$attributes,
    ]);
}

test('the blank ICS-214 ships with the app', function () {
    expect(file_get_contents(public_path('forms/ics/ics-214.pdf'), length: 5))->toBe('%PDF-');
});

test('a person\'s log has their shifts, time on duty, net traffic, checklists and notes in time order', function () {
    $role = ShiftRole::factory()->create(['event_configuration_id' => $this->config->id, 'name' => 'Aid Station Operator']);
    $shift = Shift::factory()->create([
        'event_configuration_id' => $this->config->id,
        'shift_role_id' => $role->id,
        'start_time' => now()->subHours(5),
        'end_time' => now()->addHour(),
    ]);
    ShiftAssignment::factory()->create([
        'shift_id' => $shift->id,
        'user_id' => $this->sam->id,
        'status' => ShiftAssignment::STATUS_CHECKED_OUT,
        'checked_in_at' => now()->subHours(5),
        'checked_out_at' => now()->subMinutes(10),
    ]);
    OperatingSession::factory()->create([
        'station_id' => $this->aid7->id,
        'operator_user_id' => $this->sam->id,
        'start_time' => now()->subHours(4),
        'end_time' => now()->subMinutes(20),
    ]);
    activityNetEntry($this->config, [
        'logged_at' => now()->subHours(3),
        'from_station' => 'Aid 7',
        'from_callsign' => 'K1SAM',
        'to_station' => 'NCS',
        'message' => 'WATER LOW',
        'priority' => NetPriority::Priority,
    ]);
    activityNetEntry($this->config, [
        'logged_at' => now()->subHours(2),
        'from_station' => 'Aid 3',
        'from_callsign' => 'K1OTH',
        'to_station' => 'NCS',
        'message' => 'NOT SAMS TRAFFIC',
    ]);
    $checklist = Checklist::factory()->create(['event_configuration_id' => $this->config->id, 'name' => 'Station Setup', 'scope' => ChecklistScope::Station]);
    $run = ChecklistRun::factory()->create([
        'checklist_id' => $checklist->id,
        'subject_key' => ChecklistRun::stationKey($this->aid7->id),
        'station_id' => $this->aid7->id,
        'completed_at' => now()->subMinutes(225),
    ]);
    $run->answers()->create(['checklist_item_id' => $checklist->items()->create(['label' => 'Radio on', 'answer_type' => 'checkbox'])->id, 'value' => '1', 'answered_by_user_id' => $this->sam->id, 'answered_at' => now()->subMinutes(225)]);
    ActivityLogNote::factory()->create([
        'event_configuration_id' => $this->config->id,
        'user_id' => $this->sam->id,
        'logged_at' => now()->subHour(),
        'note' => 'Relieved by K1NEW',
    ]);

    $form = $this->actingAs($this->user)->getJson(route('reports.ics-214', ['user' => $this->sam->id]))->assertOk()->json();
    $page = $form['pages'][0];

    expect($page['1 Incident Name_19'])->toBe('City Marathon')
        ->and($page['3 Name'])->toBe('Sam Ray, K1SAM')
        ->and($page['4 ICS Position'])->toBe('Aid Station Operator')
        ->and($page['5 Home Agency and Unit'])->toBe('Anytown ARES')
        ->and($page['8 Prepared by Name'])->toBe('Pat Lee, W1PAT')
        ->and($page['Notable ActivitiesRow1'])->toBe('Checked in: Aid Station Operator shift')
        ->and($page['Notable ActivitiesRow2'])->toBe('On duty at Aid 7')
        ->and($page['Notable ActivitiesRow3'])->toBe('Completed checklist: Station Setup (Aid Station 7)')
        ->and($page['Notable ActivitiesRow4'])->toBe('Aid 7 (K1SAM) to NCS: PRIORITY WATER LOW')
        ->and($page['Notable ActivitiesRow5'])->toBe('Relieved by K1NEW')
        ->and($page['Notable ActivitiesRow6'])->toBe('Off duty at Aid 7')
        ->and($page['Notable ActivitiesRow7'])->toBe('Checked out: Aid Station Operator shift')
        ->and($page)->not->toHaveKey('Notable ActivitiesRow8')
        ->and($page['DateTimeRow1'])->toBe(toLocalTime(now()->subHours(5))->format('Y-m-d H:i'))
        ->and($page)->not->toHaveKey('NameRow1_3')
        ->and($form['pages'])->toHaveCount(1)
        ->and($form['layout'])->toBe([0])
        ->and($form['instructions_from'])->toBe(2);

    expectFieldsExistInFemaActivityLog($form);
});

test('a station\'s log has who was on duty, its net traffic, checklists and notes, and lists its operators', function () {
    OperatingSession::factory()->create([
        'station_id' => $this->aid7->id,
        'operator_user_id' => $this->sam->id,
        'start_time' => now()->subHours(4),
        'end_time' => now()->subHours(2),
    ]);
    activityNetEntry($this->config, [
        'logged_at' => now()->subHours(3),
        'from_station' => 'NCS',
        'to_station' => 'AID 7',
        'message' => 'SEND A RUNNER',
    ]);
    ActivityLogNote::factory()->forStation($this->aid7)->create(['logged_at' => now()->subMinutes(90), 'note' => 'Moved to the north tent']);
    ActivityLogNote::factory()->create(['event_configuration_id' => $this->config->id, 'user_id' => $this->sam->id, 'note' => 'Sam only']);

    $form = app(IcsFormBuilder::class)->ics214($this->config, $this->aid7, $this->user);
    $page = $form['pages'][0];

    expect($page['3 Name'])->toBe('Aid Station 7 / Aid 7')
        ->and($page['NameRow1_3'])->toBe('Sam Ray, K1SAM')
        ->and($page['ICS PositionRow1'])->toBe('Radio operator')
        ->and($page['Home Agency and UnitRow1'])->toBe('Anytown ARES')
        ->and($page['Notable ActivitiesRow1'])->toBe('K1SAM on duty')
        ->and($page['Notable ActivitiesRow2'])->toBe('NCS to AID 7: SEND A RUNNER')
        ->and($page['Notable ActivitiesRow3'])->toBe('K1SAM off duty')
        ->and($page['Notable ActivitiesRow4'])->toBe('Moved to the north tent')
        ->and($page)->not->toHaveKey('Notable ActivitiesRow5');

    expectFieldsExistInFemaActivityLog($form);
});

test('a station with more operators than the form holds ends its list with a count', function () {
    foreach (range(1, 10) as $index) {
        OperatingSession::factory()->create([
            'station_id' => $this->aid7->id,
            'start_time' => now()->subMinutes(200 - $index * 10),
            'end_time' => now()->subMinutes(195 - $index * 10),
        ]);
    }

    $page = app(IcsFormBuilder::class)->ics214($this->config, $this->aid7, $this->user)['pages'][0];

    expect($page)->toHaveKey('NameRow7')
        ->and($page['NameRow8'])->toBe('and 3 more')
        ->and($page['ICS PositionRow8'])->toBe('');
});

test('activity past the first page goes on FEMA\'s continuation page, and long entries wrap', function () {
    foreach (range(1, 40) as $minute) {
        ActivityLogNote::factory()->create([
            'event_configuration_id' => $this->config->id,
            'user_id' => $this->sam->id,
            'logged_at' => now()->subMinutes(300 - $minute),
            'note' => "Note {$minute}",
        ]);
    }
    ActivityLogNote::factory()->create([
        'event_configuration_id' => $this->config->id,
        'user_id' => $this->sam->id,
        'logged_at' => now()->subMinute(),
        'note' => str_repeat('LONG MESSAGE ', 10),
    ]);

    $form = app(IcsFormBuilder::class)->ics214($this->config, $this->sam, $this->user);
    [$first, $second] = $form['pages'];

    expect($form['pages'])->toHaveCount(2)
        ->and($form['layout'])->toBe([0, 1])
        ->and($first['Notable ActivitiesRow24'])->toBe('Note 24')
        ->and($second['1 Incident Name_20'])->toBe('City Marathon')
        ->and($second['8 Prepared by Name_2'])->toBe('Pat Lee, W1PAT')
        ->and($second['Notable ActivitiesRow1_2'])->toBe('Note 25')
        ->and($second['Notable ActivitiesRow16_2'])->toBe('Note 40')
        ->and(mb_strlen($second['Notable ActivitiesRow17_2']))->toBeLessThanOrEqual(72)
        ->and($second['DateTimeRow17_2'])->not->toBe('')
        ->and($second['DateTimeRow18_2'])->toBe('')
        ->and($second['Notable ActivitiesRow18_2'])->not->toBe('');

    expectFieldsExistInFemaActivityLog($form);
});

test('a saved period limits the log to what happened during it and fills the header', function () {
    $period = OperationalPeriod::factory()->create([
        'event_configuration_id' => $this->config->id,
        'name' => 'Day 1 PM',
        'start_time' => now()->subHours(3),
        'end_time' => now()->addHours(3),
    ]);
    ActivityLogNote::factory()->create(['event_configuration_id' => $this->config->id, 'user_id' => $this->sam->id, 'logged_at' => now()->subHours(4), 'note' => 'Before']);
    ActivityLogNote::factory()->create(['event_configuration_id' => $this->config->id, 'user_id' => $this->sam->id, 'logged_at' => now()->subHour(), 'note' => 'During']);

    $page = $this->actingAs($this->user)
        ->getJson(route('reports.ics-214', ['user' => $this->sam->id, 'period' => $period->id]))
        ->assertOk()
        ->json('pages.0');

    expect($page['Notable ActivitiesRow1'])->toBe('During')
        ->and($page)->not->toHaveKey('Notable ActivitiesRow2')
        ->and($page['Date From'])->toBe(toLocalTime($period->start_time)->format('Y-m-d'));
});

test('the ICS-214 needs a person or one of the event\'s stations', function () {
    $otherStation = Station::factory()->create();

    $this->actingAs($this->user)->getJson(route('reports.ics-214'))->assertNotFound();
    $this->actingAs($this->user)->getJson(route('reports.ics-214', ['station' => $otherStation->id]))->assertNotFound();
    $this->actingAs($this->user)->getJson(route('reports.ics-214', ['station' => $this->aid7->id]))->assertOk();
});

test('the ICS-214 and activity log need the view-reports permission', function (string $route) {
    $this->actingAs(User::factory()->create())->get(route($route, ['user' => $this->sam->id]))->assertForbidden();
})->with(['reports.ics-214', 'reports.activity-log']);

test('the reports page links to the activity log', function () {
    Livewire::actingAs($this->user)->test(ReportsIndex::class)
        ->assertSee('ICS-214 Activity Log')
        ->assertSeeHtml('href="'.route('reports.activity-log').'"');
});

test('the activity log lists people with a shift, session or note, and the event\'s stations', function () {
    $shift = Shift::factory()->create(['event_configuration_id' => $this->config->id]);
    ShiftAssignment::factory()->create(['shift_id' => $shift->id, 'user_id' => $this->sam->id]);
    $noShow = User::factory()->create(['call_sign' => 'K1NOSHOW']);
    ShiftAssignment::factory()->create(['shift_id' => $shift->id, 'user_id' => $noShow->id, 'status' => ShiftAssignment::STATUS_NO_SHOW]);
    $operator = User::factory()->create(['call_sign' => 'K1OPR']);
    OperatingSession::factory()->create(['station_id' => $this->aid7->id, 'operator_user_id' => $operator->id]);

    $options = Livewire::actingAs($this->user)->test(ActivityLog::class)->instance()->subjectOptions;

    expect(collect($options['People'])->pluck('id')->all())->toEqualCanonicalizing(["user:{$this->sam->id}", "user:{$operator->id}"])
        ->and($options['Stations'])->toBe([['id' => "station:{$this->aid7->id}", 'name' => 'Aid Station 7 / Aid 7']]);
});

test('adding a note puts it in the log and the audit log, in local time', function () {
    Livewire::actingAs($this->user)->test(ActivityLog::class)
        ->set('subject', "station:{$this->aid7->id}")
        ->assertSeeHtml('data-activity-empty')
        ->set('noteTime', toLocalTime(now()->subMinutes(30))->format('Y-m-d H:i'))
        ->set('noteText', '  Generator refueled  ')
        ->call('addNote')
        ->assertHasNoErrors()
        ->assertSet('noteText', '')
        ->assertSee('Generator refueled')
        ->assertSeeHtml('aria-label="Delete note"');

    $note = ActivityLogNote::sole();

    expect($note->station_id)->toBe($this->aid7->id)
        ->and($note->user_id)->toBeNull()
        ->and($note->note)->toBe('Generator refueled')
        ->and($note->created_by_user_id)->toBe($this->user->id)
        ->and($note->logged_at->format('Y-m-d H:i'))->toBe(now()->subMinutes(30)->utc()->format('Y-m-d H:i'))
        ->and(AuditLog::where('action', 'activity_log_note.created')->exists())->toBeTrue();
});

test('a note needs text and a time', function () {
    OperatingSession::factory()->create(['station_id' => $this->aid7->id, 'operator_user_id' => $this->sam->id]);

    Livewire::actingAs($this->user)->test(ActivityLog::class)
        ->set('subject', "user:{$this->sam->id}")
        ->set('noteTime', '')
        ->call('addNote')
        ->assertHasErrors(['noteTime' => 'required', 'noteText' => 'required']);

    expect(ActivityLogNote::count())->toBe(0);
});

test('a note can be deleted, but not one from another event', function () {
    $note = ActivityLogNote::factory()->forStation($this->aid7)->create(['logged_at' => now()->subMinutes(5), 'note' => 'Wrong station']);
    $elsewhere = ActivityLogNote::factory()->create();

    $component = Livewire::actingAs($this->user)->test(ActivityLog::class)
        ->set('subject', "station:{$this->aid7->id}")
        ->call('deleteNote', $note->id)
        ->assertDontSee('Wrong station');

    expect(ActivityLogNote::find($note->id))->toBeNull()
        ->and(AuditLog::where('action', 'activity_log_note.deleted')->exists())->toBeTrue();

    $component->call('deleteNote', $elsewhere->id)->assertNotFound();
    expect(ActivityLogNote::find($elsewhere->id))->not->toBeNull();
});

test('a station from another event is not shown', function () {
    $otherStation = Station::factory()->create(['name' => 'Elsewhere']);

    Livewire::actingAs($this->user)->test(ActivityLog::class)
        ->set('subject', "station:{$otherStation->id}")
        ->assertDontSee('Elsewhere')
        ->assertDontSeeHtml('data-testid="ics-214"');
});

test('the activity log page gives the PDF button the subject and period', function () {
    $period = OperationalPeriod::factory()->create([
        'event_configuration_id' => $this->config->id,
        'start_time' => now()->subHour(),
        'end_time' => now()->addHour(),
    ]);

    $this->actingAs($this->user)
        ->get(route('reports.activity-log', ['for' => "station:{$this->aid7->id}"]))
        ->assertOk()
        ->assertSee('ICS-214 Activity Log')
        ->assertSee('Operational period')
        ->assertSee(e(route('reports.ics-214', ['station' => $this->aid7->id, 'period' => $period->id])), false)
        ->assertSee('Add a note');
});

test('a wrapped entry moves to the next page rather than splitting across two', function () {
    foreach (range(1, 23) as $minute) {
        ActivityLogNote::factory()->create([
            'event_configuration_id' => $this->config->id,
            'user_id' => $this->sam->id,
            'logged_at' => now()->subMinutes(300 - $minute),
            'note' => "Note {$minute}",
        ]);
    }
    ActivityLogNote::factory()->create([
        'event_configuration_id' => $this->config->id,
        'user_id' => $this->sam->id,
        'logged_at' => now()->subMinute(),
        'note' => str_repeat('LONG MESSAGE ', 10),
    ]);

    [$first, $second] = app(IcsFormBuilder::class)->ics214($this->config, $this->sam, $this->user)['pages'];

    expect($first['Notable ActivitiesRow23'])->toBe('Note 23')
        ->and($first)->not->toHaveKey('Notable ActivitiesRow24')
        ->and($second['DateTimeRow1_2'])->not->toBe('')
        ->and($second['Notable ActivitiesRow1_2'])->toStartWith('LONG MESSAGE')
        ->and($second['DateTimeRow2_2'])->toBe('');
});

test('a linked event\'s activity log uses the site\'s shared schedule', function () {
    $linkedEvent = Event::factory()->publicService()->create([
        'name' => 'City Marathon K1ABC',
        'linked_event_id' => $this->event->id,
        'start_time' => $this->event->start_time,
        'end_time' => $this->event->end_time,
    ]);
    $linkedConfig = EventConfiguration::factory()->publicService()->create(['event_id' => $linkedEvent->id]);
    $role = ShiftRole::factory()->create(['event_configuration_id' => $this->config->id, 'name' => 'Aid Station Operator']);
    $shift = Shift::factory()->create([
        'event_configuration_id' => $this->config->id,
        'shift_role_id' => $role->id,
        'start_time' => now()->subHours(5),
        'end_time' => now()->addHour(),
    ]);
    ShiftAssignment::factory()->create([
        'shift_id' => $shift->id,
        'user_id' => $this->sam->id,
        'status' => ShiftAssignment::STATUS_CHECKED_IN,
        'checked_in_at' => now()->subHours(4),
    ]);

    $page = app(IcsFormBuilder::class)->ics214($linkedConfig->fresh(), $this->sam, $this->user)['pages'][0];

    expect(app(ActivityLogService::class)->people($linkedConfig->fresh())->pluck('id')->all())->toBe([$this->sam->id])
        ->and($page['4 ICS Position'])->toBe('Aid Station Operator')
        ->and($page['Notable ActivitiesRow1'])->toBe('Checked in: Aid Station Operator shift');
});
