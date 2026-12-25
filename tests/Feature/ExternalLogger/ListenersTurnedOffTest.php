<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Admin\ExternalLoggerManagement;
use App\Models\EventConfiguration;
use App\Models\ExternalLoggerSetting;
use App\Models\User;
use App\Services\ExternalLoggerManager;
use App\Services\ListenerProcessRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Yaml\Yaml;

/*
 * EXTERNAL_LOGGERS_ENABLED=false keeps every direct listener from running,
 * so hosted clubs connect logging programs only through Relay. The page
 * stays, grayed out, because ADIF import lives on it.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    DB::table('system_config')->insert(['key' => 'setup_completed', 'value' => 'true']);
    Permission::create(['name' => 'import-contacts']);

    $this->config = EventConfiguration::factory()->create(['is_active' => true]);
    $this->user = User::factory()->create();
    $this->user->givePermissionTo('import-contacts');
    $this->actingAs($this->user);

    $this->processRunner = new class extends ListenerProcessRunner
    {
        /** @var list<string> */
        public array $spawnedCommands = [];

        public function spawnDetached(array $arguments): ?int
        {
            $this->spawnedCommands[] = implode(' ', $arguments);

            return 424242;
        }

        public function isAlive(int $pid): bool
        {
            return false;
        }

        public function terminate(int $pid): void {}

        public function commandLine(int $pid): ?string
        {
            return null;
        }
    };
    $this->app->instance(ListenerProcessRunner::class, $this->processRunner);

    config(['external-loggers.enabled' => false]);
});

test('listeners are allowed unless the server turns them off', function () {
    config(['external-loggers.enabled' => true]);
    expect(ExternalLoggerManager::listenersAllowed())->toBeTrue();

    config(['external-loggers.enabled' => false]);
    expect(ExternalLoggerManager::listenersAllowed())->toBeFalse();
});

test('the page grays out the listeners and points to Relay, keeping ADIF import', function () {
    Livewire::test(ExternalLoggerManagement::class)
        ->assertOk()
        ->assertSee('Field Day Commander Relay')
        ->assertSee(route('admin.import-adif'))
        ->assertSeeHtml('opacity-50 cursor-not-allowed')
        ->assertDontSee('Security Notice');
});

test('a server with listeners on shows no Relay notice', function () {
    config(['external-loggers.enabled' => true]);

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSee('Security Notice')
        ->assertDontSeeHtml('opacity-50 cursor-not-allowed');
});

test('no listener can be turned on, restarted or moved from the page', function (string $action, string $type) {
    Livewire::test(ExternalLoggerManagement::class)->call($action, $type);

    expect(ExternalLoggerSetting::where('is_enabled', true)->exists())->toBeFalse()
        ->and($this->processRunner->spawnedCommands)->toBeEmpty();
})->with([
    'toggle N1MM' => ['toggleListener', 'n1mm'],
    'toggle WSJT-X' => ['toggleListener', 'wsjtx'],
    'toggle UDP ADIF' => ['toggleListener', 'udp-adif'],
    'toggle N3FJP' => ['toggleListener', 'n3fjp'],
    'toggle fldigi Field Day server' => ['toggleListener', 'fdserver'],
    'restart N1MM' => ['restartListener', 'n1mm'],
    'restart WSJT-X' => ['restartListener', 'wsjtx'],
    'restart UDP ADIF' => ['restartListener', 'udp-adif'],
    'restart N3FJP' => ['restartListener', 'n3fjp'],
    'restart fldigi Field Day server' => ['restartListener', 'fdserver'],
]);

test('a listener left enabled from before is shown off and never restarted', function () {
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'n1mm',
        'is_enabled' => true,
        'port' => 12060,
    ]);

    Livewire::test(ExternalLoggerManagement::class)
        ->assertSet('n1mmEnabled', false)
        ->assertSet('processStatus', 'stopped')
        ->call('pollStatus');

    $this->artisan('external-logger:monitor')->assertExitCode(0);

    expect($this->processRunner->spawnedCommands)->toBeEmpty()
        ->and(app(ExternalLoggerManager::class)->startProcess($this->config->id, 'n1mm'))->toBeNull();
});

test('the port cannot be changed while listeners are off', function () {
    $setting = ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => 'wsjtx',
        'is_enabled' => false,
        'port' => 2237,
    ]);

    Livewire::test(ExternalLoggerManagement::class)
        ->set('wsjtxPort', 4000)
        ->call('updateListenerPort', 'wsjtx');

    expect($setting->fresh()->port)->toBe(2237);
});

test('listener commands refuse to start', function (string $command) {
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id,
        'listener_type' => str($command)->after('external-logger:')->toString(),
        'is_enabled' => true,
        'port' => 40000,
    ]);

    $this->artisan($command, ['--event' => $this->config->id])
        ->expectsOutputToContain('turned off on this server')
        ->assertExitCode(1);
})->with(['external-logger:n1mm', 'external-logger:wsjtx', 'external-logger:udp-adif', 'external-logger:n3fjp', 'external-logger:fdserver']);

test('the Helm chart passes externalLoggers.enabled to the app', function () {
    $configmap = file_get_contents(base_path('charts/fd-commander/templates/configmap.yaml'));

    expect($configmap)->toContain('EXTERNAL_LOGGERS_ENABLED: {{ .Values.externalLoggers.enabled | quote }}')
        ->and(Yaml::parseFile(base_path('charts/fd-commander/values-hosted.yaml'))['externalLoggers']['enabled'])->toBeFalse()
        ->and(file_get_contents(base_path('.env.example')))->toContain('EXTERNAL_LOGGERS_ENABLED=true');
});
