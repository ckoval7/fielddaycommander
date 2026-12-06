<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\LicenseClass;
use App\Livewire\Guestbook\GuestbookForm;
use App\Livewire\Interest\InterestForm;
use App\Livewire\Settings\SystemPreferences;
use App\Livewire\Users\UserManagement;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Setting;
use App\Models\User;
use App\Services\CallsignLookupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/**
 * A HamDB response for one licensee.
 *
 * @param  array<string, string>  $overrides
 * @return array<string, mixed>
 */
function hamdbRecord(array $overrides = []): array
{
    return ['hamdb' => [
        'version' => '1',
        'callsign' => array_merge([
            'call' => 'K1ABC',
            'class' => 'G',
            'fname' => 'PAUL',
            'mi' => 'F',
            'name' => 'MACDONALD',
            'suffix' => '',
            'state' => 'NH',
        ], $overrides),
        'messages' => ['status' => 'OK'],
    ]];
}

function hamdbNotFound(): array
{
    return ['hamdb' => [
        'version' => '1',
        'callsign' => ['call' => 'NOT_FOUND', 'fname' => 'NOT_FOUND', 'name' => 'NOT_FOUND', 'class' => 'NOT_FOUND'],
        'messages' => ['status' => 'NOT_FOUND'],
    ]];
}

beforeEach(function () {
    config(['services.hamdb.url' => 'https://api.hamdb.org']);
});

describe('lookup service', function () {
    test('returns a title-cased name and license class', function () {
        Http::fake(['api.hamdb.org/*' => Http::response(hamdbRecord())]);

        $result = app(CallsignLookupService::class)->lookup(' k1abc ');

        expect($result->firstName)->toBe('Paul')
            ->and($result->lastName)->toBe('Macdonald')
            ->and($result->fullName())->toBe('Paul Macdonald')
            ->and($result->licenseClass)->toBe(LicenseClass::General);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.hamdb.org/v1/k1abc/json/fielddaycommander');
    });

    test('caches results so a call sign is fetched once', function () {
        Http::fake(['api.hamdb.org/*' => Http::response(hamdbRecord())]);

        app(CallsignLookupService::class)->lookup('K1ABC');
        app(CallsignLookupService::class)->lookup('K1ABC');

        Http::assertSentCount(1);
    });

    test('returns null for unknown calls and caches the miss', function () {
        Http::fake(['api.hamdb.org/*' => Http::response(hamdbNotFound())]);

        expect(app(CallsignLookupService::class)->lookup('ZZ9ZZZ'))->toBeNull()
            ->and(app(CallsignLookupService::class)->lookup('ZZ9ZZZ'))->toBeNull();

        Http::assertSentCount(1);
    });

    test('splits a Canadian record, which holds the whole name in the first-name field', function () {
        Http::fake(['api.hamdb.org/*' => Http::response(hamdbRecord(['call' => 'VE7CC', 'fname' => 'Leslie Gene Sawkins', 'name' => '', 'class' => '']))]);

        $result = app(CallsignLookupService::class)->lookup('VE7CC');

        expect($result->firstName)->toBe('Leslie')
            ->and($result->lastName)->toBe('Sawkins')
            ->and($result->licenseClass)->toBeNull();
    });

    test('skips club licenses, which have no first name', function () {
        Http::fake(['api.hamdb.org/*' => Http::response(hamdbRecord(['call' => 'W1AW', 'fname' => '', 'name' => 'ARRL HQ OPERATORS CLUB', 'class' => '']))]);

        expect(app(CallsignLookupService::class)->lookup('W1AW'))->toBeNull();
    });

    test('never sends portable or malformed calls', function (string $callsign) {
        Http::fake();

        expect(app(CallsignLookupService::class)->lookup($callsign))->toBeNull();

        Http::assertNothingSent();
    })->with(['K1ABC/P', 'VE3/K1ABC', 'ABCDEF', '../x', 'K1', '']);

    test('backs off after HamDB is unreachable, so offline sites do not wait on each call', function () {
        Http::fake(fn () => throw new ConnectionException('Could not resolve host'));

        expect(app(CallsignLookupService::class)->lookup('K1ABC'))->toBeNull()
            ->and(app(CallsignLookupService::class)->lookup('K2ABC'))->toBeNull();

        Http::assertSentCount(0);
    });

    test('backs off when connecting to HamDB times out', function () {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Failed to connect to api.hamdb.org port 443 after 2002 ms: Timeout was reached'));

        app(CallsignLookupService::class)->lookup('K1ABC');
        app(CallsignLookupService::class)->lookup('K2ABC');

        Http::assertSentCount(0);
        expect(Cache::has('callsign_lookup.unreachable'))->toBeTrue();
    });

    test('keeps looking up after HamDB is slow to answer one call', function () {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 1) {
                throw new ConnectionException('cURL error 28: Operation timed out after 8001 milliseconds with 0 bytes received');
            }

            return Http::response(hamdbRecord());
        });

        expect(app(CallsignLookupService::class)->lookup('K1ABC'))->toBeNull()
            ->and(app(CallsignLookupService::class)->lookup('K1ABC')?->firstName)->toBe('Paul')
            ->and(Cache::has('callsign_lookup.unreachable'))->toBeFalse();
    });

    test('logs when HamDB fails, so a self-hoster can see why names are not filled in', function () {
        Log::spy();
        Http::fake(['api.hamdb.org/*' => Http::response('Bad gateway', 502)]);

        app(CallsignLookupService::class)->lookup('K1ABC');

        Log::shouldHaveReceived('warning')->once();
    });

    test('backs off after a server error', function () {
        Http::fake(['api.hamdb.org/*' => Http::response('Bad gateway', 502)]);

        app(CallsignLookupService::class)->lookup('K1ABC');
        app(CallsignLookupService::class)->lookup('K2ABC');

        Http::assertSentCount(1);
    });

    test('uses a local mirror set by HAMDB_URL', function () {
        config(['services.hamdb.url' => 'http://hamdb.internal:8080/']);
        Http::fake(['hamdb.internal:8080/*' => Http::response(hamdbRecord())]);

        expect(app(CallsignLookupService::class)->lookup('K1ABC')?->firstName)->toBe('Paul');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://hamdb.internal:8080/v1/k1abc/json/fielddaycommander');
    });

    test('names itself with the app version in the User-Agent', function () {
        config(['app.version' => '26.12.1']);
        Http::fake(['api.hamdb.org/*' => Http::response(hamdbRecord())]);

        app(CallsignLookupService::class)->lookup('K1ABC');

        Http::assertSent(fn (Request $request): bool => $request->header('User-Agent') === ['FieldDayCommander/26.12.1 (+https://fieldday.tools)']);
    });

    test('gives up waiting for an answer after 3 seconds', function () {
        $options = [];
        Http::fake(function (Request $request, array $requestOptions) use (&$options) {
            $options = $requestOptions;

            return Http::response(hamdbRecord());
        });

        app(CallsignLookupService::class)->lookup('K1ABC');

        expect($options['timeout'] ?? null)->toBe(3);
    });

    test('backs off after the mirror rate-limits or refuses a lookup', function (int $status) {
        Http::fake(['api.hamdb.org/*' => Http::response('', $status)]);

        expect(app(CallsignLookupService::class)->lookup('K1ABC'))->toBeNull()
            ->and(app(CallsignLookupService::class)->lookup('K2ABC'))->toBeNull()
            ->and(Cache::has('callsign_lookup.unreachable'))->toBeTrue()
            ->and(Cache::has('callsign_lookup.K1ABC'))->toBeFalse();

        Http::assertSentCount(1);
    })->with([429, 404]);

    test('does nothing when turned off in system preferences', function () {
        Http::fake();
        Setting::set(CallsignLookupService::SETTING_KEY, '0');

        expect(app(CallsignLookupService::class)->lookup('K1ABC'))->toBeNull();

        Http::assertNothingSent();
    });
});

describe('lookup server config', function () {
    /**
     * services.hamdb.url as config/services.php builds it from HAMDB_URL.
     */
    function hamdbUrlFor(?string $value): string
    {
        $saved = [$_ENV['HAMDB_URL'] ?? null, $_SERVER['HAMDB_URL'] ?? null, getenv('HAMDB_URL')];

        try {
            if ($value === null) {
                unset($_ENV['HAMDB_URL'], $_SERVER['HAMDB_URL']);
                putenv('HAMDB_URL');
            } else {
                $_ENV['HAMDB_URL'] = $_SERVER['HAMDB_URL'] = $value;
                putenv("HAMDB_URL={$value}");
            }

            return (require config_path('services.php'))['hamdb']['url'];
        } finally {
            unset($_ENV['HAMDB_URL'], $_SERVER['HAMDB_URL']);
            putenv('HAMDB_URL');
            if ($saved[0] !== null) {
                $_ENV['HAMDB_URL'] = $saved[0];
            }
            if ($saved[1] !== null) {
                $_SERVER['HAMDB_URL'] = $saved[1];
            }
            if ($saved[2] !== false) {
                putenv("HAMDB_URL={$saved[2]}");
            }
        }
    }

    test('defaults to the Field Day Commander mirror', function (?string $value) {
        expect(hamdbUrlFor($value))->toBe('https://callsign.fieldday.tools');
    })->with([null, '']);

    test('HAMDB_URL points lookups back at HamDB.org or any other server', function () {
        expect(hamdbUrlFor('https://api.hamdb.org'))->toBe('https://api.hamdb.org');
    });
});

describe('guestbook', function () {
    beforeEach(function () {
        $event = Event::factory()->create([
            'is_active' => true,
            'start_time' => now()->subHours(12),
            'end_time' => now()->addHours(12),
        ]);
        EventConfiguration::factory()->create(['event_id' => $event->id, 'guestbook_enabled' => true]);
    });

    test('suggests the full name without changing the form', function () {
        Http::fake(['api.hamdb.org/*' => Http::response(hamdbRecord())]);

        Livewire::test(GuestbookForm::class)
            ->set('name', 'Mac')
            ->call('lookupCallsign', 'k1abc')
            ->assertReturned(['name' => 'Paul Macdonald'])
            ->assertSet('name', 'Mac');
    });

    test('suggests nothing for an unknown call', function () {
        Http::fake(['api.hamdb.org/*' => Http::response(hamdbNotFound())]);

        Livewire::test(GuestbookForm::class)
            ->call('lookupCallsign', 'ZZ9ZZZ')
            ->assertReturned([]);
    });

    test('wires the call sign field to the browser-side prefill', function () {
        Livewire::test(GuestbookForm::class)
            ->assertSeeHtml('x-data="callsignPrefill(')
            ->assertSeeHtml('x-on:blur="lookup($event.target.value)"')
            ->assertSeeHtml("isPrefilled('name')");
    });

    test('stops looking up after the per-minute limit', function () {
        Http::fake(['api.hamdb.org/*' => Http::response(hamdbNotFound())]);
        $component = Livewire::test(GuestbookForm::class);

        foreach (range(1, GuestbookForm::CALLSIGN_LOOKUPS_PER_MINUTE) as $i) {
            $component->call('lookupCallsign', "K{$i}ZZZ");
        }

        Http::fake(['api.hamdb.org/*' => Http::response(hamdbRecord())]);

        $component->call('lookupCallsign', 'K1ABC')->assertReturned([]);
    });
});

test('the interest form suggests first name, last name and license class', function () {
    Http::fake(['api.hamdb.org/*' => Http::response(hamdbRecord(['class' => 'E']))]);

    Livewire::test(InterestForm::class)
        ->call('lookupCallsign', 'K1ABC')
        ->assertReturned([
            'firstName' => 'Paul',
            'lastName' => 'Macdonald',
            'licenseClass' => LicenseClass::Extra->value,
        ]);
});

describe('user administration', function () {
    beforeEach(function () {
        Permission::create(['name' => 'manage-users']);
        Role::create(['name' => 'Operator', 'guard_name' => 'web']);
        Role::create(['name' => 'System Administrator', 'guard_name' => 'web'])->givePermissionTo('manage-users');

        $this->admin = User::factory()->create();
        $this->admin->assignRole('System Administrator');
        $this->actingAs($this->admin);
    });

    test('a new user gets name and license class suggestions', function () {
        Http::fake(['api.hamdb.org/*' => Http::response(hamdbRecord(['class' => 'T']))]);

        Livewire::test(UserManagement::class)
            ->call('openCreateModal')
            ->call('lookupCallsign', 'K1ABC')
            ->assertReturned([
                'first_name' => 'Paul',
                'last_name' => 'Macdonald',
                'license_class' => 'Technician',
            ]);
    });

    test('editing an existing user never looks anything up', function () {
        Http::fake();
        $user = User::factory()->create();

        Livewire::test(UserManagement::class)
            ->call('openEditModal', $user->id)
            ->call('lookupCallsign', 'K1ABC')
            ->assertReturned([]);

        Http::assertNothingSent();
    });
});

describe('registration endpoint', function () {
    beforeEach(function () {
        Setting::set('setup_completed', 'true');
    });

    test('returns the name for a call sign', function () {
        Http::fake(['api.hamdb.org/*' => Http::response(hamdbRecord())]);

        $this->getJson(route('callsign-lookup', ['callsign' => 'k1abc']))
            ->assertOk()
            ->assertExactJson(['found' => true, 'first_name' => 'Paul', 'last_name' => 'Macdonald']);
    });

    test('reports not found without an error', function () {
        Http::fake(['api.hamdb.org/*' => Http::response(hamdbNotFound())]);

        $this->getJson(route('callsign-lookup', ['callsign' => 'ZZ9ZZZ']))
            ->assertOk()
            ->assertExactJson(['found' => false]);
    });

    test('is rate limited', function () {
        Http::fake(['api.hamdb.org/*' => Http::response(hamdbNotFound())]);

        foreach (range(1, 30) as $i) {
            $this->getJson(route('callsign-lookup', ['callsign' => 'ZZ9ZZZ']))->assertOk();
        }

        $this->getJson(route('callsign-lookup', ['callsign' => 'ZZ9ZZZ']))->assertTooManyRequests();
    });
});

test('system preferences turn lookups off and on', function () {
    Permission::firstOrCreate(['name' => 'manage-settings']);
    $admin = User::factory()->create();
    $admin->givePermissionTo('manage-settings');
    Setting::set('default_organization_id', null);

    Livewire::actingAs($admin)
        ->test(SystemPreferences::class)
        ->assertSet('callsign_lookup', true)
        ->set('organization_name', 'Test Club')
        ->set('callsign_lookup', false)
        ->call('save')
        ->assertHasNoErrors();

    expect(CallsignLookupService::isEnabled())->toBeFalse();
});
