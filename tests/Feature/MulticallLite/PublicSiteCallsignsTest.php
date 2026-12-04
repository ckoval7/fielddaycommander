<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Components\SiteCallsignStats;
use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Setting;
use App\Services\PublicSnapshotService;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    Setting::set('setup_completed', 'true');

    $window = ['start_time' => now()->subHours(2), 'end_time' => now()->addHours(20)];

    $this->primary = Event::factory()->create(['name' => 'Site Primary'] + $window);
    $this->primaryConfig = EventConfiguration::factory()->create(['event_id' => $this->primary->id, 'callsign' => 'W1AW']);

    $this->linked = Event::factory()->create(['name' => 'Site Second Call', 'linked_event_id' => $this->primary->id] + $window);
    $this->linkedConfig = EventConfiguration::factory()->create(['event_id' => $this->linked->id, 'callsign' => 'K1ABC']);
});

test('the public page lists every callsign at the site', function () {
    $this->get('/public')
        ->assertOk()
        ->assertSee('Callsigns at this site')
        ->assertSeeLivewire(SiteCallsignStats::class);
});

test('the public page shows no callsign list for an unlinked event', function () {
    $this->linked->update(['linked_event_id' => null]);

    $this->get('/public')
        ->assertOk()
        ->assertDontSeeLivewire(SiteCallsignStats::class);
});

test('each callsign shows its own QSOs and score', function () {
    Contact::factory()->count(3)->create(['event_configuration_id' => $this->primaryConfig->id, 'is_duplicate' => false]);
    Contact::factory()->create(['event_configuration_id' => $this->linkedConfig->id, 'is_duplicate' => false]);
    Contact::factory()->create(['event_configuration_id' => $this->linkedConfig->id, 'is_duplicate' => true]);

    $rows = collect(Livewire::test(SiteCallsignStats::class, ['eventId' => $this->linked->id])->instance()->callsigns())
        ->keyBy('callsign');

    expect($rows->keys()->all())->toBe(['W1AW', 'K1ABC'])
        ->and($rows['W1AW']['qsos'])->toBe(3)
        ->and($rows['K1ABC']['qsos'])->toBe(1)
        ->and($rows['W1AW']['score'])->toBe($this->primaryConfig->calculateFinalScore());
});

test('a third linked callsign is listed too', function () {
    $third = Event::factory()->create(['linked_event_id' => $this->primary->id, 'start_time' => $this->primary->start_time, 'end_time' => $this->primary->end_time]);
    EventConfiguration::factory()->create(['event_id' => $third->id, 'callsign' => 'N1XYZ']);

    Livewire::test(SiteCallsignStats::class, ['eventId' => $this->primary->id])
        ->assertSee('W1AW')
        ->assertSee('K1ABC')
        ->assertSee('N1XYZ');
});

test('the QSO counts for every callsign come from one query', function () {
    $component = Livewire::test(SiteCallsignStats::class, ['eventId' => $this->primary->id]);

    DB::enableQueryLog();
    $component->instance()->callsigns();
    $contactQueries = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains($query['query'], 'count(*) as qsos'));

    expect($contactQueries)->toHaveCount(1);
});

test('the event id can\'t be changed from the browser', function () {
    Livewire::test(SiteCallsignStats::class, ['eventId' => $this->primary->id])
        ->set('eventId', 999);
})->throws(CannotUpdateLockedPropertyException::class);

test('the snapshot lists every callsign at the site', function () {
    $html = app(PublicSnapshotService::class)->render();

    expect($html)->toContain('Callsigns at this site: W1AW, K1ABC')
        ->toContain('Site Primary');
});
