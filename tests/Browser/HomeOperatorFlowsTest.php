<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Contact;
use App\Models\EventConfiguration;
use App\Models\Image;
use App\Models\OperatingSession;
use App\Models\SafetyChecklistEntry;
use App\Models\Section;
use App\Models\User;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Storage;
use Tests\Browser\Support\FieldDayScene;

/*
 * Drives the screens a member operating from home uses: the home and site
 * mode strip, the club site station question, the station picker, Site
 * Safety, Relays, the shared photo album and notifications from a home log.
 */

/**
 * Opens a page at phone size.
 */
function homeVisit(string $path): object
{
    return visit($path)->on()->mobile()->resize(360, 740);
}

/**
 * Waits until a JavaScript expression is truthy, failing after a timeout.
 */
function homeWaitUntil(object $page, string $expression, string $what, float $seconds = 8): void
{
    $deadline = microtime(true) + $seconds;

    while (microtime(true) < $deadline) {
        if ($page->script("() => Boolean({$expression})")) {
            return;
        }

        $page->wait(0.2);
    }

    throw new RuntimeException("Timed out waiting for {$what}.");
}

function homeWaitForText(object $page, string $text): void
{
    $needle = json_encode($text);
    homeWaitUntil($page, "document.body.innerText.includes({$needle})", "\"{$text}\" on screen");
}

/**
 * Waits until an open dialog shows the given text.
 */
function homeWaitForOpenDialog(object $page, string $text): void
{
    $needle = json_encode($text);
    homeWaitUntil($page, "[...document.querySelectorAll('dialog[open]')].some((d) => d.innerText.includes({$needle}))", "a dialog showing \"{$text}\"");
}

/**
 * Waits until no open dialog shows the given text.
 */
function homeWaitForClosedDialog(object $page, string $text): void
{
    $needle = json_encode($text);
    homeWaitUntil($page, "![...document.querySelectorAll('dialog[open]')].some((d) => d.innerText.includes({$needle}))", "\"{$text}\" to close");
}

/**
 * Clicks the first visible element matching the selector whose text is exactly the given text.
 */
function homeClickText(object $page, string $selector, string $text): void
{
    $sel = json_encode($selector);
    $needle = json_encode($text);
    $clicked = $page->script("() => { const el = [...document.querySelectorAll({$sel})].find((e) => e.offsetParent !== null && e.textContent.trim() === {$needle}); if (el) { el.click(); } return Boolean(el); }");
    expect($clicked)->toBeTrue("No visible {$selector} reading \"{$text}\"");
}

/**
 * Picks a callsign in the header's station picker.
 */
function homePickStation(object $page, string $callsign): void
{
    $needle = json_encode($callsign);
    $picked = $page->script("() => { const s = document.querySelector('[data-testid=station-picker] select'); const o = s && [...s.options].find((x) => x.text.trim() === {$needle}); if (o) { s.value = o.value; s.dispatchEvent(new Event('change')); } return Boolean(o); }");
    expect($picked)->toBeTrue("No {$callsign} in the station picker");
}

/**
 * Opens the club site station question by tapping the first site station.
 */
function homeTapSiteStation(object $page): void
{
    $page->script('() => [...document.querySelectorAll("button")].find((b) => (b.getAttribute("wire:click") || "").startsWith("selectStation")).click()');
    homeWaitForOpenDialog($page, 'Are you at the club site?');
}

/**
 * Lets Livewire file uploads work under the browser plugin's test server
 * (see SharedSiteFlowsTest for why).
 */
function homeNestUploadedFiles(): void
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

beforeEach(function () {
    $this->scene = FieldDayScene::create();
    $this->k1hom = $this->scene->addHomeMembers();
    $this->n1pnd = User::where('call_sign', 'N1PND')->firstOrFail();
    $this->homeConfig = EventConfiguration::where('callsign', 'K1HOM')->firstOrFail();
});

it('switches the logbook and section map between the site and members at home', function () {
    $this->actingAs($this->k1hom);

    $page = homeVisit('/logbook');
    homeWaitForText($page, 'Logbook Browser · K1HOM (home)');
    homePickStation($page, 'N1PND');
    homeWaitForText($page, 'Logbook Browser · N1PND (home)');
    homePickStation($page, 'W1AW');
    homeWaitForText($page, 'Logbook Browser · W1AW');
    expect($page->script('() => location.search'))->toContain('event='.$this->scene->event->id);

    $page = homeVisit('/section-map');
    homeWaitForText($page, 'Section Map · K1HOM (home)');
    homePickStation($page, 'KC1MOB');
    homeWaitForText($page, 'Section Map · KC1MOB (home)');
    homePickStation($page, 'W1AW');
    homeWaitForText($page, 'Section Map · W1AW');
});

it('asks a member at home before a club site station and answers every way', function () {
    $this->actingAs($this->n1pnd);

    $page = homeVisit('/logging');
    homeWaitForText($page, 'Select Station · N1PND (home)');
    $page->assertSee("N1PND's Home Station")->assertSee('Home mode');

    // To the club site from the strip.
    homeClickText($page, 'button', 'Switch to club site');
    homeWaitForText($page, 'Site mode');
    homeWaitForText($page, 'Select Station · W1AW');

    // Cancel leaves the member on the site's stations with nothing open.
    homeTapSiteStation($page);
    homeClickText($page, 'dialog[open] button', 'Cancel');
    homeWaitForClosedDialog($page, 'Are you at the club site?');
    expect($page->script('() => document.querySelectorAll("dialog[open]").length'))->toBe(0);

    // Log from home instead goes back to the home entry.
    homeTapSiteStation($page);
    homeClickText($page, 'dialog[open] button', 'Log from home instead');
    homeWaitForText($page, 'Select Station · N1PND (home)');
    homeWaitForText($page, 'Home mode');

    // I'm at the site opens the station's session setup.
    homeClickText($page, 'button', 'Switch to club site');
    homeWaitForText($page, 'Select Station · W1AW');
    homeTapSiteStation($page);
    homeClickText($page, 'dialog[open] button', "I'm at the site");
    homeWaitForOpenDialog($page, 'Start Logging Session');
    homeClickText($page, 'dialog[open] button', 'Cancel');
    homeWaitForClosedDialog($page, 'Start Logging Session');

    // And the strip's button takes the member home again.
    homeClickText($page, 'button', 'Switch to N1PND (home)');
    homeWaitForText($page, 'Select Station · N1PND (home)');
    homeWaitForText($page, 'Home mode');
});

it('lets a member at home check off their own safety list and names their call on Relays', function () {
    $this->actingAs($this->k1hom);

    $page = homeVisit('/site-safety');
    homeWaitForText($page, 'K1HOM (home)');
    $page->assertDontSee('Only volunteers');

    $page->script('() => [...document.querySelectorAll("input[type=checkbox]")].find((c) => !c.disabled && (c.getAttribute("wire:click") || "").startsWith("toggleItem")).click()');
    homeWaitUntil($page, 'true', 'the toggle');
    $page->wait(1);
    expect(SafetyChecklistEntry::query()
        ->whereHas('checklistItem', fn ($query) => $query->where('event_configuration_id', $this->homeConfig->id))
        ->where('is_completed', true)
        ->exists())->toBeTrue();

    $page = homeVisit('/relays');
    homeWaitForText($page, 'Relays · K1HOM (home)');
    $page->assertSee('Contacts will go to K1HOM');
});

it('opens and uploads to the club site album from a home entry', function () {
    Storage::fake('local');
    homeNestUploadedFiles();
    $this->actingAs($this->k1hom);
    $siteConfigId = $this->scene->config->id;

    $page = homeVisit("/gallery/{$this->homeConfig->id}");
    homeWaitUntil($page, "location.pathname === '/gallery/{$siteConfigId}'", 'the site album');

    $photo = sys_get_temp_dir().'/home-album-photo.png';
    $image = imagecreatetruecolor(800, 600);
    imagefill($image, 0, 0, imagecolorallocate($image, 40, 120, 200));
    imagepng($image, $photo);

    $page = homeVisit("/gallery/{$this->homeConfig->id}/upload");
    homeWaitUntil($page, "location.pathname === '/gallery/{$siteConfigId}/upload'", 'the site upload page');
    $page->attach('input[type=file]', $photo);
    homeWaitUntil($page, 'Livewire.all().some((c) => String(c.$wire.photo ?? "").startsWith("livewire-file:"))', 'the upload to finish');
    homeClickText($page, 'button', 'Upload Photo');
    homeWaitUntil($page, "location.pathname === '/gallery/{$siteConfigId}'", 'the album after uploading');

    expect(Image::where('uploaded_by_user_id', $this->k1hom->id)->pluck('event_configuration_id')->all())->toBe([$siteConfigId]);
});

it('tells only the member about a new section in their home log', function () {
    $this->actingAs($this->k1hom);
    $session = OperatingSession::query()->where('operator_user_id', $this->k1hom->id)->active()->firstOrFail();
    $worked = Contact::where('event_configuration_id', $this->homeConfig->id)->pluck('section_id');
    $newSection = Section::whereNotIn('id', $worked)->whereNotIn('code', ['DX', 'MX'])->where('is_active', true)->orderBy('code')->firstOrFail();

    $page = homeVisit("/logging/session/{$session->id}");
    $page->type('#exchange-input', "N0NEW 1D {$newSection->code}");
    $page->wait(0.4);
    $page->keys('#exchange-input', 'Enter');
    homeWaitUntil($page, '!document.querySelector("#exchange-input").value', 'the contact to log');
    $page->wait(1.5);

    $messages = fn (User $user): array => $user->notifications()->get()->map(fn ($n) => $n->data['message'])->all();
    expect(collect($messages($this->k1hom))->contains(fn (string $m): bool => str_contains($m, "worked {$newSection->code}") && str_ends_with($m, 'for K1HOM')))->toBeTrue()
        ->and(collect($messages($this->scene->admin))->contains(fn (string $m): bool => str_contains($m, 'K1HOM')))->toBeFalse()
        ->and(collect($messages($this->n1pnd))->contains(fn (string $m): bool => str_contains($m, 'K1HOM')))->toBeFalse();

    $page = homeVisit('/');
    $page->script('() => [...document.querySelectorAll("button[title=Notifications]")].find((b) => b.offsetParent).click()');
    homeWaitForText($page, "worked {$newSection->code}");
    $page->assertSee('for K1HOM');
});
