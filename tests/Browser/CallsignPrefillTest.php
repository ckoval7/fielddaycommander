<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\StationDevice;
use App\Models\User;
use App\Support\StationMode;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Http;
use Tests\Browser\Support\FieldDayScene;
use Tests\Browser\Support\LayoutAudit;

/*
 * Name suggestions from a call sign, in a real browser. HamDB answers slowly
 * here so the tests can type while the lookup is still running.
 */

beforeEach(function () {
    $this->scene = FieldDayScene::create();
    config(['services.hamdb.url' => 'https://api.hamdb.org']);

    Http::fake(function () {
        usleep(1_500_000);

        return Http::response(['hamdb' => [
            'callsign' => ['call' => 'K1ABC', 'class' => 'G', 'fname' => 'PAUL', 'name' => 'MACDONALD'],
            'messages' => ['status' => 'OK'],
        ]]);
    });
});

it('fills in the guestbook name from the call sign', function () {
    $page = visit('/guestbook')->on()->mobile()->resize(390, 844)
        ->type('[wire\\:model="callsign"]', 'k1abc')
        ->click('[wire\\:model="comments"]')
        ->wait(2.5)
        ->assertValue('[wire\\:model="name"]', 'Paul Macdonald')
        ->assertSee('From your license')
        ->assertNoJavaScriptErrors();

    LayoutAudit::assertClean($page);
});

it('keeps a name typed while the lookup is still running', function () {
    visit('/guestbook')->on()->mobile()->resize(390, 844)
        ->type('[wire\\:model="callsign"]', 'k1abc')
        ->type('[wire\\:model="name"]', 'Mac')
        ->wait(2.5)
        ->assertValue('[wire\\:model="name"]', 'Mac')
        ->assertDontSee('From your license')
        ->assertNoJavaScriptErrors();
});

it('keeps a name typed on the registration page while the lookup is running', function () {
    visit('/register')->on()->mobile()->resize(390, 844)
        ->type('input[name="call_sign"]', 'k1abc')
        ->type('input[name="first_name"]', 'Mac')
        ->wait(2.5)
        ->assertValue('input[name="first_name"]', 'Mac')
        ->assertValue('input[name="last_name"]', 'Macdonald')
        ->assertNoJavaScriptErrors();
});

it('fills in the registration name and keeps the hint on screen on a phone', function () {
    $page = visit('/register')->on()->mobile()->resize(390, 844)
        ->type('input[name="call_sign"]', 'k1abc')
        ->click('input[name="email"]')
        ->wait(2.5)
        ->assertValue('input[name="first_name"]', 'Paul')
        ->assertValue('input[name="last_name"]', 'Macdonald')
        ->assertSee('From your license')
        ->assertNoJavaScriptErrors();

    LayoutAudit::assertClean($page);
});

it('fills in the interest form name and license class', function () {
    $page = visit('/interest')->on()->mobile()->resize(390, 844)
        ->type('[wire\\:model="callsign"]', 'k1abc')
        ->type('[wire\\:model="lastName"]', 'Mac')
        ->wait(2.5)
        ->assertValue('[wire\\:model="firstName"]', 'Paul')
        ->assertValue('[wire\\:model="lastName"]', 'Mac')
        ->assertValue('[wire\\:model="licenseClass"]', 'General')
        ->assertSee('From your license')
        ->assertNoJavaScriptErrors();

    LayoutAudit::assertClean($page);
});

it('fills in a new user in the admin modal', function () {
    $this->actingAs($this->scene->admin);

    $page = visit('/users')->on()->mobile()->resize(390, 844);
    $page->script('() => [...document.querySelectorAll("button")].find((b) => b.textContent.includes("Add User")).click()');
    $page->wait(0.8);

    $page->type('.modal-box [wire\\:model="call_sign"]', 'k1abc')
        ->click('.modal-box [wire\\:model="email"]')
        ->wait(2.5)
        ->assertValue('.modal-box [wire\\:model="first_name"]', 'Paul')
        ->assertValue('.modal-box [wire\\:model="last_name"]', 'Macdonald')
        ->assertSee('From their license')
        ->assertNoJavaScriptErrors();

    LayoutAudit::assertClean($page, skip: ['gutter']);
});

it('fills in a walk-up operator\'s name on an enrolled station browser', function () {
    $token = str_repeat('c', 64);
    StationDevice::create([
        'station_id' => $this->scene->station->id,
        'token_hash' => StationDevice::hashToken($token),
        'enrolled_by_user_id' => $this->scene->admin->id,
    ]);
    $cookie = encrypt(CookieValuePrefix::create(StationMode::COOKIE, app('encrypter')->getKey()).$token, false);

    $page = visit('/login')->on()->mobile()->resize(390, 844);
    $page->script("() => { document.cookie = 'station_device={$cookie}; path=/'; location.href = '/station-mode'; }");
    $page->wait(1.5);

    $page->assertPathIs('/station-mode')
        ->type('[wire\\:model\\.live\\.debounce\\.400ms="callSign"]', 'k1abc')
        ->wait(0.6)
        ->click('form[wire\\:submit="start"] button[type="submit"]')
        ->wait(3)
        ->assertValue('[wire\\:model="firstName"]', 'Paul')
        ->assertValue('[wire\\:model="lastName"]', 'Macdonald')
        ->assertSee('From your license')
        ->assertNoJavaScriptErrors();

    LayoutAudit::assertClean($page);

    $page->click('form[wire\\:submit="start"] button[type="submit"]')
        ->wait(1.5)
        ->assertPathIs('/logging');

    expect(User::where('call_sign', 'K1ABC')->sole())
        ->first_name->toBe('Paul')
        ->last_name->toBe('Macdonald');
});
