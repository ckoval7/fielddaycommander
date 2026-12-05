<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Components\SiteCallsignStats;
use App\Livewire\Dashboard\Widgets\StatCard;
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

test('the public page opens on the main callsign\'s details', function () {
    $this->get('/public')
        ->assertOk()
        ->assertSee('W1AW details')
        ->assertSee('wire:click="selectCallsign(', false)
        ->assertDontSee('?callsign=', false);
});

test('picking a tab swaps the details in place without changing the visitor\'s event', function () {
    Livewire::test(SiteCallsignStats::class, ['eventId' => $this->primary->id])
        ->assertSee('W1AW details')
        ->call('selectCallsign', 'k1abc')
        ->assertSet('callsign', 'K1ABC')
        ->assertSee('K1ABC details')
        ->assertSeeHtml('data-event-id="'.$this->linked->id.'"')
        ->call('selectCallsign', 'W1AW')
        ->assertSet('callsign', '')
        ->assertSee('W1AW details');

    expect(session()->has('viewing_event_id'))->toBeFalse();
});

test('a picked tab survives a reload through the address bar', function () {
    $this->get('/public?callsign=k1abc')
        ->assertOk()
        ->assertSee('K1ABC details')
        ->assertSessionMissing('viewing_event_id');
});

test('the page header stays on the main callsign when another tab is picked', function () {
    $this->get('/public?callsign=K1ABC')
        ->assertOk()
        ->assertSeeInOrder(['<h1', 'W1AW', '</h1>'], false);
});

test('a callsign from outside the site is ignored', function () {
    $other = Event::factory()->create(['start_time' => now()->subHour(), 'end_time' => now()->addDay()]);
    EventConfiguration::factory()->create(['event_id' => $other->id, 'callsign' => 'N0OTH']);

    Livewire::test(SiteCallsignStats::class, ['eventId' => $this->primary->id])
        ->call('selectCallsign', 'N0OTH')
        ->assertSet('callsign', '')
        ->assertSee('W1AW details');

    $this->get('/public?callsign=N0OTH')
        ->assertOk()
        ->assertSee('W1AW details');
});

test('the selected tab is marked for screen readers', function () {
    Livewire::withQueryParams(['callsign' => 'K1ABC'])
        ->test(SiteCallsignStats::class, ['eventId' => $this->primary->id])
        ->assertSeeHtml('role="tablist"')
        ->assertSeeHtml('id="site-callsign-tab-'.$this->linked->id.'"')
        ->assertSeeHtml('aria-labelledby="site-callsign-tab-'.$this->linked->id.'"')
        ->assertSeeHtml('aria-selected="true"');
});

test('the details widgets show the picked callsign\'s contacts', function () {
    Contact::factory()->count(3)->create(['event_configuration_id' => $this->primaryConfig->id, 'is_duplicate' => false]);
    Contact::factory()->count(5)->create(['event_configuration_id' => $this->linkedConfig->id, 'is_duplicate' => false]);

    Livewire::test(StatCard::class, [
        'config' => ['metric' => 'qso_count', 'show_trend' => false],
        'widgetId' => 'public-qso-count',
        'forEventId' => $this->linked->id,
    ])->assertSet('statValue', '5');

    Livewire::test(StatCard::class, [
        'config' => ['metric' => 'qso_count', 'show_trend' => false],
        'widgetId' => 'public-qso-count',
    ])->assertSet('statValue', '3');
});

test('the widget\'s event can\'t be changed from the browser', function () {
    Livewire::test(StatCard::class, [
        'config' => ['metric' => 'qso_count'],
        'forEventId' => $this->linked->id,
    ])->set('forEventId', $this->primary->id);
})->throws(CannotUpdateLockedPropertyException::class);
