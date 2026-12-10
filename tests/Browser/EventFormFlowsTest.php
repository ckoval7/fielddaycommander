<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Contact;
use App\Models\Equipment;
use App\Models\EquipmentEvent;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\OperatingClass;
use App\Models\SavedLocation;
use App\Models\Section;
use App\Models\Station;
use App\Models\StationDevice;
use App\Models\User;
use App\Support\StationMode;
use Illuminate\Cookie\CookieValuePrefix;
use Tests\Browser\Support\FieldDayScene;
use Tests\Browser\Support\LayoutAudit;

/*
 * The event form driven like a person would: typing, picking, saving and
 * reloading in a real browser, where wire:model modifiers and Alpine run.
 */

const EVENT_NAME = '[wire\\:model\\.live\\.debounce\\.500ms="name"]';
const EVENT_YEAR = '[wire\\:model\\.live\\.blur="year"]';
const EVENT_TYPE = 'input[wire\\:model\\.live="event_type_id"]';
const EVENT_RULES = 'select[wire\\:model\\.live="rules_version"]';
const EVENT_START = 'input[wire\\:model\\.live="start_time"]';
const EVENT_END = 'input[wire\\:model="end_time"]';
const SUBMIT = 'button[type="submit"][wire\\:target="submitStep"]';

/**
 * Opens a path at a viewport size, as a touch device or with a mouse.
 */
function openFormAt(string $path, int $width, int $height, bool $touch): object
{
    $page = visit($path);
    $page = $touch ? $page->on()->mobile() : $page->on()->desktop();

    return $page->resize($width, $height);
}

/**
 * Picks an event type card.
 */
function pickEventType(object $page, int|string $eventTypeId): void
{
    $page->click(EVENT_TYPE."[value=\"{$eventTypeId}\"]");
}

/**
 * Presses the form's main button (Next, Create Event or Update Event) and
 * waits for the step to change or the page to leave.
 */
function submitStep(object $page): void
{
    // Tap outside any open date picker first, as a person would.
    $page->click('#setup-step-heading');
    $page->click(SUBMIT);
    $page->wait(0.8);
}

/**
 * Opens a step from the step list.
 */
function openStep(object $page, string $step): void
{
    $page->click("[data-testid=\"setup-steps\"] button[wire\\:click=\"goToStep('{$step}')\"]");
    waitForScript($page, "!document.querySelector('[data-step=\"{$step}\"]').classList.contains('hidden')");
}

/**
 * Waits up to $seconds for a JavaScript condition to become true in the page.
 */
function waitForScript(object $page, string $condition, float $seconds = 6): void
{
    $ms = (int) ($seconds * 1000);
    $met = $page->script("async () => { const end = Date.now() + {$ms}; while (Date.now() < end) { if ({$condition}) { return true; } await new Promise((r) => setTimeout(r, 100)); } return {$condition}; }");

    expect($met)->toBeTrue("Timed out waiting for: {$condition}");
}

/**
 * Waits for a field to hold a value, then asserts it so a failure names both.
 */
function waitForValue(object $page, string $selector, string $value, float $seconds = 6): void
{
    $js = json_encode($selector);
    $expected = json_encode($value);
    $page->script("async () => { const end = Date.now() + 6000; while (Date.now() < end) { if (document.querySelector({$js})?.value === {$expected}) { return; } await new Promise((r) => setTimeout(r, 100)); } }");
    $page->assertValue($selector, $value);
}

/**
 * Moves focus out of a field, as tapping elsewhere on a phone would.
 */
function leaveField(object $page, string $selector): void
{
    $page->keys($selector, 'Tab');
}

it('follows the name for the year while typing, and keeps a typed year', function () {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);
    $fieldDay = EventType::where('code', 'FD')->value('id');

    $page = openFormAt('/events/create', 360, 740, true);
    pickEventType($page, $fieldDay);
    waitForValue($page, EVENT_RULES, '2026');

    // The year changes while the name is still being typed, before the field loses focus.
    $page->typeSlowly(EVENT_NAME, 'Field Day 2025', 60);
    waitForValue($page, EVENT_YEAR, '2025');
    waitForValue($page, EVENT_RULES, '2025');
    waitForScript($page, 'document.activeElement?.matches('.json_encode(EVENT_NAME).')');
    expect($page->script('() => document.querySelector('.json_encode(EVENT_START).').value'))->toStartWith('2025-06-28');
    $page->screenshot(true, 'year-from-name');

    // A year typed by hand wins, and moves the default rules with it.
    $page->type(EVENT_YEAR, '2026');
    leaveField($page, EVENT_YEAR);
    waitForValue($page, EVENT_RULES, '2026');
    $page->assertValue(EVENT_YEAR, '2026');

    $page->clear(EVENT_NAME)->typeSlowly(EVENT_NAME, 'Field Day 2025 Encore', 40);
    $page->wait(1.5);
    $page->assertValue(EVENT_YEAR, '2026')->assertValue(EVENT_RULES, '2026');
    $page->screenshot(true, 'year-typed-sticks');

    // Clearing the year hands it back to the name.
    $page->clear(EVENT_YEAR);
    leaveField($page, EVENT_YEAR);
    waitForValue($page, EVENT_YEAR, '2025');
    waitForValue($page, EVENT_RULES, '2025');

    // With no year in the name, the start date sets it.
    $page->clear(EVENT_NAME)->typeSlowly(EVENT_NAME, 'Riverside Club Field Day', 30);
    $page->wait(1.2);
    $page->assertValue(EVENT_YEAR, '2025');
    $page->clear(EVENT_START)->type(EVENT_START, '2027-06-26 18:00');
    leaveField($page, EVENT_START);
    $page->clear(EVENT_END)->type(EVENT_END, '2027-06-27 20:59');
    leaveField($page, EVENT_END);
    waitForValue($page, EVENT_YEAR, '2027');
    $page->screenshot(true, 'year-from-start-date');

    // Fill in the rest, step by step, and save.
    submitStep($page);
    fillFieldDayStation($page, 'N1RIV');
    $page->assertPathIs('/events')->assertNoJavaScriptErrors();

    $event = Event::where('name', 'Riverside Club Field Day')->firstOrFail();
    expect($event->year)->toBe(2027)
        ->and($event->start_time->format('Y-m-d H:i'))->toBe('2027-06-26 18:00');
    $storedRules = $event->rules_version;

    // Reload the edit page: the stored year and rules come back.
    $page = openFormAt("/events/{$event->id}/edit", 360, 740, true);
    $page->assertValue(EVENT_NAME, 'Riverside Club Field Day')
        ->assertValue(EVENT_YEAR, '2027')
        ->assertValue(EVENT_RULES, (string) $storedRules);
    $page->screenshot(true, 'year-after-reload');
});

/**
 * Fills the required station and power fields of a new Field Day event.
 */
function fillFieldDayStation(object $page, string $callsign): void
{
    $fieldDay = EventType::where('code', 'FD')->value('id');
    $classA = OperatingClass::where('event_type_id', $fieldDay)->where('code', 'A')->value('id');

    $page->type('[wire\\:model="callsign"]', $callsign)
        ->select('select[wire\\:model\\.live="section_id"]', (string) Section::where('code', 'CT')->value('id'))
        ->click("input[wire\\:model\\.live=\"operating_class_id\"][value=\"{$classA}\"]");
    $page->wait(0.5);
    $count = '[wire\\:model\\.live\\.debounce\\.300ms="transmitter_count"]';
    $page->clear($count)->type($count, '1');

    // The spinner arrows change the count without leaving the field; the exchange follows.
    $page->keys($count, 'ArrowUp');
    waitForScript($page, "document.querySelector('[data-testid=\"entry-exchange\"]').textContent.includes('2A CT')");
    submitStep($page);

    $page->type('[wire\\:model\\.blur\\.live="max_power_watts"]', '100')
        ->check('[wire\\:model\\.live="uses_commercial_power"]');
    $page->wait(0.8);

    // Power, then the optional Location and Visitors steps, then Create Event on Review.
    foreach (range(1, 4) as $step) {
        submitStep($page);
    }
}

it('keeps a typed year that differs from the name after saving and editing the name', function () {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = openFormAt('/events/create', 360, 740, true);
    pickEventType($page, EventType::where('code', 'FD')->value('id'));
    waitForValue($page, EVENT_RULES, '2026');
    $page->typeSlowly(EVENT_NAME, 'Field Day 2025 Encore', 40);
    waitForValue($page, EVENT_YEAR, '2025');
    $page->type(EVENT_YEAR, '2026');
    leaveField($page, EVENT_YEAR);
    waitForValue($page, EVENT_RULES, '2026');
    submitStep($page);
    fillFieldDayStation($page, 'N1ENC');
    $page->assertPathIs('/events');

    $event = Event::where('name', 'Field Day 2025 Encore')->firstOrFail();
    expect($event->year)->toBe(2026);

    // Back on the edit page, renaming the event keeps the year that was typed.
    $page = openFormAt("/events/{$event->id}/edit", 360, 740, true);
    $page->assertValue(EVENT_YEAR, '2026');
    $page->clear(EVENT_NAME)->typeSlowly(EVENT_NAME, 'Field Day 2025 Encore Night', 40);
    $page->wait(1.5);
    $page->assertValue(EVENT_YEAR, '2026')->assertValue(EVENT_RULES, '2026');
    $page->click(SUBMIT);
    $page->assertPathIs('/events');

    expect($event->fresh()->year)->toBe(2026)
        ->and($event->fresh()->name)->toBe('Field Day 2025 Encore Night');
});

it('keeps a scoring rules version picked by hand when the year changes', function () {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = openFormAt('/events/create', 1280, 800, false);
    pickEventType($page, EventType::where('code', 'FD')->value('id'));
    waitForValue($page, EVENT_RULES, '2026');

    $page->select(EVENT_RULES, '2025');
    $page->wait(0.8);
    $page->typeSlowly(EVENT_NAME, 'Field Day 2026', 40);
    $page->wait(1.2);
    $page->assertValue(EVENT_YEAR, '2026')->assertValue(EVENT_RULES, '2025');

    $page->type(EVENT_YEAR, '2025');
    leaveField($page, EVENT_YEAR);
    $page->wait(1);
    $page->assertValue(EVENT_RULES, '2025')->assertNoJavaScriptErrors();
    LayoutAudit::assertClean($page);
});

it('shows and saves start and end dates in a phone\'s own date picker for another year', function () {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    // A date in another year than the phone's clock is what used to leave the field blank.
    $event = $scene->event;
    $event->update([
        'start_time' => now()->addYear()->setTime(16, 0),
        'end_time' => now()->addYear()->addDay()->setTime(21, 59),
    ]);
    $event->refresh();

    // An Android user agent makes flatpickr hand off to the browser's own picker.
    $page = visit("/events/{$event->id}/edit")
        ->withUserAgent('Mozilla/5.0 (Android 14; Mobile; rv:133.0) Gecko/133.0 Firefox/133.0')
        ->on()->mobile()
        ->resize(360, 740);

    $nativeStart = 'document.querySelector('.json_encode(EVENT_START).').nextElementSibling';
    $nativeEnd = 'document.querySelector('.json_encode(EVENT_END).').nextElementSibling';
    waitForScript($page, "{$nativeStart}?.matches('input.flatpickr-mobile') && {$nativeEnd}?.matches('input.flatpickr-mobile')");
    waitForScript($page, "{$nativeStart}.value === '{$event->start_time->format('Y-m-d\\TH:i')}'");
    waitForScript($page, "{$nativeEnd}.value === '{$event->end_time->format('Y-m-d\\TH:i')}'");

    // Picking a new end in the native picker reaches the form.
    $newEnd = $event->end_time->copy()->addHour();
    $page->script("() => { const el = {$nativeEnd}; el.value = '{$newEnd->format('Y-m-d\\TH:i')}'; el.dispatchEvent(new Event('change', { bubbles: true })); }");
    waitForValue($page, EVENT_END, $newEnd->format('Y-m-d H:i'));
    $page->assertNoJavaScriptErrors();
});

it('lays out every setup step cleanly', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = openFormAt("/events/{$scene->event->id}/edit", $width, $height, $touch);

    foreach (['event', 'station', 'power', 'location', 'visitors', 'review'] as $step) {
        if ($step !== 'event') {
            openStep($page, $step);
        }

        $page->wait(0.3)->screenshot(true, "setup-step-{$step}-{$width}");
        LayoutAudit::assertClean($page);
    }

    $page->assertNoJavaScriptErrors();
})->with([
    'phone 360' => [360, 740, true],
    'tablet 810' => [810, 1080, true],
    'desktop 1280' => [1280, 800, false],
]);

/**
 * Moves a linked site to next week and clears the second call's log, so its
 * callsign fields are still editable, as they are while a club sets up.
 */
function upcomingLinkedSite(): FieldDayScene
{
    $primary = FieldDayScene::create();
    $second = $primary->linkSecondCallsign();

    foreach ([$primary->event, $second->event] as $event) {
        $event->update([
            'start_time' => now()->addDays(7),
            'end_time' => now()->addDays(8),
            'setup_allowed_from' => now()->addDays(6),
        ]);
    }
    Contact::where('event_configuration_id', $second->config->id)->delete();

    return $second;
}

it('refuses a callsign the other event at the site already uses', function (int $width, int $height, bool $touch) {
    $second = upcomingLinkedSite();
    $this->actingAs($second->admin);

    $page = openFormAt("/events/{$second->event->id}/edit", $width, $height, $touch);
    $page->assertEnabled('[wire\\:model="callsign"]');
    $page->clear('[wire\\:model="callsign"]')->type('[wire\\:model="callsign"]', 'W1AW');
    $page->click(SUBMIT);
    $page->assertSee('This callsign is already in use at this site');
    $page->assertPathIs("/events/{$second->event->id}/edit");

    $error = $page->script(<<<'JS'
        () => {
            const input = document.querySelector('[wire\\:model="callsign"]');
            const fieldset = input.closest('fieldset');
            return fieldset?.textContent.includes('already in use at this site') ?? false;
        }
        JS);
    expect($error)->toBeTrue('The error should sit with the Station Callsign field');
    $page->wait(1)->screenshot(false, "dupe-callsign-{$width}");
    expect($second->config->fresh()->callsign)->toBe('K1ABC');
})->with([
    'phone 360' => [360, 740, true],
    'desktop 1280' => [1280, 800, false],
]);

it('lists the other callsigns at the site in Station Configuration', function (int $width, int $height, bool $touch) {
    $second = upcomingLinkedSite();
    $this->actingAs($second->admin);

    $page = openFormAt("/events/{$second->event->linked_event_id}/edit", $width, $height, $touch);
    openStep($page, 'station');
    $page->assertValue('[data-testid="site-callsign-row"] [wire\\:model="siteCallsigns.0.callsign"]', 'K1ABC');
    $page->script("() => document.querySelector('[data-testid=\"site-callsigns\"]').scrollIntoView({ block: 'center' })");
    $page->wait(0.3)->screenshot(false, "site-callsigns-{$width}");
    LayoutAudit::assertClean($page);

    $page->click('[data-testid="add-site-callsign"]');
    $page->wait(0.8)->assertVisible('[wire\\:model="siteCallsigns.1.callsign"]');
    $page->script("() => document.querySelector('[data-testid=\"add-site-callsign\"]').scrollIntoView({ block: 'center' })");
    $page->wait(0.3)->screenshot(false, "site-callsigns-added-{$width}");
    LayoutAudit::assertClean($page);
})->with([
    'phone 360' => [360, 740, true],
    'desktop 1280' => [1280, 800, false],
]);

it('opens a newly added callsign\'s settings from its row before the form is saved', function (int $width, int $height, bool $touch) {
    $second = upcomingLinkedSite();
    $primaryId = $second->event->linked_event_id;
    $this->actingAs($second->admin);

    $page = openFormAt("/events/{$primaryId}/edit", $width, $height, $touch);
    openStep($page, 'station');
    $page->click('[data-testid="add-site-callsign"]');
    $page->wait(0.8)->type('[wire\\:model="siteCallsigns.1.callsign"]', 'N1TRD');
    $page->select('select[wire\\:model\\.live="siteCallsigns.1.operating_class_id"]', (string) $second->config->operating_class_id);
    $page->wait(0.8);

    $button = '[data-testid="site-callsign-row"] button[wire\\:click^="configureSiteCallsign"]';
    $page->assertVisible($button);
    $page->script("() => document.querySelector('[data-testid=\\\"add-site-callsign\\\"]').scrollIntoView({ block: 'center' })");
    $page->wait(0.3)->screenshot(false, "site-callsign-new-row-{$width}");
    LayoutAudit::assertClean($page);

    $page->click($button);
    waitForScript($page, "location.pathname !== '/events/{$primaryId}/edit'");
    $third = EventConfiguration::where('callsign', 'N1TRD')->firstOrFail()->event;
    $page->assertPathIs("/events/{$third->id}/edit")->assertNoJavaScriptErrors();
    expect($third->linked_event_id)->toBe($primaryId);
})->with([
    'phone 360' => [360, 740, true],
    'desktop 1280' => [1280, 800, false],
]);

it('shows a linked callsign where its shared settings live', function (int $width, int $height, bool $touch) {
    $second = upcomingLinkedSite();
    $this->actingAs($second->admin);

    $page = openFormAt("/events/{$second->event->id}/edit", $width, $height, $touch);
    $page->assertSeeIn('[data-testid="site-entry-note"]', 'K1ABC runs at the same site as W1AW')
        ->assertDontSee('Event Location')
        ->assertDontSee('Enable Guestbook');
    $page->screenshot(false, "site-entry-{$width}");
    LayoutAudit::assertClean($page);
})->with([
    'phone 360' => [360, 740, true],
    'desktop 1280' => [1280, 800, false],
]);

it('refuses a GOTA callsign the other event at the site already uses', function () {
    $second = upcomingLinkedSite();
    $this->actingAs($second->admin);

    $page = openFormAt("/events/{$second->event->id}/edit", 360, 740, true);
    openStep($page, 'power');
    $page->check('[wire\\:model\\.live="has_gota_station"]');
    $page->assertVisible('[wire\\:model="gota_callsign"]');
    $page->type('[wire\\:model="gota_callsign"]', 'W1AW');
    $page->click(SUBMIT);
    $page->assertSee('This callsign is already in use at this site');

    $error = $page->script(<<<'JS'
        () => document.querySelector('[wire\\:model="gota_callsign"]').closest('fieldset')?.textContent.includes('already in use at this site') ?? false
        JS);
    expect($error)->toBeTrue('The error should sit with the GOTA Callsign field');
    $page->wait(1)->screenshot(false, 'dupe-gota-callsign');

    $config = $second->config->fresh();
    expect($config->gota_callsign)->toBeNull()
        ->and((bool) $config->has_gota_station)->toBeFalse();
});

it('offers to save an existing event location and lists it once saved', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $scene->config->update([
        'grid_square' => 'FN31pr',
        'latitude' => 41.7147,
        'longitude' => -72.7272,
        'city' => 'Newington',
        'state' => 'CT',
        'talk_in_frequency' => '146.52 MHz FM',
    ]);
    $this->actingAs($scene->admin);

    // The offer is there on load, before any field is touched.
    $page = openFormAt("/events/{$scene->event->id}/edit", $width, $height, $touch);
    openStep($page, 'location');
    $page->assertVisible('[data-testid="saved-location-offer"]')
        ->assertSee('Save this location for next time');

    // It sits in the Event Location card on the Location step, next to the fields it saves.
    $placement = $page->script(<<<'JS'
        () => {
            const offer = document.querySelector('[data-testid="saved-location-offer"]');
            const card = offer.closest('.card');

            return {
                card: card?.querySelector('.card-title, [class*="text-xl"], h2')?.textContent.trim() ?? card?.textContent.trim().slice(0, 30),
                step: offer.closest('[data-step]')?.dataset.step,
            };
        }
        JS);
    expect($placement['card'])->toStartWith('Event Location')
        ->and($placement['step'])->toBe('location');

    $page->check('[data-testid="saved-location-offer"] input[type="checkbox"]');
    waitForValue($page, '[wire\\:model="newLocationName"]', 'Newington');
    $page->clear('[wire\\:model="newLocationName"]')->type('[wire\\:model="newLocationName"]', 'Newington HQ');
    $page->screenshot(false, "location-offer-{$width}");
    $page->click(SUBMIT);
    $page->assertPathIs('/events')->assertNoJavaScriptErrors();

    $saved = SavedLocation::where('name', 'Newington HQ')->firstOrFail();
    expect($saved->grid_square)->toBe('FN31pr')
        ->and($saved->city)->toBe('Newington')
        ->and((float) $saved->latitude)->toBe(41.7147);

    $page = openFormAt('/events/locations', $width, $height, $touch);
    $page->assertSee('Newington HQ')->assertNoJavaScriptErrors();
    $page->screenshot(false, "saved-locations-{$width}");
    LayoutAudit::assertClean($page);

    // Back on the event, the picker has it and the offer is gone.
    $page = openFormAt("/events/{$scene->event->id}/edit", $width, $height, $touch);
    $options = $page->script(<<<'JS'
        () => [...document.querySelectorAll('[data-testid="saved-location-picker"] option')].map((o) => o.textContent.trim())
        JS);
    expect($options)->toContain('Newington HQ');
    $page->assertNotPresent('[data-testid="saved-location-offer"]');
})->with([
    'phone 360' => [360, 740, true],
    'desktop 1280' => [1280, 800, false],
]);

it('keeps the setup when saved locations are managed in another tab', function () {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = openFormAt("/events/{$scene->event->id}/edit", 360, 740, true);
    openStep($page, 'location');
    $link = $page->script(<<<'JS'
        () => document.querySelector('[data-testid="saved-location-picker"] a').target
        JS);
    expect($link)->toBe('_blank');

    // A location added in the other tab shows up when this tab comes back, still on Location.
    SavedLocation::factory()->create(['name' => 'Riverside Park']);
    $page->script("() => document.dispatchEvent(new Event('visibilitychange'))");
    waitForScript($page, "[...document.querySelectorAll('[data-testid=\"saved-location-picker\"] option')].some((o) => o.textContent.includes('Riverside Park'))");
    $page->assertVisible('[data-step="location"]')->assertNoJavaScriptErrors();
});

function enrollBrowserTo(Station $station, User $by, int $width, int $height, bool $touch): object
{
    $token = str_repeat('b', 64);
    StationDevice::create([
        'station_id' => $station->id,
        'token_hash' => StationDevice::hashToken($token),
        'name' => 'Phone tent laptop',
        'enrolled_by_user_id' => $by->id,
    ]);
    $cookie = encrypt(CookieValuePrefix::create(StationMode::COOKIE, app('encrypter')->getKey()).$token, false);

    $page = openFormAt('/login', $width, $height, $touch);
    $page->script("() => { document.cookie = 'station_device={$cookie}; path=/'; location.href = '/station-mode'; }");
    $page->wait(1.5);

    return $page;
}

/**
 * The callsign marked current in the event menu's switcher, and the brand.
 *
 * @return array{current: ?string, brand: string}
 */
function currentCallsign(object $page): array
{
    return $page->script(<<<'JS'
        () => ({
            current: document.querySelector('fieldset button[aria-current="true"]')?.textContent.trim() ?? null,
            brand: [...document.querySelectorAll('header')].map((h) => h.innerText).join(' | '),
        })
        JS);
}

/**
 * Signs in on the login page with a callsign and the factory password.
 */
function signInAs(object $page, string $callsign): void
{
    $page->navigate('/login')
        ->type('input[name="email"]', $callsign)
        ->type('input[name="password"]', 'password')
        ->click('form[method="POST"] button[type="submit"]:not([aria-label])');
    $page->assertPathIsNot('/login');
}

it('stays on the station callsign after a walk-up session ends and a captain signs in', function (int $width, int $height, bool $touch) {
    $primary = FieldDayScene::create();
    $second = $primary->linkSecondCallsign();
    User::factory()->create(['call_sign' => 'KB1WLK', 'first_name' => 'Wanda', 'last_name' => 'Walker'])->syncRoles(['Operator']);

    $page = enrollBrowserTo($second->station, $primary->admin, $width, $height, $touch);
    $page->assertPathIs('/station-mode')->assertSee('Phone 2');

    $page->type('[wire\\:model\\.live\\.debounce\\.400ms="callSign"]', 'kb1wlk')
        ->click('button[type="submit"]:has-text("Start Logging")');
    $page->assertPathIs('/logging')->assertSee('Phone 2')->assertDontSee('Phone 1');
    $page->screenshot(false, "station-mode-session-{$width}");

    // The walk-up operator signs out; the browser goes back to the station's landing page.
    $page->click('[data-station-mode-controls] button[type="submit"]:visible');
    $page->assertPathIs('/station-mode')->assertSee('Start Logging');

    signInAs($page, 'W1AW');
    $page->navigate('/');
    $state = currentCallsign($page);
    $page->screenshot(false, "station-mode-after-signin-{$width}");

    expect($state['current'])->toBe('K1ABC')
        ->and($state['brand'])->toContain('K1ABC');
})->with([
    'phone 360' => [360, 740, true],
    'desktop 1280' => [1280, 800, false],
]);

it('stays on the station callsign after a captain takes the browser out of station mode', function () {
    $primary = FieldDayScene::create();
    $second = $primary->linkSecondCallsign();

    $page = enrollBrowserTo($second->station, $primary->admin, 360, 740, true);
    $page->click('button:has-text("Station captain: exit station mode")');
    $page->assertSee('A station captain or administrator must enter their email and password');
    $page->type('.modal-box input[type="email"]', $primary->admin->email)
        ->type('.modal-box input[type="password"]', 'password')
        ->click('.modal-box button:has-text("Exit Station Mode")');
    $page->assertPathIs('/login');

    expect(StationDevice::first()->revoked_at)->not->toBeNull();

    signInAs($page, 'W1AW');
    $page->navigate('/');
    $state = currentCallsign($page);
    $page->screenshot(false, 'station-mode-revoked-signin');

    expect($state['current'])->toBe('K1ABC')
        ->and($state['brand'])->toContain('K1ABC');
});

/**
 * Taps a callsign in the event menu, opening the drawer first on a phone,
 * and waits for the page to come back on that callsign.
 */
function switchCallsign(object $page, string $callsign, bool $phone): void
{
    if ($phone) {
        $page->click('button[aria-label="Navigation menu"]');
        $page->wait(0.5);
    }

    $page->click("#main-drawer-panel fieldset button:has-text(\"{$callsign}\")");
    waitForScript($page, "document.querySelector('fieldset button[aria-current=\"true\"]')?.textContent.trim() === '{$callsign}'");
    $page->wait(0.5);
}

/**
 * What the header, countdown bar and event menu say about the event.
 *
 * @return array{current: ?string, header: string, menu: string, brand: string}
 *
 * The header text includes the notification menu, which names callsigns too.
 */
function siteHeadings(object $page): array
{
    return $page->script(<<<'JS'
        () => ({
            current: document.querySelector('fieldset button[aria-current="true"]')?.textContent.trim() ?? null,
            header: [...document.querySelectorAll('header')].map((h) => h.textContent.replace(/\s+/g, ' ')).join(' | '),
            menu: document.querySelector('#main-drawer-panel button[aria-expanded]')?.textContent.replace(/\s+/g, ' ').trim() ?? '',
            brand: [...document.querySelectorAll('a[href="/"]')].filter((a) => a.offsetParent !== null).map((a) => a.innerText.replace(/\s+/g, ' ').trim()).join(' | '),
        })
        JS);
}

it('switches between the callsigns at a site with one site name', function (int $width, int $height, bool $touch) {
    $primary = FieldDayScene::create();
    $second = $primary->linkSecondCallsign();
    // The scene leaves the admin running a station at both calls; with one
    // open, the station picker would jump straight back to it.
    $primary->session->update(['end_time' => now()]);
    $second->session->update(['end_time' => now()]);
    $this->actingAs($primary->admin);
    $phone = $width < 1024;

    $page = openFormAt('/', $width, $height, $touch);
    $before = siteHeadings($page);
    expect($before['current'])->toBe('W1AW')
        ->and($before['header'])->toContain('W1AW')
        ->and($before['header'])->toContain('Field Day 2026 Browser Test')
        ->and($before['menu'])->toContain('Field Day 2026 Browser Test');

    switchCallsign($page, 'K1ABC', $phone);
    $after = siteHeadings($page);
    $page->screenshot(false, "switch-k1abc-{$width}");

    expect($after['current'])->toBe('K1ABC')
        ->and($after['header'])->toContain('K1ABC')
        ->and($after['brand'])->toContain('W1AW')
        ->and($after['brand'])->not->toContain('K1ABC')
        ->and($after['header'])->toContain('Field Day 2026 Browser Test · K1ABC')
        ->and($after['header'])->not->toContain('Second Call')
        ->and($after['menu'])->toContain('Field Day 2026 Browser Test')
        ->and($after['menu'])->not->toContain('Second Call');

    // Pages follow the switch.
    $page->navigate('/logging')->assertSee('Phone 2')->assertSee('CW 2')->assertDontSee('Digital 1');
    $page->navigate('/stations')->assertSee('Phone 2')->assertDontSee('Digital 1');

    // Switching back from a page keeps you on it, now on the other call.
    switchCallsign($page, 'W1AW', $phone);
    $page->assertPathIs('/stations')->assertSee('Digital 1')->assertDontSee('CW 2');
    $back = siteHeadings($page);
    $page->screenshot(false, "switch-w1aw-{$width}");
    expect($back['header'])->toContain('Field Day 2026 Browser Test · W1AW')
        ->and($back['header'])->not->toContain('· K1ABC');
    $page->assertNoJavaScriptErrors();
})->with([
    'phone 360' => [360, 740, true],
    'desktop 1280' => [1280, 800, false],
]);

/**
 * The countdown bar's site name and callsign as shown at this width: the
 * text of each visible part, and whether any of it is cut off.
 *
 * @return list<array{text: string, cut: bool, right: float}>
 */
function countdownTitle(object $page): array
{
    return $page->script(<<<'JS'
        () => [...document.querySelectorAll('[data-countdown-site], [data-countdown-callsign]')]
            .filter((el) => el.offsetParent !== null)
            .map((el) => ({
                text: el.textContent.replace(/\s+/g, ' ').trim(),
                cut: el.scrollWidth > el.clientWidth + 1,
                right: el.getBoundingClientRect().right,
            }))
        JS);
}

it('keeps the callsign in the countdown bar when the site name is cut short', function (int $width, int $height, bool $touch) {
    $primary = FieldDayScene::create();
    $primary->linkSecondCallsign();
    $this->actingAs($primary->admin);

    $page = openFormAt('/', $width, $height, $touch);
    $page->wait(0.5);
    $parts = countdownTitle($page);
    $page->screenshot(false, "countdown-callsign-{$width}");

    if ($width >= 1024 && $width < 1280) {
        // The brand beside the bar names the event, so the bar leaves it out.
        expect($parts)->toBe([]);
    } else {
        $callsign = collect($parts)->firstWhere('text', '· W1AW');
        expect($callsign)->not->toBeNull('The callsign should show on its own')
            ->and($callsign['cut'])->toBeFalse()
            ->and($callsign['right'])->toBeLessThanOrEqual($width);
        expect(collect($parts)->pluck('text'))->toContain('Field Day 2026 Browser Test');
    }
    LayoutAudit::assertClean($page);
})->with([
    'phone 360' => [360, 740, true],
    'tablet 1024' => [1024, 768, false],
    'desktop 1280' => [1280, 800, false],
    'desktop 1440' => [1440, 900, false],
]);

it('shows an unlinked event name in the countdown bar as before', function (int $width, int $height, bool $touch) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = openFormAt('/', $width, $height, $touch);
    $page->wait(0.5);
    $page->screenshot(false, "countdown-unlinked-{$width}");

    $parts = countdownTitle($page);
    expect(collect($parts)->pluck('text')->all())->toBe(['Field Day 2026 Browser Test'])
        ->and($page->script('() => document.querySelectorAll("[data-countdown-callsign]").length'))->toBe(0);
    LayoutAudit::assertClean($page);
})->with([
    'phone 360' => [360, 740, true],
    'desktop 1280' => [1280, 800, false],
]);

it('adds a third callsign in Station Configuration and switches to it', function () {
    $primary = FieldDayScene::create();
    $second = $primary->linkSecondCallsign();
    $primary->session->update(['end_time' => now()]);
    $second->session->update(['end_time' => now()]);
    $radio = Equipment::whereNotNull('owner_organization_id')->orderBy('make')->orderBy('model')->firstOrFail();
    EquipmentEvent::factory()->create(['equipment_id' => $radio->id, 'event_id' => $second->event->id, 'station_id' => null]);
    $this->actingAs($primary->admin);

    $page = openFormAt("/events/{$primary->event->id}/edit", 360, 740, true);
    openStep($page, 'station');
    $page->click('[data-testid="add-site-callsign"]');
    $page->wait(0.8)->type('[wire\\:model="siteCallsigns.1.callsign"]', 'N1TRD');
    $page->select('select[wire\\:model\\.live="siteCallsigns.1.operating_class_id"]', (string) $primary->config->operating_class_id);
    $page->wait(0.8);
    $page->click(SUBMIT);
    $page->assertPathIs('/events')->assertNoJavaScriptErrors();

    $third = EventConfiguration::where('callsign', 'N1TRD')->firstOrFail()->event;
    expect($third->linked_event_id)->toBe($primary->event->id);

    // All three calls are in the switcher, and switching to the new one works.
    $page->navigate('/');
    $calls = $page->script(<<<'JS'
        () => [...document.querySelectorAll('#main-drawer-panel fieldset button')].map((b) => b.textContent.trim())
        JS);
    expect($calls)->toEqualCanonicalizing(['W1AW', 'K1ABC', 'N1TRD']);
    switchCallsign($page, 'N1TRD', true);
    $headings = siteHeadings($page);
    $page->screenshot(false, 'third-call-switched');
    expect($headings['header'])->toContain('Field Day 2026 Browser Test · N1TRD')
        ->and($headings['menu'])->toContain('Field Day 2026 Browser Test');
    $page->navigate('/logging')->assertDontSee('Phone 2')->assertDontSee('Phone 1');
    $page->screenshot(false, 'third-call-logging');

    // Gear already at both other calls: the warning names both.
    $page->navigate("/events/{$third->id}/equipment");
    $page->click('button:has-text("Commit Club Equipment")');
    $page->wait(0.8)->assertVisible('.modal-box select[wire\\:model="commitEquipmentId"]');
    $page->select('.modal-box select[wire\\:model="commitEquipmentId"]', (string) $radio->id);
    $page->click('.modal-box button[type="submit"]');
    $page->assertSee('Also committed to the events for W1AW and K1ABC.')
        ->assertSee("ARRL rule 6.2 doesn't allow a radio to be used under more than one callsign.");
    $page->screenshot(false, 'third-call-equipment-warning');
});

it('asks what to delete when other callsigns share the site', function (int $width, int $height, bool $touch) {
    $second = upcomingLinkedSite();
    $this->actingAs($second->admin);
    $primary = $second->event->linkedTo;

    $page = openFormAt("/events/{$primary->id}", $width, $height, $touch);
    $page->click('button[wire\\:click="delete"]');
    $page->wait(0.8)->assertVisible('[data-testid="site-delete-choices"]');
    $page->assertSee('K1ABC takes over the site\'s volunteer schedule');
    $page->screenshot(false, "site-delete-{$width}");
    LayoutAudit::assertClean($page);

    $page->click('[data-testid="site-delete-choices"] button[wire\\:click="deleteWholeSite"]');
    $page->wait(0.8)->assertSee('Check the box to remove every callsign at this site.');
    expect(Event::find($primary->id))->not->toBeNull();
})->with([
    'phone 360' => [360, 740, true],
    'desktop 1280' => [1280, 800, false],
]);
