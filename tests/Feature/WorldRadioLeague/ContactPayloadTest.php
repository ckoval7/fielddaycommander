<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Band;
use App\Models\Contact;
use App\Models\EventConfiguration;
use App\Models\Mode;
use App\Models\Section;
use App\Models\User;
use App\Services\WorldRadioLeague\ContactPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->config = EventConfiguration::factory()->create(['callsign' => 'W1AW', 'gota_callsign' => 'K1GOT', 'grid_square' => 'FN31pr']);
    $this->twenty = Band::create(['name' => '20m', 'meters' => 20, 'frequency_mhz' => 14.0]);
    $this->phone = Mode::create(['name' => 'Phone', 'category' => 'Phone']);
    $this->payloads = app(ContactPayload::class);
});

function wrlContact(array $attributes = []): Contact
{
    return Contact::factory()->create(array_merge([
        'event_configuration_id' => test()->config->id,
        'band_id' => test()->twenty->id,
        'mode_id' => test()->phone->id,
        'callsign' => 'K2ABC',
        'qso_time' => Carbon::parse('2027-06-27 18:05:09', 'UTC'),
    ], $attributes))->load(['band', 'mode', 'section', 'logger']);
}

test('builds the WRL fields for a phone contact', function () {
    $section = Section::factory()->create(['code' => 'EPA']);
    $logger = User::factory()->create(['call_sign' => 'n3xyz']);

    $payload = $this->payloads->build($this->config, wrlContact([
        'submode' => 'USB',
        'frequency_hz' => 14_250_000,
        'exchange_class' => '2A',
        'section_id' => $section->id,
        'logger_user_id' => $logger->id,
        'power_watts' => 100,
        'notes' => "Loud\nsignal",
        'rst_sent' => '59',
    ]));

    expect($payload)->toMatchArray([
        'programId' => 'FieldDayCommander',
        'call' => 'K2ABC',
        'timestamp' => '2027-06-27T18:05:09Z',
        'freq' => 14.25,
        'band' => '20m',
        'mode' => 'USB',
        'stationCallsign' => 'W1AW',
        'operator' => 'N3XYZ',
        'txPwr' => '100',
        'myGridsquare' => 'FN31pr',
        'rstSent' => '59',
        'notes' => 'Exchange: 2A EPA. Loud signal',
    ])->not->toHaveKey('logbookId')->not->toHaveKey('rstRcvd');
});

test('a phone contact with no sub-mode goes out as SSB on the band frequency', function () {
    $payload = $this->payloads->build($this->config, wrlContact(['submode' => null, 'frequency_hz' => null]));

    expect($payload['mode'])->toBe('SSB')
        ->and($payload['freq'])->toBe(14.0);
});

test('GOTA contacts use the GOTA call sign and operator', function () {
    $payload = $this->payloads->build($this->config, wrlContact([
        'is_gota_contact' => true,
        'gota_operator_callsign' => 'kd2new',
    ]));

    expect($payload['stationCallsign'])->toBe('K1GOT')
        ->and($payload['operator'])->toBe('KD2NEW');
});

test('satellite contacts take the band their frequency falls in', function () {
    $satellite = Band::create(['name' => 'Satellite', 'is_satellite' => true]);

    $contact = wrlContact(['band_id' => $satellite->id, 'frequency_hz' => 435_300_000]);

    expect($this->payloads->build($this->config, $contact)['band'])->toBe('70cm');
});

test('contacts WRL has no band for are not sent', function () {
    $satellite = Band::create(['name' => 'Satellite', 'is_satellite' => true]);
    $thirteen = Band::create(['name' => '13cm', 'frequency_mhz' => 2300.0]);

    expect($this->payloads->build($this->config, wrlContact(['band_id' => $thirteen->id])))->toBeNull()
        ->and($this->payloads->build($this->config, wrlContact(['band_id' => $satellite->id, 'frequency_hz' => null])))->toBeNull();
});

test('an invalid grid square is left out rather than refused', function () {
    $payload = $this->payloads->build($this->config, wrlContact(['grid_square' => 'ZZ99']));

    expect($payload)->not->toHaveKey('gridsquare');
});

test('updates leave out the fields WRL only takes on create', function () {
    $payload = $this->payloads->build($this->config, wrlContact()) + ['logbookId' => 'x'];

    expect($this->payloads->forUpdate($payload))->not->toHaveKeys(['programId', 'logbookId']);
});
