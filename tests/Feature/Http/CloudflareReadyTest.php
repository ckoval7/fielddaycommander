<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Support\CloudflareNetwork;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    DB::table('system_config')->updateOrInsert(
        ['key' => 'setup_completed'],
        ['value' => 'true', 'updated_at' => now()]
    );

    Route::get('/__cloudflare-ip-probe', fn (Request $request) => response()->json(['ip' => $request->ip()]));
});

test('the cloudflare keyword trusts the visitor address cloudflare forwards', function () {
    config(['trustedproxy.proxies' => CloudflareNetwork::expandTrustedProxies('127.0.0.1,::1,cloudflare')]);

    // Cloudflare appends the real visitor to whatever X-Forwarded-For the visitor sent.
    $this->withServerVariables(['REMOTE_ADDR' => '172.70.1.2'])
        ->withHeaders(['X-Forwarded-For' => '10.9.9.9, 198.51.100.1'])
        ->getJson('/__cloudflare-ip-probe')
        ->assertJson(['ip' => '198.51.100.1']);
});

test('cloudflare addresses are not trusted unless configured', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '172.70.1.2'])
        ->withHeaders(['X-Forwarded-For' => '198.51.100.1'])
        ->getJson('/__cloudflare-ip-probe')
        ->assertJson(['ip' => '172.70.1.2']);
});

test('pages opt out of cloudflare rewrites, including the livewire script', function () {
    $response = $this->get('/login')->assertOk();

    $content = $response->getContent();

    expect($response->headers->get('Cache-Control'))->not->toContain('no-transform')
        ->and($content)->toMatch('~^<!DOCTYPE html>\s*<html\b[^>]*><!--email_off-->~i')
        ->and($content)->toMatch('~<!--/email_off--></html>\s*$~i')
        ->and(substr_count($content, '<!--email_off-->'))->toBe(1)
        ->and($content)->toContain('data-update-uri')
        ->and(preg_match_all('~<script\b~i', $content))->toBeGreaterThan(0)
        ->and(preg_match_all('~<script\b~i', $content))->toBe(substr_count($content, '<script data-cfasync="false"'));
});

test('json responses are left as they are', function () {
    $response = $this->getJson('/__cloudflare-ip-probe');

    expect($response->getContent())->not->toContain('email_off');
});
