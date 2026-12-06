<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\IcsPosition;
use App\Livewire\Reports\ReportsIndex;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\OperationalPeriod;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftRole;
use App\Models\User;
use App\Services\IcsFormBuilder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    DB::table('system_config')->insert(['key' => 'setup_completed', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    Permission::firstOrCreate(['name' => 'view-reports']);

    $this->user = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Lee', 'call_sign' => 'W1PAT']);
    $this->user->givePermissionTo('view-reports');

    $this->event = Event::factory()->publicService()->create([
        'name' => 'City Marathon',
        'start_time' => now()->subHours(2),
        'end_time' => now()->addHours(6),
    ]);
    $this->config = EventConfiguration::factory()->publicService()->create(['event_id' => $this->event->id]);
});

/**
 * A role at the event with one shift over the given hours, staffed by the given people.
 *
 * @param  list<User>  $people
 */
function staffRole(EventConfiguration $config, string $name, ?IcsPosition $position, array $people, int $fromHour = -1, int $toHour = 3, array $role = []): ShiftRole
{
    $shiftRole = ShiftRole::factory()->create(['event_configuration_id' => $config->id, 'name' => $name, 'ics_position' => $position, 'tactical_callsign' => null, ...$role]);
    $shift = Shift::factory()->create([
        'event_configuration_id' => $config->id,
        'shift_role_id' => $shiftRole->id,
        'start_time' => now()->addHours($fromHour),
        'end_time' => now()->addHours($toHour),
        'capacity' => max(1, count($people)),
    ]);

    foreach ($people as $person) {
        ShiftAssignment::factory()->create(['shift_id' => $shift->id, 'user_id' => $person->id]);
    }

    return $shiftRole;
}

function person(string $first, string $last, string $call): User
{
    return User::factory()->create(['first_name' => $first, 'last_name' => $last, 'call_sign' => $call]);
}

/**
 * @param  array{pages: list<array<string, string>>}  $form
 */
function expectIcs203Fields(array $form): void
{
    $known = json_decode(file_get_contents(base_path('tests/fixtures/ics-form-fields.json')), true)['ics-203'];

    foreach ($form['pages'] as $page) {
        expect(array_diff(array_keys($page), $known))->toBe([]);
    }
}

test('the ICS-203 puts people in the box their role names and other roles under representatives', function () {
    staffRole($this->config, 'Event Lead', IcsPosition::IncidentCommander, [person('Dana', 'Ward', 'K1DW')]);
    staffRole($this->config, 'Comms Lead', IcsPosition::CommunicationsUnit, [person('Sam', 'Young', 'K1SAM'), person('Ann', 'Abbott', 'W1ANN')]);
    staffRole($this->config, 'Net Control', IcsPosition::OperationsChief, [person('Lou', 'Park', 'N1LOU')]);
    staffRole($this->config, 'Aid Station', IcsPosition::DivisionGroup, [person('Kim', 'Ono', 'KB1KIM')], role: ['tactical_callsign' => 'Aid 7']);
    staffRole($this->config, 'Operator', null, [person('Max', 'Ruiz', 'W1MAX')]);

    $form = $this->actingAs($this->user)->getJson(route('reports.ics-203'))->assertOk()->json();
    $page = $form['pages'][0];

    expect($form['template'])->toEndWith('/forms/ics/ics-203.pdf')
        ->and($form['filename'])->toBe('ics-203-city-marathon.pdf')
        ->and($form['pages'])->toHaveCount(1)
        ->and($page['1 Incident Name'])->toBe('City Marathon')
        ->and($page['9 Prepared by Name'])->toBe('Pat Lee, W1PAT')
        ->and($page['PositionTitle_6'])->toBe('Communications')
        ->and($page['ICUCs'])->toBe('Dana Ward, K1DW')
        ->and($page['Service Branch Communications Unit'])->toBe('Ann Abbott, W1ANN; Sam Young, K1SAM')
        ->and($page['Operations Section Chief 1'])->toBe('Lou Park, N1LOU')
        ->and($page)->not->toHaveKey('Operations Section Chief 2')
        ->and($page['Division/Group Identifier 1'])->toBe('Aid Station / Aid 7')
        ->and($page['DivisionGroup Name 1'])->toBe('Kim Ono, KB1KIM')
        ->and($page['AgencyOrganizationRow1'])->toBe('Operator')
        ->and($page['NameRow1'])->toBe('Max Ruiz, W1MAX')
        ->and($page)->not->toHaveKey('AgencyOrganizationRow2');

    expectIcs203Fields($form);
});

test('people past a position\'s boxes share its last box', function () {
    staffRole($this->config, 'Event Lead', IcsPosition::IncidentCommander, [
        person('Dee', 'Davis', 'K1D'), person('Al', 'Adams', 'K1A'), person('Cy', 'Clark', 'K1C'), person('Bo', 'Baker', 'K1B'),
    ]);

    $page = app(IcsFormBuilder::class)->ics203($this->config->fresh(), $this->user)['pages'][0];

    // Same shift, so by last name.
    expect($page['ICUCs'])->toBe('Al Adams, K1A')
        ->and($page['3 Incident Commanders and Command StaffRow2'])->toBe('Bo Baker, K1B')
        ->and($page['3 Incident Commanders and Command StaffRow3'])->toBe('Cy Clark, K1C; Dee Davis, K1D');
});

test('representatives past six rows continue on another copy of the form', function () {
    $people = collect(range(1, 8))->map(fn (int $n) => person("Op{$n}", 'Smith', "K1O{$n}"))->all();
    staffRole($this->config, 'Operator', null, $people);
    staffRole($this->config, 'Event Lead', IcsPosition::IncidentCommander, [person('Dana', 'Ward', 'K1DW')]);

    $form = app(IcsFormBuilder::class)->ics203($this->config->fresh(), $this->user);
    [$first, $second] = $form['pages'];

    expect($form['pages'])->toHaveCount(2)
        ->and($first['NameRow6'])->toBe('Op6 Smith, K1O6')
        ->and($second['NameRow1'])->toBe('Op7 Smith, K1O7')
        ->and($second['NameRow2'])->toBe('Op8 Smith, K1O8')
        ->and($second['1 Incident Name'])->toBe('City Marathon')
        ->and($second)->not->toHaveKey('ICUCs');

    expectIcs203Fields($form);
});

test('the first technical specialist row names the specialty after the person', function () {
    staffRole($this->config, 'Packet', IcsPosition::TechnicalSpecialist, [person('Ted', 'Lane', 'K1TED'), person('Uma', 'Ray', 'K1UMA')]);

    $page = app(IcsFormBuilder::class)->ics203($this->config->fresh(), $this->user)['pages'][0];

    expect($page['Planning Section Technical Specialists'])->toBe('Ted Lane, K1TED (Packet)')
        ->and($page['Technical SpecialistsRow1'])->toBe('Packet')
        ->and($page['5 Planning SectionRow8'])->toBe('Uma Ray, K1UMA');
});

test('an operational period limits the ICS-203 to shifts that overlap it and skips no-shows', function () {
    $period = OperationalPeriod::factory()->create([
        'event_configuration_id' => $this->config->id,
        'start_time' => now()->addHours(4),
        'end_time' => now()->addHours(6),
    ]);
    staffRole($this->config, 'Morning Lead', IcsPosition::IncidentCommander, [person('Early', 'Bird', 'K1EB')], -1, 3);
    $late = staffRole($this->config, 'Evening Lead', IcsPosition::IncidentCommander, [person('Night', 'Owl', 'K1NO')], 3, 6);
    $gone = person('Gone', 'Away', 'K1GA');
    ShiftAssignment::factory()->noShow()->create(['shift_id' => $late->shifts()->first()->id, 'user_id' => $gone->id]);

    $form = $this->actingAs($this->user)->getJson(route('reports.ics-203', ['period' => $period->id]))->assertOk()->json();

    expect($form['pages'][0]['ICUCs'])->toBe('Night Owl, K1NO')
        ->and($form['pages'][0])->not->toHaveKey('3 Incident Commanders and Command StaffRow2')
        ->and($form['pages'][0]['Time From'])->toBe(toLocalTime($period->start_time)->format('H:i'));
});

test('a linked event\'s ICS-203 lists the site\'s shared schedule', function () {
    $linkedEvent = Event::factory()->publicService()->create([
        'name' => 'City Marathon K1ABC',
        'linked_event_id' => $this->event->id,
        'start_time' => $this->event->start_time,
        'end_time' => $this->event->end_time,
    ]);
    $linkedConfig = EventConfiguration::factory()->publicService()->create(['event_id' => $linkedEvent->id]);
    staffRole($this->config, 'Event Lead', IcsPosition::IncidentCommander, [person('Dana', 'Ward', 'K1DW')]);

    $page = app(IcsFormBuilder::class)->ics203($linkedConfig->fresh(), $this->user)['pages'][0];

    expect($page['ICUCs'])->toBe('Dana Ward, K1DW');
});

test('Reports offers the ICS-203 and warns when a role has too many people reporting to it', function () {
    $lead = staffRole($this->config, 'Net Control', null, [person('Lou', 'Park', 'N1LOU')]);
    $operators = ShiftRole::factory()->create(['event_configuration_id' => $this->config->id, 'name' => 'Operator']);
    $shift = Shift::factory()->create([
        'event_configuration_id' => $this->config->id,
        'shift_role_id' => $operators->id,
        'reports_to_shift_role_id' => $lead->id,
        'start_time' => now()->subHour(),
        'end_time' => now()->addHours(2),
        'capacity' => 8,
    ]);
    User::factory()->count(8)->create()->each(fn (User $user) => ShiftAssignment::factory()->create(['shift_id' => $shift->id, 'user_id' => $user->id]));

    $this->actingAs($this->user);

    Livewire::test(ReportsIndex::class)
        ->assertSeeHtml('data-testid="ics-203"')
        ->assertSee('Too many volunteers for Net Control')
        ->assertSee('8 people report to Net Control');
});
