<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\PowerSource;
use App\Models\Band;
use App\Models\BonusType;
use App\Models\Contact;
use App\Models\Event;
use App\Models\EventBonus;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\Mode;
use App\Models\OperatingClass;
use App\Models\OperatingSession;
use App\Models\Section;
use App\Models\Station;
use App\Models\User;
use App\Scoring\Dto\ScoreSnapshot;
use App\Services\ScoreCache;
use Database\Seeders\BonusTypeSeeder;
use Database\Seeders\EventTypeSeeder;
use Database\Seeders\OperatingClassSeeder;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventBus;

beforeEach(function () {
    DB::table('system_config')->insert(['key' => 'setup_completed', 'value' => 'true']);
    $this->seed(EventTypeSeeder::class);
    $this->seed(OperatingClassSeeder::class);
    $this->seed(BonusTypeSeeder::class);

    $this->band = Band::firstOrCreate(['name' => '20m'], ['meters' => 20, 'frequency_mhz' => 14.175, 'allowed_fd' => true, 'sort_order' => 4]);
    $this->cw = Mode::firstOrCreate(['name' => 'CW'], ['category' => 'CW', 'points_fd' => 2, 'points_wfd' => 2]);
    $this->section = Section::firstOrCreate(['code' => 'CT'], ['name' => 'Connecticut', 'region' => 'W1', 'country' => 'US', 'is_active' => true]);

    $fd = EventType::where('code', 'FD')->value('id');
    $this->event = Event::factory()->create([
        'event_type_id' => $fd,
        'rules_version' => '2025',
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    $this->config = EventConfiguration::factory()->create([
        'event_id' => $this->event->id,
        'section_id' => $this->section->id,
        'operating_class_id' => OperatingClass::where('code', 'A')->where('event_type_id', $fd)->value('id'),
        'transmitter_count' => 1,
        'max_power_watts' => 100,
        'uses_commercial_power' => false,
        'uses_generator' => true,
        'uses_battery' => false,
        'uses_solar' => false,
        'uses_wind' => false,
        'uses_water' => false,
        'uses_other_power' => null,
    ]);
    $this->station = Station::factory()->create([
        'event_configuration_id' => $this->config->id,
        'max_power_watts' => 100,
        'power_source' => PowerSource::Generator,
    ]);
    $this->user = User::factory()->create();

    $this->logContact = function (): Contact {
        $session = OperatingSession::factory()->create([
            'station_id' => $this->station->id,
            'operator_user_id' => $this->user->id,
            'band_id' => $this->band->id,
            'mode_id' => $this->cw->id,
            'power_watts' => 100,
        ]);

        return Contact::factory()->create([
            'event_configuration_id' => $this->config->id,
            'operating_session_id' => $session->id,
            'logger_user_id' => $this->user->id,
            'band_id' => $this->band->id,
            'mode_id' => $this->cw->id,
            'section_id' => $this->section->id,
            'power_watts' => 100,
            'points' => 2,
        ]);
    };
});

test('the cached score matches the configuration score methods', function () {
    ($this->logContact)();
    ($this->logContact)();
    $config = $this->config->fresh();

    $score = app(ScoreCache::class)->forConfiguration($config);

    expect($score->total())->toBe($config->calculateFinalScore())
        ->and($score->powerMultiplier)->toBe((int) $config->calculatePowerMultiplier())
        ->and($score->qsoScore)->toBe($config->calculateQsoScore())
        ->and($score->bonusScore)->toBe($config->calculateBonusScore())
        ->and($score->gotaBonus)->toBe($config->calculateGotaBonus())
        ->and($score->gotaCoachBonus)->toBe($config->calculateGotaCoachBonus())
        ->and($score->emergencyPowerBonus)->toBe($config->calculateEmergencyPowerBonus())
        ->and($score->breakdown->headline)->toEqual($config->scoreBreakdown()->headline);
});

test('the score is worked out once and reused', function () {
    ($this->logContact)();
    $first = app(ScoreCache::class)->forConfiguration($this->config->fresh())->total();

    // A write that skips model events doesn't clear the cache.
    Contact::withoutEvents(fn () => ($this->logContact)());

    expect(app(ScoreCache::class)->forConfiguration($this->config->fresh())->total())->toBe($first);
});

test('logging, editing and deleting a contact each clear the score', function () {
    $cache = app(ScoreCache::class);
    $contact = ($this->logContact)();
    $oneContact = $cache->forConfiguration($this->config->fresh())->total();

    ($this->logContact)();
    $twoContacts = $cache->forConfiguration($this->config->fresh())->total();
    expect($twoContacts)->toBeGreaterThan($oneContact);

    $contact->update(['points' => 0]);
    $edited = $cache->forConfiguration($this->config->fresh())->total();
    expect($edited)->toBeLessThan($twoContacts);

    $contact->update(['points' => 2]);
    $contact->delete();
    expect($cache->forConfiguration($this->config->fresh())->total())->toBe($oneContact);
});

test('a contact change moves the event data version on', function () {
    $before = ScoreCache::dataVersion($this->event->id);

    ($this->logContact)();

    expect(ScoreCache::dataVersion($this->event->id))->not->toBe($before);
});

test('a score worked out while a contact is saved is not served afterwards', function () {
    ($this->logContact)();
    $cache = app(ScoreCache::class);
    $saved = false;

    // A contact is saved after the score was worked out but before it is
    // stored, the way a slow reader and a logger overlap.
    EventBus::listen(WritingKey::class, function (WritingKey $event) use (&$saved): void {
        if ($saved || ! str_contains($event->key, ':score')) {
            return;
        }

        $saved = true;
        ($this->logContact)();
    });

    $stale = $cache->forConfiguration($this->config->fresh())->total();

    expect($saved)->toBeTrue()
        ->and($cache->forConfiguration($this->config->fresh())->total())->toBeGreaterThan($stale);
});

test('editing the event clears the score and moves the data version on', function () {
    ($this->logContact)();
    $cache = app(ScoreCache::class);
    $cache->forConfiguration($this->config->fresh());
    $version = ScoreCache::dataVersion($this->event->id);

    $this->event->update(['end_time' => now()->addHours(13)]);

    expect(ScoreCache::dataVersion($this->event->id))->not->toBe($version);
});

test('clearing the score does not look up the configuration event again', function () {
    ($this->logContact)();
    $contact = Contact::query()->latest('id')->firstOrFail();

    DB::enableQueryLog();
    ScoreCache::forget($contact->event_configuration_id);
    ScoreCache::forget($contact->event_configuration_id);
    $lookups = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains($query['query'], 'from "event_configurations"'));
    DB::disableQueryLog();

    expect($lookups)->toHaveCount(0);
});

test('claiming a bonus clears the score', function () {
    ($this->logContact)();
    $cache = app(ScoreCache::class);
    $before = $cache->forConfiguration($this->config->fresh())->total();

    $bonusType = BonusType::where('code', 'public_location')->where('rules_version', '2025')->firstOrFail();
    EventBonus::create([
        'event_configuration_id' => $this->config->id,
        'bonus_type_id' => $bonusType->id,
        'quantity' => 1,
        'calculated_points' => $bonusType->base_points,
        'is_verified' => true,
    ]);

    expect($cache->forConfiguration($this->config->fresh())->total())->toBe($before + $bonusType->base_points);
});

test('a score snapshot survives the trip through the cache store', function () {
    ($this->logContact)();
    $snapshot = ScoreSnapshot::compute($this->config->fresh());

    $copy = ScoreSnapshot::fromArray(unserialize(serialize($snapshot->toArray())));

    expect($copy)->toEqual($snapshot);
});
