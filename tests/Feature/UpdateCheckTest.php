<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Components\UpdateBanner;
use App\Livewire\Settings\SystemPreferences;
use App\Models\Setting;
use App\Models\User;
use App\Services\UpdateCheckService;
use App\Support\UpdateCheckSchedule;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

const UPDATE_URL = 'https://fieldday.tools/api/v1/releases/latest';

/**
 * The update notice as fieldday.tools serves it.
 *
 * @param  list<string>  $security
 * @return array<string, mixed>
 */
function updateNotice(?string $version = '26.12.2', array $security = []): array
{
    return [
        'schema' => 1,
        'latest' => $version === null ? null : [
            'version' => $version,
            'released' => '2026-12-05',
            'notes_url' => "https://github.com/ckoval7/fielddaycommander/releases/tag/v{$version}",
            'security' => in_array($version, $security, true),
        ],
        'security_versions' => $security,
    ];
}

function updateAdmin(): User
{
    Permission::firstOrCreate(['name' => 'manage-settings']);
    $admin = User::factory()->create();
    $admin->givePermissionTo('manage-settings');

    return $admin;
}

beforeEach(function () {
    config(['app.version' => '26.12.1', 'services.updates.enabled' => true, 'services.updates.url' => UPDATE_URL]);
});

describe('the daily check', function () {
    test('keeps the notice and names itself with only the version', function () {
        Http::fake([UPDATE_URL => Http::response(updateNotice())]);

        $this->artisan('updates:check')->expectsOutput('Field Day Commander 26.12.2 is available.')->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request->url() === UPDATE_URL
            && $request->header('User-Agent') === ['FieldDayCommander/26.12.1 (+https://fieldday.tools)']
            && $request->data() === []);

        expect(UpdateCheckService::available())->toBe([
            'version' => '26.12.2',
            'notes_url' => 'https://github.com/ckoval7/fielddaycommander/releases/tag/v26.12.2',
            'security' => false,
        ]);
    });

    test('says nothing when this version is the latest or newer', function (string $latest) {
        Http::fake([UPDATE_URL => Http::response(updateNotice($latest))]);

        $this->artisan('updates:check')->expectsOutput('Field Day Commander is up to date.')->assertSuccessful();

        expect(UpdateCheckService::available())->toBeNull();
    })->with(['the same' => '26.12.1', 'older' => '26.11.4']);

    test('a release candidate install is told about its release', function () {
        config(['app.version' => '26.12.2-rc.1']);
        Http::fake([UPDATE_URL => Http::response(updateNotice())]);

        app(UpdateCheckService::class)->check();

        expect(UpdateCheckService::available()['version'])->toBe('26.12.2');
    });

    test('flags a missing security fix even when the latest release isn\'t one', function () {
        Http::fake([UPDATE_URL => Http::response(updateNotice('26.12.3', ['26.12.2', '26.11.1']))]);

        app(UpdateCheckService::class)->check();

        expect(UpdateCheckService::available()['security'])->toBeTrue();

        config(['app.version' => '26.12.2']);
        expect(UpdateCheckService::available()['security'])->toBeFalse();
    });

    test('keeps the last answer when the notice can\'t be reached or read', function (string $case) {
        $failure = match ($case) {
            'offline' => fn () => throw new ConnectionException('Could not resolve host'),
            'server error' => Http::response('', 503),
            'not JSON' => Http::response('<html>', 200),
            'a schema it can\'t read' => Http::response([...updateNotice(), 'schema' => 2]),
            'a bad version' => Http::response(['schema' => 1, 'latest' => ['version' => '<b>27</b>', 'notes_url' => 'https://example.org'], 'security_versions' => []]),
            'notes that aren\'t https' => Http::response(['schema' => 1, 'latest' => ['version' => '27.1.1', 'notes_url' => 'javascript:alert(1)'], 'security_versions' => []]),
        };
        $first = true;
        Http::fake([UPDATE_URL => function () use (&$first, $failure) {
            if ($first) {
                $first = false;

                return Http::response(updateNotice());
            }

            return $failure instanceof Closure ? $failure() : $failure;
        }]);

        app(UpdateCheckService::class)->check();

        $this->artisan('updates:check')->expectsOutput('No answer from the update notice. Nothing changed.')->assertSuccessful();

        expect(UpdateCheckService::available()['version'])->toBe('26.12.2');
    })->with(['offline', 'server error', 'not JSON', 'a schema it can\'t read', 'a bad version', 'notes that aren\'t https']);

    test('no release at all clears an older answer', function () {
        Http::fake([UPDATE_URL => Http::sequence()->push(updateNotice())->push(updateNotice(null))]);

        app(UpdateCheckService::class)->check();
        app(UpdateCheckService::class)->check();

        expect(UpdateCheckService::available())->toBeNull();
    });

    test('never asks when it\'s turned off, or on a development build', function (string $case) {
        Http::fake();
        match ($case) {
            'UPDATE_CHECK=false' => config(['services.updates.enabled' => false]),
            'turned off by an admin' => Setting::set(UpdateCheckService::SETTING_KEY, '0'),
            'a development build' => config(['app.version' => '0.0.0-dev']),
            'a dev version' => config(['app.version' => '26.12.2-dev']),
        };

        $this->artisan('updates:check')->assertSuccessful();

        Http::assertNothingSent();
    })->with(['UPDATE_CHECK=false', 'turned off by an admin', 'a development build', 'a dev version']);

    test('runs once a day, at a time taken from the app key', function () {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'updates:check'));

        [$hour, $minute] = explode(':', UpdateCheckSchedule::time((string) config('app.key')));

        expect($event)->not->toBeNull()
            ->and($event->expression)->toBe((int) $minute.' '.(int) $hour.' * * *')
            ->and(UpdateCheckSchedule::time('base64:one'))->not->toBe(UpdateCheckSchedule::time('base64:two'))
            ->and(UpdateCheckSchedule::time('base64:one'))->toMatch('/^([01]\d|2[0-3]):[0-5]\d$/');
    });
});

/**
 * Store a notice as the daily check would.
 *
 * @param  list<string>  $security
 */
function storeUpdateNotice(string $version, array $security = []): void
{
    Setting::set(UpdateCheckService::LATEST_KEY, [
        'version' => $version,
        'notes_url' => "https://github.com/ckoval7/fielddaycommander/releases/tag/v{$version}",
        'security_versions' => $security,
        'checked_at' => now()->toIso8601String(),
    ]);
}

describe('the banner', function () {
    beforeEach(function () {
        storeUpdateNotice('26.12.2');
    });

    test('shows admins the new version, linked to its release notes', function () {
        Livewire::actingAs(updateAdmin())
            ->test(UpdateBanner::class)
            ->assertSee('Field Day Commander 26.12.2 is available.')
            ->assertSee('You\'re running 26.12.1.', false)
            ->assertSee('https://github.com/ckoval7/fielddaycommander/releases/tag/v26.12.2')
            ->assertDontSee('security fixes');
    });

    test('appears on pages for admins only', function () {
        $this->withoutVite();
        DB::table('system_config')->insert(['key' => 'setup_completed', 'value' => 'true']);
        $this->actingAs(updateAdmin())->get(route('dashboard'))->assertSeeLivewire(UpdateBanner::class)->assertSee('26.12.2 is available');
        $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertDontSee('26.12.2 is available');
    });

    test('isn\'t on the page at all while the check is off', function () {
        $this->withoutVite();
        DB::table('system_config')->insert(['key' => 'setup_completed', 'value' => 'true']);
        config(['services.updates.enabled' => false]);

        $this->actingAs(updateAdmin())->get(route('dashboard'))->assertDontSeeLivewire(UpdateBanner::class);
    });

    test('stays dismissed for that version, and comes back for the next', function () {
        $admin = updateAdmin();

        Livewire::actingAs($admin)->test(UpdateBanner::class)->call('dismiss')->assertDontSee('is available');
        Livewire::actingAs($admin->fresh())->test(UpdateBanner::class)->assertDontSee('is available');
        Livewire::actingAs(updateAdmin())->test(UpdateBanner::class)->assertSee('26.12.2 is available');

        storeUpdateNotice('26.12.3');

        Livewire::actingAs($admin->fresh())->test(UpdateBanner::class)->assertSee('26.12.3 is available');
    });

    test('a dismissed security notice comes back after a week', function () {
        storeUpdateNotice('26.12.2', ['26.12.2']);
        $admin = updateAdmin();

        Livewire::actingAs($admin)->test(UpdateBanner::class)->assertSee('with security fixes')->call('dismiss');

        $this->travel(6)->days();
        Livewire::actingAs($admin->fresh())->test(UpdateBanner::class)->assertDontSee('is available');

        $this->travel(2)->days();
        Livewire::actingAs($admin->fresh())->test(UpdateBanner::class)->assertSee('with security fixes');
    });
});

test('system preferences turn the check off and on', function () {
    Setting::set('default_organization_id', null);

    Livewire::actingAs(updateAdmin())
        ->test(SystemPreferences::class)
        ->assertSee('Check for new versions')
        ->assertSet('update_check', true)
        ->set('organization_name', 'Test Club')
        ->set('update_check', false)
        ->call('save')
        ->assertHasNoErrors();

    expect(UpdateCheckService::isEnabled())->toBeFalse();
});

test('system preferences hide the switch when UPDATE_CHECK is off', function () {
    config(['services.updates.enabled' => false]);
    Setting::set('default_organization_id', null);

    Livewire::actingAs(updateAdmin())
        ->test(SystemPreferences::class)
        ->assertDontSee('Check for new versions')
        ->set('organization_name', 'Test Club')
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::get(UpdateCheckService::SETTING_KEY))->toBeNull();
});
