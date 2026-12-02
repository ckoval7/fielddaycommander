<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Events\ContactChanged;
use App\Livewire\Logging\LoggingInterface;
use App\Models\AuditLog;
use App\Models\Band;
use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\Mode;
use App\Models\OperatingSession;
use App\Models\Section;
use App\Models\Station;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    DB::table('system_config')->insert(
        ['key' => 'setup_completed', 'value' => 'true'],
    );

    // Create reference data
    $this->band = Band::first() ?? Band::create([
        'name' => '20m', 'meters' => 20, 'frequency_mhz' => 14.175,
        'allowed_fd' => true, 'sort_order' => 4,
    ]);

    $this->phoneMode = Mode::where('name', 'Phone')->first() ?? Mode::create([
        'name' => 'Phone', 'category' => 'Phone', 'points_fd' => 1, 'points_wfd' => 1,
    ]);

    $this->cwMode = Mode::where('name', 'CW')->first() ?? Mode::create([
        'name' => 'CW', 'category' => 'CW', 'points_fd' => 2, 'points_wfd' => 2,
    ]);

    $this->section = Section::firstOrCreate(
        ['code' => 'CT'],
        ['name' => 'Connecticut', 'region' => 'W1', 'country' => 'US', 'is_active' => true],
    );

    $this->stxSection = Section::firstOrCreate(
        ['code' => 'STX'],
        ['name' => 'South Texas', 'region' => 'W5', 'country' => 'US', 'is_active' => true],
    );

    // Create active event
    $this->event = Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);

    $this->config = EventConfiguration::factory()->create([
        'event_id' => $this->event->id,
        'section_id' => $this->stxSection->id,
        'transmitter_count' => 3,
    ]);

    $this->station = Station::factory()->create([
        'event_configuration_id' => $this->config->id,
        'name' => 'Phone 1',
    ]);

    // Create user with permission
    $this->user = User::factory()->create();
    Permission::firstOrCreate(['name' => 'log-contacts']);
    $role = Role::firstOrCreate(['name' => 'Operator', 'guard_name' => 'web']);
    $role->givePermissionTo('log-contacts');
    $this->user->assignRole($role);

    // Create active session
    $this->session = OperatingSession::factory()->active()->create([
        'station_id' => $this->station->id,
        'operator_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'power_watts' => 100,
        'qso_count' => 0,
    ]);
});

test('unauthenticated user is redirected', function () {
    $this->get(route('logging.session', $this->session))
        ->assertRedirect(route('login'));
});

test('user without log-contacts permission is forbidden', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('logging.session', $this->session))
        ->assertForbidden();
});

test('session operator with log-contacts can open the logging page', function () {
    $this->actingAs($this->user)
        ->get(route('logging.session', $this->session))
        ->assertOk()
        ->assertSeeLivewire(LoggingInterface::class);
});

test('user cannot access another users session', function () {
    $otherUser = User::factory()->create();
    $otherUser->givePermissionTo('log-contacts');

    $this->actingAs($otherUser);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertForbidden();
});

test('ended session redirects to station select', function () {
    $this->actingAs($this->user);

    $endedSession = OperatingSession::factory()->ended()->create([
        'station_id' => $this->station->id,
        'operator_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $endedSession])
        ->assertRedirect(route('logging.station-select'));
});

test('external session redirects to station select with warning', function () {
    $this->actingAs($this->user);

    $externalSession = OperatingSession::factory()->active()->external('N1MM')->create([
        'station_id' => $this->station->id,
        'operator_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $externalSession])
        ->assertRedirect(route('logging.station-select'));

    expect(session('warning'))->toBe('This session is managed by N1MM.');
});

test('session info displays correctly', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertStatus(200)
        ->assertSee('Phone 1')
        ->assertSee('20m')
        ->assertSee('Phone')
        ->assertSee('100W');
});

test('queued contact sync indicators wait for the pending delay', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSee("contact.status !== 'editing' && isPendingIndicatorVisible(contact)", false)
        ->assertSee("contact.status === 'syncing') && isPendingIndicatorVisible(contact)", false);
});

test('logging screen has a warning for contacts the browser cannot save', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSeeHtml('data-queue-storage-warning')
        ->assertSee('x-show="storageWarningVisible"', false)
        ->assertSee("Contacts waiting to sync aren't saved on this device.", false);
});

test('club exchange is displayed with callsign', function () {
    $this->actingAs($this->user);

    $callsign = $this->config->callsign;
    $classCode = $this->config->operatingClass->code ?? '?';
    $expectedExchange = "{$callsign} 3{$classCode} STX";

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSee($expectedExchange);
});

test('phonetic exchange is displayed', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSee('Sierra Tango X-ray');
});

test('duplicate warning appears for dupe callsign', function () {
    $this->actingAs($this->user);

    // Create an existing contact for this callsign/band/mode/config
    Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1AW',
        'is_duplicate' => false,
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->set('exchangeInput', 'W1AW 3A CT')
        ->assertSet('isDuplicate', true)
        ->assertSee('W1AW already worked on 20m Phone');
});

test('clear input resets fields', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->set('exchangeInput', 'W1AW 3A CT')
        ->call('clearInput')
        ->assertSet('exchangeInput', '')
        ->assertSet('isDuplicate', false)
        ->assertSet('dupeWarning', '')
        ->assertSet('parseError', '');
});

test('recent contacts shows session contacts only', function () {
    $this->actingAs($this->user);

    // Create a contact for this session
    Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'K5ABC',
        'qso_time' => now(),
    ]);

    // Create another session and a contact for it
    $otherSession = OperatingSession::factory()->active()->create([
        'station_id' => $this->station->id,
        'operator_user_id' => User::factory()->create()->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
    ]);

    Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $otherSession->id,
        'logger_user_id' => $otherSession->operator_user_id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'N0OTHER',
        'qso_time' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSee('K5ABC')
        ->assertDontSee('N0OTHER');
});

test('recent contacts render oldest first so the newest sits above the input', function () {
    $this->actingAs($this->user);

    Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'K5OLD',
        'qso_time' => now()->subMinutes(10),
        'exchange_class' => '1D',
    ]);

    Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1NEW',
        'qso_time' => now(),
        'exchange_class' => '3A',
    ]);

    // The older contact (K5OLD) should appear before the newest one (W1NEW)
    // in the rendered HTML
    $html = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->html();

    $posNew = strpos($html, 'W1NEW');
    $posOld = strpos($html, 'K5OLD');

    expect($posOld)->toBeLessThan($posNew);
});

test('end session sets end time and redirects', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->call('endSession')
        ->assertRedirect(route('logging.station-select'));

    $this->session->refresh();
    expect($this->session->end_time)->not->toBeNull();
});

test('cw mode points are assigned by API on sync', function () {
    $this->actingAs($this->user);

    // Create a CW session
    $cwSession = OperatingSession::factory()->active()->create([
        'station_id' => $this->station->id,
        'operator_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->cwMode->id,
        'power_watts' => 100,
        'qso_count' => 0,
    ]);

    // Sync a CW contact via API to verify points
    $this->postJson('/logging/contacts', [
        'uuid' => fake()->uuid(),
        'operating_session_id' => $cwSession->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->cwMode->id,
        'callsign' => 'W1AW',
        'section_id' => $this->section->id,
        'exchange_class' => '3A',
        'power_watts' => 100,
        'qso_time' => now()->toISOString(),
    ])->assertCreated();

    $contact = Contact::where('callsign', 'W1AW')->first();
    expect($contact->points)->toBe(2);
});

test('phone mode points are assigned by API on sync', function () {
    $this->actingAs($this->user);

    $this->postJson('/logging/contacts', [
        'uuid' => fake()->uuid(),
        'operating_session_id' => $this->session->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1AW',
        'section_id' => $this->section->id,
        'exchange_class' => '3A',
        'power_watts' => 100,
        'qso_time' => now()->toISOString(),
    ])->assertCreated();

    $contact = Contact::where('callsign', 'W1AW')->first();
    expect($contact->points)->toBe(1);
});

test('suggestions appear for callsign worked on different band', function () {
    $this->actingAs($this->user);

    // Create a second band for the existing contact
    $otherBand = Band::where('name', '!=', '20m')->first() ?? Band::create([
        'name' => '40m', 'meters' => 40, 'frequency_mhz' => 7.150,
        'allowed_fd' => true, 'sort_order' => 5,
    ]);

    // W1AW was worked on 40m Phone (different band from our 20m session)
    Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $otherBand->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1AW',
        'exchange_class' => '3A',
        'section_id' => $this->section->id,
        'is_duplicate' => false,
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->set('exchangeInput', 'W1')
        ->assertCount('suggestions', 1)
        ->assertSee('W1AW 3A CT');
});

test('suggestions do not include callsigns already worked on current band and mode', function () {
    $this->actingAs($this->user);

    // W1AW already worked on 20m Phone (same as current session) = dupe, not a suggestion
    Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1AW',
        'exchange_class' => '3A',
        'section_id' => $this->section->id,
        'is_duplicate' => false,
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->set('exchangeInput', 'W1')
        ->assertCount('suggestions', 0);
});

test('suggestions clear after typing a space', function () {
    $this->actingAs($this->user);

    $otherBand = Band::where('name', '!=', '20m')->first() ?? Band::create([
        'name' => '40m', 'meters' => 40, 'frequency_mhz' => 7.150,
        'allowed_fd' => true, 'sort_order' => 5,
    ]);

    Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $otherBand->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1AW',
        'exchange_class' => '3A',
        'section_id' => $this->section->id,
        'is_duplicate' => false,
    ]);

    // Typing callsign shows suggestions
    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->set('exchangeInput', 'W1')
        ->assertCount('suggestions', 1)
        // Adding a space (moving to class/section) clears them
        ->set('exchangeInput', 'W1AW ')
        ->assertCount('suggestions', 0);
});

test('selectSuggestion fills full exchange and clears suggestions', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->call('selectSuggestion', 'W1AW 3A CT')
        ->assertSet('exchangeInput', 'W1AW 3A CT')
        ->assertCount('suggestions', 0)
        ->assertDispatched('suggestion-selected');
});

test('contact-synced event refreshes recent contacts list', function () {
    $this->actingAs($this->user);

    $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertDontSee('K5NEW');

    // Simulate a contact being synced via the API (as the JS queue does)
    Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'K5NEW',
        'qso_time' => now(),
    ]);

    $this->session->update(['qso_count' => 1]);

    // Fire the Livewire event that the JS queue dispatches after sync
    $component->dispatch('contact-synced')
        ->assertSee('K5NEW');
});

test('GOTA station shows operator fields', function () {
    $this->actingAs($this->user);

    $gotaStation = Station::factory()->gota()->create([
        'event_configuration_id' => $this->config->id,
    ]);

    $gotaSession = OperatingSession::factory()->active()->create([
        'station_id' => $gotaStation->id,
        'operator_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'power_watts' => 100,
        'qso_count' => 0,
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $gotaSession])
        ->assertSee('GOTA Operator')
        ->assertSee('First Name')
        ->assertSee('Last Name');
});

test('GOTA operator panel is refilled from the latest contact after a reload', function () {
    $this->actingAs($this->user);

    $gotaStation = Station::factory()->gota()->create([
        'event_configuration_id' => $this->config->id,
    ]);

    $gotaSession = OperatingSession::factory()->active()->create([
        'station_id' => $gotaStation->id,
        'operator_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'power_watts' => 100,
        'qso_count' => 0,
    ]);

    Contact::factory()->gota()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $gotaSession->id,
        'qso_time' => now()->subMinutes(10),
        'gota_operator_first_name' => 'Earlier',
        'gota_operator_last_name' => 'Operator',
        'gota_operator_callsign' => 'KC1OLD',
    ]);

    Contact::factory()->gota()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $gotaSession->id,
        'qso_time' => now()->subMinute(),
        'gota_operator_first_name' => 'Jamie',
        'gota_operator_last_name' => 'Rivera',
        'gota_operator_callsign' => 'KC1NEW',
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $gotaSession])
        ->assertSet('gotaOperatorFirstName', 'Jamie')
        ->assertSet('gotaOperatorLastName', 'Rivera')
        ->assertSet('gotaOperatorCallsign', 'KC1NEW')
        ->assertSet('gotaOperatorUserId', null);
});

test('GOTA operator panel starts empty when the session has no contacts', function () {
    $this->actingAs($this->user);

    $gotaStation = Station::factory()->gota()->create([
        'event_configuration_id' => $this->config->id,
    ]);

    $gotaSession = OperatingSession::factory()->active()->create([
        'station_id' => $gotaStation->id,
        'operator_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'power_watts' => 100,
        'qso_count' => 0,
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $gotaSession])
        ->assertSet('gotaOperatorFirstName', '')
        ->assertSet('gotaOperatorCallsign', '');
});

test('non-GOTA station does not show operator fields', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertDontSee('GOTA Operator');
});

test('GOTA station uses gota_callsign in exchange', function () {
    $this->actingAs($this->user);

    $this->config->update(['gota_callsign' => 'W5GOT']);

    $gotaStation = Station::factory()->gota()->create([
        'event_configuration_id' => $this->config->id,
    ]);

    $gotaSession = OperatingSession::factory()->active()->create([
        'station_id' => $gotaStation->id,
        'operator_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'power_watts' => 100,
        'qso_count' => 0,
    ]);

    $classCode = $this->config->operatingClass->code ?? '?';
    $expectedExchange = "W5GOT {$this->config->transmitter_count}{$classCode} STX";

    Livewire::test(LoggingInterface::class, ['operatingSession' => $gotaSession])
        ->assertSee($expectedExchange);
});

test('selectGotaUser fills operator fields from user record', function () {
    $this->actingAs($this->user);

    $gotaStation = Station::factory()->gota()->create([
        'event_configuration_id' => $this->config->id,
    ]);

    $gotaSession = OperatingSession::factory()->active()->create([
        'station_id' => $gotaStation->id,
        'operator_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'power_watts' => 100,
        'qso_count' => 0,
    ]);

    $gotaOperator = User::factory()->create([
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'call_sign' => 'KD5TST',
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $gotaSession])
        ->call('selectGotaUser', $gotaOperator->id)
        ->assertSet('gotaOperatorUserId', $gotaOperator->id)
        ->assertSet('gotaOperatorFirstName', 'Jane')
        ->assertSet('gotaOperatorLastName', 'Doe')
        ->assertSet('gotaOperatorCallsign', 'KD5TST');
});

test('clearGotaUser resets all operator fields', function () {
    $this->actingAs($this->user);

    $gotaStation = Station::factory()->gota()->create([
        'event_configuration_id' => $this->config->id,
    ]);

    $gotaSession = OperatingSession::factory()->active()->create([
        'station_id' => $gotaStation->id,
        'operator_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'power_watts' => 100,
        'qso_count' => 0,
    ]);

    $gotaOperator = User::factory()->create([
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'call_sign' => 'KD5TST',
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $gotaSession])
        ->call('selectGotaUser', $gotaOperator->id)
        ->call('clearGotaUser')
        ->assertSet('gotaOperatorUserId', null)
        ->assertSet('gotaOperatorFirstName', '')
        ->assertSet('gotaOperatorLastName', '')
        ->assertSet('gotaOperatorCallsign', '');
});

test('gotaUserResults returns matching users', function () {
    $this->actingAs($this->user);

    $gotaStation = Station::factory()->gota()->create([
        'event_configuration_id' => $this->config->id,
    ]);

    $gotaSession = OperatingSession::factory()->active()->create([
        'station_id' => $gotaStation->id,
        'operator_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'power_watts' => 100,
        'qso_count' => 0,
    ]);

    User::factory()->create([
        'first_name' => 'Unique',
        'last_name' => 'SearchTarget',
        'call_sign' => 'KD5UNQ',
    ]);

    $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $gotaSession])
        ->set('gotaUserSearch', 'SearchTarget');

    $results = $component->get('gotaUserResults');
    expect($results)->toHaveCount(1)
        ->and($results[0]['call_sign'])->toBe('KD5UNQ');
});

test('gotaUserResults returns empty for short search', function () {
    $this->actingAs($this->user);

    $gotaStation = Station::factory()->gota()->create([
        'event_configuration_id' => $this->config->id,
    ]);

    $gotaSession = OperatingSession::factory()->active()->create([
        'station_id' => $gotaStation->id,
        'operator_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'power_watts' => 100,
        'qso_count' => 0,
    ]);

    $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $gotaSession])
        ->set('gotaUserSearch', 'K');

    $results = $component->get('gotaUserResults');
    expect($results)->toBeEmpty();
});

test('suggestions show full exchange and worked-on bands', function () {
    $this->actingAs($this->user);

    $otherBand = Band::where('name', '!=', '20m')->first() ?? Band::create([
        'name' => '40m', 'meters' => 40, 'frequency_mhz' => 7.150,
        'allowed_fd' => true, 'sort_order' => 5,
    ]);

    Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $otherBand->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'K5ABC',
        'exchange_class' => '1D',
        'section_id' => $this->stxSection->id,
        'is_duplicate' => false,
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->set('exchangeInput', 'K5')
        ->assertSee('K5ABC 1D STX')
        ->assertSee('40m Phone');
});

test('deleteContact soft-deletes contact and decrements qso_count', function () {
    $this->actingAs($this->user);
    $this->session->update(['qso_count' => 1]);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1DEL',
        'qso_time' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->call('deleteContact', $contact->id);

    expect($contact->fresh()->trashed())->toBeTrue()
        ->and($this->session->fresh()->qso_count)->toBe(0);
});

test('deleteContact and restoreContact broadcast to open event pages', function () {
    $this->actingAs($this->user);
    EventFacade::fake([ContactChanged::class]);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1DEL',
        'qso_time' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->call('deleteContact', $contact->id)
        ->call('restoreContact', $contact->id);

    EventFacade::assertDispatched(ContactChanged::class, fn (ContactChanged $event) => $event->broadcastAs() === 'ContactDeleted'
        && $event->eventId === $this->config->event_id
        && $event->contactIds === [$contact->id]);
    EventFacade::assertDispatched(ContactChanged::class, fn (ContactChanged $event) => $event->broadcastAs() === 'ContactUpdated');
});

test('deleteContact logs audit entry', function () {
    $this->actingAs($this->user);
    $this->session->update(['qso_count' => 1]);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1AUD',
        'qso_time' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->call('deleteContact', $contact->id);

    $this->assertDatabaseHas('audit_logs', [
        'action' => 'contact.deleted',
        'auditable_type' => Contact::class,
        'auditable_id' => $contact->id,
        'user_id' => $this->user->id,
    ]);
});

test('deleteContact rejects when session is ended', function () {
    $this->actingAs($this->user);
    $this->session->update(['qso_count' => 1]);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1END',
        'qso_time' => now(),
    ]);

    // Mount while session is active, then end it before calling delete
    $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session]);

    $this->session->update(['end_time' => now()]);

    $component->call('deleteContact', $contact->id)
        ->assertForbidden();

    expect($contact->fresh()->trashed())->toBeFalse();
});

test('deleteContact rejects contact from another session', function () {
    $this->actingAs($this->user);

    $otherSession = OperatingSession::factory()->active()->create([
        'station_id' => $this->station->id,
        'operator_user_id' => User::factory()->create()->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
    ]);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $otherSession->id,
        'logger_user_id' => $otherSession->operator_user_id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1OTH',
        'qso_time' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->call('deleteContact', $contact->id)
        ->assertForbidden();

    expect($contact->fresh()->trashed())->toBeFalse();
});

test('restoreContact restores soft-deleted contact and increments qso_count', function () {
    $this->actingAs($this->user);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1RST',
        'qso_time' => now(),
        'deleted_at' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->call('restoreContact', $contact->id);

    expect($contact->fresh()->trashed())->toBeFalse()
        ->and($this->session->fresh()->qso_count)->toBe(1);
});

test('restoreContact logs audit entry', function () {
    $this->actingAs($this->user);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1RSA',
        'qso_time' => now(),
        'deleted_at' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->call('restoreContact', $contact->id);

    $this->assertDatabaseHas('audit_logs', [
        'action' => 'contact.restored',
        'auditable_type' => Contact::class,
        'auditable_id' => $contact->id,
        'user_id' => $this->user->id,
    ]);
});

test('restoreContact rejects contact from another session', function () {
    $this->actingAs($this->user);

    $otherSession = OperatingSession::factory()->active()->create([
        'station_id' => $this->station->id,
        'operator_user_id' => User::factory()->create()->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
    ]);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $otherSession->id,
        'logger_user_id' => $otherSession->operator_user_id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1OTR',
        'qso_time' => now(),
        'deleted_at' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->call('restoreContact', $contact->id)
        ->assertForbidden();

    expect($contact->fresh()->trashed())->toBeTrue();
});

test('restoreContact rejects when session is ended', function () {
    $this->actingAs($this->user);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1RSE',
        'qso_time' => now(),
        'deleted_at' => now(),
    ]);

    $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session]);

    $this->session->update(['end_time' => now()]);

    $component->call('restoreContact', $contact->id)
        ->assertForbidden();

    expect($contact->fresh()->trashed())->toBeTrue();
});

test('updateContact rejects when session is ended', function () {
    $this->actingAs($this->user);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1UPE',
        'exchange_class' => '3A',
        'section_id' => $this->section->id,
        'qso_time' => now(),
    ]);

    $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session]);

    $this->session->update(['end_time' => now()]);

    $component->call('updateContact', $contact->id, 'W1NEW 1D STX')
        ->assertForbidden();

    expect($contact->fresh()->callsign)->toBe('W1UPE');
});

test('updateContact updates contact fields', function () {
    $this->actingAs($this->user);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1OLD',
        'exchange_class' => '3A',
        'section_id' => $this->section->id,
        'qso_time' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->call('updateContact', $contact->id, 'W1NEW 1D STX')
        ->assertReturned(null);

    $contact->refresh();
    expect($contact->callsign)->toBe('W1NEW')
        ->and($contact->exchange_class)->toBe('1D')
        ->and($contact->section_id)->toBe($this->stxSection->id);
});

test('updateContact logs audit entry with old and new values', function () {
    $this->actingAs($this->user);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1OLD',
        'exchange_class' => '3A',
        'section_id' => $this->section->id,
        'qso_time' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->call('updateContact', $contact->id, 'W1FIX 1D STX');

    $audit = AuditLog::where('action', 'contact.updated')
        ->where('auditable_id', $contact->id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->old_values['callsign'])->toBe('W1OLD')
        ->and($audit->new_values['callsign'])->toBe('W1FIX');
});

test('updateContact rejects invalid exchange', function () {
    $this->actingAs($this->user);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1OLD',
        'exchange_class' => '3A',
        'section_id' => $this->section->id,
        'qso_time' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->call('updateContact', $contact->id, 'INVALID')
        ->assertSet('parseError', 'Enter callsign, class, and section (e.g. W1AW 3A CT)')
        ->assertReturned('Enter callsign, class, and section (e.g. W1AW 3A CT)');

    expect($contact->fresh()->callsign)->toBe('W1OLD');
});

test('updateContact rejects contact from another session', function () {
    $this->actingAs($this->user);

    $otherSession = OperatingSession::factory()->active()->create([
        'station_id' => $this->station->id,
        'operator_user_id' => User::factory()->create()->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
    ]);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $otherSession->id,
        'logger_user_id' => $otherSession->operator_user_id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1OTH',
        'exchange_class' => '3A',
        'section_id' => $this->section->id,
        'qso_time' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->call('updateContact', $contact->id, 'W1NEW 1D STX')
        ->assertForbidden();

    expect($contact->fresh()->callsign)->toBe('W1OTH');
});

test('deleted contact shows in recent contacts with undo button', function () {
    $this->actingAs($this->user);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1DEL',
        'qso_time' => now(),
        'deleted_at' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSee('W1DEL')
        ->assertSeeHtml('Undo');
});

test('delete then undo restores contact fully', function () {
    $this->actingAs($this->user);
    $this->session->update(['qso_count' => 1]);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1RND',
        'qso_time' => now(),
    ]);

    $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->call('deleteContact', $contact->id);

    expect($contact->fresh()->trashed())->toBeTrue()
        ->and($this->session->fresh()->qso_count)->toBe(0);

    $component->call('restoreContact', $contact->id);

    expect($contact->fresh()->trashed())->toBeFalse()
        ->and($this->session->fresh()->qso_count)->toBe(1);
});

test('logging interface emits mobile-friendly responsive classes', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSeeHtml('max-lg:z-10 lg:z-30')
        ->assertSeeHtml('flex flex-col sm:flex-row gap-2')
        ->assertSeeHtml('hidden sm:grid md:grid-cols-2');
});

test('sub-mode input sits in the sticky bar beside power on desktop and mobile', function () {
    $this->actingAs($this->user);

    $html = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])->html();

    $stickyBar = Str::between($html, 'data-log-sticky-bar', 'Your Exchange');

    expect(substr_count($stickyBar, 'list="log-submodes"'))->toBe(2)
        ->and(substr_count($html, 'list="log-submodes"'))->toBe(2)
        ->and($stickyBar)->toContain('id="log-submodes"');
});

test('logging interface wraps action buttons so they share mobile row', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSeeHtml('<div class="flex gap-2 sm:contents">');
});

test('logging interface exchange input has a stable DOM id', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSeeHtml('id="exchange-input"');
});

test('logging interface renders mobile card list for recent QSOs', function () {
    $this->actingAs($this->user);

    Contact::factory()->create([
        'operating_session_id' => $this->session->id,
        'event_configuration_id' => $this->config->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'section_id' => $this->section->id,
        'callsign' => 'W1AW',
        'exchange_class' => '3A',
        'qso_time' => now(),
    ]);

    $html = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])->html();

    expect($html)->toContain('max-sm:group-has-[tbody_tr]/log:block space-y-1.5')
        ->toContain('recallByContactId(')
        ->toContain('recallByUuid(contact.uuid)')
        ->toContain('class="hidden sm:group-has-[tbody_tr]/log:block"');
});

test('logging interface renders button-morph templates for recall mode', function () {
    $this->actingAs($this->user);

    $html = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])->html();

    expect($html)->toContain('x-if="!isRecalling"')
        ->toContain('saveRecalled($refs.exchangeInput)')
        ->toContain('deleteRecalled($refs.exchangeInput)')
        ->toContain('exitRecall($refs.exchangeInput)')
        ->toContain('>Save<')
        ->toContain('>Delete<')
        ->toContain('>Cancel<');
});

test('recentContacts includes trashed contacts during active session', function () {
    $this->actingAs($this->user);

    Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1ACT',
        'qso_time' => now(),
    ]);

    Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1DEL',
        'qso_time' => now()->subMinute(),
        'deleted_at' => now(),
    ]);

    $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session]);

    $recentContacts = $component->get('recentContacts');
    $callsigns = $recentContacts->pluck('callsign')->toArray();

    expect($callsigns)->toContain('W1ACT')
        ->and($callsigns)->toContain('W1DEL');
});

test('recentContacts puts the later of two same-second contacts first', function () {
    $this->actingAs($this->user);

    $qsoTime = now()->startOfSecond();

    foreach (['W1FST', 'W1SND'] as $callsign) {
        Contact::factory()->create([
            'event_configuration_id' => $this->config->id,
            'operating_session_id' => $this->session->id,
            'logger_user_id' => $this->user->id,
            'band_id' => $this->band->id,
            'mode_id' => $this->phoneMode->id,
            'callsign' => $callsign,
            'qso_time' => $qsoTime,
        ]);
    }

    $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session]);

    expect($component->get('recentContacts')->pluck('callsign')->all())->toBe(['W1SND', 'W1FST']);
});

test('QSO history renders oldest to newest on both mobile and desktop', function () {
    $this->actingAs($this->user);

    $older = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1OLD',
        'qso_time' => now()->subMinutes(5),
    ]);

    $newer = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1NEW',
        'qso_time' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSeeHtmlInOrder([
            'wire:key="card-'.$older->id.'"',
            'wire:key="card-'.$newer->id.'"',
            'wire:key="contact-'.$older->id.'"',
            'wire:key="contact-'.$newer->id.'"',
        ]);
});

test('exchange input is docked below the QSO history', function () {
    $this->actingAs($this->user);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => 'W1AW',
        'qso_time' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSeeHtmlInOrder([
            'wire:key="card-'.$contact->id.'"',
            'wire:key="contact-'.$contact->id.'"',
            'id="exchange-input"',
        ]);
});

test('recent QSO rows expose the contact uuid so queued copies can be pruned', function () {
    $this->actingAs($this->user);

    $contact = Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'uuid' => (string) Str::uuid(),
        'qso_time' => now(),
    ]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSeeHtml('data-contact-uuid="'.$contact->uuid.'"')
        ->assertSeeHtml('parseInt('.$this->session->fresh()->qso_count.') + sessionQueueCount');
});

test('empty log hides its containers with CSS, not x-cloak that a morph would re-add', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSee('No contacts logged yet.')
        ->assertSeeHtml('group-has-[tbody_tr]/log:hidden')
        ->assertSeeHtml('class="hidden max-sm:group-has-[tbody_tr]/log:block space-y-1.5 p-3"')
        ->assertSeeHtml('class="hidden sm:group-has-[tbody_tr]/log:block"')
        ->assertDontSeeHtml('x-show="queue.length > 0"');
});

test('recent QSOs are numbered by session order, skipping deleted contacts', function () {
    $this->actingAs($this->user);

    $makeContact = fn (string $callsign, int $minutesAgo, bool $deleted = false) => Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'callsign' => $callsign,
        'qso_time' => now()->subMinutes($minutesAgo),
        'deleted_at' => $deleted ? now() : null,
    ]);

    $first = $makeContact('W1ONE', 30);
    $deleted = $makeContact('W1DEL', 20, deleted: true);
    $second = $makeContact('W1TWO', 10);
    $third = $makeContact('W1THR', 0);

    $numbers = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->get('recentContactNumbers');

    expect($numbers)->toBe([
        $first->id => 1,
        $second->id => 2,
        $third->id => 3,
    ]);
});

test('recent QSO numbers continue from contacts older than the recent list', function () {
    $this->actingAs($this->user);

    Contact::factory()->count(55)->sequence(fn ($sequence) => [
        'qso_time' => now()->subMinutes(100 - $sequence->index),
    ])->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
    ]);

    $numbers = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->get('recentContactNumbers');

    expect($numbers)->toHaveCount(50)
        ->and(min($numbers))->toBe(6)
        ->and(max($numbers))->toBe(55);
});

test('the contact queue is given the server clock to stamp qso times on', function () {
    Date::setTestNow(now()->startOfSecond());

    Livewire::actingAs($this->user)
        ->test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSeeHtml('server_time_ms: '.now()->getTimestampMs().',');
});

test('failed contact retry and discard buttons are labelled for touch and screen readers', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSeeHtml(":aria-label=\"'Retry ' + contact.callsign\"")
        ->assertSeeHtml(":aria-label=\"'Discard ' + contact.callsign\"");
});

test('full-bleed logging layout matches the 12px phone gutter', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSeeHtml('class="max-sm:-mx-3"')
        ->assertDontSeeHtml('max-sm:-mx-5');
});

test('first contact with a section in the event is marked New Section', function () {
    $this->actingAs($this->user);

    $contact = fn (array $attributes) => Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'is_duplicate' => false,
        ...$attributes,
    ]);

    $otherSession = OperatingSession::factory()->create([
        'station_id' => $this->station->id,
        'operator_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->cwMode->id,
    ]);

    // STX was first worked in another session, so it is not new here
    $contact(['operating_session_id' => $otherSession->id, 'callsign' => 'W5OLD', 'section_id' => $this->stxSection->id, 'qso_time' => now()->subHours(2)]);
    $stxAgain = $contact(['callsign' => 'W5NEW', 'section_id' => $this->stxSection->id, 'qso_time' => now()->subHour()]);

    $firstCt = $contact(['callsign' => 'W1AAA', 'section_id' => $this->section->id, 'qso_time' => now()->subMinutes(30)]);
    $secondCt = $contact(['callsign' => 'W1BBB', 'section_id' => $this->section->id, 'qso_time' => now()->subMinutes(10)]);

    $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session]);

    expect($component->instance()->newSectionContactIds)->toBe([$firstCt->id => true]);
    $component->assertSee('New Section!');
});

test('a deleted new-section contact passes the mark to the next one', function () {
    $this->actingAs($this->user);

    $contact = fn (array $attributes) => Contact::factory()->create([
        'event_configuration_id' => $this->config->id,
        'operating_session_id' => $this->session->id,
        'logger_user_id' => $this->user->id,
        'band_id' => $this->band->id,
        'mode_id' => $this->phoneMode->id,
        'section_id' => $this->section->id,
        'is_duplicate' => false,
        ...$attributes,
    ]);

    $deleted = $contact(['callsign' => 'W1AAA', 'qso_time' => now()->subMinutes(30)]);
    $next = $contact(['callsign' => 'W1BBB', 'qso_time' => now()->subMinutes(10)]);
    $deleted->delete();

    $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session]);

    expect($component->instance()->newSectionContactIds)->toBe([$next->id => true]);
});

test('no contacts means no New Section marks', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertDontSee('New Section!');
});

test('exchange example follows the event type', function () {
    $this->actingAs($this->user);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
        ->assertSeeHtml('placeholder="W1AW 3A CT"')
        ->assertSeeHtml("exchange_example: 'W1AW 3A CT'");

    $wfd = EventType::firstOrCreate(
        ['code' => 'WFD'],
        ['name' => 'Winter Field Day', 'is_active' => true],
    );
    $this->event->update(['event_type_id' => $wfd->id]);

    Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session->fresh()])
        ->assertSeeHtml('placeholder="W1AW 1H CT"')
        ->assertSeeHtml("exchange_example: 'W1AW 1H CT'")
        ->assertDontSeeHtml('W1AW 3A CT');
});
