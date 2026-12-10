<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\VisitorCategory;
use App\Models\BulletinScheduleEntry;
use App\Models\Equipment;
use App\Models\EquipmentEvent;
use App\Models\EventInterest;
use App\Models\GuestbookEntry;
use App\Models\Shift;
use App\Models\W1awBulletin;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Browser\Support\FieldDayScene;
use Tests\Browser\Support\LayoutAudit;

/*
 * What linked events at one site share, driven through the real UI: the
 * get-ready checklist, weather, the guestbook and its bonuses, the bulletin
 * schedule, the shared page titles, and the interest form once shifts open.
 */

/**
 * Opens a path as a phone (360, touch) or a desktop (1280, mouse).
 */
function sharedVisit(string $path, bool $phone = true): object
{
    $page = visit($path);

    return $phone
        ? $page->on()->mobile()->resize(360, 740)
        : $page->on()->desktop()->resize(1280, 800);
}

/**
 * Waits until a JavaScript expression is truthy in the page, polling for up
 * to $seconds (under Playwright's 5 second script timeout), and fails with
 * $what when it never is.
 */
function sharedWaitUntil(object $page, string $expression, string $what, float $seconds = 4.5): void
{
    $ms = (int) ($seconds * 1000);
    $ok = $page->script("async () => {
        const deadline = Date.now() + {$ms};
        while (Date.now() < deadline) {
            try { if ({$expression}) { return true; } } catch (e) {}
            await new Promise((resolve) => setTimeout(resolve, 100));
        }
        return false;
    }");

    if (! $ok) {
        $page->screenshot(true, 'shared-timeout');
    }

    expect($ok)->toBeTrue("Timed out waiting for {$what} on ".$page->url());
}

/**
 * Waits for text to be visible somewhere on the page.
 */
function sharedWaitForText(object $page, string $text, float $seconds = 4.5): void
{
    sharedWaitUntil($page, 'document.body.innerText.includes('.json_encode($text).')', "\"{$text}\"", $seconds);
}

/**
 * Switches the browser to another callsign at the site with the sidebar's
 * callsign buttons, opening the menu drawer first on a phone.
 */
function sharedSwitchCallsign(object $page, string $callsign, bool $phone = true): void
{
    if ($phone) {
        // A toast from the last action can sit over the menu button for a few seconds.
        sharedWaitUntil($page, '(() => { const b = document.querySelector(\'[aria-label="Navigation menu"]\'); const r = b.getBoundingClientRect(); return b.contains(document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2)); })()', 'the menu button to be uncovered', 4.9);
        $page->click('[aria-label="Navigation menu"]');
    }

    $page->click('#main-drawer-panel fieldset button:has-text("'.$callsign.'")');

    sharedWaitUntil(
        $page,
        '[...document.querySelectorAll(\'#main-drawer-panel fieldset button[aria-current="true"]\')].some((b) => b.textContent.trim() === '.json_encode($callsign).')',
        "{$callsign} to become the current callsign",
    );
}

/**
 * Fills a flatpickr field by its wire:model name. Phones get flatpickr's
 * native picker input (YYYY-MM-DDTHH:MM); elsewhere the visitor types into
 * the text field (YYYY-MM-DD HH:MM).
 */
function sharedFillPicker(object $page, string $model, string $value): void
{
    $id = 'picker-'.$model;
    $native = $page->script('() => {
        const input = [...document.querySelectorAll("input")].find((el) => el.getAttribute("wire:model") === '.json_encode($model).');
        const mobile = input.parentElement.querySelector(".flatpickr-mobile");
        (mobile ?? input).id = '.json_encode($id).';
        return mobile !== null;
    }');

    $page->type('#'.$id, $native ? str_replace(' ', 'T', $value) : $value);
    $page->keys('#'.$id, 'Tab');
}

/**
 * A CSS selector for the field bound to a Livewire property, such as
 * `input[wire:model="email"]` with the colon (and any dots) escaped.
 */
function sharedModel(string $model, string $tag = '', string $directive = 'wire:model'): string
{
    return $tag.'['.str_replace([':', '.'], ['\\:', '\\.'], $directive).'="'.$model.'"]';
}

/**
 * The visible text of the element with the given wire:key, or null.
 */
function sharedKeyedText(object $page, string $key): ?string
{
    return $page->script('() => [...document.querySelectorAll("*")].find((el) => el.getAttribute("wire:key") === '.json_encode($key).')?.innerText ?? null');
}

/**
 * Lets Livewire file uploads work under the browser plugin's test server.
 * Livewire stores test uploads on a `tmp-for-tests` disk, and the server
 * keeps a multipart field named `files[]` flat where PHP nests it into a
 * `files` list, so the upload endpoint would find no file. Fake the disk
 * and nest the field the way PHP would before the route runs.
 */
function sharedNestUploadedFiles(): void
{
    Storage::fake('tmp-for-tests');

    app('events')->listen(RouteMatched::class, function (RouteMatched $event): void {
        $file = $event->request->files->get('files[]');

        if ($file !== null) {
            $event->request->files->remove('files[]');
            $event->request->files->set('files', [$file]);
        }
    });
}

/**
 * The selector for the event form's setup-step button that opens a step.
 * Edit mode starts on the first step and keeps the others hidden.
 */
function sharedSetupStep(string $step): string
{
    return '[data-testid="setup-steps"] button[wire\\:click="goToStep(\''.$step.'\')"]';
}

/**
 * The get-ready checklist as label => done.
 *
 * @return array<string, bool>
 */
function sharedChecklist(object $page): array
{
    return $page->script('() => Object.fromEntries([...document.querySelectorAll(".card-body .space-y-3 > div")]
        .map((row) => [row.querySelector(".flex-1").innerText.trim(), row.classList.contains("bg-success/5")]))');
}

it('ticks the get-ready checklist on a linked event for setup done on the primary', function () {
    $primary = FieldDayScene::upcoming();
    $second = $primary->linkSecondCallsign();
    $radio = Equipment::factory()->create(['owner_user_id' => $primary->admin->id, 'make' => 'Yaesu', 'model' => 'FT-991A']);
    $this->actingAs($primary->admin)->withSession(['viewing_event_id' => $primary->event->id]);

    // Nothing is set up yet on either callsign.
    $page = sharedVisit('/');
    sharedWaitForText($page, 'Setup Checklist');
    expect(sharedChecklist($page))->toMatchArray([
        'Interest form opened' => false,
        'Equipment inventoried' => false,
        'Shifts scheduled' => false,
        'W1AW Bulletin schedule set up' => false,
    ]);

    // Open the interest form.
    $page->navigate('/schedule/manage?tab=interest');
    sharedWaitForText($page, 'Accept interest responses');
    $page->click('input[wire\\:model\\.live="formEnabled"]');
    sharedWaitForText($page, 'Copy link');
    expect($primary->config->fresh()->interest_form_enabled)->toBeTrue();

    // Commit a radio to W1AW's event.
    $page->navigate('/equipment');
    $page->click('[aria-label="Actions for Yaesu FT-991A"]:visible');
    $page->click('li:visible:has-text("Commit to Event")');
    sharedWaitForText($page, 'Commit Equipment to Event');
    $page->assertSelected('select[wire\\:model="commitEventId"]', (string) $primary->event->id);
    $page->click('button[type="submit"]:has-text("Commit Equipment")');
    sharedWaitUntil($page, '!document.body.innerText.includes("Commit Equipment to Event")', 'the commit modal to close');
    expect(EquipmentEvent::where('equipment_id', $radio->id)->value('event_id'))->toBe($primary->event->id);

    // Add a bulletin schedule entry.
    $page->navigate('/w1aw-bulletin');
    sharedWaitForText($page, 'Add Transmission');
    sharedFillPicker($page, 'scheduleScheduledAt', now()->addDays(3)->utc()->format('Y-m-d').' 01:00');
    $page->select('select[wire\\:model="scheduleMode"]', 'cw');
    $page->type('input[wire\\:model="scheduleFrequencies"]', '7.0475, 14.0475');
    $page->click('button:has-text("Add Transmission")');
    sharedWaitForText($page, '7.0475, 14.0475');
    expect(BulletinScheduleEntry::where('event_id', $primary->event->id)->count())->toBe(1);

    // Schedule a shift.
    $page->navigate('/schedule/manage');
    $page->click('button:visible:has-text("Add Shift")');
    sharedWaitForText($page, 'Save Shift');
    $page->select('.modal-box select[wire\\:model="shiftRoleId"]', 'Public Greeter');
    $day = now()->addDays(3)->format('Y-m-d');
    sharedFillPicker($page, 'shiftStartTime', "{$day} 14:00");
    sharedFillPicker($page, 'shiftEndTime', "{$day} 16:00");
    $page->click('.modal-box button:has-text("Save Shift")');
    sharedWaitForText($page, '14:00 - 16:00');
    expect(Shift::where('event_configuration_id', $primary->config->id)->count())->toBe(1);

    // On K1ABC, everything the site shares shows as done.
    $page->navigate('/');
    sharedWaitForText($page, 'Setup Checklist');
    sharedSwitchCallsign($page, 'K1ABC');
    sharedWaitForText($page, 'Setup Checklist');
    expect(sharedChecklist($page))->toMatchArray([
        'Interest form opened' => true,
        'Equipment inventoried' => true,
        'Shifts scheduled' => true,
        'W1AW Bulletin schedule set up' => true,
    ]);
    $page->assertSee($second->event->name)->assertNoJavaScriptErrors();
    LayoutAudit::assertClean($page);
});

it('shows the primary event\'s location and forecast on a linked event', function () {
    // The site has no internet: every Open-Meteo or NWS call fails.
    Http::fake(fn () => throw new ConnectionException('No route to host'));
    $primary = FieldDayScene::create();
    $second = $primary->linkSecondCallsign();
    $this->actingAs($primary->admin)->withSession(['viewing_event_id' => $primary->event->id]);

    // Set the location on W1AW's event; K1ABC follows it.
    $page = sharedVisit('/events/'.$primary->event->id.'/edit');
    $page->click(sharedSetupStep('location'));
    sharedWaitForText($page, 'Event Location');
    $field = fn (string $name): string => sharedModel($name, 'input', 'wire:model.blur.live');
    $page->type($field('latitude'), '41.7148')
        ->type($field('longitude'), '-72.7271')
        ->type($field('city'), 'Newington')
        ->type($field('state'), 'CT');
    $page->keys($field('state'), 'Tab');
    $page->click('button[type="submit"]:has-text("Update Event")');
    sharedWaitUntil($page, '!location.pathname.endsWith("/edit")', 'the event to save');

    expect($primary->config->fresh())
        ->latitude->toEqual(41.7148)
        ->city->toBe('Newington')
        ->and($second->config->fresh()->latitude)->toEqual(41.7148);

    // K1ABC's weather is the site's.
    $page->navigate('/');
    sharedSwitchCallsign($page, 'K1ABC');
    $page->navigate('/weather');
    sharedWaitForText($page, 'Weather for Newington, CT');
    $page->assertSeeIn('[data-site-events]', 'K1ABC')
        ->assertSeeIn('[data-site-events]', 'W1AW')
        ->assertNoJavaScriptErrors();
    LayoutAudit::assertClean($page);

    $page->navigate('/weather/manage');
    sharedWaitForText($page, 'Open-Meteo');
    $page->assertDontSee('Event location needed');
    // The polling toggle sits over the collapse's title, so open it as a tap on its arrow would.
    $page->script('() => document.querySelector(\'input[aria-label="Open-Meteo troubleshooting details"]\').click()');
    sharedWaitForText($page, 'Requested 41.7148, -72.7271');
    $page->assertNoJavaScriptErrors();
    LayoutAudit::assertClean($page);
});

it('shares one guestbook and its visitor bonuses across linked events', function () {
    $primary = FieldDayScene::create();
    $second = $primary->linkSecondCallsign();

    // A visitor signs the public guestbook on their phone.
    $page = sharedVisit('/guestbook');
    sharedWaitForText($page, 'Sign Guestbook');
    $page->type(sharedModel('name'), 'Jane Mayor')
        ->select(sharedModel('visitor_category', 'select'), VisitorCategory::ElectedOfficial->value);
    $page->click('input[type="radio"][value="in_person"]');
    $page->click('button[type="submit"]:has-text("Sign Guestbook")');
    sharedWaitForText($page, 'Add Another Entry');
    $entry = GuestbookEntry::where('first_name', 'Jane')->sole();
    expect($entry->event_configuration_id)->toBe($primary->config->id);

    // An admin working K1ABC opens Manage Guestbook from the guestbook page.
    $this->actingAs($primary->admin);
    $page->navigate('/');
    sharedSwitchCallsign($page, 'K1ABC');
    $page->navigate('/guestbook');
    $page->click('a:has-text("Manage Guestbook")');
    // The public guestbook already lists Jane, so wait for the manager's controls.
    sharedWaitForText($page, 'Edit or Verify');
    sharedWaitForText($page, 'Jane Mayor');
    expect($page->url())->toEndWith('/events/'.$primary->event->id.'/guestbook');

    $card = sharedModel('guestbook-card-'.$entry->id, '', 'wire:key');
    $page->click($card.' button:has-text("Edit or Verify")');
    sharedWaitForText($page, 'Mark as Verified');
    $page->check(sharedModel('editVerified', '.modal-box input'));
    $page->click('.modal-box button:has-text("Save Changes")');
    sharedWaitUntil(
        $page,
        '[...document.querySelectorAll("*")].find((el) => el.getAttribute("wire:key") === "guestbook-card-'.$entry->id.'").innerText.includes("Bonus Eligible")',
        'the entry to show as verified',
    );
    expect($entry->fresh()->is_verified)->toBeTrue();

    // The bonus counts on both callsigns' scoring pages.
    $bonusRow = '() => [...document.querySelectorAll("#col-bonus .justify-between")].find((row) => row.innerText.includes("Elected Official Visit"))?.innerText ?? ""';
    $page->navigate('/scoring');
    sharedWaitForText($page, 'Elected Official Visit');
    expect($page->script($bonusRow))->toContain('Verified')->toContain('+100');

    sharedSwitchCallsign($page, 'W1AW');
    sharedWaitForText($page, 'Elected Official Visit');
    expect($page->script($bonusRow))->toContain('Verified')->toContain('+100');

    // K1ABC's event form points to the main event for the guestbook settings.
    $page->navigate('/events/'.$second->event->id.'/edit');
    sharedWaitForText($page, 'K1ABC runs at the same site as W1AW');
    $page->assertNotPresent('[data-step="visitors"]')->assertNotPresent(sharedSetupStep('visitors'));

    $page->navigate('/events/'.$primary->event->id.'/edit');
    $page->click(sharedSetupStep('visitors'));
    sharedWaitForText($page, 'Enable Guestbook');
    $page->assertDontSee('runs at the same site as');
});

it('shares the bulletin schedule but keeps each callsign\'s copied bulletin', function () {
    $primary = FieldDayScene::create();
    $second = $primary->linkSecondCallsign();
    $this->actingAs($primary->admin)->withSession(['viewing_event_id' => $primary->event->id]);

    // On W1AW: schedule a transmission and save the copied bulletin.
    $page = sharedVisit('/w1aw-bulletin');
    sharedWaitForText($page, 'Add Transmission');
    sharedFillPicker($page, 'scheduleScheduledAt', now()->utc()->addHours(2)->format('Y-m-d H:i'));
    $page->select(sharedModel('scheduleMode', 'select'), 'cw');
    $page->type(sharedModel('scheduleFrequencies', 'input'), '3.5815, 7.0475');
    $page->click('button:has-text("Add Transmission")');
    sharedWaitForText($page, '3.5815, 7.0475');

    $page->type(sharedModel('frequency', 'input'), '7.0475');
    $page->select(sharedModel('mode', 'select'), 'cw');
    sharedFillPicker($page, 'receivedAt', now()->utc()->format('Y-m-d H:i'));
    $page->type(sharedModel('bulletinText', 'textarea'), 'QST DE W1AW ARRL FIELD DAY BULLETIN');
    $page->click('button[type="submit"]:has-text("Save Bulletin")');
    sharedWaitForText($page, 'Update Bulletin');
    expect(W1awBulletin::where('event_configuration_id', $primary->config->id)->count())->toBe(1);

    // On K1ABC: the same transmission, editable; the copied bulletin is its own.
    $page->navigate('/');
    sharedSwitchCallsign($page, 'K1ABC');
    $page->navigate('/w1aw-bulletin');
    sharedWaitForText($page, '3.5815, 7.0475');
    $page->assertSee('Not Yet Saved')
        ->assertSeeIn('[data-site-events]', 'K1ABC')
        ->assertSeeIn('[data-site-events]', 'W1AW');

    $page->click('button[aria-label="Edit transmission"]');
    sharedWaitForText($page, 'Update Transmission');
    $page->type(sharedModel('scheduleFrequencies', 'input'), '3.5815, 7.0475, 14.0475');
    $page->click('button:has-text("Update Transmission")');
    sharedWaitForText($page, '3.5815, 7.0475, 14.0475');
    expect(BulletinScheduleEntry::sole())
        ->event_id->toBe($primary->event->id)
        ->frequencies->toBe('3.5815, 7.0475, 14.0475');

    // A CSV imported on K1ABC lands in the shared schedule.
    $csv = sys_get_temp_dir().'/shared-bulletin-schedule.csv';
    file_put_contents($csv, "time_utc,mode,frequencies,source,notes\r\n"
        .now()->utc()->addHours(5)->format('Y-m-d H:i').",Phone,3.990,W1AW,\r\n");
    $page->click('button[aria-label="Upload schedule"]');
    sharedWaitForText($page, 'Import a published CSV schedule');
    sharedNestUploadedFiles();
    $page->attach(sharedModel('scheduleCsv', 'input'), $csv);
    sharedWaitUntil($page, 'Livewire.all().some((c) => String(c.$wire.scheduleCsv ?? "").startsWith("livewire-file:"))', 'the upload to finish');
    $page->click('.modal-box button:has-text("Import CSV")');
    sharedWaitForText($page, '3.990');
    expect(BulletinScheduleEntry::pluck('event_id')->all())->toBe([$primary->event->id, $primary->event->id])
        ->and(W1awBulletin::where('event_configuration_id', $second->config->id)->exists())->toBeFalse();

    // Back on W1AW the import is there and its bulletin is still saved.
    sharedSwitchCallsign($page, 'W1AW');
    sharedWaitForText($page, '3.990');
    $page->assertSee('Update Bulletin');
});

dataset('shared pages', [
    'schedule' => '/schedule',
    'manage schedule' => '/schedule/manage',
    'my shifts' => '/schedule/my-shifts',
    'schedule dashboard' => '/schedule/dashboard',
    'weather' => '/weather',
    'w1aw bulletin' => '/w1aw-bulletin',
    'interest form' => '/interest',
]);

it('lists both callsigns under the title of a shared page', function (string $path, bool $phone) {
    $primary = FieldDayScene::create();
    $second = $primary->linkSecondCallsign();
    $this->actingAs($primary->admin)->withSession(['viewing_event_id' => $second->event->id]);

    $page = sharedVisit($path, $phone);
    sharedWaitUntil($page, 'document.querySelector("[data-site-events]")', 'the callsign list');
    $listed = $page->script('() => [...document.querySelectorAll("[data-site-events] li")].map((li) => li.innerText.trim())');
    expect($listed)->toBe(['W1AW · Field Day 2026 Browser Test', 'K1ABC · Field Day 2026 Second Call']);
    $page->assertNoJavaScriptErrors();
    LayoutAudit::assertClean($page);
})->with('shared pages')->with(['phone 360' => true, 'desktop 1280' => false]);

it('shows an unlinked event the way it did before', function (string $path) {
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    $page = sharedVisit($path);
    sharedWaitForText($page, str_starts_with($path, '/schedule') ? 'Field Day 2026 Browser Test' : 'W1AW');
    $page->assertNotPresent('[data-site-events]')->assertNoJavaScriptErrors();
})->with('shared pages');

it('points people to the schedule once shifts are open, and to the interest form before', function () {
    $scene = FieldDayScene::create();

    // A visitor, with shifts open: the form says sign-ups are open.
    $page = sharedVisit('/interest');
    sharedWaitForText($page, 'Shift sign-ups are open');
    LayoutAudit::assertClean($page);

    // The visitor still sends the form once.
    $page->type(sharedModel('firstName'), 'Pat')
        ->type(sharedModel('lastName'), 'Volunteer')
        ->type(sharedModel('email'), 'pat@example.com');
    $page->click(sharedModel('availability', 'input').' >> nth=0');
    $page->click('button[type="submit"]:has-text("Send")');
    sharedWaitForText($page, 'Thanks for letting us know');
    expect(EventInterest::where('email', 'pat@example.com')->sole())
        ->event_configuration_id->toBe($scene->config->id)
        ->first_name->toBe('Pat');

    // Signed in, the schedule has no Count Me In banner and the form links to it.
    $this->actingAs($scene->admin);
    $page->navigate('/schedule');
    sharedWaitForText($page, 'Shift Schedule');
    $page->assertDontSee('Count Me In')->assertDontSee('Planning to participate?');

    $page->navigate('/interest');
    sharedWaitForText($page, 'Shift sign-ups are open');
    $page->click('a:has-text("View the Schedule")');
    sharedWaitUntil($page, 'location.pathname === "/schedule"', 'the schedule to open');
    sharedWaitForText($page, 'Shift Schedule');

    // With no shift open, the old behaviour comes back.
    Shift::query()->update(['is_open' => false]);
    $page->navigate('/schedule');
    sharedWaitForText($page, 'Planning to participate?');
    $page->click('a:has-text("Count Me In")');
    sharedWaitUntil($page, 'location.pathname === "/interest"', 'the interest form to open');
    sharedWaitForText($page, 'Shift sign-ups aren\'t open yet');
    $page->assertDontSee('View the Schedule')->assertNoJavaScriptErrors();
});

it('lets a visitor pick which callsign\'s stats the public page shows', function (bool $phone) {
    $primary = FieldDayScene::create();
    $primary->linkSecondCallsign();
    $width = $phone ? 360 : 1280;

    $page = sharedVisit('/public', $phone);
    sharedWaitForText($page, 'W1AW details');
    $page->script("() => document.querySelector('[data-testid=\"site-callsign-stats\"]').scrollIntoView({ block: 'start' })");
    $page->wait(0.3)->screenshot(false, "public-site-w1aw-{$width}");
    LayoutAudit::assertClean($page);

    // Picking a tab swaps the stats in place: no reload, no jump, same page.
    $page->script('() => { window.__sameDocument = true; }');
    $before = $page->script('() => window.scrollY');
    $page->click('[data-testid="site-callsign-card"]:has-text("K1ABC")');
    sharedWaitForText($page, 'K1ABC details');
    $page->assertSeeIn('[aria-selected="true"]', 'K1ABC');
    expect($page->script('() => window.__sameDocument === true'))->toBeTrue()
        ->and($page->script('() => location.pathname'))->toBe('/public')
        ->and($page->script('() => new URLSearchParams(location.search).get("callsign")'))->toBe('K1ABC')
        ->and(abs($page->script('() => window.scrollY') - $before))->toBeLessThan(50);

    // The page header stays on the site's main callsign.
    expect($page->script('() => document.querySelector("h1").textContent.trim()'))->toBe('W1AW');

    // The selected tab opens into the details panel: its bottom edge meets the panel's top.
    sharedWaitUntil($page, 'getComputedStyle(document.querySelector("[data-testid=site-callsign-stats]")).display === "flex"', 'the page styles to load');
    $join = $page->script(<<<'JS'
        () => {
            const tab = document.querySelector('[aria-selected="true"]').getBoundingClientRect();
            const panel = document.querySelector('[data-testid="site-callsign-details"]').getBoundingClientRect();
            return Math.abs(tab.bottom - panel.top);
        }
        JS);
    expect($join)->toBeLessThan(2);

    $page->wait(0.3)->screenshot(false, "public-site-k1abc-{$width}");
    LayoutAudit::assertClean($page);
})->with([
    'phone' => [true],
    'desktop' => [false],
]);
