<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Band;
use App\Models\Contact;
use App\Models\Mode;
use App\Models\Section;
use Tests\Browser\Support\FieldDayScene;

/*
 * Exchange suggestions open above the box. The first one sits next to the box,
 * its rest shows greyed out after what was typed, Tab completes it, and Up
 * moves away from the box.
 */

beforeEach(function () {
    $this->scene = FieldDayScene::create();
    $this->actingAs($this->scene->admin);

    foreach (['K9AAB' => 30, 'K9AAA' => 10] as $callsign => $minutesAgo) {
        Contact::factory()->create([
            'event_configuration_id' => $this->scene->config->id,
            'operating_session_id' => $this->scene->session->id,
            'logger_user_id' => $this->scene->admin->id,
            'callsign' => $callsign,
            'exchange_class' => '2A',
            'section_id' => Section::where('code', 'CT')->value('id'),
            'band_id' => Band::where('name', '40m')->value('id'),
            'mode_id' => Mode::where('name', 'CW')->value('id'),
            'is_duplicate' => false,
            'qso_time' => now()->subMinutes($minutesAgo),
        ]);
    }
});

function exchangePage(): mixed
{
    $page = visit(test()->scene->path('/logging/session/{session}'))->on()->desktop()->resize(1280, 800)
        ->assertNoJavaScriptErrors()
        ->type('#exchange-input', 'k9aa')
        ->wait(1.5);

    expect($page->script('() => document.querySelectorAll("[id^=exchange-suggestion-]").length'))->toBe(2);

    return $page;
}

it('shows the rest of the first suggestion and completes it with Tab', function () {
    $page = exchangePage();

    expect($page->script('() => document.querySelector("[data-exchange-ghost] span span:last-child").textContent'))->toBe('A 2A CT');

    $page->keys('#exchange-input', 'Tab')->wait(1);

    expect($page->script('() => document.activeElement?.id'))->toBe('exchange-input');
    $page->assertValue('#exchange-input', 'K9AAA 2A CT');
});

it('puts the first suggestion next to the box and moves up the list with the Up arrow', function () {
    $page = exchangePage();

    $tops = $page->script('() => [0, 1].map((i) => document.getElementById("exchange-suggestion-" + i).getBoundingClientRect().top)');
    expect($tops[0])->toBeGreaterThan($tops[1]);

    $highlighted = '() => document.querySelector("[id^=exchange-suggestion-].bg-primary")?.id ?? null';

    $page->keys('#exchange-input', 'ArrowUp');
    expect($page->script($highlighted))->toBe('exchange-suggestion-0');

    $page->keys('#exchange-input', 'ArrowUp');
    expect($page->script($highlighted))->toBe('exchange-suggestion-1');
    expect($page->script('() => document.querySelector("[data-exchange-ghost] span span:last-child").textContent'))->toBe('B 2A CT');

    $page->keys('#exchange-input', 'ArrowDown');
    $page->keys('#exchange-input', 'ArrowDown');
    expect($page->script($highlighted))->toBeNull();

    $page->keys('#exchange-input', 'ArrowUp');
    $page->keys('#exchange-input', 'ArrowUp');
    $page->keys('#exchange-input', 'Tab')->wait(1);
    $page->assertValue('#exchange-input', 'K9AAB 2A CT');
});
