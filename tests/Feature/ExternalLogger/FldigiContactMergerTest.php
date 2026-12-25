<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\DTOs\ExternalContactDto;
use App\Exceptions\OutOfPeriodContactException;
use App\Models\Contact;
use App\Models\EventConfiguration;
use App\Models\ExternalLoggerSetting;
use App\Services\AdifContactMapper;
use App\Services\AdifExporter;
use App\Services\AdifParserService;
use App\Services\Fdserver\FdserverServer;
use App\Services\Fdserver\FldigiContactMerger;
use Database\Seeders\BandSeeder;
use Database\Seeders\ModeSeeder;
use Database\Seeders\SectionSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\ExternalLoggers\Fldigi;
use Tests\Support\ExternalLoggers\LoggerWire;
use Tests\Support\ExternalLoggers\WireHarness;

/*
 * fldigi can send one contact twice: as ADIF over UDP and as an ADD to the
 * Field Day server. Two listeners get them, in either order.
 */

beforeEach(function () {
    DB::table('system_config')->insert(['key' => 'setup_completed', 'value' => 'true']);
    Event::fake();
    $this->seed([BandSeeder::class, ModeSeeder::class, SectionSeeder::class]);
    $this->travelTo(now()->startOfMinute()->addSeconds(20));

    $this->config = EventConfiguration::factory()->create(['is_active' => true, 'callsign' => 'W2XYZ']);
    $this->config->event->update(['start_time' => now()->subHours(2), 'end_time' => now()->addHours(20)]);
    ExternalLoggerSetting::create([
        'event_configuration_id' => $this->config->id, 'listener_type' => 'fdserver', 'is_enabled' => true, 'port' => 20001,
    ]);

    $this->server = app()->makeWith(FdserverServer::class, ['config' => $this->config]);
    $this->server->connect(1, '192.168.1.23:50000');
    $this->server->receive(1, 'LOGON K3CPK 20,DIG');

    $this->add = fn (string $call = 'W1AW') => $this->server->receive(1, "ADD {$call} CT 2A");
    $this->udp = fn (string $call = 'W1AW', array $overrides = []) => app(FldigiContactMerger::class)->handleUdpContact(
        fldigiUdpDto($call, $overrides),
        $this->config,
    );
});

/**
 * @param  array<string, string>  $overrides
 */
function fldigiUdpDto(string $call, array $overrides = []): ExternalContactDto
{
    $datagram = Fldigi::datagram(Fldigi::fieldDayQso($call, now()->subMinute(), $overrides));
    $tags = app(AdifParserService::class)->parse($datagram)['records'][0];

    return app(AdifContactMapper::class)->map($tags, 'udp-adif', 'W2XYZ @ 192.168.1.23');
}

test('the two copies make one contact with the UDP details, whichever comes first', function (array $order) {
    foreach ($order as $feed) {
        ($this->{$feed})();
    }

    $contact = Contact::withTrashed()->sole();

    expect($contact->callsign)->toBe('W1AW')
        ->and($contact->frequency_hz)->toBe(14_070_150)
        ->and($contact->submode)->toBe('PSK31')
        ->and($contact->rst_received)->toBe('599')
        ->and($contact->qso_time->toDateTimeString())->toBe(now()->subMinute()->startOfMinute()->toDateTimeString())
        ->and($contact->logger->call_sign)->toBe('K3CPK')
        ->and($contact->is_duplicate)->toBeFalse()
        ->and($contact->operatingSession->station->name)->toBe('W2XYZ @ 192.168.1.23')
        ->and($contact->operatingSession->qso_count)->toBe(1);
})->with([
    'UDP first, as fldigi sends them' => [['udp', 'add']],
    'server first' => [['add', 'udp']],
]);

test('a UDP copy sent again after the merge does not make another contact', function () {
    ($this->add)();
    ($this->udp)();
    ($this->udp)();

    expect(Contact::count())->toBe(1);
});

test('fields the UDP record leaves out come from the server copy', function () {
    ($this->udp)('W1AW', ['arrl_class' => '', 'arrl_sect' => '']);
    expect(Contact::sole()->section_id)->toBeNull();

    ($this->add)();

    expect(Contact::sole()->section->code)->toBe('CT')
        ->and(Contact::sole()->exchange_class)->toBe('2A');
});

test('an operator in the UDP record is kept', function () {
    ($this->udp)('W1AW', ['op_call' => 'N1XYZ']);
    ($this->add)();

    expect(Contact::sole()->logger->call_sign)->toBe('N1XYZ');
});

test('contacts sent over the server alone are all kept', function () {
    ($this->add)('W1AW');
    ($this->add)('K1ABC');
    ($this->add)('W1AW');

    expect(Contact::where('is_duplicate', false)->count())->toBe(2)
        ->and(Contact::where('is_duplicate', true)->count())->toBe(1);
});

test('each contact takes only one copy', function () {
    ($this->udp)();
    ($this->add)();
    ($this->add)();

    expect(Contact::where('is_duplicate', false)->count())->toBe(1)
        ->and(Contact::where('is_duplicate', true)->count())->toBe(1);
});

test('a contact on another band or mode, or from long ago, is not a copy', function (array $overrides, int $secondsLater) {
    ($this->add)();
    $this->travel($secondsLater)->seconds();
    ($this->udp)('W1AW', $overrides);

    expect(Contact::count())->toBe(2);
})->with([
    'another band' => [['freq' => '7.070150', 'band' => '40m'], 1],
    'another mode' => [['mode' => 'CW'], 1],
    'a minute later' => [[], 60],
]);

test('a UDP copy with a bad clock is refused but the server copy stays', function () {
    ($this->add)();

    expect(fn () => ($this->udp)('W1AW', ['date_on' => '20010101']))->toThrow(OutOfPeriodContactException::class)
        ->and(Contact::sole()->qso_time->toDateTimeString())->toBe(now()->toDateTimeString());
});

test('UDP contacts are left alone when the Field Day server is off', function () {
    ($this->add)();
    ExternalLoggerSetting::query()->update(['is_enabled' => false]);
    ($this->udp)();

    expect(Contact::count())->toBe(2);
});

test('a contact is still saved when the other listener never lets go of the lock', function () {
    $lock = Cache::lock("external-logger:fldigi-pair:{$this->config->id}:".hash('xxh128', 'W1AW'), 60);
    $lock->get();

    // The lock wait compares against the clock, which the test froze.
    $this->travelBack();
    ($this->add)();
    $lock->release();

    expect(Contact::count())->toBe(1);
});

test('operators behind one address are not guessed at for UDP contacts', function () {
    $this->server->connect(2, '192.168.1.23:50001');
    $this->server->receive(2, 'LOGON N1XYZ 40,DIG');
    ($this->udp)();

    expect(Contact::sole()->logger_user_id)->toBeNull();
});

test('an operator who logged off is not credited with later UDP contacts', function () {
    $this->server->receive(1, 'LOGOFF');
    ($this->udp)();

    expect(Contact::sole()->logger_user_id)->toBeNull();
});

test('the real UDP listener merges its copy into the server\'s contact', function () {
    $this->travelBack();
    ($this->add)();
    $datagram = Fldigi::datagram(Fldigi::fieldDayQso('W1AW', now()));

    WireHarness::run('external-logger:udp-adif', $this->config, 'udp-adif', 'udp', fn (LoggerWire $wire) => $wire->datagram($datagram));

    expect(Contact::sole()->frequency_hz)->toBe(14_070_150);
});

test('a contact with only a mode group exports as a real ADIF mode', function () {
    ($this->add)();

    expect(app(AdifExporter::class)->export($this->config))->toContain('<MODE:4>RTTY');
});
