<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Components\EventCountdown;
use App\Models\Event;
use App\Models\EventType;
use App\Models\Setting;
use App\Models\User;
use App\Services\EventContextService;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

beforeEach(function () {
    $this->eventType = EventType::create([
        'code' => 'FD',
        'name' => 'Field Day',
        'description' => 'ARRL Field Day',
        'is_active' => true,
    ]);
});

test('component renders when upcoming event exists', function () {
    $event = Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(3),
        'end_time' => now()->addDays(4),
    ]);

    Livewire::test(EventCountdown::class)
        ->assertSee($event->name)
        ->assertSee('Starts in')
        ->assertSee('UPCOMING');
});

test('component renders when active event exists', function () {
    $event = Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subHours(2),
        'end_time' => now()->addHours(22),
    ]);

    Livewire::test(EventCountdown::class)
        ->assertSee($event->name)
        ->assertSee('Ends in')
        ->assertSee('LIVE');
});

test('component renders when event recently ended', function () {
    $event = Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subDays(3),
        'end_time' => now()->subDays(2),
    ]);

    Livewire::test(EventCountdown::class)
        ->assertSee($event->name)
        ->assertSee('Ended')
        ->assertSee('ENDED')
        ->assertSee('ago');
});

test('component does not render when no relevant events exist', function () {
    Livewire::test(EventCountdown::class)
        ->assertDontSee('Starts in')
        ->assertDontSee('Ends in')
        ->assertDontSee('Ended');
});

test('component switches to upcoming event when recent event ended and next event within 4 weeks', function () {
    // Create an event that ended 2 weeks ago
    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subDays(16),
        'end_time' => now()->subDays(14),
    ]);

    // Create upcoming event in 3 weeks
    $upcomingEvent = Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(21),
        'end_time' => now()->addDays(22),
    ]);

    Livewire::test(EventCountdown::class)
        ->assertSee($upcomingEvent->name)
        ->assertSee('Starts in')
        ->assertSee('UPCOMING');
});

test('component shows ended state when next event is more than 4 weeks away', function () {
    // Create an event that ended 2 weeks ago
    $endedEvent = Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subDays(16),
        'end_time' => now()->subDays(14),
    ]);

    // Create upcoming event in 6 weeks
    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(42),
        'end_time' => now()->addDays(43),
    ]);

    Livewire::test(EventCountdown::class)
        ->assertSee($endedEvent->name)
        ->assertSee('Ended')
        ->assertSee('ENDED');
});

test('component displays both timezone and UTC times', function () {
    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(3),
        'end_time' => now()->addDays(4),
    ]);

    $component = Livewire::test(EventCountdown::class);

    // Should display timezone abbreviation (not generic "Local")
    expect($component->get('timezoneLabel'))->not->toBeEmpty();

    // Should display UTC label
    $component->assertSee('UTC:');
});

test('component displays user preferred timezone abbreviation when user is authenticated', function () {
    $user = User::factory()->create([
        'preferred_timezone' => 'America/New_York',
    ]);

    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(3),
        'end_time' => now()->addDays(4),
    ]);

    $this->actingAs($user);

    $component = Livewire::test(EventCountdown::class);

    // Should see timezone abbreviation (EST or EDT depending on season)
    $timezoneLabel = $component->get('timezoneLabel');
    expect($timezoneLabel)->toBeIn(['EST', 'EDT']);

    // Should not see generic "Local:" label
    $component->assertDontSee('Local:');
});

test('component falls back to system timezone when user has no preferred timezone', function () {
    $user = User::factory()->create([
        'preferred_timezone' => null,
    ]);

    Setting::set('timezone', 'America/Chicago');

    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(3),
        'end_time' => now()->addDays(4),
    ]);

    $this->actingAs($user);

    $component = Livewire::test(EventCountdown::class);

    // Should see system timezone abbreviation (CST or CDT)
    $timezoneLabel = $component->get('timezoneLabel');
    expect($timezoneLabel)->toBeIn(['CST', 'CDT']);
});

test('component uses system timezone when no user is authenticated', function () {
    Setting::set('timezone', 'America/Los_Angeles');

    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(3),
        'end_time' => now()->addDays(4),
    ]);

    $component = Livewire::test(EventCountdown::class);

    // Should see system timezone abbreviation (PST or PDT)
    $timezoneLabel = $component->get('timezoneLabel');
    expect($timezoneLabel)->toBeIn(['PST', 'PDT']);
});

test('component displays correct timezone abbreviation for different timezones', function () {
    $testCases = [
        ['timezone' => 'America/Denver', 'expected' => ['MST', 'MDT']],
        ['timezone' => 'Europe/London', 'expected' => ['GMT', 'BST']],
        ['timezone' => 'Asia/Tokyo', 'expected' => ['JST']],
        ['timezone' => 'Australia/Sydney', 'expected' => ['AEDT', 'AEST']],
    ];

    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(3),
        'end_time' => now()->addDays(4),
    ]);

    foreach ($testCases as $testCase) {
        $user = User::factory()->create([
            'preferred_timezone' => $testCase['timezone'],
        ]);

        $this->actingAs($user);

        $component = Livewire::test(EventCountdown::class);
        $timezoneLabel = $component->get('timezoneLabel');

        expect($timezoneLabel)->toBeIn($testCase['expected']);
    }
});

test('component uses 30 second polling for event state sync', function () {
    // Clocks and countdown tick client-side via Alpine; Livewire only syncs event state
    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(3),
        'end_time' => now()->addDays(4),
    ]);

    Livewire::test(EventCountdown::class)
        ->assertSet('pollingInterval', 30);
});

test('countdown formats correctly for days remaining', function () {
    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(2)->addHours(5)->addMinutes(30),
        'end_time' => now()->addDays(3),
    ]);

    $component = Livewire::test(EventCountdown::class);
    expect($component->get('formattedCountdown'))->toContain('d');
    expect($component->get('formattedCountdown'))->toContain('h');
    expect($component->get('formattedCountdown'))->toContain('m');
});

test('countdown formats correctly for hours remaining', function () {
    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addHours(5)->addMinutes(30),
        'end_time' => now()->addDays(1),
    ]);

    $component = Livewire::test(EventCountdown::class);
    expect($component->get('formattedCountdown'))->toContain('h');
    expect($component->get('formattedCountdown'))->toContain('m');
    expect($component->get('formattedCountdown'))->not->toContain('d');
});

test('countdown formats correctly for minutes remaining', function () {
    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addMinutes(30)->addSeconds(15),
        'end_time' => now()->addDays(1),
    ]);

    $component = Livewire::test(EventCountdown::class);
    expect($component->get('formattedCountdown'))->toContain('m');
    expect($component->get('formattedCountdown'))->toContain('s');
    expect($component->get('formattedCountdown'))->not->toContain('h');
});

test('component prioritizes in-progress event over upcoming event', function () {
    // Create an upcoming event
    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(3),
        'end_time' => now()->addDays(4),
    ]);

    // Create an in-progress event
    $activeEvent = Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subHours(2),
        'end_time' => now()->addHours(22),
    ]);

    Livewire::test(EventCountdown::class)
        ->assertSee($activeEvent->name)
        ->assertSee('Ends in')
        ->assertSee('LIVE');
});

test('component updates when updateComponent is called', function () {
    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(3),
        'end_time' => now()->addDays(4),
    ]);

    Livewire::test(EventCountdown::class)
        ->call('updateComponent')
        ->assertSee('Starts in');
});

test('component does not render when event ended more than 4 weeks ago and no upcoming events', function () {
    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subDays(35),
        'end_time' => now()->subDays(30), // Clearly more than 28 days
    ]);

    $component = Livewire::test(EventCountdown::class);

    // Component should render (root div) but have no event
    expect($component->get('event'))->toBeNull();
});

test('view syncs from $wire on tick instead of registering $wire watchers', function () {
    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subHours(2),
        'end_time' => now()->addHours(22),
    ]);

    // $wire.$watch inside this lazy component's init() throws on teardown and
    // silently aborts wire:navigate, so the countdown must not register any.
    Livewire::test(EventCountdown::class)
        ->assertSeeHtml('syncFromServer()')
        ->assertDontSeeHtml('$wire.$watch(');
});

test('lazy placeholder renders the countdown so the header does not shift when it loads', function () {
    $event = Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subHours(2),
        'end_time' => now()->addHours(22),
    ]);

    $html = Blade::render('<livewire:components.event-countdown lazy />');

    expect($html)
        ->toContain($event->name)
        ->toContain('Ends in')
        ->toContain('LIVE')
        ->not->toContain('x-text="countdown"');
});

test('the desktop header hides the event name until it fits on one line', function () {
    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subHours(2),
        'end_time' => now()->addHours(22),
    ]);

    // The brand beside the countdown already names the event; on an iPad the
    // repeated name wrapped onto three lines.
    Livewire::test(EventCountdown::class)
        ->assertSeeHtml('whitespace-nowrap max-xl:hidden');
});

test('the countdown follows an upcoming event picked while nothing is running', function () {
    Event::factory()->create([
        'name' => 'Just Ended Event',
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subDays(3),
        'end_time' => now()->subDays(2),
    ]);
    $picked = Event::factory()->create([
        'name' => 'Picked Future Event',
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(60),
        'end_time' => now()->addDays(61),
    ]);

    Livewire::test(EventCountdown::class)->assertSee('Just Ended Event');

    session(['viewing_event_id' => $picked->id]);
    app(EventContextService::class)->clearCache();

    Livewire::test(EventCountdown::class)
        ->assertSee('Picked Future Event')
        ->assertDontSee('Just Ended Event');
});

test('the countdown follows a picked grace-period event over an upcoming one', function () {
    $picked = Event::factory()->create([
        'name' => 'Picked Grace Event',
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subDays(3),
        'end_time' => now()->subDays(2),
    ]);
    Event::factory()->create([
        'name' => 'Soon Event',
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(10),
        'end_time' => now()->addDays(11),
    ]);

    session(['viewing_event_id' => $picked->id]);

    Livewire::test(EventCountdown::class)
        ->assertSee('Picked Grace Event')
        ->assertDontSee('Soon Event');
});

test('the countdown follows the picked one of two grace-period events', function () {
    $picked = Event::factory()->create([
        'name' => 'Older Grace Event',
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subDays(9),
        'end_time' => now()->subDays(8),
    ]);
    Event::factory()->create([
        'name' => 'Newer Grace Event',
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subDays(3),
        'end_time' => now()->subDays(2),
    ]);

    session(['viewing_event_id' => $picked->id]);

    Livewire::test(EventCountdown::class)
        ->assertSee('Older Grace Event')
        ->assertDontSee('Newer Grace Event');
});

test('the countdown ignores a picked past event', function () {
    $past = Event::factory()->create([
        'name' => 'Last Year Event',
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subYear(),
        'end_time' => now()->subYear()->addDay(),
    ]);
    Event::factory()->create([
        'name' => 'Next Event',
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->addDays(10),
        'end_time' => now()->addDays(11),
    ]);

    session(['viewing_event_id' => $past->id]);

    Livewire::test(EventCountdown::class)
        ->assertSee('Next Event')
        ->assertDontSee('Last Year Event');
});

test('component anchors the client clock to the server time to the millisecond', function () {
    $this->travelTo(now()->startOfSecond()->addMilliseconds(250));

    Event::factory()->create([
        'event_type_id' => $this->eventType->id,
        'start_time' => now()->subHours(2),
        'end_time' => now()->addHours(22),
    ]);

    Livewire::test(EventCountdown::class)
        ->assertSet('serverTimeMs', now()->getTimestampMs())
        ->assertSee('fdcServerClock.onSecond', false)
        ->assertDontSee('setInterval', false);
});
