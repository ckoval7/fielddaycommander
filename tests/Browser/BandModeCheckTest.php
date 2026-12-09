<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Contact;
use Tests\Browser\Support\FieldDayScene;

/*
 * Coming back to a logging session that has sat quiet for a while asks the
 * operator to check the radio is still on the session's band and mode.
 */

beforeEach(function () {
    $this->scene = FieldDayScene::create();
    $this->actingAs($this->scene->admin);
});

function makeSessionQuiet(): void
{
    test()->scene->session->update(['start_time' => now()->subHours(2)]);
    Contact::where('operating_session_id', test()->scene->session->id)->update(['qso_time' => now()->subMinutes(50)]);
}

/**
 * Page errors other than Chrome's harmless "ResizeObserver loop" notice,
 * which opening a dialog over the phone layout can raise.
 *
 * @return list<string>
 */
function bandModeCheckErrors(object $page): array
{
    $errors = $page->script('() => (window.__pestBrowser?.jsErrors ?? []).map((error) => error.message)');

    return array_values(array_filter($errors, fn (string $message): bool => ! str_starts_with($message, 'ResizeObserver loop')));
}

$dialogOpen = '() => document.querySelector("[data-band-mode-check]").open';

it('does not ask during an active session', function () use ($dialogOpen) {
    $page = visit(test()->scene->path('/logging/session/{session}'))->on()->desktop()->resize(1280, 800)
        ->assertNoJavaScriptErrors()
        ->wait(0.5);

    expect($page->script($dialogOpen))->toBeFalse();
});

it('asks after a quiet stretch and stays answered on reload', function () use ($dialogOpen) {
    makeSessionQuiet();

    $page = visit(test()->scene->path('/logging/session/{session}'))->on()->mobile()->resize(390, 844)
        ->wait(0.5);

    expect(bandModeCheckErrors($page))->toBe([]);
    expect($page->script($dialogOpen))->toBeTrue();
    $page->assertSee('Still on 20m Phone?')->assertSee('50 minutes');

    $page->script('() => document.querySelector("[data-band-mode-confirm]").click()');
    $page->wait(0.3);

    expect($page->script($dialogOpen))->toBeFalse();
    expect($page->script('() => document.activeElement?.id'))->toBe('exchange-input');

    $page->script('() => location.reload()');
    $page->wait(1.5);
    expect($page->script('() => document.querySelector("[data-band-mode-check]") !== null'))->toBeTrue();
    expect($page->script($dialogOpen))->toBeFalse();
});

it('takes the operator to the band picker when they want to change', function () use ($dialogOpen) {
    makeSessionQuiet();

    $page = visit(test()->scene->path('/logging/session/{session}'))->on()->desktop()->resize(1280, 800)
        ->wait(0.5);

    expect(bandModeCheckErrors($page))->toBe([]);
    $page->script('() => document.querySelector("[data-band-mode-change]").click()');
    $page->wait(0.3);

    expect($page->script($dialogOpen))->toBeFalse();
    expect($page->script('() => document.activeElement?.matches("[data-band-switch]")'))->toBeTrue();
});

it('holds a contact logged after a quiet stretch until the operator answers', function () use ($dialogOpen) {
    $page = visit(test()->scene->path('/logging/session/{session}'))->on()->desktop()->resize(1280, 800)
        ->assertNoJavaScriptErrors()
        ->wait(0.5);
    expect($page->script($dialogOpen))->toBeFalse();

    // The screen sat open with nobody logging.
    $page->script('() => localStorage.setItem("fd-commander-band-mode-checked", JSON.stringify({ session_id: '.test()->scene->session->id.', at: Date.now() - 45 * 60000 }))');

    $queued = '() => JSON.parse(localStorage.getItem("fd-commander-queue-'.test()->scene->session->id.'") ?? "[]").filter((c) => c.callsign === "K9ZZZ").length';

    $page->type('#exchange-input', 'K9ZZZ 2A CT')->keys('#exchange-input', 'Enter');
    $page->wait(0.3);

    expect($page->script($dialogOpen))->toBeTrue();
    expect($page->script('() => getComputedStyle(document.querySelector("[data-band-mode-held]")).display'))->not->toBe('none');
    expect($page->script($queued))->toBe(0);
    $page->assertValue('#exchange-input', 'K9ZZZ 2A CT');

    $page->script('() => document.querySelector("[data-band-mode-confirm]").click()');
    $page->wait(0.5);

    expect($page->script($dialogOpen))->toBeFalse();
    $page->assertValue('#exchange-input', '');
    $page->assertSee('K9ZZZ');
});

it('leaves a held contact in the box when the operator presses Escape', function () use ($dialogOpen) {
    $page = visit(test()->scene->path('/logging/session/{session}'))->on()->desktop()->resize(1280, 800)
        ->wait(0.5);

    $page->script('() => localStorage.setItem("fd-commander-band-mode-checked", JSON.stringify({ session_id: '.test()->scene->session->id.', at: Date.now() - 45 * 60000 }))');

    $page->type('#exchange-input', 'K9ZZY 2A CT')->keys('#exchange-input', 'Enter');
    $page->wait(0.3);
    expect($page->script($dialogOpen))->toBeTrue();

    $page->script('() => document.querySelector("[data-band-mode-check]").dispatchEvent(new Event("cancel", { cancelable: true }))');
    $page->wait(0.3);

    expect($page->script($dialogOpen))->toBeFalse();
    $page->assertValue('#exchange-input', 'K9ZZY 2A CT');
    expect($page->script('() => document.activeElement?.id'))->toBe('exchange-input');
});
