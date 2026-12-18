<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Band;
use App\Models\Contact;
use App\Models\EventConfiguration;
use App\Models\Mode;
use App\Models\WorldRadioLeagueConnection;
use App\Models\WorldRadioLeagueContactSync;
use App\Services\WorldRadioLeague\LiveSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->config = EventConfiguration::factory()->create(['callsign' => 'W1AW']);
    $this->band = Band::create(['name' => '20m', 'meters' => 20, 'frequency_mhz' => 14.0]);
    $this->mode = Mode::create(['name' => 'CW', 'category' => 'CW']);
    $this->connection = WorldRadioLeagueConnection::factory()->syncing()->create([
        'event_configuration_id' => $this->config->id,
        'logbook_id' => '11111111-1111-1111-1111-111111111111',
    ]);
});

function syncContact(array $attributes = []): Contact
{
    return Contact::factory()->create(array_merge([
        'event_configuration_id' => test()->config->id,
        'band_id' => test()->band->id,
        'mode_id' => test()->mode->id,
    ], $attributes));
}

function runSync(): array
{
    return app(LiveSync::class)->run(test()->connection->fresh());
}

test('a new contact is posted to the chosen logbook and its WRL id kept', function () {
    Http::fake(['api.worldradioleague.com/v1/contacts' => Http::response(['data' => ['id' => 'wrl-1']], 201)]);
    $contact = syncContact(['callsign' => 'K2ABC']);

    expect(runSync())->toMatchArray(['sent' => 1, 'stopped' => null]);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request['call'] === 'K2ABC'
        && $request['logbookId'] === '11111111-1111-1111-1111-111111111111'
        && $request['mode'] === 'CW'
        && $request->hasHeader('Authorization', 'Bearer '.test()->connection->api_key));

    expect($contact->worldRadioLeagueSync->wrl_contact_id)->toBe('wrl-1')
        ->and($this->connection->fresh()->last_synced_at)->not->toBeNull();
});

test('a contact already sent is not sent again until it changes, then it is patched', function () {
    Http::fake([
        'api.worldradioleague.com/v1/contacts' => Http::response(['data' => ['id' => 'wrl-1']], 201),
        'api.worldradioleague.com/v1/contacts/wrl-1' => Http::response(['data' => ['id' => 'wrl-1']]),
    ]);
    $contact = syncContact();

    runSync();
    expect(runSync()['sent'])->toBe(0);

    $this->travel(5)->seconds();
    $contact->update(['callsign' => 'K2XYZ']);

    expect(runSync()['sent'])->toBe(1);

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
        && str_ends_with($request->url(), '/v1/contacts/wrl-1')
        && $request['call'] === 'K2XYZ'
        && ! isset($request['logbookId'], $request['programId']));
});

test('deleting a contact, or it becoming a dupe, deletes it in WRL', function () {
    Http::fake(['api.worldradioleague.com/v1/contacts/*' => Http::response(['data' => ['deleted' => true]])]);
    $deleted = syncContact();
    $dupe = syncContact();
    WorldRadioLeagueContactSync::factory()->create(['contact_id' => $deleted->id, 'wrl_contact_id' => 'gone-1', 'contact_updated_at' => $deleted->updated_at]);
    WorldRadioLeagueContactSync::factory()->create(['contact_id' => $dupe->id, 'wrl_contact_id' => 'gone-2', 'contact_updated_at' => $dupe->updated_at]);

    $this->travel(5)->seconds();
    $deleted->delete();
    $dupe->forceFill(['is_duplicate' => true])->saveQuietly();

    expect(runSync()['removed'])->toBe(2);

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/gone-1'));
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/gone-2'));
    expect($deleted->worldRadioLeagueSync()->first()->wrl_contact_id)->toBeNull();
});

test('a contact WRL already holds is recorded as sent', function () {
    Http::fake(['api.worldradioleague.com/v1/contacts' => Http::response(['error' => [
        'code' => 'DUPLICATE_CONTACT', 'message' => 'Already logged', 'existingContactId' => 'wrl-old',
    ]], 409)]);
    $contact = syncContact();

    expect(runSync()['sent'])->toBe(1)
        ->and($contact->worldRadioLeagueSync->wrl_contact_id)->toBe('wrl-old');
});

test('a contact WRL refuses is recorded and not retried until it changes', function () {
    Http::fake(['api.worldradioleague.com/v1/contacts' => Http::response(['error' => [
        'code' => 'VALIDATION_ERROR', 'message' => 'call is not a callsign', 'field' => 'call',
    ]], 422)]);
    $contact = syncContact();

    expect(runSync()['refused'])->toBe(1);
    expect(runSync()['refused'])->toBe(0);
    Http::assertSentCount(1);

    $sync = $contact->worldRadioLeagueSync;
    expect($sync->skipped_reason)->toBe(WorldRadioLeagueContactSync::SKIPPED_REFUSED)
        ->and($sync->error_code)->toBe('VALIDATION_ERROR');
});

test('contacts on bands WRL lacks are skipped without a request', function () {
    Http::fake();
    $contact = syncContact(['band_id' => Band::create(['name' => '13cm', 'frequency_mhz' => 2300.0])->id]);

    runSync();

    Http::assertNothingSent();
    expect($contact->worldRadioLeagueSync->skipped_reason)->toBe(WorldRadioLeagueContactSync::SKIPPED_BAND);
});

test('with no internet the pass stops quietly and the contact waits', function () {
    Http::fake(fn () => throw new ConnectionException('Could not resolve host'));
    $contact = syncContact();

    expect(runSync()['stopped'])->toBe('NETWORK');

    expect($contact->worldRadioLeagueSync)->toBeNull()
        ->and($this->connection->fresh()->last_error_code)->toBe('NETWORK')
        ->and($this->connection->fresh()->paused_until)->toBeNull();
});

test('a rate limit pauses sync for as long as WRL asks', function () {
    Http::fake(['api.worldradioleague.com/v1/contacts' => Http::response(['error' => ['code' => 'RATE_LIMITED', 'message' => 'Slow down']], 429, ['Retry-After' => '120'])]);
    syncContact();

    runSync();

    $connection = $this->connection->fresh();
    expect($connection->isPaused())->toBeTrue()
        ->and($connection->paused_until->diffInSeconds(now(), true))->toBeGreaterThan(100);
    expect(runSync()['stopped'])->toBe('not_ready');
});

test('a revoked key stops the pass and records why', function () {
    Http::fake(['api.worldradioleague.com/*' => Http::response(['error' => ['code' => 'KEY_REVOKED', 'message' => 'Revoked']], 401)]);
    syncContact();

    runSync();

    expect($this->connection->fresh())
        ->last_error_code->toBe('KEY_REVOKED')
        ->isPaused()->toBeTrue();
});

test('a contact deleted in WRL is logged again when it changes here', function () {
    Http::fake([
        'api.worldradioleague.com/v1/contacts/wrl-1' => Http::response(['error' => ['code' => 'NOT_FOUND', 'message' => 'No such contact']], 404),
        'api.worldradioleague.com/v1/contacts' => Http::response(['data' => ['id' => 'wrl-2']], 201),
    ]);
    $contact = syncContact();
    WorldRadioLeagueContactSync::factory()->create(['contact_id' => $contact->id, 'wrl_contact_id' => 'wrl-1', 'contact_updated_at' => $contact->updated_at->copy()->subMinute()]);

    runSync();

    expect($contact->worldRadioLeagueSync()->first()->wrl_contact_id)->toBe('wrl-2');
});

test('the scheduled command syncs only connections with live sync on', function () {
    Http::fake(['api.worldradioleague.com/v1/contacts' => Http::response(['data' => ['id' => 'wrl-1']], 201)]);
    syncContact();
    $other = EventConfiguration::factory()->create();
    WorldRadioLeagueConnection::factory()->create(['event_configuration_id' => $other->id]);
    Contact::factory()->create(['event_configuration_id' => $other->id, 'band_id' => $this->band->id, 'mode_id' => $this->mode->id]);

    $this->artisan('wrl:sync')->assertSuccessful();

    Http::assertSentCount(1);
});
