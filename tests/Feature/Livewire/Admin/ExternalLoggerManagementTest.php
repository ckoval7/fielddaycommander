<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Admin\ExternalLoggerManagement;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\ExternalLoggerSetting;
use App\Models\User;
use App\Scoring\Rules\WinterFieldDay2027;
use App\Services\ListenerProcessRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    DB::table('system_config')->insert(
        ['key' => 'setup_completed', 'value' => 'true'],
    );

    Permission::create(['name' => 'import-contacts']);

    $this->config = EventConfiguration::factory()->create(['is_active' => true]);
    $this->user = User::factory()->create();
    $this->user->givePermissionTo('import-contacts');
    $this->actingAs($this->user);

    // Fake the OS process layer so toggling never spawns real listeners or binds ports.
    $this->processRunner = new class extends ListenerProcessRunner
    {
        /** @var list<string> */
        public array $spawnedCommands = [];

        /** @var list<int> */
        public array $terminatedPids = [];

        /** @var list<list<string>> */
        public array $spawnedArguments = [];

        /** @var array<int, string> */
        public array $commandLines = [];

        public function spawnDetached(array $arguments): ?int
        {
            $this->spawnedArguments[] = $arguments;
            $this->spawnedCommands[] = implode(' ', $arguments);

            return 424242;
        }

        public function isAlive(int $pid): bool
        {
            return true;
        }

        public function terminate(int $pid): void
        {
            $this->terminatedPids[] = $pid;
        }

        public function commandLine(int $pid): ?string
        {
            return $this->commandLines[$pid] ?? null;
        }
    };
    $this->app->instance(ListenerProcessRunner::class, $this->processRunner);
});

test('renders with correct process status when stopped', function () {
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'n1mm',
        'is_enabled' => false,
        'port' => 12060,
    ]);

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('Stopped');
});

test('renders with running status when heartbeat exists', function () {
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'n1mm',
        'is_enabled' => true,
        'port' => 12060,
        'pid' => 12345,
    ]);

    Cache::put("external-logger:n1mm:{$this->config->id}:heartbeat", [
        'pid' => 12345,
        'started_at' => now()->toIso8601String(),
        'last_heartbeat_at' => now()->toIso8601String(),
        'packets_received' => 50,
        'packets_processed' => 48,
        'errors' => 2,
        'last_packet_at' => now()->subSeconds(3)->toIso8601String(),
        'port' => 12060,
    ], 15);

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('Listening on port 12060')
        ->assertSee('50 packets')
        ->assertSee('2 errors');
});

test('toggling N1MM enables and starts process', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->call('toggleListener', 'n1mm');

    $setting = ExternalLoggerSetting::where('event_configuration_id', $this->config->id)
        ->where('listener_type', 'n1mm')
        ->first();

    expect($setting->is_enabled)->toBeTrue()
        ->and($setting->pid)->toBe(424242)
        ->and($this->processRunner->spawnedCommands)->toHaveCount(1)
        ->and($this->processRunner->spawnedCommands[0])->toContain("external-logger:{$setting->listener_type} ");
});

test('toggling N1MM disables and stops process', function () {
    $this->processRunner->commandLines[31337] = 'php artisan external-logger:n1mm';
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'n1mm',
        'is_enabled' => true,
        'port' => 12060,
        'pid' => 31337,
    ]);

    Livewire::test(ExternalLoggerManagement::class)
        ->set('n1mmEnabled', true)
        ->call('toggleListener', 'n1mm');

    $setting = ExternalLoggerSetting::where('event_configuration_id', $this->config->id)
        ->where('listener_type', 'n1mm')
        ->first();

    expect($setting->is_enabled)->toBeFalse()
        ->and($setting->pid)->toBeNull()
        ->and($this->processRunner->terminatedPids)->toBe([31337]);
});

test('displays firewall reminder in setup instructions', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('sudo ufw allow');
});

test('renders WSJTX section with stopped status', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('WSJT-X / JTDX')
        ->assertSee('Stopped');
});

test('renders WSJTX with running status when heartbeat exists', function () {
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'wsjtx',
        'is_enabled' => true,
        'port' => 2237,
        'pid' => 12345,
    ]);

    Cache::put("external-logger:wsjtx:{$this->config->id}:heartbeat", [
        'pid' => 12345,
        'started_at' => now()->toIso8601String(),
        'last_heartbeat_at' => now()->toIso8601String(),
        'packets_received' => 25,
        'packets_processed' => 24,
        'errors' => 1,
        'last_packet_at' => now()->subSeconds(3)->toIso8601String(),
        'port' => 2237,
    ], 15);

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('Listening on port 2237')
        ->assertSee('25 packets')
        ->assertSee('1 error');
});

test('toggling WSJT-X enables and starts process', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->call('toggleListener', 'wsjtx');

    $setting = ExternalLoggerSetting::where('event_configuration_id', $this->config->id)
        ->where('listener_type', 'wsjtx')
        ->first();

    expect($setting->is_enabled)->toBeTrue()
        ->and($setting->pid)->toBe(424242)
        ->and($this->processRunner->spawnedCommands)->toHaveCount(1)
        ->and($this->processRunner->spawnedCommands[0])->toContain("external-logger:{$setting->listener_type} ");
});

test('toggling WSJT-X disables and stops process', function () {
    $this->processRunner->commandLines[31337] = 'php artisan external-logger:wsjtx';
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'wsjtx',
        'is_enabled' => true,
        'port' => 2237,
        'pid' => 31337,
    ]);

    Livewire::test(ExternalLoggerManagement::class)
        ->set('wsjtxEnabled', true)
        ->call('toggleListener', 'wsjtx');

    $setting = ExternalLoggerSetting::where('event_configuration_id', $this->config->id)
        ->where('listener_type', 'wsjtx')
        ->first();

    expect($setting->is_enabled)->toBeFalse()
        ->and($setting->pid)->toBeNull()
        ->and($this->processRunner->terminatedPids)->toBe([31337]);
});

test('displays WSJTX setup instructions', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('File > Settings > Reporting > UDP Server');
});

test('WSJT-X card names JS8Call and explains its UDP setup', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('WSJT-X / JTDX / JS8Call')
        ->assertSee('Enable WSJT-X UDP Server API')
        ->assertSee('Additional Fields');
});

test('WSJTX setup instructions do not point to multicast outgoing interfaces', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertDontSee('Outgoing Interfaces')
        ->assertSee('not a multicast address')
        ->assertSee('Op Call')
        ->assertSee('Special operating activity');
});

test('WSJTX and UDP ADIF setup instructions explain station callsign matching', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertSeeInOrder(['WSJT-X / JTDX', 'station callsign', 'UDP ADIF (fldigi, etc.)', 'station callsign'])
        ->assertSee('receiving station')
        ->assertDontSee('each station');
});

test('renders UDP ADIF section with stopped status', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('UDP ADIF (fldigi, etc.)')
        ->assertSee('Stopped');
});

test('renders UDP ADIF with running status when heartbeat exists', function () {
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'udp-adif',
        'is_enabled' => true,
        'port' => 2238,
        'pid' => 12345,
    ]);

    Cache::put("external-logger:udp-adif:{$this->config->id}:heartbeat", [
        'pid' => 12345,
        'started_at' => now()->toIso8601String(),
        'last_heartbeat_at' => now()->toIso8601String(),
        'packets_received' => 30,
        'packets_processed' => 28,
        'errors' => 2,
        'last_packet_at' => now()->subSeconds(3)->toIso8601String(),
        'port' => 2238,
    ], 15);

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('Listening on port 2238')
        ->assertSee('30 packets')
        ->assertSee('2 errors');
});

test('toggling UDP ADIF enables and starts process', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->call('toggleListener', 'udp-adif');

    $setting = ExternalLoggerSetting::where('event_configuration_id', $this->config->id)
        ->where('listener_type', 'udp-adif')
        ->first();

    expect($setting->is_enabled)->toBeTrue()
        ->and($setting->pid)->toBe(424242)
        ->and($this->processRunner->spawnedCommands)->toHaveCount(1)
        ->and($this->processRunner->spawnedCommands[0])->toContain("external-logger:{$setting->listener_type} ");
});

test('toggling UDP ADIF disables and stops process', function () {
    $this->processRunner->commandLines[31337] = 'php artisan external-logger:udp-adif';
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'udp-adif',
        'is_enabled' => true,
        'port' => 2238,
        'pid' => 31337,
    ]);

    Livewire::test(ExternalLoggerManagement::class)
        ->set('udpAdifEnabled', true)
        ->call('toggleListener', 'udp-adif');

    $setting = ExternalLoggerSetting::where('event_configuration_id', $this->config->id)
        ->where('listener_type', 'udp-adif')
        ->first();

    expect($setting->is_enabled)->toBeFalse()
        ->and($setting->pid)->toBeNull()
        ->and($this->processRunner->terminatedPids)->toBe([31337]);
});

test('displays UDP ADIF setup instructions', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('Configure > Config Dialog > Logging > Cloud-UDP');
});

test('shows last log received section with no-contact placeholder when listener is running but no log yet', function () {
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'n1mm',
        'is_enabled' => true,
        'port' => 12060,
        'pid' => 12345,
    ]);

    Cache::put("external-logger:n1mm:{$this->config->id}:heartbeat", [
        'pid' => 12345,
        'started_at' => now()->toIso8601String(),
        'last_heartbeat_at' => now()->toIso8601String(),
        'packets_received' => 0,
        'packets_processed' => 0,
        'errors' => 0,
        'last_packet_at' => null,
        'port' => 12060,
    ], 15);

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('Last Contact Received')
        ->assertSee('No contacts received yet');
});

test('shows accepted badge and callsign when last log was accepted', function () {
    Cache::put("external-logger:n1mm:{$this->config->id}:last-log", [
        'callsign' => 'W1AW',
        'band' => '20m',
        'mode' => 'SSB',
        'qso_time' => now()->toIso8601String(),
        'section' => 'CT',
        'source' => 'n1mm',
        'received_at' => now()->toIso8601String(),
        'accepted' => true,
        'rejection_reason' => null,
    ], 60 * 60 * 24);

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('Last Contact Received')
        ->assertSee('Accepted')
        ->assertSee('W1AW');
});

test('shows rejection reason badge and callsign when last log was out of period', function () {
    Cache::put("external-logger:n1mm:{$this->config->id}:last-log", [
        'callsign' => 'K1XYZ',
        'band' => '40m',
        'mode' => 'CW',
        'qso_time' => now()->toIso8601String(),
        'section' => null,
        'source' => 'n1mm',
        'received_at' => now()->toIso8601String(),
        'accepted' => false,
        'rejection_reason' => 'outside event window',
    ], 60 * 60 * 24);

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('Last Contact Received')
        ->assertSee('outside event window')
        ->assertSee('K1XYZ');
});

test('warns that WSJT-X contacts earn no credit under WFD 2027', function () {
    $wfd = EventType::firstOrCreate(['code' => 'WFD'], ['name' => 'Winter Field Day']);
    $this->config->event->update(['event_type_id' => $wfd->id, 'rules_version' => '2027']);

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee(WinterFieldDay2027::NO_CREDIT_WSJT)
        ->assertSee('Contacts in those modes (FT8, FT4, and related modes) are still logged');
});

test('does not warn about WSJT-X credit for rulesets that allow it', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertDontSee('Contacts in those modes (FT8, FT4, and related modes) are still logged');
});

test('logger panels trim their padding on phones', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertSeeHtml('sm:rounded-lg p-3 sm:p-6');
});

test('toggling N3FJP enables the N3FJP server on port 1000 and starts it', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->call('toggleListener', 'n3fjp')
        ->assertHasNoErrors();

    $setting = ExternalLoggerSetting::where('event_configuration_id', $this->config->id)
        ->where('listener_type', 'n3fjp')
        ->sole();

    expect($setting->is_enabled)->toBeTrue()
        ->and($setting->port)->toBe(1000)
        ->and($this->processRunner->spawnedCommands)->toHaveCount(1)
        ->and($this->processRunner->spawnedCommands[0])->toContain('external-logger:n3fjp ');
});

test('toggling N3FJP disables and stops the N3FJP server', function () {
    $this->processRunner->commandLines[31337] = 'php artisan external-logger:n3fjp';
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'n3fjp',
        'is_enabled' => true,
        'port' => 1000,
        'pid' => 31337,
    ]);

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSet('n3fjpEnabled', true)
        ->call('toggleListener', 'n3fjp');

    expect(ExternalLoggerSetting::where('listener_type', 'n3fjp')->sole())
        ->is_enabled->toBeFalse()
        ->pid->toBeNull()
        ->and($this->processRunner->terminatedPids)->toBe([31337]);
});

test('the N3FJP port may be below 1024 but must be a real port', function () {
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'n3fjp',
        'is_enabled' => false,
        'port' => 1000,
    ]);

    Livewire::test(ExternalLoggerManagement::class)
        ->set('n3fjpPort', 1001)
        ->call('updateListenerPort', 'n3fjp')
        ->assertHasNoErrors()
        ->set('n3fjpPort', 0)
        ->call('updateListenerPort', 'n3fjp')
        ->assertHasErrors(['n3fjpPort']);

    expect(ExternalLoggerSetting::where('listener_type', 'n3fjp')->value('port'))->toBe(1001);
});

test('shows the N3FJP server port and connected PCs when running', function () {
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'n3fjp',
        'is_enabled' => true,
        'port' => 1000,
        'pid' => 424242,
    ]);
    Cache::put("external-logger:n3fjp:{$this->config->id}:heartbeat", [
        'pid' => 424242,
        'started_at' => now()->subMinutes(5)->toIso8601String(),
        'last_heartbeat_at' => now()->toIso8601String(),
        'packets_received' => 42,
        'packets_processed' => 42,
        'errors' => 0,
        'clients' => 3,
        'port' => 1000,
    ], 15);

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSet('n3fjpProcessStatus', 'running')
        ->assertSeeInOrder(['1000', '3', '42']);
});

test('shows why the N3FJP server could not start, and a manual restart retries at once', function () {
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'n3fjp',
        'is_enabled' => true,
        'port' => 1000,
    ]);
    Cache::put("external-logger:n3fjp:{$this->config->id}:startup-failure", [
        'reason' => 'Failed to open TCP port 1000: Permission denied.',
        'attempts' => 3,
        'failed_at' => now()->getTimestamp(),
    ], now()->addDay());

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('Failed to open TCP port 1000: Permission denied.')
        ->call('restartListener', 'n3fjp');

    expect($this->processRunner->spawnedCommands)->toHaveCount(1)
        ->and($this->processRunner->spawnedCommands[0])->toContain('external-logger:n3fjp ');
});

test('explains how to point N3FJP PCs at the server', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('Settings > Network')
        ->assertSee('Enable Status / Chat Functions')
        ->assertSee('This Station Name')
        ->assertSee('sudo ufw allow 1000/tcp')
        ->assertSee('never forward it from the internet');
});

test('saves a changed port and keeps the UDP listeners at 1024 or above', function () {
    $setting = ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'n1mm',
        'is_enabled' => false,
        'port' => 12060,
    ]);

    Livewire::test(ExternalLoggerManagement::class)
        ->set('n1mmPort', 1000)
        ->call('updateListenerPort', 'n1mm')
        ->assertHasErrors(['n1mmPort' => 'min'])
        ->set('n1mmPort', 12070)
        ->call('updateListenerPort', 'n1mm')
        ->assertHasNoErrors();

    expect($setting->fresh()->port)->toBe(12070);
});

test('refuses a listener type it does not know', function (string $action) {
    Livewire::test(ExternalLoggerManagement::class)
        ->call($action, 'telnet')
        ->assertStatus(404);

    expect(ExternalLoggerSetting::count())->toBe(0)
        ->and($this->processRunner->spawnedCommands)->toBeEmpty();
})->with(['toggleListener', 'restartListener', 'updateListenerPort']);

test('links to World Radio League only for people who can edit events', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertDontSee(route('admin.world-radio-league'));

    Permission::create(['name' => 'edit-events']);
    $this->user->givePermissionTo('edit-events');

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee(route('admin.world-radio-league'))
        ->assertSee('World Radio League');
});

test('toggling the fldigi Field Day server enables it on port 20001 and starts it', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->call('toggleListener', 'fdserver')
        ->assertHasNoErrors();

    expect(ExternalLoggerSetting::where('listener_type', 'fdserver')->sole())
        ->is_enabled->toBeTrue()
        ->port->toBe(20001)
        ->and($this->processRunner->spawnedCommands)->toHaveCount(1)
        ->and($this->processRunner->spawnedCommands[0])->toContain('external-logger:fdserver ');
});

test('toggling the fldigi Field Day server again disables and stops it', function () {
    $this->processRunner->commandLines[31337] = 'php artisan external-logger:fdserver';
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'fdserver',
        'is_enabled' => true,
        'port' => 20001,
        'pid' => 31337,
    ]);

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSet('fdserverEnabled', true)
        ->call('toggleListener', 'fdserver');

    expect(ExternalLoggerSetting::where('listener_type', 'fdserver')->sole())
        ->is_enabled->toBeFalse()
        ->pid->toBeNull()
        ->and($this->processRunner->terminatedPids)->toBe([31337]);
});

test('the fldigi Field Day server port must be 1024 or higher', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->set('fdserverPort', 1000)
        ->call('toggleListener', 'fdserver')
        ->assertHasErrors(['fdserverPort']);

    expect(ExternalLoggerSetting::where('listener_type', 'fdserver')->exists())->toBeFalse();
});

test('a crashed fldigi Field Day server is restarted, and the page says why it could not start', function () {
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'fdserver',
        'is_enabled' => true,
        'port' => 20001,
    ]);

    Livewire::test(ExternalLoggerManagement::class)->call('pollStatus');
    expect($this->processRunner->spawnedCommands[0])->toContain('external-logger:fdserver ');

    Cache::put("external-logger:fdserver:{$this->config->id}:startup-failure", [
        'reason' => 'Failed to open TCP port 20001: Address already in use.',
        'attempts' => 1,
        'failed_at' => now()->getTimestamp(),
    ], now()->addDay());

    Livewire::test(ExternalLoggerManagement::class)->assertSee('Failed to open TCP port 20001: Address already in use.');
});

test('lists N3FJP first, then the other loggers', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertSeeHtmlInOrder([
            'external-logger-n3fjp-details',
            'external-logger-n1mm-details',
            'external-logger-wsjtx-details',
            'external-logger-fdserver-details',
            'external-logger-udp-adif-details',
        ]);
});

test('each card collapses, starts closed, and remembers its own state', function (string $listener) {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertSeeHtml("\$persist(false).as('external-logger-{$listener}-open')")
        ->assertSeeHtml('aria-controls="external-logger-'.$listener.'-details"')
        ->assertSeeHtml('id="external-logger-'.$listener.'-details" x-show="open" x-collapse x-cloak');
})->with(['n3fjp', 'n1mm', 'wsjtx', 'fdserver', 'udp-adif']);

test('a closed card still shows its switch, status, and why the server could not start', function () {
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'n3fjp',
        'port' => 1000,
        'is_enabled' => true,
    ]);
    Cache::put("external-logger:n3fjp:{$this->config->id}:startup-failure", [
        'reason' => 'Failed to open TCP port 1000: Permission denied.',
        'attempts' => 1,
        'failed_at' => now()->timestamp,
    ], 3600);

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSeeHtmlInOrder([
            "toggleListener('n3fjp')",
            'Failed to open TCP port 1000: Permission denied.',
            'id="external-logger-n3fjp-details"',
            'Setup Instructions',
        ]);
});

test('a closed card says why a bad port keeps its listener off', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->set('n3fjpPort', 70000)
        ->call('toggleListener', 'n3fjp')
        ->assertHasErrors('n3fjpPort')
        ->assertSeeHtmlInOrder([
            '<p x-show="! open" class="text-sm text-red-600">',
            'id="external-logger-n3fjp-details"',
        ]);
});

test('the switch gets a taller touch target without stretching its track', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertSeeHtml('items-center focus:outline-none pointer-coarse:min-h-11')
        ->assertSeeHtml('<span class="pointer-events-none inline-flex h-6 w-11 rounded-full');
});
