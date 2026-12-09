<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Dashboard\Widgets\ProgressBar;
use App\Models\Band;
use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Mode;
use App\Models\OperatingSession;
use App\Models\Section;
use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

beforeEach(function () {
    // Clear cache before each test
    Cache::flush();
});

test('progress bar component can be instantiated', function () {
    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone'],
        'size' => 'normal',
    ]);

    $component->assertStatus(200);
});

test('progress bar returns empty progress when no active event', function () {
    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone'],
        'size' => 'normal',
    ]);

    $data = $component->viewData('data');

    expect($data)
        ->toBeArray()
        ->toHaveKeys(['current', 'target', 'percentage'])
        ->and($data['current'])->toBe(0)
        ->and($data['target'])->toBe(50)
        ->and($data['percentage'])->toBe(0.0);
});

test('progress bar calculates milestone progress correctly', function () {
    $event = Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    $eventConfig = EventConfiguration::factory()->create(['event_id' => $event->id]);

    $user = User::factory()->create();
    $station = Station::factory()->create(['event_configuration_id' => $eventConfig->id]);
    $band = Band::factory()->create();
    $mode = Mode::factory()->create();
    $section = Section::factory()->create();

    $session = OperatingSession::factory()->create([
        'station_id' => $station->id,
        'operator_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
    ]);

    // Create 25 contacts (50% to milestone of 50)
    Contact::factory()->count(25)->create([
        'event_configuration_id' => $eventConfig->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
        'section_id' => $section->id,
        'is_duplicate' => false,
    ]);

    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone'],
        'size' => 'normal',
    ]);

    $data = $component->viewData('data');

    expect($data)
        ->toBeArray()
        ->and($data['current'])->toBe(25)
        ->and($data['target'])->toBe(50)
        ->and($data['percentage'])->toBe(50.0);
});

test('progress bar advances to next milestone after reaching 50', function () {
    $event = Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    $eventConfig = EventConfiguration::factory()->create(['event_id' => $event->id]);

    $user = User::factory()->create();
    $station = Station::factory()->create(['event_configuration_id' => $eventConfig->id]);
    $band = Band::factory()->create();
    $mode = Mode::factory()->create();
    $section = Section::factory()->create();

    $session = OperatingSession::factory()->create([
        'station_id' => $station->id,
        'operator_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
    ]);

    // Create 75 contacts (past first milestone, 25 toward second)
    Contact::factory()->count(75)->create([
        'event_configuration_id' => $eventConfig->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
        'section_id' => $section->id,
        'is_duplicate' => false,
    ]);

    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone'],
        'size' => 'normal',
    ]);

    $data = $component->viewData('data');

    expect($data)
        ->toBeArray()
        ->and($data['current'])->toBe(75)
        ->and($data['target'])->toBe(100) // Next milestone is 100
        ->and($data['percentage'])->toBe(50.0); // 25 of the 50 since the 50 milestone
});

test('progress bar shows 100% when exactly at milestone', function () {
    $event = Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    $eventConfig = EventConfiguration::factory()->create(['event_id' => $event->id]);

    $user = User::factory()->create();
    $station = Station::factory()->create(['event_configuration_id' => $eventConfig->id]);
    $band = Band::factory()->create();
    $mode = Mode::factory()->create();
    $section = Section::factory()->create();

    $session = OperatingSession::factory()->create([
        'station_id' => $station->id,
        'operator_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
    ]);

    // Create exactly 50 contacts
    Contact::factory()->count(50)->create([
        'event_configuration_id' => $eventConfig->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
        'section_id' => $section->id,
        'is_duplicate' => false,
    ]);

    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone'],
        'size' => 'normal',
    ]);

    $data = $component->viewData('data');

    expect($data)
        ->toBeArray()
        ->and($data['current'])->toBe(50)
        ->and($data['target'])->toBe(100) // Next milestone is 100
        ->and($data['percentage'])->toBe(0.0); // just reached 50, nothing yet toward 100
});

test('progress bar excludes duplicate contacts', function () {
    $event = Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    $eventConfig = EventConfiguration::factory()->create(['event_id' => $event->id]);

    $user = User::factory()->create();
    $station = Station::factory()->create(['event_configuration_id' => $eventConfig->id]);
    $band = Band::factory()->create();
    $mode = Mode::factory()->create();
    $section = Section::factory()->create();

    $session = OperatingSession::factory()->create([
        'station_id' => $station->id,
        'operator_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
    ]);

    // Create 20 valid contacts
    Contact::factory()->count(20)->create([
        'event_configuration_id' => $eventConfig->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
        'section_id' => $section->id,
        'is_duplicate' => false,
    ]);

    // Create 10 duplicate contacts
    Contact::factory()->count(10)->create([
        'event_configuration_id' => $eventConfig->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
        'section_id' => $section->id,
        'is_duplicate' => true,
    ]);

    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone'],
        'size' => 'normal',
    ]);

    $data = $component->viewData('data');

    expect($data['current'])->toBe(20); // Only non-duplicates counted
});

test('progress bar handles large contact counts', function () {
    $event = Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    $eventConfig = EventConfiguration::factory()->create(['event_id' => $event->id]);

    $user = User::factory()->create();
    $station = Station::factory()->create(['event_configuration_id' => $eventConfig->id]);
    $band = Band::factory()->create();
    $mode = Mode::factory()->create();
    $section = Section::factory()->create();

    $session = OperatingSession::factory()->create([
        'station_id' => $station->id,
        'operator_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
    ]);

    // Create 575 contacts (past 11 milestones, 25 toward 12th)
    Contact::factory()->count(575)->create([
        'event_configuration_id' => $eventConfig->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
        'section_id' => $section->id,
        'is_duplicate' => false,
    ]);

    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone'],
        'size' => 'normal',
    ]);

    $data = $component->viewData('data');

    expect($data)
        ->toBeArray()
        ->and($data['current'])->toBe(575)
        ->and($data['target'])->toBe(600) // Next milestone is 600
        ->and($data['percentage'])->toBe(50.0); // 25 of the 50 since the 550 milestone
});

test('progress bar caches results for 3 seconds', function () {
    $event = Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    $eventConfig = EventConfiguration::factory()->create(['event_id' => $event->id]);

    $user = User::factory()->create();
    $station = Station::factory()->create(['event_configuration_id' => $eventConfig->id]);
    $band = Band::factory()->create();
    $mode = Mode::factory()->create();
    $section = Section::factory()->create();

    $session = OperatingSession::factory()->create([
        'station_id' => $station->id,
        'operator_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
    ]);

    Contact::factory()->count(25)->create([
        'event_configuration_id' => $eventConfig->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
        'section_id' => $section->id,
        'is_duplicate' => false,
    ]);

    // First call - should cache
    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone'],
        'size' => 'normal',
    ]);

    $data1 = $component->viewData('data');
    expect($data1['current'])->toBe(25);

    // Add more contacts without model events: nothing clears the cache
    Contact::withoutEvents(fn () => Contact::factory()->count(10)->create([
        'event_configuration_id' => $eventConfig->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
        'section_id' => $section->id,
        'is_duplicate' => false,
    ]));

    // Second call - should return cached value
    $component2 = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone'],
        'size' => 'normal',
    ]);

    $data2 = $component2->viewData('data');
    expect($data2['current'])->toBe(25); // Still cached value

    // Logging a contact moves the event's data version on
    Contact::factory()->create([
        'event_configuration_id' => $eventConfig->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
        'section_id' => $section->id,
        'is_duplicate' => false,
    ]);

    $data3 = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone'],
        'size' => 'normal',
    ])->viewData('data');
    expect($data3['current'])->toBe(36);
});

test('progress bar uses IsWidget trait', function () {
    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone'],
        'size' => 'tv',
        'widgetId' => 'test-progress-123',
    ]);

    expect($component->get('size'))->toBe('tv')
        ->and($component->get('widgetId'))->toBe('test-progress-123')
        ->and($component->get('config'))->toBe(['metric' => 'next_milestone']);
});

test('progress bar calculates percentage correctly for edge cases', function () {
    $event = Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    $eventConfig = EventConfiguration::factory()->create(['event_id' => $event->id]);

    $user = User::factory()->create();
    $station = Station::factory()->create(['event_configuration_id' => $eventConfig->id]);
    $band = Band::factory()->create();
    $mode = Mode::factory()->create();
    $section = Section::factory()->create();

    $session = OperatingSession::factory()->create([
        'station_id' => $station->id,
        'operator_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
    ]);

    // Create 1 contact (2% of 50)
    Contact::factory()->create([
        'event_configuration_id' => $eventConfig->id,
        'operating_session_id' => $session->id,
        'logger_user_id' => $user->id,
        'band_id' => $band->id,
        'mode_id' => $mode->id,
        'section_id' => $section->id,
        'is_duplicate' => false,
    ]);

    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone'],
        'size' => 'normal',
    ]);

    $data = $component->viewData('data');

    expect($data)
        ->toBeArray()
        ->and($data['current'])->toBe(1)
        ->and($data['target'])->toBe(50)
        ->and($data['percentage'])->toBe(2.0); // 1/50 = 2%
});

test('progress bar refreshes live on contact broadcasts for signed-in viewers only', function () {
    config(['broadcasting.default' => 'reverb', 'reverb.apps.apps.0.key' => 'test-key']);
    $event = Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    EventConfiguration::factory()->create(['event_id' => $event->id]);
    $this->actingAs(User::factory()->create());

    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone'],
        'size' => 'normal',
    ]);

    expect($component->instance()->getWidgetListeners())->toBe([
        "echo-private:event.{$event->id},.ContactLogged" => 'handleUpdate',
        "echo-private:event.{$event->id},.ContactUpdated" => 'handleUpdate',
        "echo-private:event.{$event->id},.ContactDeleted" => 'handleUpdate',
    ]);

    // Guests (the public TV dashboard) cannot join the private event channel and rely on polling.
    auth()->logout();

    expect($component->instance()->getWidgetListeners())->toBe([]);
});

test('progress bar registers no listeners without an active event', function () {
    config(['broadcasting.default' => 'reverb', 'reverb.apps.apps.0.key' => 'test-key']);
    $this->actingAs(User::factory()->create());

    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone'],
        'size' => 'normal',
    ]);

    expect($component->instance()->getWidgetListeners())->toBe([]);
});

test('progress bar event_goal metric reports score-based progress', function () {
    $event = Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    EventConfiguration::factory()->create([
        'event_id' => $event->id,
        'power_multiplier' => 1,
    ]);

    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'event_goal'],
        'size' => 'normal',
    ]);

    $data = $component->viewData('data');

    expect($data)
        ->toHaveKeys(['current', 'target', 'percentage', 'unit_label', 'footer_label'])
        ->and($data['target'])->toBe(5000)
        ->and($data['unit_label'])->toBe('points')
        ->and($data['footer_label'])->toBe('To event score goal');
});

test('progress bar class_target metric scales target by transmitter count', function () {
    $event = Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    EventConfiguration::factory()->create(['event_id' => $event->id]);

    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'class_target'],
        'size' => 'normal',
    ]);

    $data = $component->viewData('data');

    // EventConfigurationFactory pins to class "1A" → 1 transmitter × 200 = 200.
    expect($data)
        ->toHaveKeys(['current', 'target', 'percentage', 'unit_label', 'footer_label'])
        ->and($data['target'])->toBe(200)
        ->and($data['unit_label'])->toBe('QSOs')
        ->and($data['footer_label'])->toBe('Toward Class 1A target');
});

test('progress bar bonus_progress metric reports bonus point ceiling', function () {
    $event = Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    EventConfiguration::factory()->create(['event_id' => $event->id]);

    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'bonus_progress'],
        'size' => 'normal',
    ]);

    $data = $component->viewData('data');

    expect($data)
        ->toHaveKeys(['current', 'target', 'percentage', 'unit_label', 'footer_label'])
        ->and($data['current'])->toBe(0)
        ->and($data['target'])->toBeGreaterThanOrEqual(1)
        ->and($data['unit_label'])->toBe('bonus points')
        ->and($data['footer_label'])->toBe('Toward maximum bonus points');
});

test('progress bar render passes show_percentage flag from config', function () {
    $event = Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    EventConfiguration::factory()->create(['event_id' => $event->id]);

    $component = Livewire::test(ProgressBar::class, [
        'config' => ['metric' => 'next_milestone', 'show_percentage' => false],
        'size' => 'normal',
    ]);

    expect($component->viewData('showPercentage'))->toBeFalse();
});
