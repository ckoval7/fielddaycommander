<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\ClubMemberStatus;
use App\Livewire\Aggregate\HomeEntryPage;
use App\Livewire\Aggregate\HomeMembers;
use App\Livewire\Components\EventContextSelector;
use App\Models\Contact;
use App\Models\OperatingSession;
use App\Models\Section;
use App\Models\Station;
use App\Models\User;
use App\Services\AggregateEntryService;
use App\Services\CabrilloExporter;
use App\Services\ClubAggregateService;
use App\Services\EventContextService;
use App\Services\LoggingWarningService;
use App\Services\ParticipantCountService;
use App\Services\SubmissionReportService;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\AggregateClub;
use Tests\Support\RepeatedQueries;

beforeEach(function () {
    foreach (['log-contacts', 'edit-events', 'enroll-relays', 'view-events'] as $permission) {
        Permission::firstOrCreate(['name' => $permission]);
    }
    Role::firstOrCreate(['name' => 'Operator', 'guard_name' => 'web'])->givePermissionTo(['log-contacts', 'enroll-relays']);

    $this->club = AggregateClub::create();
    $this->member = User::factory()->create(['call_sign' => 'K1XYZ']);
    $this->member->assignRole('Operator');
    $this->entry = AggregateClub::join($this->club, $this->member);

    $this->stranger = User::factory()->create(['call_sign' => 'N1OTH']);
    $this->stranger->assignRole('Operator');

    $this->manager = User::factory()->create();
    $this->manager->givePermissionTo(['edit-events', 'view-events']);
});

test('my field day shows the member their entry and the exact club name', function () {
    $this->actingAs($this->member)
        ->get(route('home-entry.show'))
        ->assertOk()
        ->assertSee('K1XYZ')
        ->assertSee('value="Podunk Hollow Radio Club"', false)
        ->assertSee(route('home-entry.cabrillo', $this->entry));
});

test('my field day loads each row once', function () {
    $station = Station::factory()->create(['event_configuration_id' => $this->entry->eventConfiguration->id]);
    $session = OperatingSession::factory()->create(['station_id' => $station->id, 'operator_user_id' => $this->member->id]);
    Contact::factory()->count(3)->create([
        'event_configuration_id' => $this->entry->eventConfiguration->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $this->member->id,
    ]);

    $this->actingAs($this->member);

    // The header, the event switcher and its list of calls at the site each
    // eager-load configurations for a different list of events, and the
    // entry and the club event each load their (shared) event type.
    $repeats = RepeatedQueries::during(fn () => $this->get(route('home-entry.show'))->assertOk(), [
        'select * from "event_configurations" where "event_configurations"."event_id" in' => 3,
        'select * from "event_types" where "event_types"."id" in' => 2,
    ]);

    expect($repeats)->toBe([]);
});

test('someone else cannot open a member entry', function () {
    $this->actingAs($this->stranger)
        ->get(route('home-entry.show', $this->entry))
        ->assertForbidden();

    $this->actingAs($this->stranger)
        ->get(route('home-entry.cabrillo', $this->entry))
        ->assertForbidden();
});

test('the member downloads their own cabrillo with the club name', function () {
    $response = $this->actingAs($this->member)->get(route('home-entry.cabrillo', $this->entry));

    $response->assertOk();
    expect($response->streamedContent())
        ->toContain('CALLSIGN: K1XYZ')
        ->toContain('CLUB: Podunk Hollow Radio Club');
});

test('the club event itself is not a home entry download', function () {
    $this->actingAs($this->manager)
        ->get(route('home-entry.cabrillo', $this->club))
        ->assertNotFound();
});

test('a member lands on their own entry and can switch to the club site', function () {
    $this->actingAs($this->member);
    $context = app(EventContextService::class);

    expect($context->getContextEvent()->id)->toBe($this->entry->id)
        ->and($context->isViewingPastEvent())->toBeFalse();

    Livewire::test(EventContextSelector::class)
        ->assertSee('K1XYZ')
        ->assertSee('W1AW')
        ->call('switchEvent', $this->club->id);

    $context->clearCache();
    expect($context->getContextEvent()->id)->toBe($this->club->id)
        ->and($context->isViewingPastEvent())->toBeFalse();
});

test('nobody else can make a member entry their context', function () {
    $this->actingAs($this->stranger);
    $context = app(EventContextService::class);

    expect($context->getContextEvent()->id)->toBe($this->club->id);

    session(['viewing_event_id' => $this->entry->id]);
    $context->clearCache();
    expect($context->getContextEvent()->id)->toBe($this->club->id);

    Livewire::test(EventContextSelector::class)->call('switchEvent', $this->entry->id);
    expect(session('viewing_event_id'))->toBe($this->entry->id);
    $context->clearCache();
    expect($context->getContextEvent()->id)->toBe($this->club->id);
});

test('opening logging from my field day works the home entry', function () {
    Livewire::actingAs($this->member)
        ->test(HomeEntryPage::class)
        ->call('open', 'logging')
        ->assertRedirect(route('logging.station-select'));

    expect(session('viewing_event_id'))->toBe($this->entry->id);
});

test('the member changes their section and power', function () {
    $section = Section::create(['code' => 'EMA', 'name' => 'Eastern Massachusetts', 'region' => 'W1', 'is_active' => true]);

    Livewire::actingAs($this->member)
        ->test(HomeEntryPage::class)
        ->call('startEditing')
        ->set('sectionId', $section->id)
        ->set('power', 'qrp')
        ->call('save')
        ->assertHasNoErrors();

    $config = $this->entry->eventConfiguration->fresh();
    expect($config->section_id)->toBe($section->id)
        ->and($config->max_power_watts)->toBe(5);
});

test('two members at home can work each other without a warning', function () {
    $other = AggregateClub::join($this->club, null, ['callsign' => 'K1TWO']);
    $warnings = app(LoggingWarningService::class);

    expect($warnings->participantWarning('K1TWO', $this->entry->eventConfiguration->id))->toBeNull()
        ->and($warnings->participantWarning('K1XYZ', $other->eventConfiguration->id))->toBeNull()
        ->and($warnings->participantWarning('W1AW', $this->entry->eventConfiguration->id))->toBeNull();
});

test('a member who also operated at the club site is warned off the club call', function () {
    $siteStation = Station::factory()->create(['event_configuration_id' => $this->club->eventConfiguration->id]);
    OperatingSession::factory()->create(['station_id' => $siteStation->id, 'operator_user_id' => $this->member->id]);

    $warning = app(LoggingWarningService::class)->participantWarning('W1AW', $this->entry->eventConfiguration->id);

    expect($warning)->toContain('rule 6.1');
});

test('managers approve members and only approved entries count in the club total', function () {
    $club = AggregateClub::create(requiresApproval: true);
    $pending = AggregateClub::join($club, null, ['callsign' => 'K1PEN']);
    $approved = AggregateClub::join($club, null, ['callsign' => 'K1APP']);
    $session = OperatingSession::factory()->create(['station_id' => $approved->eventConfiguration->stations()->first()->id]);
    Contact::factory()->create(['event_configuration_id' => $approved->eventConfiguration->id, 'operating_session_id' => $session->id, 'points' => 2, 'is_duplicate' => false]);

    Livewire::actingAs($this->manager)
        ->test(HomeMembers::class, ['event' => $club])
        ->assertSee('K1PEN')
        ->call('setStatus', $approved->id, 'approved');

    ClubAggregateService::forget($club->id);
    $aggregate = app(ClubAggregateService::class)->forClub($club);
    $calls = array_column($aggregate['rows'], 'callsign');

    expect($approved->eventConfiguration->fresh()->club_status)->toBe(ClubMemberStatus::Approved)
        ->and($calls)->toContain('W1AW', 'K1APP')
        ->and($calls)->not->toContain('K1PEN')
        ->and($aggregate['home_count'])->toBe(1)
        ->and($aggregate['total'])->toBe(array_sum(array_column($aggregate['rows'], 'score')));
});

test('the members page is for event managers only', function () {
    $this->actingAs($this->member)
        ->get(route('events.home-members', $this->club))
        ->assertForbidden();

    $this->actingAs($this->manager)
        ->get(route('events.home-members', $this->club))
        ->assertOk()
        ->assertSee(route('home-entry.join', $this->club->aggregate_join_token), false);
});

test('the club aggregate shows apart from the site score on the public page', function () {
    $this->get(route('public.landing'))
        ->assertOk()
        ->assertSee('Club aggregate')
        ->assertSee('K1XYZ')
        ->assertDontSee('approved member');
});

test('a one-person home entry exports as single-op and counts its participants', function () {
    $cabrillo = app(CabrilloExporter::class)->export($this->entry->eventConfiguration);
    $clubCabrillo = app(CabrilloExporter::class)->export($this->club->eventConfiguration);

    expect($cabrillo)->toContain('CATEGORY-OPERATOR: SINGLE-OP')
        ->and($clubCabrillo)->toContain('CATEGORY-OPERATOR: MULTI-OP')
        ->and(app(ParticipantCountService::class)->forConfiguration($this->entry->eventConfiguration))->toBe(1);

    $this->entry->eventConfiguration->update(['participant_count_override' => 3]);

    expect(app(CabrilloExporter::class)->export($this->entry->eventConfiguration->fresh()))->toContain('CATEGORY-OPERATOR: MULTI-OP')
        ->and(app(ParticipantCountService::class)->forConfiguration($this->entry->eventConfiguration))->toBe(3);
});

test('a signed-in operator is invited to join from the dashboard until they do', function () {
    $this->actingAs($this->stranger)
        ->get('/')
        ->assertOk()
        ->assertSee('data-home-entry-invite="'.$this->club->id.'"', false)
        ->assertSee(route('home-entry.join', $this->club->aggregate_join_token), false);

    AggregateClub::join($this->club, $this->stranger, ['callsign' => 'N1OTH']);

    $this->actingAs($this->stranger)
        ->get(route('home-entry.show'))
        ->assertOk()
        ->assertDontSee('data-home-entry-invite', false);
});

test('a member with last year\'s entry is invited to this year\'s club event', function () {
    $this->entry->update(['start_time' => now()->subYear(), 'end_time' => now()->subYear()->addDay()]);
    $this->club->update(['start_time' => now()->subYear(), 'end_time' => now()->subYear()->addDay()]);
    $thisYear = AggregateClub::create(['name' => 'Field Day 2028']);

    $this->actingAs($this->member)
        ->get(route('home-entry.show'))
        ->assertOk()
        ->assertSee('K1XYZ')
        ->assertSee('data-home-entry-invite="'.$thisYear->id.'"', false)
        ->assertDontSee('data-home-entry-invite="'.$this->club->id.'"', false);
});

test('nobody is invited to a club event that is not taking home entries', function () {
    app(AggregateEntryService::class)->configure($this->club, false, false);

    expect(app(AggregateEntryService::class)->joinableClubsFor($this->stranger))->toBeEmpty();
});

test('my field day shows the score without building the submission sheet', function () {
    $this->mock(SubmissionReportService::class)->shouldNotReceive('getData');
    $configuration = $this->entry->eventConfiguration;

    $summary = Livewire::actingAs($this->member)
        ->test(HomeEntryPage::class, ['event' => $this->entry])
        ->instance()
        ->summary;

    expect($summary)->toBe([
        'final_score' => $configuration->calculateFinalScore(),
        'power_multiplier' => (int) $configuration->calculatePowerMultiplier(),
        'entry_class' => $configuration->transmitter_count.$configuration->operatingClass->code,
        'section' => $configuration->section->code,
        'participant_count' => app(ParticipantCountService::class)->forConfiguration($configuration),
    ]);
});

test('my field day follows the event picked in the sidebar', function () {
    $this->entry->update(['start_time' => now()->subDays(3), 'end_time' => now()->subDays(2)]);
    $this->club->update(['start_time' => now()->subDays(3), 'end_time' => now()->subDays(2)]);
    $next = AggregateClub::create(['name' => 'Winter Field Day 2027', 'start_time' => now()->addDays(60), 'end_time' => now()->addDays(61)]);

    $this->actingAs($this->member);

    // Nothing picked: the just-ended entry.
    $this->get(route('home-entry.show'))->assertSee(route('home-entry.cabrillo', $this->entry));

    // Picking the next club event, not yet joined, offers to join it rather
    // than showing last event's entry.
    session(['viewing_event_id' => $next->id]);
    app(EventContextService::class)->clearCache();
    $this->get(route('home-entry.show'))
        ->assertOk()
        ->assertDontSee(route('home-entry.cabrillo', $this->entry))
        ->assertSee('Join from home');

    // Once joined, the picked event's entry.
    $nextEntry = AggregateClub::join($next, $this->member);
    app(EventContextService::class)->clearCache();
    $this->get(route('home-entry.show'))
        ->assertSee(route('home-entry.cabrillo', $nextEntry))
        ->assertDontSee(route('home-entry.cabrillo', $this->entry));
});
