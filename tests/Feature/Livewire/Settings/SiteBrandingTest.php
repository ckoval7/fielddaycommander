<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\GotaCertificateDesign;
use App\Livewire\Settings\SiteBranding;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Storage::fake('public');

    $this->user = User::factory()->create();
    $role = Role::create(['name' => 'Admin', 'guard_name' => 'web']);
    Permission::create(['name' => 'manage-settings']);
    $role->givePermissionTo('manage-settings');
    $this->user->assignRole($role);
    $this->actingAs($this->user);
});

test('component can mount', function () {
    Livewire::test(SiteBranding::class)
        ->assertStatus(200);
});

test('validates site name required', function () {
    Livewire::test(SiteBranding::class)
        ->set('site_name', '')
        ->call('save')
        ->assertHasErrors(['site_name' => 'required']);
});

test('validates logo max size', function () {
    // Create a 3MB fake image (over 2MB limit)
    $file = UploadedFile::fake()->image('logo.png')->size(3000);

    Livewire::test(SiteBranding::class)
        ->set('site_name', 'Test Site')
        ->set('new_logo', $file)
        ->call('save')
        ->assertHasErrors(['new_logo']);
});

test('saves branding settings', function () {
    Livewire::test(SiteBranding::class)
        ->set('site_name', 'My Club')
        ->set('site_tagline', 'Field Day 2026')
        ->call('save')
        ->assertDispatched('notify');

    expect(Setting::get('site_name'))->toBe('My Club');
    expect(Setting::get('site_tagline'))->toBe('Field Day 2026');
});

test('uploads and saves logo', function () {
    $logo = UploadedFile::fake()->image('logo.png');

    Livewire::test(SiteBranding::class)
        ->set('site_name', 'Test')
        ->set('new_logo', $logo)
        ->call('save');

    $logoPath = Setting::get('site_logo_path');
    expect($logoPath)->not->toBeNull();
    Storage::disk('public')->assertExists($logoPath);
});

test('saves and clears site tagline', function () {
    Livewire::test(SiteBranding::class)
        ->set('site_name', 'Test Site')
        ->set('site_tagline', 'Field Day 2026')
        ->call('save')
        ->assertDispatched('notify');

    expect(Setting::get('site_tagline'))->toBe('Field Day 2026');

    Livewire::test(SiteBranding::class)
        ->set('site_name', 'Test Site')
        ->set('site_tagline', '')
        ->call('save');

    expect(Setting::get('site_tagline'))->toBe('');
});

test('saves and clears footer text', function () {
    Livewire::test(SiteBranding::class)
        ->set('site_name', 'Test Site')
        ->set('footer_text', 'Copyright 2026 My Club')
        ->call('save')
        ->assertDispatched('notify');

    expect(Setting::get('site_footer_text'))->toBe('Copyright 2026 My Club');

    Livewire::test(SiteBranding::class)
        ->set('site_name', 'Test Site')
        ->set('footer_text', '')
        ->call('save');

    expect(Setting::get('site_footer_text'))->toBe('');
});

test('footer renders custom text when set', function () {
    Setting::set('setup_completed', 'true');
    Setting::set('site_footer_text', 'W1AW Field Day 2026');

    $this->get('/')
        ->assertOk()
        ->assertSee('W1AW Field Day 2026');
});

test('footer hides custom text when empty', function () {
    Setting::set('setup_completed', 'true');
    Setting::set('site_footer_text', '');

    $this->get('/')
        ->assertOk()
        ->assertDontSee('W1AW Field Day 2026');
});

test('footer always shows project info', function () {
    Setting::set('setup_completed', 'true');

    $this->get('/')
        ->assertOk()
        ->assertSee('Field Day Commander')
        ->assertSeeHtml('<span aria-hidden="true">v'.config('app.version').'</span>')
        ->assertSee('Powered by Laravel');
});

test('removes logo', function () {
    $logo = UploadedFile::fake()->image('logo.png');
    $path = $logo->storeAs('branding', 'test-logo.png', 'public');
    Setting::set('site_logo_path', $path);

    Livewire::test(SiteBranding::class)
        ->call('removeLogo')
        ->assertDispatched('notify');

    Storage::disk('public')->assertMissing($path);
    expect(Setting::get('site_logo_path'))->toBe('');
});

test('saving branding logs to audit log', function () {
    Livewire::test(SiteBranding::class)
        ->set('site_name', 'My Radio Club')
        ->set('site_tagline', 'Field Day 2026')
        ->call('save');

    $auditLog = AuditLog::where('action', 'settings.branding.updated')->first();
    expect($auditLog)->not->toBeNull();
    expect($auditLog->new_values['site_name'])->toBe('My Radio Club');
});

test('can save a welcome message', function () {
    Livewire::test(SiteBranding::class)
        ->set('site_name', 'Test Site')
        ->set('welcome_message', 'Welcome to our Field Day site!')
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::get('site_welcome_message'))->toBe('Welcome to our Field Day site!');
});

test('validates welcome message max length', function () {
    Livewire::test(SiteBranding::class)
        ->set('site_name', 'Test Site')
        ->set('welcome_message', str_repeat('a', 2001))
        ->call('save')
        ->assertHasErrors(['welcome_message']);
});

test('removing logo logs to audit log', function () {
    $logo = UploadedFile::fake()->image('logo.png');
    $path = $logo->storeAs('branding', 'test-logo.png', 'public');
    Setting::set('site_logo_path', $path);

    Livewire::test(SiteBranding::class)
        ->call('removeLogo');

    $auditLog = AuditLog::where('action', 'settings.branding.updated')->first();
    expect($auditLog)->not->toBeNull();
    expect($auditLog->old_values['logo'])->toBe($path);
});

test('rejects svg logos', function () {
    $logo = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10"/></svg>');

    Livewire::test(SiteBranding::class)
        ->set('site_name', 'Test')
        ->set('new_logo', $logo)
        ->assertHasErrors(['new_logo']);

    expect(Setting::get('site_logo_path'))->toBeNull();
    expect(Storage::disk('public')->allFiles('branding'))->toBeEmpty();
});

test('text fields show character counters with the saved length and limit', function () {
    Setting::set('site_name', 'W1AW Club');
    Setting::set('site_tagline', 'Héllo');
    Setting::set('site_footer_text', '');
    Setting::set('site_welcome_message', 'Welcome!');

    Livewire::test(SiteBranding::class)
        ->assertSeeHtml('id="site-name-count"')
        ->assertSeeHtml('<span x-text="count">9</span> / 100')
        ->assertSeeHtml('<span x-text="count">5</span> / 200')
        ->assertSeeHtml('<span x-text="count">0</span> / 500')
        ->assertSeeHtml('<span x-text="count">8</span> / 2,000')
        ->assertSeeHtml('aria-describedby="footer-text-hint footer-text-count"');
});

test('saves the GOTA certificate design', function () {
    expect(GotaCertificateDesign::current())->toBe(GotaCertificateDesign::RadioShack);

    Livewire::test(SiteBranding::class)
        ->assertSeeHtml(GotaCertificateDesign::Woodland->previewUrl())
        ->set('certificate_design', 'woodland')
        ->call('save')
        ->assertHasNoErrors();

    Setting::clearCache();

    expect(GotaCertificateDesign::current())->toBe(GotaCertificateDesign::Woodland);
});

test('rejects an unknown GOTA certificate design', function () {
    Livewire::test(SiteBranding::class)
        ->set('certificate_design', 'neon')
        ->call('save')
        ->assertHasErrors(['certificate_design']);
});

test('lays the club logo over the GOTA certificate previews', function () {
    $file = UploadedFile::fake()->image('club.png', 300, 200);
    $path = $file->storeAs('branding', 'logo-1.png', 'public');
    Setting::set('site_logo_path', $path);

    Livewire::test(SiteBranding::class)
        ->assertSeeHtml('data-certificate-logo')
        ->assertSeeHtml(Storage::disk('public')->url($path))
        ->assertSeeHtml('top: '.GotaCertificateDesign::Woodland->logoBox()['top'].'%');
});

test('previews a newly chosen logo on the certificates before saving', function () {
    $component = Livewire::test(SiteBranding::class)
        ->set('new_logo', UploadedFile::fake()->image('new.png', 300, 200));

    expect($component->viewData('certificateLogoUrl'))->toContain('livewire');
});

test('falls back to the default logo on the certificate previews', function () {
    Livewire::test(SiteBranding::class)
        ->assertSeeHtml('data-certificate-logo')
        ->assertSeeHtml(asset('images/logo.png'));
});
