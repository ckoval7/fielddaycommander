<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\PresenceType;
use App\Models\GuestbookEntry;
use Tests\Browser\Support\FieldDayScene;
use Tests\Browser\Support\LayoutAudit;

/*
 * Signing the guestbook in person on a phone when the event lists local
 * subnets or coordinates. The test server sees the browser as 127.0.0.1, so
 * 127.0.0.0/8 puts the phone on the event network and 10.0.0.0/8 leaves it
 * off. The browser grants no location unless a test asks for it.
 */

beforeEach(function () {
    $this->scene = FieldDayScene::create();
    $this->scene->config->update([
        'latitude' => 41.7147,
        'longitude' => -72.7272,
        'guestbook_detection_radius' => 500,
    ]);
});

/**
 * Waits up to $seconds for text to appear on the page.
 */
function guestbookWaitForText(object $page, string $text, float $seconds = 6): void
{
    $ms = (int) ($seconds * 1000);
    $ok = $page->script('async () => {
        const deadline = Date.now() + '.$ms.';
        while (Date.now() < deadline) {
            if (document.body.innerText.includes('.json_encode($text).')) { return true; }
            await new Promise((resolve) => setTimeout(resolve, 100));
        }
        return false;
    }');

    if (! $ok) {
        $page->screenshot(true, 'guestbook-presence-timeout');
    }

    expect($ok)->toBeTrue("Timed out waiting for \"{$text}\"");
}

/**
 * Fills in the visitor's name and taps Sign Guestbook.
 */
function guestbookSign(object $page, string $name): void
{
    $page->type('[wire\\:model="name"]', $name);
    $page->click('button[type="submit"]:has-text("Sign Guestbook")');
}

it('lets a phone on a listed subnet sign in person with location blocked', function () {
    $this->scene->config->update(['guestbook_local_subnets' => ['127.0.0.0/8']]);

    $page = visit('/guestbook')->on()->mobile()->resize(360, 740);
    guestbookWaitForText($page, "You're on the event network. In Person is selected.");

    expect($page->script('() => document.querySelector(\'input[value="in_person"]\').checked'))->toBeTrue();
    $page->assertDontSee('Check location again');
    LayoutAudit::assertClean($page);

    guestbookSign($page, 'Nora Network');
    guestbookWaitForText($page, 'Your guestbook entry has been recorded.');
    $page->assertNoJavaScriptErrors();

    expect(GuestbookEntry::where('first_name', 'Nora')->sole()->presence_type)->toBe(PresenceType::InPerson);
});

it('refuses an in-person entry from a phone off the network with location blocked', function () {
    $this->scene->config->update(['guestbook_local_subnets' => ['10.0.0.0/8']]);

    $page = visit('/guestbook')->on()->mobile()->resize(360, 740);
    guestbookWaitForText($page, 'Location access is blocked. Online is selected.');
    $page->assertSee('To sign in person, connect to the event network or allow location access and tap Check location again.');

    $page->click('input[value="in_person"]');
    guestbookSign($page, 'Remy Remote');
    guestbookWaitForText($page, "Your visit couldn't be confirmed.");

    // The floating error summary covers the form by design; close it to check the inline message
    $page->click('[aria-label="Hide error summary"]');
    $page->wait(0.5);
    LayoutAudit::assertClean($page);

    expect(GuestbookEntry::where('first_name', 'Remy')->exists())->toBeFalse();

    // Online still works for the same visitor
    $page->click('input[value="online"]');
    $page->click('button[type="submit"]:has-text("Sign Guestbook")');
    guestbookWaitForText($page, 'Your guestbook entry has been recorded.');
    $page->assertNoJavaScriptErrors();

    expect(GuestbookEntry::where('first_name', 'Remy')->sole()->presence_type)->toBe(PresenceType::Online);
});

it('lets a phone the browser places within the radius sign in person', function () {
    // About 110 m north of the event
    $page = visit('/guestbook')->geolocation(41.7157, -72.7272)->on()->mobile()->resize(360, 740);
    guestbookWaitForText($page, "You're within the event's check-in radius");

    expect($page->script('() => document.querySelector(\'input[value="in_person"]\').checked'))->toBeTrue();

    guestbookSign($page, 'Gina Gps');
    guestbookWaitForText($page, 'Your guestbook entry has been recorded.');
    $page->assertNoJavaScriptErrors();

    expect(GuestbookEntry::where('first_name', 'Gina')->sole()->presence_type)->toBe(PresenceType::InPerson);
});
