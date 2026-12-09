<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\ChecklistType;
use App\Models\Contact;
use App\Models\Equipment;
use App\Models\EquipmentEvent;
use App\Models\SafetyChecklistItem;
use App\Models\Section;
use App\Models\ShiftAssignment;
use PHPUnit\Framework\Assert;
use Tests\Browser\Support\FieldDayScene;
use Tests\Browser\Support\LayoutAudit;

/*
 * Recent fixes driven end to end in a real browser: the participant warning
 * while logging, Winter Field Day power source help, a radio shared between
 * linked stations, notifications that name the callsign, the general safety
 * checklist, and the profile tab's single Save button.
 */

/**
 * Opens a path as a 360px touch phone or a 1280px desktop.
 */
function miscVisit(string $path, bool $phone = true): object
{
    $page = visit($path);

    return $phone ? $page->on()->mobile()->resize(360, 740) : $page->on()->desktop()->resize(1280, 800);
}

/**
 * Waits until a JavaScript expression is truthy, failing after a timeout.
 */
function waitUntil(object $page, string $expression, string $what, float $seconds = 8): void
{
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        if ($page->script("() => Boolean({$expression})")) {
            return;
        }
        $page->wait(0.2);
    }

    $page->screenshot(true, 'timeout-'.preg_replace('/[^a-z0-9]+/i', '-', $what));
    Assert::fail("Timed out waiting for {$what}");
}

/**
 * Waits until the page shows the given text.
 */
function waitForVisibleText(object $page, string $text, float $seconds = 8): void
{
    $needle = json_encode($text);
    waitUntil($page, "document.body.innerText.includes({$needle})", "\"{$text}\" on screen", $seconds);
}

/**
 * The bounding box of the first element matching a selector, or null.
 *
 * @return array{top: float, bottom: float, left: float, right: float}|null
 */
function boxOf(object $page, string $selector): ?array
{
    $sel = json_encode($selector);

    return $page->script("() => { const r = [...document.querySelectorAll({$sel})].find((e) => e.offsetParent !== null)?.getBoundingClientRect(); return r ? { top: r.top, bottom: r.bottom, left: r.left, right: r.right } : null; }");
}

/**
 * Scrolls the first element matching a selector to the middle of the screen.
 */
function scrollToCenter(object $page, string $selector): void
{
    $sel = json_encode($selector);
    $page->script("() => document.querySelector({$sel})?.scrollIntoView({ block: 'center' })");
}

/**
 * Where the logging screen's Log button sits: on screen and uncovered, and inside
 * the log card rather than spilling out of it. Names whatever covers it, to debug.
 *
 * @return array{settled: bool, top: float, bottom: float, hit: string|null, cardBottom: float, viewport: int, scrollY: float}
 */
function participantLogButtonState(object $page): array
{
    return $page->script('() => {
        const button = [...document.querySelectorAll("button")].find((x) => x.offsetParent && x.textContent.trim() === "Log");
        const box = button.getBoundingClientRect();
        const card = document.querySelector("[data-log-history]").parentElement.getBoundingClientRect();
        const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
        return {
            settled: button.contains(hit) && box.bottom <= card.bottom + 1,
            top: box.top,
            bottom: box.bottom,
            hit: hit && !button.contains(hit) ? hit.outerHTML.slice(0, 400) : null,
            cardBottom: card.bottom,
            viewport: innerHeight,
            scrollY: scrollY,
        };
    }');
}

describe('participant warning', function () {
    it('warns about an operator, then logs the contact anyway on a phone', function () {
        $scene = FieldDayScene::create();
        $this->actingAs($scene->admin);
        $operator = ShiftAssignment::query()->with('user')->whereHas('user', fn ($q) => $q->role('Operator'))->firstOrFail()->user;
        $call = strtoupper($operator->call_sign);

        $page = miscVisit($scene->path('/logging/session/{session}'));
        // The worst case on a short phone, and how this test used to flake under load: the
        // header's event row stays open (it only folds away past 80px of scroll), so the log
        // card is at its shortest when the warning grows the composer.
        $page->wait(2);
        $page->script('() => window.scrollTo(0, 0)');
        waitUntil($page, 'document.querySelector("header.sticky").offsetHeight > 100', 'the header event row to open');
        $page->wait(0.5);
        $page->script('() => window.scrollBy(0, document.querySelector("[data-log-history]").parentElement.getBoundingClientRect().bottom - innerHeight)');
        $page->wait(0.5);
        expect($page->script('() => document.querySelector("header.sticky").offsetHeight'))->toBeGreaterThan(100);

        $page->type('#exchange-input', "{$call} 1A CT");
        waitForVisibleText($page, "{$call} is a participant in this event.");
        $page->assertSee("don't count for QSO credit")
            ->assertDontSee('earn no QSO credit');

        // The warning grows the composer; give the card time to grow with it and the page to scroll the Log button back on screen.
        $logButton = participantLogButtonState($page);
        for ($deadline = microtime(true) + 5; ! $logButton['settled'] && microtime(true) < $deadline; $logButton = participantLogButtonState($page)) {
            $page->wait(0.2);
        }
        $page->screenshot(false, 'misc-participant-operator-360');

        $warning = boxOf($page, '.alert-warning');
        expect($warning)->not->toBeNull();
        expect($logButton['settled'])->toBeTrue('The Log button stayed off screen, covered, or outside its card: '.json_encode($logButton));
        expect($warning['bottom'])->toBeLessThanOrEqual($logButton['top']);
        LayoutAudit::assertClean($page);

        $page->script('() => [...document.querySelectorAll("button")].find((x) => x.offsetParent && x.textContent.trim() === "Log").click()');
        waitUntil($page, '!document.querySelector("#exchange-input").value', 'the exchange box to clear');
        $page->wait(1);

        expect(Contact::where('event_configuration_id', $scene->config->id)->where('callsign', $call)->exists())->toBeTrue();

        $page->refresh();
        waitForVisibleText($page, $call);
        $page->screenshot(false, 'misc-participant-logged-360');
    });

    it('warns about the other callsign at a linked site', function () {
        $scene = FieldDayScene::create();
        $scene->linkSecondCallsign();
        $this->actingAs($scene->admin);

        $page = miscVisit($scene->path('/logging/session/{session}'));
        $page->type('#exchange-input', 'K1ABC 2A CT');
        waitForVisibleText($page, 'K1ABC is taking part at your site.');
        $page->assertSee("including the other callsigns there, don't count for QSO credit")
            ->assertDontSee('earn no QSO credit')
            ->screenshot(false, 'misc-participant-linked-360');
        LayoutAudit::assertClean($page);

        $before = Contact::where('event_configuration_id', $scene->config->id)->where('callsign', 'K1ABC')->count();
        $page->keys('#exchange-input', 'Enter');
        waitUntil($page, '!document.querySelector("#exchange-input").value', 'the exchange box to clear');
        $page->wait(1);

        expect(Contact::where('event_configuration_id', $scene->config->id)->where('callsign', 'K1ABC')->count())->toBe($before + 1);
    });
});

describe('station power source help', function () {
    $powerSelect = 'select[wire\\:model\\.live="power_source"]';
    $arrlText = ['100% emergency power bonus', '5× natural power multiplier'];

    it('shows Winter Field Day alternative power help on a WFD event', function () use ($powerSelect, $arrlText) {
        $scene = FieldDayScene::create('WFD');
        $this->actingAs($scene->admin);

        $page = miscVisit($scene->path('/stations/{station}/edit'));

        $page->select($powerSelect, 'commercial_mains');
        waitForVisibleText($page, 'Rules out alternative power credit for the whole entry.');
        foreach ($arrlText as $text) {
            $page->assertDontSee($text);
        }
        scrollToCenter($page, $powerSelect);
        $page->screenshot(false, 'misc-wfd-power-mains-360');

        foreach (['generator', 'battery'] as $source) {
            $page->select($powerSelect, $source);
            waitForVisibleText($page, 'Counts as alternative power.');
            $page->assertSee('including generators')
                ->assertDontSee('Rules out alternative power credit');
            foreach ($arrlText as $text) {
                $page->assertDontSee($text);
            }
        }
        scrollToCenter($page, $powerSelect);
        $page->screenshot(false, 'misc-wfd-power-battery-360');
        LayoutAudit::assertClean($page);

        // Over-limit power: WFD has no power multiplier, only a 100 W cap. The
        // watts field is wire:model.blur (no request of its own in Livewire 4),
        // so the power source change carries it to the server.
        $page->type('input[max="5000"]', '200');
        $page->keys('input[max="5000"]', 'Tab');
        $page->select($powerSelect, 'generator');
        waitForVisibleText($page, 'Winter Field Day caps every station at 100 W PEP.');
        $page->assertSee('Power over limit:')
            ->assertDontSee('ARRL Field Day')
            ->assertDontSee('power multiplier');
        scrollToCenter($page, 'input[max="5000"]');
        $page->screenshot(false, 'misc-wfd-power-overlimit-360');
    });

    it('still shows the ARRL bonus help on a Field Day event', function () use ($powerSelect) {
        $scene = FieldDayScene::create();
        $this->actingAs($scene->admin);

        $page = miscVisit($scene->path('/stations/{station}/edit'));

        $page->select($powerSelect, 'generator');
        waitForVisibleText($page, 'Counts toward the 100% emergency power bonus. Rules out the 5× natural power multiplier');
        $page->assertDontSee('Counts as alternative power');

        $page->select($powerSelect, 'battery');
        waitForVisibleText($page, '5× natural power multiplier (5W or less');

        $page->select($powerSelect, 'commercial_mains');
        waitForVisibleText($page, 'Rules out the 100% emergency power bonus and the 5× natural power multiplier');
        $page->assertDontSee('alternative power credit');
        scrollToCenter($page, $powerSelect);
        $page->screenshot(false, 'misc-fd-power-mains-360');
    });
});

/**
 * Clicks the first visible element whose trimmed text matches exactly.
 */
function clickText(object $page, string $selector, string $text): void
{
    $sel = json_encode($selector);
    $needle = json_encode($text);
    $clicked = $page->script("() => { const el = [...document.querySelectorAll({$sel})].find((e) => e.offsetParent !== null && e.textContent.trim() === {$needle}); if (el) { el.click(); } return Boolean(el); }");
    expect($clicked)->toBeTrue("No visible {$selector} reading \"{$text}\"");
}

describe('radio on two linked stations', function () {
    it('flags a radio that is the primary radio at a W1AW station, warns, and saves', function () {
        $scene = FieldDayScene::create();
        $second = $scene->linkSecondCallsign();
        $this->actingAs($scene->admin);
        $scene->station->primaryRadio->update(['make' => 'Zulu', 'model' => 'ZR-100', 'type' => 'radio']);
        $radioId = $scene->station->radio_equipment_id;

        $page = miscVisit($second->path('/stations/{station}/edit'));
        $page->script('() => document.querySelector("[x-ref=container]").click()');
        $page->type('input[x-ref="searchInput"]', 'Zulu');
        waitForVisibleText($page, '[Primary radio at W1AW]');
        // The flag is at the end of a long label: it has to wrap, not be cut off.
        $flag = $page->script('() => { const o = [...document.querySelectorAll("[wire\\\\:key^=option-]")].find((e) => e.offsetParent && e.textContent.includes("[Primary radio at W1AW]")); const t = [...o.querySelectorAll("*")].find((e) => !e.children.length && e.textContent.includes("[Primary radio at W1AW]")); return { clipped: t.scrollWidth > t.clientWidth + 1, right: t.getBoundingClientRect().right, vw: innerWidth }; }');
        expect($flag['clipped'])->toBeFalse();
        expect($flag['right'])->toBeLessThanOrEqual($flag['vw']);
        $page->screenshot(false, 'misc-radio-picker-360');
        $page->script('() => [...document.querySelectorAll("[wire\\\\:key^=option-]")].find((o) => o.offsetParent && o.textContent.includes("Zulu ZR-100")).click()');

        waitForVisibleText($page, 'This radio is also the primary radio at Phone 1 (W1AW).');
        $page->assertSee("ARRL rule 6.2 doesn't allow a radio to be used under more than one callsign.");
        scrollToCenter($page, '.alert-warning');
        $page->screenshot(false, 'misc-radio-warning-360');
        LayoutAudit::assertClean($page);

        clickText($page, 'button', 'Update Station');
        waitUntil($page, '[...document.querySelectorAll(".toast .alert")].some((t) => t.innerText.includes("Phone 1 (W1AW)"))', 'the warning toast');
        $page->screenshot(false, 'misc-radio-toast-360');

        expect($second->station->fresh()->radio_equipment_id)->toBe($radioId);
        expect($scene->station->fresh()->radio_equipment_id)->toBe($radioId);
    });

    it('warns in the confirm dialog when assigning gear committed to the linked event', function () {
        $scene = FieldDayScene::create();
        $second = $scene->linkSecondCallsign();
        $this->actingAs($scene->admin);
        $tent = Equipment::factory()->create(['owner_user_id' => $scene->admin->id, 'make' => 'Kelty', 'model' => 'Canopy Tent', 'type' => 'other']);
        EquipmentEvent::factory()->create(['equipment_id' => $tent->id, 'event_id' => $scene->event->id, 'station_id' => null]);

        $page = miscVisit($second->path('/stations/{station}/edit'));
        clickText($page, 'button.tab', 'Equipment');
        waitForVisibleText($page, 'Equipment Catalog');
        clickText($page, 'button.tab', 'Equipment Catalog');
        $page->type('[wire\\:model\\.live\\.debounce\\.300ms="searchQuery"]', 'Kelty');
        waitUntil($page, 'document.querySelector("[aria-label=\'Commit and assign Kelty Canopy Tent\']")?.offsetParent', 'the tent in the catalog');
        $page->script('() => document.querySelector("[aria-label=\'Commit and assign Kelty Canopy Tent\']").click()');

        waitForVisibleText($page, 'Assignment Warnings');
        $page->assertSee("Also committed to W1AW's event.")
            ->assertSee('Linked Event')
            ->screenshot(false, 'misc-gear-warning-360');
        LayoutAudit::assertClean($page);

        clickText($page, 'button', 'Assign Anyway');
        waitUntil($page, '!document.body.innerText.includes("Assignment Warnings")', 'the dialog to close');
        $page->wait(0.5);

        expect(EquipmentEvent::where('equipment_id', $tent->id)->where('event_id', $second->event->id)->where('station_id', $second->station->id)->exists())->toBeTrue();
    });
});

/**
 * The callsign the browser is on, from the site's callsign switcher.
 */
function currentSiteCallsign(object $page): ?string
{
    return $page->script('() => document.querySelector("fieldset button[aria-current=true]")?.textContent.trim() ?? null');
}

/**
 * Types an exchange into the logging screen, presses Enter and waits for the
 * box to clear.
 */
function logExchange(object $page, string $exchange): void
{
    $page->type('#exchange-input', $exchange);
    $page->wait(0.4);
    $page->keys('#exchange-input', 'Enter');
    waitUntil($page, '!document.querySelector("#exchange-input").value', "{$exchange} to log");
}

describe('notifications at a linked site', function () {
    it('names K1ABC in new section and milestone notifications and switches to K1ABC when opened', function () {
        $scene = FieldDayScene::create();
        $second = $scene->linkSecondCallsign();
        $this->actingAs($scene->admin);

        $worked = Contact::where('event_configuration_id', $second->config->id)->pluck('section_id');
        $newSection = Section::whereNotIn('id', $worked)->whereNotIn('code', ['DX', 'MX'])->where('is_active', true)->orderBy('code')->firstOrFail();
        $before = Contact::where('event_configuration_id', $second->config->id)->where('is_duplicate', false)->count();
        expect($before)->toBe(40);

        $page = miscVisit($second->path('/logging/session/{session}'));
        logExchange($page, "N0NEW 1D {$newSection->code}");
        for ($i = 1; $i <= 9; $i++) {
            logExchange($page, "W{$i}MLS 1D CT");
        }
        $page->wait(1.5);
        expect(Contact::where('event_configuration_id', $second->config->id)->where('is_duplicate', false)->count())->toBe(50);

        $titles = $scene->admin->notifications()->get()->map(fn ($n) => $n->data['title'].' | '.$n->data['message'])->all();
        expect($titles)->toContain('QSO Milestone! | Congratulations! 50 QSOs logged for K1ABC.');
        // The scene's own contacts already opened a grouped "N New Sections Worked!" for K1ABC.
        expect($titles)->toContain("41 New Sections Worked! | W1AW worked {$newSection->code} on 40m CW for K1ABC");

        // Look at the bell from W1AW.
        $page = miscVisit('/');
        if (currentSiteCallsign($page) !== 'W1AW') {
            $page->script('() => document.getElementById("main-drawer").click()');
            $page->wait(0.4);
            clickText($page, 'fieldset button', 'W1AW');
            waitUntil($page, 'document.querySelector("fieldset button[aria-current=true]")?.textContent.trim() === "W1AW"', 'the switch to W1AW');
        }
        $page->refresh();
        expect(currentSiteCallsign($page))->toBe('W1AW');

        $page->script('() => [...document.querySelectorAll("button[title=Notifications]")].find((b) => b.offsetParent).click()');
        waitForVisibleText($page, 'QSO Milestone!');
        $page->assertSee('50 QSOs logged for K1ABC.')
            ->assertSee('41 New Sections Worked!')
            ->assertSee('on 40m CW for K1ABC')
            ->screenshot(false, 'misc-bell-360');
        // The open panel floats over the dashboard on purpose.
        LayoutAudit::assertClean($page, skip: ['overlapping', 'covered']);

        $page->script('() => [...document.querySelectorAll("button[wire\\\\:click^=openNotification]")].find((b) => b.innerText.includes("QSO Milestone!")).click()');
        waitUntil($page, 'location.pathname === "/logbook"', 'the logbook to open');
        $page->wait(0.5);
        expect(currentSiteCallsign($page))->toBe('K1ABC');
        $page->screenshot(false, 'misc-bell-opened-360');
    });
});

/**
 * Adds a General Safety item through the manage screen's Add Item dialog.
 */
function addGeneralSafetyItem(object $page, string $label): void
{
    clickText($page, 'button', 'Add Item');
    waitUntil($page, 'document.querySelector("[wire\\\\:model=itemLabel]")?.offsetParent', 'the Add Item dialog');
    $page->type('[wire\\:model="itemLabel"]', $label);
    $page->select('select[wire\\:model="itemChecklistType"]', 'general');
    clickText($page, 'button', 'Save Item');
    waitForVisibleText($page, $label);
}

describe('general safety checklist', function () {
    it('adds a General Safety item on Winter Field Day and lets someone with a shift check it off', function () {
        $scene = FieldDayScene::create('WFD');
        $this->actingAs($scene->admin);

        $page = miscVisit('/site-safety/manage');
        addGeneralSafetyItem($page, 'Fire extinguisher by the generator');
        waitForVisibleText($page, 'Fire extinguisher by the generator');
        $page->screenshot(false, 'misc-safety-manage-wfd-360');
        // The "added" toast sits over the header for a few seconds by design.
        waitUntil($page, '![...document.querySelectorAll(".toast .alert")].some((t) => t.getClientRects().length)', 'the toast to go', 12);
        LayoutAudit::assertClean($page);

        $item = SafetyChecklistItem::where('label', 'Fire extinguisher by the generator')->firstOrFail();
        expect($item->checklist_type)->toBe(ChecklistType::General);

        $operator = ShiftAssignment::query()->with('user')->whereHas('user', fn ($q) => $q->role('Operator'))->firstOrFail()->user;
        $this->actingAs($operator);

        $page = miscVisit('/site-safety');
        waitForVisibleText($page, 'General Safety');
        $page->assertSee('Fire extinguisher by the generator')
            ->assertDontSee('bonus points')
            ->assertDontSee('Only volunteers');
        expect($page->script('() => [...document.querySelectorAll(".card")].filter((c) => c.innerText.includes("General Safety")).flatMap((c) => [...c.querySelectorAll(".badge")].map((b) => b.innerText.trim()))'))->toBe([]);

        $checkbox = 'input[aria-label="Mark complete: Fire extinguisher by the generator"]';
        expect($page->script("() => document.querySelector('{$checkbox}').disabled"))->toBeFalse();
        $page->script("() => document.querySelector('{$checkbox}').closest('label').click()");
        waitForVisibleText($page, 'Completed by '.$operator->first_name);
        $page->screenshot(false, 'misc-safety-checked-wfd-360');
        LayoutAudit::assertClean($page);

        $page->refresh();
        waitForVisibleText($page, 'Fire extinguisher by the generator');
        expect($page->script("() => document.querySelector('{$checkbox}').checked"))->toBeTrue();
        $page->assertSee('Completed by '.$operator->first_name);
        expect($item->entry()->first()?->is_completed)->toBeTrue();
    });

    it('shows General Safety after the bonus checklist on Field Day', function () {
        $scene = FieldDayScene::create();
        $this->actingAs($scene->admin);

        $page = miscVisit('/site-safety/manage');
        addGeneralSafetyItem($page, 'First aid kit in the operating tent');

        $page = miscVisit('/site-safety', false);
        waitForVisibleText($page, 'General Safety');
        $order = $page->script('() => { const t = document.body.innerText; return [t.indexOf("Safety Officer"), t.indexOf("General Safety")]; }');
        expect($order[0])->toBeGreaterThan(-1);
        expect($order[0])->toBeLessThan($order[1]);
        $page->assertSee('100 bonus points')
            ->assertSee('First aid kit in the operating tent');
        scrollToCenter($page, 'input[aria-label="Mark complete: First aid kit in the operating tent"]');
        $page->screenshot(false, 'misc-safety-fd-1280');
    });
});

/**
 * Stages reminder changes on the profile tab: shift 15 → 30 minutes and
 * bulletin 15 → 5 minutes, then changes the first name.
 */
function stageProfileChanges(object $page): void
{
    // Shift reminders come first on the page, bulletin reminders second.
    $removeFirst = '() => [...document.querySelectorAll("button[aria-label=\'Remove 15-minute reminder\']")].find((b) => b.offsetParent).click()';
    $addNth = fn (int $n) => "() => [...document.querySelectorAll('button')].filter((b) => b.offsetParent && b.textContent.trim() === 'Add Reminder')[{$n}].click()";

    $page->type('input[wire\\:model="shiftReminderMinute"]', '30');
    $page->script($addNth(0));
    waitForVisibleText($page, '30 min');
    $page->script($removeFirst);
    waitUntil($page, 'document.querySelectorAll("button[aria-label=\'Remove 15-minute reminder\']").length === 1', 'the shift 15-minute reminder to go');

    $page->type('input[wire\\:model="bulletinReminderMinute"]', '5');
    $page->script($addNth(1));
    waitForVisibleText($page, '5 min');
    $page->script($removeFirst);
    waitUntil($page, 'document.querySelectorAll("button[aria-label=\'Remove 15-minute reminder\']").length === 0', 'the bulletin 15-minute reminder to go');

    waitForVisibleText($page, "Reminder changes aren't saved yet.");
    $page->clear('input[wire\\:model="first_name"]')
        ->type('input[wire\\:model="first_name"]', 'Hank');
}

describe('profile single save', function () {
    it('saves reminders and name together with the one Save Changes button on a phone', function () {
        $scene = FieldDayScene::create();
        $this->actingAs($scene->admin);
        expect($scene->admin->getShiftReminderMinutes())->toBe([15]);
        expect($scene->admin->getBulletinReminderMinutes())->toBe([15]);

        $page = miscVisit('/profile');
        waitForVisibleText($page, 'Shift Reminder Settings');
        expect($page->script('() => [...document.querySelectorAll("button")].filter((b) => b.offsetParent && b.textContent.trim() === "Save Changes").length'))->toBe(1);

        stageProfileChanges($page);
        scrollToCenter($page, 'button[type=submit].btn-primary');
        $page->screenshot(false, 'misc-profile-unsaved-360');
        LayoutAudit::assertClean($page);

        clickText($page, 'button', 'Save Changes');
        waitForVisibleText($page, 'Profile updated.');
        waitUntil($page, '!document.body.innerText.includes("Reminder changes aren\'t saved yet.")', 'the unsaved note to clear');

        $page->refresh();
        waitForVisibleText($page, 'Shift Reminder Settings');
        $page->assertValue('input[wire\\:model="first_name"]', 'Hank')
            ->assertSee('30 min')
            ->assertSee('5 min')
            ->assertDontSee("Reminder changes aren't saved yet.");
        expect($page->script('() => document.querySelectorAll("button[aria-label=\'Remove 15-minute reminder\']").length'))->toBe(0);

        $user = $scene->admin->fresh();
        expect($user->first_name)->toBe('Hank');
        expect($user->getShiftReminderMinutes())->toBe([30]);
        expect($user->getBulletinReminderMinutes())->toBe([5]);
    });

    it('saves nothing when you leave without pressing Save Changes', function () {
        $scene = FieldDayScene::create();
        $this->actingAs($scene->admin);

        $page = miscVisit('/profile');
        waitForVisibleText($page, 'Shift Reminder Settings');
        stageProfileChanges($page);

        $page->navigate('/');
        $page->navigate('/profile');
        waitForVisibleText($page, 'Shift Reminder Settings');
        $page->assertValue('input[wire\\:model="first_name"]', 'Hiram')
            ->assertDontSee("Reminder changes aren't saved yet.");
        expect($page->script('() => document.querySelectorAll("button[aria-label=\'Remove 15-minute reminder\']").length'))->toBe(2);

        $user = $scene->admin->fresh();
        expect($user->first_name)->toBe('Hiram');
        expect($user->getShiftReminderMinutes())->toBe([15]);
        expect($user->getBulletinReminderMinutes())->toBe([15]);
    });

    it('asks before leaving with reminder changes that are not saved', function () {
        $scene = FieldDayScene::create();
        $this->actingAs($scene->admin);
        $dialogOpen = 'document.querySelector("[data-confirm-dialog]")?.open';

        // Arrive by a wire:navigate link, so back is a Livewire navigation too.
        $page = miscVisit('/');
        $page->script('() => Livewire.navigate("/profile")');
        waitForVisibleText($page, 'Shift Reminder Settings');

        // Nothing staged yet: leaving needs no answer.
        expect($page->script('() => { const e = new Event("beforeunload", { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; }'))->toBeFalse();

        stageProfileChanges($page);

        // The browser's own prompt guards reloads, plain links and closing the tab.
        expect($page->script('() => { const e = new Event("beforeunload", { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; }'))->toBeTrue();

        // A wire:navigate link asks first, and Cancel stays with the changes.
        $page->click('button[aria-label="Navigation menu"]');
        $page->wait(0.5);
        $page->click('#main-drawer-panel a:has-text("Dashboard")');
        waitUntil($page, $dialogOpen, 'the leave-page question');
        $page->assertSee("Your reminder changes aren't saved. Leave this page anyway?");
        $page->screenshot(false, 'misc-profile-leave-question-360');
        $page->click('[data-confirm-dialog] button:has-text("Cancel")');
        waitUntil($page, "!{$dialogOpen}", 'the question to close');
        $page->assertPathIs('/profile')->assertSee("Reminder changes aren't saved yet.")->assertSee('30 min');

        // Back asks too, and keeps this page's address while it asks.
        $page->script('() => history.back()');
        waitUntil($page, $dialogOpen, 'the leave-page question on back');
        $page->assertPathIs('/profile');
        $page->click('[data-confirm-dialog] button:has-text("Cancel")');
        waitUntil($page, "!{$dialogOpen}", 'the question to close after back');
        $page->assertPathIs('/profile')->assertSee('30 min');

        // Leave page goes, and nothing was saved.
        $page->script('() => Livewire.navigate("/")');
        waitUntil($page, $dialogOpen, 'the leave-page question again');
        $page->click('[data-confirm-dialog] button:has-text("Leave page")');
        waitUntil($page, 'location.pathname === "/"', 'the dashboard');
        expect($scene->admin->fresh()->getShiftReminderMinutes())->toBe([15]);

        // After saving there is nothing to warn about.
        $page->navigate('/profile');
        waitForVisibleText($page, 'Shift Reminder Settings');
        stageProfileChanges($page);
        clickText($page, 'button', 'Save Changes');
        waitForVisibleText($page, 'Profile updated.');
        waitUntil($page, '!document.body.innerText.includes("Reminder changes aren\'t saved yet.")', 'the unsaved note to clear');
        expect($page->script('() => { const e = new Event("beforeunload", { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; }'))->toBeFalse();
        $page->script('() => Livewire.navigate("/")');
        waitUntil($page, 'location.pathname === "/"', 'the dashboard after saving');
        expect($page->script("() => Boolean({$dialogOpen})"))->toBeFalse();
        $page->assertNoJavaScriptErrors();
    });

    it('shows a light, full-size remove button on reminder badges in both themes', function (string $theme) {
        $scene = FieldDayScene::create();
        $this->actingAs($scene->admin);

        $page = miscVisit('/profile');
        $page->script("() => { localStorage.setItem('theme', '{$theme}'); document.documentElement.dataset.theme = '{$theme}'; }");
        waitForVisibleText($page, 'Shift Reminder Settings');
        scrollToCenter($page, 'button[aria-label="Remove 15-minute reminder"]');

        $button = $page->script(<<<'JS'
            () => {
                // Computed colours come back as oklch or oklab; paint them to compare.
                const rgb = (color) => {
                    const context = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
                    context.fillStyle = color;
                    context.fillRect(0, 0, 1, 1);

                    return [...context.getImageData(0, 0, 1, 1).data].join(',');
                };
                const button = [...document.querySelectorAll('button[aria-label="Remove 15-minute reminder"]')].find((b) => b.offsetParent);
                const badge = button.closest('.badge');
                const box = button.getBoundingClientRect();

                return {
                    width: box.width,
                    height: box.height,
                    color: rgb(getComputedStyle(button).color),
                    badgeText: rgb(getComputedStyle(badge).color),
                    badgeBackground: rgb(getComputedStyle(badge).backgroundColor),
                };
            }
            JS);
        $page->screenshot(false, "misc-profile-badge-x-{$theme}-360");

        expect($button['width'])->toBeGreaterThanOrEqual(44)
            ->and($button['height'])->toBeGreaterThanOrEqual(44)
            ->and($button['color'])->toBe($button['badgeText'])
            ->and($button['color'])->not->toBe($button['badgeBackground']);
        LayoutAudit::assertClean($page);
    })->with(['light', 'dark']);
});

/**
 * Where a modal's action button sits, and whether a tap at its centre lands on it.
 *
 * @return array{top: float, bottom: float, viewport: int, hit: bool, scrolls: bool}
 */
function modalActionReach(object $page, string $label): array
{
    $needle = json_encode($label);

    return $page->script(<<<JS
        () => {
            const button = [...document.querySelectorAll('.modal-open .modal-action button')].find((b) => b.textContent.trim() === {$needle});
            const box = button.getBoundingClientRect();
            const body = button.closest('.modal-box').querySelector(':scope > div:has(+ .modal-action)');
            const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);

            return {
                top: box.top,
                bottom: box.bottom,
                viewport: window.innerHeight,
                hit: button.contains(hit),
                scrolls: body.scrollHeight > body.clientHeight,
            };
        }
        JS);
}

describe('modal actions', function () {
    it('keeps Cancel and Save reachable without scrolling a long modal', function (int $width, int $height, bool $touch) {
        $scene = FieldDayScene::create();
        $this->actingAs($scene->admin);

        $page = visit('/schedule/manage');
        $page = ($touch ? $page->on()->mobile() : $page->on()->desktop())->resize($width, $height);
        $modals = [
            'Add Shift' => ['Save Shift', 'misc-modal-add-shift'],
            'Create Multiple Shifts' => ['Create Shifts', 'misc-modal-bulk-shifts'],
        ];

        foreach ($modals as $opener => [$save, $shot]) {
            $page->click("button:visible:has-text(\"{$opener}\")");
            waitUntil($page, 'document.querySelector(".modal-open .modal-action")', "the {$opener} modal");
            $page->wait(0.3);

            foreach (['Cancel', $save] as $label) {
                $reach = modalActionReach($page, $label);
                expect($reach['top'])->toBeGreaterThanOrEqual(0, "{$label} in {$opener} starts above the screen")
                    ->and($reach['bottom'])->toBeLessThanOrEqual($reach['viewport'], "{$label} in {$opener} is below the fold")
                    ->and($reach['hit'])->toBeTrue("{$label} in {$opener} is covered");
            }

            if ($touch) {
                expect(modalActionReach($page, $save)['scrolls'])->toBeTrue("{$opener} should scroll at {$width}x{$height}");
            }

            $page->screenshot(false, "{$shot}-{$width}");
            LayoutAudit::assertClean($page);

            // The body scrolls under the title and above the buttons.
            $page->script('() => { const body = document.querySelector(".modal-open .modal-box > div:has(+ .modal-action)"); body.scrollTop = body.scrollHeight; }');
            $page->wait(0.2);
            expect(modalActionReach($page, $save)['hit'])->toBeTrue();
            $page->screenshot(false, "{$shot}-end-{$width}");
            LayoutAudit::assertClean($page);

            clickText($page, '.modal-open .modal-action button', 'Cancel');
            waitUntil($page, '!document.querySelector(".modal-open")', "the {$opener} modal to close");
        }
        $page->assertNoJavaScriptErrors();
    })->with([
        'phone 360' => [360, 640, true],
        'phone 390' => [390, 740, true],
        'desktop 1280' => [1280, 800, false],
    ]);
});
