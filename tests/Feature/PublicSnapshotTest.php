<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Setting;
use App\Services\PublicSnapshotService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->path = storage_path('framework/testing/snapshot-'.Str::uuid().'/away.html');
});

afterEach(function () {
    File::deleteDirectory(dirname($this->path));
});

/**
 * Elements and attributes that would run code, submit data or fetch something.
 */
function snapshotRequestsSomething(string $html): bool
{
    return preg_match('/<(script|form|iframe|object|embed|link|input|button|video|audio|source)\b|\son[a-z]+\s*=|@import|url\(|src="(?!data:)|srcset=/i', $html) === 1;
}

test('the snapshot shows the branding and event details, with the live stats marker once', function () {
    Setting::set('site_name', 'W1AW Field Day');
    Setting::set('site_tagline', 'Hartford & friends');
    Setting::set('site_welcome_message', "Come see us.\n<!-- fdc:live-stats -->");
    Setting::set('timezone', 'America/New_York');

    $event = Event::factory()->create(['name' => 'Field Day 2027', 'start_time' => '2027-06-26 18:00:00', 'end_time' => '2027-06-27 21:00:00']);
    EventConfiguration::factory()->create([
        'event_id' => $event->id,
        'city' => 'Newington',
        'state' => 'CT',
        'talk_in_frequency' => '146.520 MHz',
        'is_open_to_public' => true,
        'public_directions' => 'Behind the library.',
        'public_contact_email' => 'fd@example.org',
        'public_website_url' => 'javascript:alert(1)',
    ]);

    $html = app(PublicSnapshotService::class)->render();

    expect($html)->toContain('W1AW Field Day')
        ->toContain('Field Day 2027')
        ->toContain('Hartford &amp; friends')
        ->toContain('June 26, 2027 2:00 PM')
        ->toContain('Newington, CT')
        ->toContain('146.520 MHz')
        ->toContain('Behind the library.')
        ->toContain('mailto:fd@example.org')
        ->toContain('<h2>On the air</h2>')
        ->not->toContain('javascript:')
        ->and(substr_count($html, PublicSnapshotService::LIVE_STATS_MARKER))->toBe(1)
        ->and(snapshotRequestsSomething($html))->toBeFalse()
        ->and(strlen($html))->toBeLessThan(PublicSnapshotService::MAX_BYTES);
});

test('the snapshot inlines the uploaded logo', function () {
    Storage::fake('public');
    $logo = UploadedFile::fake()->image('logo.png', 64, 64)->store('branding', 'public');
    Setting::set('site_logo_path', $logo);

    $html = app(PublicSnapshotService::class)->render();

    expect($html)->toContain('src="data:image/png;base64,')
        ->and(snapshotRequestsSomething($html))->toBeFalse();
});

test('a logo too big for the page is left out', function () {
    Storage::fake('public');
    Storage::disk('public')->put('branding/huge.png', str_repeat('x', 1024 * 1024 + 1));
    Setting::set('site_logo_path', 'branding/huge.png');

    expect(app(PublicSnapshotService::class)->render())->not->toContain('data:image');
});

test('the snapshot works with no event at all', function () {
    $html = app(PublicSnapshotService::class)->render();

    expect($html)->toContain('<h1>')
        ->and(substr_count($html, PublicSnapshotService::LIVE_STATS_MARKER))->toBe(1);
});

test('public:snapshot writes the file and reports JSON', function () {
    Artisan::call('public:snapshot', ['--path' => $this->path, '--json' => true]);

    expect(json_decode(trim(Artisan::output()), true))->toBe(['ok' => true, 'path' => $this->path, 'bytes' => filesize($this->path)])
        ->and(File::get($this->path))->toContain(PublicSnapshotService::LIVE_STATS_MARKER);
});

test('public:snapshot without a path fails with the failed code', function () {
    expect(Artisan::call('public:snapshot', ['--json' => true]))->toBe(1)
        ->and(json_decode(trim(Artisan::output()), true))->toMatchArray(['ok' => false, 'code' => 'failed']);
});
