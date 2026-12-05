<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Components\EventContextSelector;
use App\Livewire\Components\EventCountdown;
use App\Livewire\Events\EventDashboard;
use App\Livewire\Events\EventsList;
use App\Livewire\Logging\StationSelect;
use App\Livewire\StationMode\Landing;
use App\Models\Band;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Mode;
use App\Models\OperatingSession;
use App\Models\Setting;
use App\Models\Station;
use App\Models\StationDevice;
use App\Models\User;
use App\Services\EventContextService;
use App\Services\LoggingWarningService;
use App\Support\StationMode;
use App\View\Components\AppBrand;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/**
 * A linked event is created first so the primary doesn't win by lowest id.
 */
beforeEach(function () {
    $window = ['start_time' => now()->subHours(2), 'end_time' => now()->addHours(20)];

    $this->placeholder = Event::factory()->create(['name' => 'Placeholder'] + $window);
    $this->primary = Event::factory()->create(['name' => 'Site Primary'] + $window);
    $this->linked = $this->placeholder;
    $this->linked->update(['name' => 'Site Second Call', 'linked_event_id' => $this->primary->id]);

    $this->primaryConfig = EventConfiguration::factory()->create(['event_id' => $this->primary->id, 'callsign' => 'W1AW']);
    $this->linkedConfig = EventConfiguration::factory()->create(['event_id' => $this->linked->id, 'callsign' => 'K1ABC']);

    $this->user = User::factory()->create();
});

test('the primary is the active event even when the linked event has a lower id', function () {
    expect($this->linked->id)->toBeLessThan($this->primary->id)
        ->and(app(EventContextService::class)->getActiveEvent()->id)->toBe($this->primary->id);
});

test('site helpers resolve the primary and every sibling', function () {
    expect($this->linked->fresh()->siteEvent()->id)->toBe($this->primary->id)
        ->and($this->primary->siteEvent()->id)->toBe($this->primary->id)
        ->and($this->primary->siblingEvents()->pluck('id')->all())->toBe([$this->primary->id, $this->linked->id])
        ->and($this->linked->fresh()->siblingEventIds())->toBe([$this->primary->id, $this->linked->id])
        ->and($this->linked->fresh()->scheduleConfiguration()?->id)->toBe($this->primaryConfig->id)
        ->and($this->linked->isSiblingOf($this->primary))->toBeTrue();
});

test('an unlinked event is its own site', function () {
    $solo = Event::factory()->create();

    expect($solo->siteEvent()->id)->toBe($solo->id)
        ->and($solo->siblingEventIds())->toBe([$solo->id])
        ->and($solo->isSiblingOf($this->primary))->toBeFalse();
});

test('viewing the linked event is not viewing a past event', function () {
    $this->actingAs($this->user);
    $service = app(EventContextService::class);
    $service->setViewingEvent($this->linked->id);

    expect($service->getContextEvent()->id)->toBe($this->linked->id)
        ->and($service->isViewingPastEvent())->toBeFalse();
});

test('viewing an unrelated past event still shows as past', function () {
    $past = Event::factory()->create(['start_time' => now()->subDays(60), 'end_time' => now()->subDays(59)]);
    $this->actingAs($this->user);
    $service = app(EventContextService::class);
    $service->setViewingEvent($past->id);

    expect($service->isViewingPastEvent())->toBeTrue();
});

test('the selector offers a one-tap switch between the site callsigns', function () {
    Livewire::actingAs($this->user)
        ->test(EventContextSelector::class)
        ->assertSeeHtml('<legend class="sr-only">Callsigns at this site</legend>')
        ->assertSee('W1AW')
        ->assertSee('K1ABC');
});

test('the selector shows no callsign switch for an unlinked event', function () {
    $this->linked->update(['linked_event_id' => null]);

    Livewire::actingAs($this->user)
        ->test(EventContextSelector::class)
        ->assertDontSeeHtml('<legend class="sr-only">Callsigns at this site</legend>');
});

test('station mode logs to the event of the station it is enrolled to', function () {
    $station = Station::factory()->create(['event_configuration_id' => $this->linkedConfig->id]);
    $device = StationDevice::factory()->create(['station_id' => $station->id]);
    $this->startSession();

    StationMode::startSession($device, $this->user->id);

    expect(Auth::id())->toBe($this->user->id)
        ->and(app(EventContextService::class)->getContextEvent()->id)->toBe($this->linked->id);
});

test('station mode on the primary keeps the default event', function () {
    $station = Station::factory()->create(['event_configuration_id' => $this->primaryConfig->id]);
    $device = StationDevice::factory()->create(['station_id' => $station->id]);
    $this->startSession();

    StationMode::startSession($device, $this->user->id);

    expect(session('viewing_event_id'))->toBeNull()
        ->and(app(EventContextService::class)->getContextEvent()->id)->toBe($this->primary->id);
});

test('the linked event stands in for the site once the primary ends, ahead of an unrelated event', function () {
    $this->primary->update(['end_time' => now()->subHour()]);
    Event::factory()->create(['start_time' => now()->subHour(), 'end_time' => now()->addHours(5)]);

    expect(app(EventContextService::class)->getActiveEvent()->id)->toBe($this->linked->id);
});

test('the linked event stands in for the site once the primary is archived', function () {
    $this->primary->delete();
    Event::factory()->create(['start_time' => now()->subHour(), 'end_time' => now()->addHours(5)]);

    expect(app(EventContextService::class)->getActiveEvent()->id)->toBe($this->linked->id);
});

test('viewing the sibling during the grace period is not viewing a past event', function () {
    $this->primary->update(['start_time' => now()->subDays(2), 'end_time' => now()->subDay()]);
    $this->linked->update(['start_time' => now()->subDays(2), 'end_time' => now()->subDay()]);
    $this->actingAs($this->user);
    $service = app(EventContextService::class);
    $service->setViewingEvent($this->linked->id);

    expect($service->getActiveEvent())->toBeNull()
        ->and($service->isViewingPastEvent())->toBeFalse();
});

test('the callsign switcher leaves out a sibling with no configuration', function () {
    $third = Event::factory()->create(['start_time' => now()->subHours(2), 'end_time' => now()->addHours(20), 'linked_event_id' => $this->primary->id, 'name' => 'Unconfigured Third']);

    Livewire::actingAs($this->user)
        ->test(EventContextSelector::class)
        ->assertSeeHtml('<legend class="sr-only">Callsigns at this site</legend>')
        ->assertDontSeeHtml('title="Unconfigured Third"');
});

test('the header countdown names the linked call this browser is working', function () {
    $this->actingAs($this->user);
    app(EventContextService::class)->setViewingEvent($this->linked->id);

    Livewire::test(EventCountdown::class)
        ->assertSee('Site Primary · K1ABC')
        ->assertDontSee('Site Second Call');
});

test('the header countdown keeps the callsign apart so only the site name is cut short', function () {
    $this->actingAs($this->user);
    app(EventContextService::class)->setViewingEvent($this->linked->id);

    expect($this->linked->fresh()->siteDisplayCallsign())->toBe('K1ABC');

    Livewire::test(EventCountdown::class)
        ->assertSeeHtml('<span class="truncate" data-countdown-site>Site Primary</span>')
        ->assertSeeHtml('<span class="shrink-0" data-countdown-callsign>· K1ABC</span>');
});

test('an unlinked event\'s countdown shows its name with no separate callsign', function () {
    $this->linked->update(['linked_event_id' => null]);
    $this->actingAs($this->user);
    app(EventContextService::class)->setViewingEvent($this->linked->id);

    expect($this->linked->fresh()->siteDisplayCallsign())->toBeNull();

    Livewire::test(EventCountdown::class)
        ->assertSee('Site Second Call')
        ->assertDontSeeHtml('data-countdown-callsign');
});

test('deleting a primary with linked events asks what to delete first', function () {
    $admin = User::factory()->create();
    Permission::firstOrCreate(['name' => 'delete-events']);
    Permission::firstOrCreate(['name' => 'view-events']);
    $admin->givePermissionTo(['delete-events', 'view-events']);

    Livewire::actingAs($admin)
        ->test(EventsList::class)
        ->call('delete', $this->primary->id)
        ->assertSet('showSiteDeleteModal', true)
        ->assertSet('siteDeleteEventId', $this->primary->id);

    expect(Event::find($this->primary->id))->not->toBeNull();
});

test('a station-mode browser stays on its station\'s call even after picking the other one', function () {
    $station = Station::factory()->create(['event_configuration_id' => $this->linkedConfig->id]);
    $device = StationDevice::factory()->create(['station_id' => $station->id]);
    $this->startSession();
    StationMode::startSession($device, $this->user->id);

    $service = app(EventContextService::class);
    $service->setViewingEvent($this->primary->id);

    expect($service->getContextEvent()->id)->toBe($this->linked->id)
        ->and($service->isViewingPastEvent())->toBeFalse();
});

test('signing in normally on an enrolled computer still lets you switch calls', function () {
    $station = Station::factory()->create(['event_configuration_id' => $this->linkedConfig->id]);
    $device = StationDevice::factory()->create(['station_id' => $station->id]);
    $this->startSession();
    request()->cookies->set(StationMode::COOKIE, 'token');
    $device->forceFill(['token_hash' => StationDevice::hashToken('token')])->save();
    Auth::login($this->user);

    $service = app(EventContextService::class);
    $service->setViewingEvent($this->primary->id);

    expect(StationMode::deviceFromCookie(request())?->id)->toBe($device->id)
        ->and($service->getContextEvent()->id)->toBe($this->primary->id);
});

test('station mode hides the callsign switcher', function () {
    $station = Station::factory()->create(['event_configuration_id' => $this->linkedConfig->id]);
    $device = StationDevice::factory()->create(['station_id' => $station->id]);
    $this->startSession();
    StationMode::startSession($device, $this->user->id);

    Livewire::test(EventContextSelector::class)
        ->assertDontSeeHtml('<legend class="sr-only">Callsigns at this site</legend>');
});

test('the other call can start a session on a band and mode the first call is using', function () {
    $band = Band::factory()->create();
    $mode = Mode::factory()->create();
    $primaryStation = Station::factory()->create(['event_configuration_id' => $this->primaryConfig->id]);
    $linkedStation = Station::factory()->create(['event_configuration_id' => $this->linkedConfig->id]);
    OperatingSession::factory()->active()->create(['station_id' => $primaryStation->id, 'band_id' => $band->id, 'mode_id' => $mode->id]);

    Permission::firstOrCreate(['name' => 'log-contacts']);
    $this->user->givePermissionTo('log-contacts');
    $this->actingAs($this->user);
    app(EventContextService::class)->setViewingEvent($this->linked->id);

    Livewire::test(StationSelect::class)
        ->call('selectStation', $linkedStation->id)
        ->set('selectedBandId', $band->id)
        ->set('selectedModeId', $mode->id)
        ->set('powerWatts', 100)
        ->call('startSession')
        ->assertHasNoErrors('selectedBandId');
});

test('resuming a session at the other call switches this browser to that call', function () {
    $primaryStation = Station::factory()->create(['event_configuration_id' => $this->primaryConfig->id]);
    OperatingSession::factory()->active()->create(['station_id' => $primaryStation->id, 'operator_user_id' => $this->user->id]);

    Permission::firstOrCreate(['name' => 'log-contacts']);
    $this->user->givePermissionTo('log-contacts');
    $this->actingAs($this->user);
    $service = app(EventContextService::class);
    $service->setViewingEvent($this->linked->id);

    Livewire::test(StationSelect::class)->assertRedirect();

    expect(session('viewing_event_id'))->toBe($this->primary->id);
});

test('the participant warning names the shared site when events are linked', function () {
    $warning = app(LoggingWarningService::class)->participantWarning('w1aw', $this->linkedConfig->id);

    expect($warning)->toContain('W1AW is taking part at your site')
        ->toContain("Under the rules, contacts with anyone at your site, including the other callsigns there, don't count for QSO credit.")
        ->not->toContain('earn no QSO credit');
});

test('deleting a primary from its own page asks what to delete first', function () {
    Permission::firstOrCreate(['name' => 'delete-events']);
    Permission::firstOrCreate(['name' => 'view-events']);
    $this->user->givePermissionTo(['delete-events', 'view-events']);

    Livewire::actingAs($this->user)
        ->test(EventDashboard::class, ['event' => $this->primary])
        ->call('delete')
        ->assertSet('showSiteDeleteModal', true);

    expect(Event::find($this->primary->id))->not->toBeNull();
});

test('resuming a session does not follow the other call once it has ended', function () {
    $this->primary->update(['end_time' => now()->subHour()]);
    $primaryStation = Station::factory()->create(['event_configuration_id' => $this->primaryConfig->id]);
    OperatingSession::factory()->active()->create(['station_id' => $primaryStation->id, 'operator_user_id' => $this->user->id]);

    Permission::firstOrCreate(['name' => 'log-contacts']);
    $this->user->givePermissionTo('log-contacts');
    $this->actingAs($this->user);
    $service = app(EventContextService::class);
    $service->setViewingEvent($this->linked->id);

    Livewire::test(StationSelect::class);

    expect(session('viewing_event_id'))->toBe($this->linked->id);
});

test('a call that ended early drops out of the switcher and reads as past', function () {
    $this->primary->update(['end_time' => now()->subHour()]);

    Livewire::actingAs($this->user)
        ->test(EventContextSelector::class)
        ->assertDontSeeHtml('<legend class="sr-only">Callsigns at this site</legend>');

    $service = app(EventContextService::class);
    $service->setViewingEvent($this->primary->id);

    expect($service->isViewingPastEvent())->toBeTrue();
});

test('ending a station-mode session keeps the browser on the station\'s call', function () {
    $station = Station::factory()->create(['event_configuration_id' => $this->linkedConfig->id]);
    $device = StationDevice::factory()->create(['station_id' => $station->id]);
    $this->startSession();
    StationMode::startSession($device, $this->user->id);

    StationMode::endSession(request());

    $service = app(EventContextService::class);
    $service->clearContextCache();

    expect(Auth::check())->toBeFalse()
        ->and(session('viewing_event_id'))->toBe($this->linked->id)
        ->and($service->getContextEvent()->id)->toBe($this->linked->id);
});

test('ending a station-mode session on the primary leaves no override', function () {
    $station = Station::factory()->create(['event_configuration_id' => $this->primaryConfig->id]);
    $device = StationDevice::factory()->create(['station_id' => $station->id]);
    $this->startSession();
    StationMode::startSession($device, $this->user->id);

    StationMode::endSession(request());

    expect(session('viewing_event_id'))->toBeNull();
});

test('exiting station mode keeps the browser on the station\'s call', function () {
    Permission::firstOrCreate(['name' => 'manage-stations']);
    $this->user->givePermissionTo('manage-stations');
    $station = Station::factory()->create(['event_configuration_id' => $this->linkedConfig->id]);
    $device = StationDevice::factory()->withToken('device-token')->create(['station_id' => $station->id]);

    Livewire::actingAs($this->user)
        ->withCookie(StationMode::COOKIE, 'device-token')
        ->test(Landing::class)
        ->call('exitStationMode')
        ->assertRedirect(route('stations.index'));

    expect($device->fresh()->isRevoked())->toBeTrue()
        ->and(session('viewing_event_id'))->toBe($this->linked->id);
});

test('leaving station mode at an unrelated event leaves no override', function () {
    $other = Event::factory()->create(['start_time' => now()->addDays(60), 'end_time' => now()->addDays(61)]);
    $otherConfig = EventConfiguration::factory()->create(['event_id' => $other->id, 'callsign' => 'N1XYZ']);
    $station = Station::factory()->create(['event_configuration_id' => $otherConfig->id]);
    $device = StationDevice::factory()->create(['station_id' => $station->id]);
    $this->startSession();
    StationMode::startSession($device, $this->user->id);

    StationMode::endSession(request());

    expect(session('viewing_event_id'))->toBeNull();
});

test('the header brand shows the site\'s main callsign while working a linked call', function () {
    $this->actingAs($this->user);
    app(EventContextService::class)->setViewingEvent($this->linked->id);

    $brand = new AppBrand;

    expect($brand->callsign)->toBe('W1AW')
        ->and($brand->eventName)->toBe('Site Primary');
});

test('the header brand uses the site\'s logo and tagline for a linked call', function () {
    $this->primaryConfig->update(['tagline' => 'Hilltop since 1952']);
    $this->linkedConfig->update(['tagline' => 'Second call tagline']);
    $this->actingAs($this->user);
    app(EventContextService::class)->setViewingEvent($this->linked->id);

    expect((new AppBrand)->tagline)->toBe('Hilltop since 1952');
});

test('with a site name set, the header shows the site\'s event name for every callsign', function () {
    Setting::set('site_name', 'Hilltop Radio Club');
    $this->actingAs($this->user);
    app(EventContextService::class)->setViewingEvent($this->linked->id);

    expect((new AppBrand)->callsign)->toBe('Hilltop Radio Club')
        ->and((new AppBrand)->eventName)->toBe('Site Primary');

    app(EventContextService::class)->setViewingEvent($this->primary->id);

    expect((new AppBrand)->eventName)->toBe('Site Primary');
});

test('an unlinked event keeps its own name in the header', function () {
    Setting::set('site_name', 'Hilltop Radio Club');
    $this->linked->update(['linked_event_id' => null]);
    $this->actingAs($this->user);
    app(EventContextService::class)->setViewingEvent($this->linked->id);

    expect((new AppBrand)->eventName)->toBe('Site Second Call');
});

test('the event menu shows the site\'s event name for a linked call', function () {
    $this->actingAs($this->user);
    app(EventContextService::class)->setViewingEvent($this->linked->id);

    Livewire::test(EventContextSelector::class)
        ->assertSeeHtml('title="Site Primary"');
});

test('stored event names are not changed by the header', function () {
    expect($this->linked->fresh()->name)->toBe('Site Second Call')
        ->and($this->linked->fresh()->siteDisplayName())->toBe('Site Primary');
});
