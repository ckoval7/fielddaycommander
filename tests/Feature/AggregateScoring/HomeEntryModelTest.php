<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\ClubMemberStatus;
use App\Enums\PowerSource;
use App\Models\Event;
use App\Models\EventType;
use App\Models\User;
use App\Services\AggregateEntryService;
use App\Services\EventContextService;
use Tests\Support\AggregateClub;

beforeEach(function () {
    $this->club = AggregateClub::create();
    $this->service = app(AggregateEntryService::class);
});

test('joining creates a home entry with its own call, class, station and the club name', function () {
    $member = User::factory()->create(['call_sign' => 'K1XYZ']);

    $entry = AggregateClub::join($this->club, $member, ['class' => 'E', 'power_source' => PowerSource::Solar->value, 'max_power_watts' => 5]);
    $config = $entry->eventConfiguration;

    expect($entry->club_event_id)->toBe($this->club->id)
        ->and($entry->linked_event_id)->toBeNull()
        ->and($entry->is_current)->toBeFalse()
        ->and($entry->start_time->equalTo($this->club->start_time))->toBeTrue()
        ->and($config->callsign)->toBe('K1XYZ')
        ->and($config->owner_user_id)->toBe($member->id)
        ->and($config->club_status)->toBe(ClubMemberStatus::Approved)
        ->and($config->club_name)->toBe('Podunk Hollow Radio Club')
        ->and($config->operatingClass->code)->toBe('E')
        ->and($config->uses_solar)->toBeTrue()
        ->and($config->uses_commercial_power)->toBeFalse()
        ->and($config->power_multiplier)->toBe('5')
        ->and($config->stations()->count())->toBe(1)
        ->and($config->stations()->first()->name)->toBe("K1XYZ's Home Station");
});

test('the home station follows a new callsign or class but keeps a name the member chose', function () {
    $entry = AggregateClub::join($this->club, null, ['callsign' => 'K3CPK', 'class' => 'D']);
    $station = $entry->eventConfiguration->stations()->first();

    $values = fn (array $changes): array => [
        'callsign' => 'K3CPK',
        'operating_class_id' => AggregateClub::classId('D'),
        'transmitter_count' => 1,
        'section_id' => $entry->eventConfiguration->section_id,
        'max_power_watts' => 100,
        'power_source' => PowerSource::CommercialMains->value,
        ...$changes,
    ];

    $this->service->updateEntry($entry->fresh('eventConfiguration'), $values(['callsign' => 'N3XYZ', 'operating_class_id' => AggregateClub::classId('B')]));
    expect($station->fresh()->name)->toBe("N3XYZ's Portable Station");

    $station->update(['name' => 'Attic shack']);
    $this->service->updateEntry($entry->fresh('eventConfiguration'), $values(['callsign' => 'K3CPK']));
    expect($station->fresh()->name)->toBe('Attic shack');
});

test('a club that approves members first starts them as pending', function () {
    $club = AggregateClub::create(requiresApproval: true);

    $entry = AggregateClub::join($club);

    expect($entry->eventConfiguration->club_status)->toBe(ClubMemberStatus::Pending)
        ->and($entry->eventConfiguration->countsForClub())->toBeFalse();
});

test('class D always runs on commercial power and class E never does', function () {
    $d = AggregateClub::join($this->club, null, ['callsign' => 'K1DDD', 'class' => 'D', 'power_source' => PowerSource::Battery->value]);
    $e = AggregateClub::join($this->club, null, ['callsign' => 'K1EEE', 'class' => 'E', 'power_source' => PowerSource::CommercialMains->value]);

    expect($d->eventConfiguration->uses_commercial_power)->toBeTrue()
        ->and($d->eventConfiguration->uses_battery)->toBeFalse()
        ->and($e->eventConfiguration->uses_commercial_power)->toBeFalse()
        ->and($e->eventConfiguration->uses_battery)->toBeTrue();
});

test('site calls, their variants and other members calls are taken', function () {
    AggregateClub::join($this->club, null, ['callsign' => 'K1ONE']);
    $taken = $this->service->takenCallsigns($this->club);

    expect($taken)->toContain('W1AW', 'K1ONE')
        ->and(AggregateEntryService::collidesWith('w1aw/3', $taken))->toBeTrue()
        ->and(AggregateEntryService::collidesWith('W1AW-2', $taken))->toBeTrue()
        ->and(AggregateEntryService::collidesWith('K1ONE', $taken))->toBeTrue()
        ->and(AggregateEntryService::collidesWith('K1TWO', $taken))->toBeFalse();
});

test('home entries never become the active, upcoming or listed event', function () {
    $member = User::factory()->create();
    $entry = AggregateClub::join($this->club, $member);

    expect(Event::active()->pluck('id')->all())->toBe([$this->club->id])
        ->and(Event::notEnded()->pluck('id')->all())->toBe([$this->club->id])
        ->and(Event::excludingHomeEntries()->pluck('id')->all())->toBe([$this->club->id])
        ->and(app(EventContextService::class)->getActiveEvent()->id)->toBe($this->club->id)
        ->and($this->club->homeEntries()->pluck('id')->all())->toBe([$entry->id])
        ->and($this->club->siblingEventIds())->toBe([$this->club->id]);
});

test('saving the club event copies its dates and club name to home entries', function () {
    $entry = AggregateClub::join($this->club);

    $this->club->update(['end_time' => $this->club->end_time->copy()->addHour()]);
    $this->club->eventConfiguration->update(['club_name' => 'Podunk Hollow Amateur Radio Club']);
    $this->service->syncFromClub($this->club->fresh());

    $entry->refresh()->load('eventConfiguration');

    expect($entry->end_time->equalTo($this->club->fresh()->end_time))->toBeTrue()
        ->and($entry->eventConfiguration->club_name)->toBe('Podunk Hollow Amateur Radio Club');
});

test('only running Field Day events with a club name take home entries', function () {
    $wfd = EventType::firstOrCreate(['code' => 'WFD'], ['name' => 'Winter Field Day', 'is_active' => true]);

    expect($this->club->acceptsHomeEntries())->toBeTrue();

    $this->club->update(['event_type_id' => $wfd->id]);
    expect($this->club->fresh()->acceptsHomeEntries())->toBeFalse();

    $ended = AggregateClub::create(['end_time' => now()->subHour(), 'start_time' => now()->subDay()]);
    expect($ended->acceptsHomeEntries())->toBeFalse();

    $nameless = AggregateClub::create();
    $nameless->eventConfiguration->update(['club_name' => null]);
    expect($nameless->fresh()->acceptsHomeEntries())->toBeFalse();
});

test('a join token finds its club only while it takes home entries', function () {
    expect($this->service->clubForToken($this->club->aggregate_join_token)?->id)->toBe($this->club->id)
        ->and($this->service->clubForToken('nope'))->toBeNull();

    $old = $this->club->aggregate_join_token;
    $this->service->rotateJoinToken($this->club);

    expect($this->service->clubForToken($old))->toBeNull();

    $this->service->configure($this->club->fresh(), false, false);
    expect($this->service->clubForToken($this->club->fresh()->aggregate_join_token))->toBeNull();
});
