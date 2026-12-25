<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Band;
use App\Models\Contact;
use App\Models\EventConfiguration;
use App\Models\ExternalLoggerSetting;
use App\Models\Mode;
use App\Models\OperatingClass;
use App\Models\OperatingSession;
use App\Models\Section;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\BandSeeder;
use Database\Seeders\ModeSeeder;
use Database\Seeders\SectionSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\ExternalLoggers\LoggerWire;
use Tests\Support\ExternalLoggers\TcpConnection;
use Tests\Support\ExternalLoggers\WireHarness;
use Tests\Support\ExternalLoggers\WireRun;

/*
 * fldigi's Field Day Logging window talking to Field Day Commander over
 * real TCP, with the lines fldigi writes (src/logbook/fd_logger.cxx) and the
 * answers it and W1HKJ's fdserver.tcl agree on.
 */

beforeEach(function () {
    DB::table('system_config')->insert(['key' => 'setup_completed', 'value' => 'true']);
    Event::fake();
    $this->seed([BandSeeder::class, ModeSeeder::class, SectionSeeder::class]);

    $this->config = EventConfiguration::factory()->create([
        'is_active' => true,
        'callsign' => 'W2XYZ',
        'transmitter_count' => 3,
        'section_id' => Section::where('code', 'CT')->value('id'),
    ]);
    $this->config->event->update(['start_time' => now()->subHours(2), 'end_time' => now()->addHours(20)]);
    $this->stationName = 'W2XYZ @ 127.0.0.1';
});

/**
 * @param  callable(LoggerWire): void  $script
 */
function fldigiFieldDay(EventConfiguration $config, callable $script): WireRun
{
    return WireHarness::run('external-logger:fdserver', $config, 'fdserver', 'tcp', $script);
}

/**
 * Connect and log on the way fldigi does: one write, then it reads whatever
 * has arrived.
 */
function fldigiLogOn(LoggerWire $wire, string $logon = 'LOGON K3CPK 20,DIG'): TcpConnection
{
    $fldigi = $wire->connect();
    $fldigi->write("{$logon}\n");
    $fldigi->readUntilText('WORKED {160 CW');
    $fldigi->read(quietSeconds: 0.1);

    return $fldigi;
}

/**
 * The lines a client read.
 *
 * @return list<string>
 */
function fdserverLines(WireRun $run, int $connection = 0): array
{
    return array_values(array_filter(explode("\r\n", implode('', $run->reads[$connection] ?? []))));
}

/**
 * fldigi's parse_entry(): the count and operator it shows for one cell.
 *
 * @return array{string, string}
 */
function fldigiCell(string $worked, string $cell): array
{
    $start = strpos($worked, "{{$cell} ");
    expect($start)->not->toBeFalse();
    $start += strlen($cell) + 2;
    $space = strpos($worked, ' ', $start);
    $end = strpos($worked, '}', $start);

    return [substr($worked, $start, $space - $start), substr($worked, $space + 1, $end - $space - 1)];
}

function contactAt(EventConfiguration $config, string $station, string $callsign, string $band, string $mode, bool $isGota = false): Contact
{
    $station = Station::firstOrCreate(
        ['event_configuration_id' => $config->id, 'name' => $station],
        ['hostname' => $station, 'is_gota' => $isGota],
    );
    $session = OperatingSession::factory()->create(['station_id' => $station->id, 'end_time' => now()]);

    return Contact::factory()->create([
        'event_configuration_id' => $config->id,
        'operating_session_id' => $session->id,
        'band_id' => Band::where('name', $band)->value('id'),
        'mode_id' => Mode::where('name', $mode)->value('id'),
        'callsign' => $callsign,
        'qso_time' => now()->subHour(),
        'is_gota_contact' => $isGota,
        'is_duplicate' => false,
    ]);
}

test('logging on answers with the event\'s call, class, multiplier and section, then the score and grid', function () {
    $this->config->update(['operating_class_id' => OperatingClass::where('code', 'A')->value('id') ?? $this->config->operating_class_id]);

    $run = fldigiFieldDay($this->config, fn (LoggerWire $wire) => fldigiLogOn($wire));

    $lines = fdserverLines($run);
    $config = $this->config->fresh();

    expect($run->exitCode)->toBe(0)
        ->and($lines[0])->toBe("LOGON_OK W2XYZ 3{$config->operatingClass->code} {$config->calculatePowerMultiplier()} CT")
        ->and($lines[1])->toBe('SCORE 0')
        ->and($lines[2])->toStartWith('WORKED {160 CW 0 } {160 DIG 0 } {160 PHONE 0 } {80 CW 0 }')
        ->and(substr_count($lines[2], '{'))->toBe(36)
        ->and(fldigiCell($lines[2], '20 DIG'))->toBe(['0', 'K3CPK'])
        ->and(fldigiCell($lines[2], '20 CW'))->toBe(['0', '']);
});

test('a contact is saved with the logon\'s band, mode and operator and shows up in the score and grid', function () {
    $run = fldigiFieldDay($this->config, function (LoggerWire $wire) {
        $fldigi = fldigiLogOn($wire);
        $fldigi->write("ADD w1aw CT 2A\n");
        $fldigi->readUntilText('{20 DIG 1 K3CPK}');
    });

    $contact = Contact::sole();

    expect($contact->callsign)->toBe('W1AW')
        ->and($contact->band->name)->toBe('20m')
        ->and($contact->mode->name)->toBe('Digital')
        ->and($contact->submode)->toBeNull()
        ->and($contact->section->code)->toBe('CT')
        ->and($contact->exchange_class)->toBe('2A')
        ->and($contact->logger->call_sign)->toBe('K3CPK')
        ->and($contact->external_source)->toBe('fdserver')
        ->and($contact->operatingSession->station->name)->toBe($this->stationName)
        ->and(abs($contact->qso_time->diffInSeconds(now())))->toBeLessThan(30)
        ->and(fdserverLines($run))->toContain('ACCEPT')
        ->and(fdserverLines($run))->toContain('SCORE '.$this->config->fresh()->calculateQsoScore())
        ->and(Cache::get("external-logger:fdserver:{$this->config->id}:last-log"))->toMatchArray(['callsign' => 'W1AW', 'accepted' => true]);
});

test('every band and mode fldigi logs on with lands on the right band and mode', function (string $bandMode, ?string $band, string $mode) {
    fldigiFieldDay($this->config, function (LoggerWire $wire) use ($bandMode) {
        $fldigi = fldigiLogOn($wire, "LOGON K3CPK {$bandMode}");
        $fldigi->write("ADD W1AW CT 2A\n");
        $fldigi->readUntilText('ACCEPT');
    });

    expect(Contact::sole()->band?->name)->toBe($band)
        ->and(Contact::sole()->mode->name)->toBe($mode);
})->with([
    ['160,CW', '160m', 'CW'],
    ['40,PHONE', '40m', 'Phone'],
    ['222,DIG', '1.25m', 'Digital'],
    ['440,DIG', '70cm', 'Digital'],
    'no contest band, kept without one' => ['17,DIG', null, 'Digital'],
]);

test('an exchange with no section keeps the class', function () {
    fldigiFieldDay($this->config, function (LoggerWire $wire) {
        $fldigi = fldigiLogOn($wire);
        $fldigi->write("ADD W1AW  2A\n");
        $fldigi->readUntilText('ACCEPT');
    });

    expect(Contact::sole()->section_id)->toBeNull()
        ->and(Contact::sole()->exchange_class)->toBe('2A');
});

test('a dupe check covers the whole event\'s log, on this band and mode only', function (string $band, string $mode, string $callsign, string $answer) {
    contactAt($this->config, 'Web Station', 'W1AW', $band, $mode);

    $run = fldigiFieldDay($this->config, function (LoggerWire $wire) use ($callsign) {
        $fldigi = fldigiLogOn($wire);
        $fldigi->write("DUPCHECK {$callsign}\n");
        $fldigi->readUntilText('DUP');
    });

    expect(array_values(array_intersect(fdserverLines($run), ['DUP', 'NODUP'])))->toBe([$answer]);
})->with([
    'same band and mode' => ['20m', 'Digital', 'W1AW', 'DUP'],
    'typed in lower case' => ['20m', 'Digital', 'w1aw', 'DUP'],
    'another mode' => ['20m', 'CW', 'W1AW', 'NODUP'],
    'another band' => ['40m', 'Digital', 'W1AW', 'NODUP'],
    'half a call' => ['20m', 'Digital', 'W1A', 'NODUP'],
]);

test('dupe answers arrive within the 50 ms fldigi waits for one', function () {
    contactAt($this->config, 'Web Station', 'W1AW', '20m', 'Digital');

    $run = fldigiFieldDay($this->config, function (LoggerWire $wire) {
        $fldigi = fldigiLogOn($wire);
        $late = 0;

        foreach (range(1, 30) as $i) {
            $before = strlen($fldigi->received());
            $asked = microtime(true);
            $fldigi->write("DUPCHECK W1AW\n");
            $fldigi->readUntilText('DUP', $before);
            $late += (int) (microtime(true) - $asked > 0.05);
            $wire->pause(40);
        }

        // Allow a couple for a busy test machine; a wait on the once-a-second poll would show up in far more.
        if ($late > 3) {
            throw new RuntimeException("{$late} of 30 answers were late");
        }
    });

    expect($run->exitCode)->toBe(0);
});

test('a dupe check at a GOTA station is against the GOTA log', function () {
    contactAt($this->config, 'Web Station', 'W1AW', '20m', 'Digital');
    contactAt($this->config, $this->stationName, 'K1ABC', '20m', 'Digital', isGota: true);

    $run = fldigiFieldDay($this->config, function (LoggerWire $wire) {
        $fldigi = fldigiLogOn($wire);
        $fldigi->write("DUPCHECK W1AW\n");
        $fldigi->readUntilText('NODUP');
        $fldigi->write("DUPCHECK K1ABC\n");
        $fldigi->readUntilText("\r\nDUP");
    });

    expect(array_values(array_intersect(fdserverLines($run), ['DUP', 'NODUP'])))->toBe(['NODUP', 'DUP']);
});

test('a dupe is saved and flagged, since fldigi already has it in its own log', function () {
    contactAt($this->config, 'Web Station', 'W1AW', '20m', 'Digital');

    fldigiFieldDay($this->config, function (LoggerWire $wire) {
        $fldigi = fldigiLogOn($wire);
        $fldigi->write("ADD W1AW CT 2A\n");
        $fldigi->readUntilText('ACCEPT');
    });

    expect(Contact::where('external_source', 'fdserver')->sole())
        ->is_duplicate->toBeTrue()
        ->points->toBe(0);
});

test('two operators can share a band and mode, and both show in the grid', function () {
    $run = fldigiFieldDay($this->config, function (LoggerWire $wire) {
        $first = fldigiLogOn($wire);
        fldigiLogOn($wire, 'LOGON N1XYZ 20,DIG');
        $first->readUntilText('{20 DIG 0 K3CPK,N1XYZ}');
    });

    expect(fdserverLines($run, 1)[0])->toStartWith('LOGON_OK');
});

test('operators logging in the browser show in the grid', function () {
    $station = Station::factory()->create(['event_configuration_id' => $this->config->id]);
    OperatingSession::factory()->create([
        'station_id' => $station->id,
        'operator_user_id' => User::factory()->create(['call_sign' => 'N1WEB'])->id,
        'band_id' => Band::where('name', '40m')->value('id'),
        'mode_id' => Mode::where('name', 'Phone')->value('id'),
        'start_time' => now()->subMinutes(5),
        'end_time' => null,
        'is_transcription' => false,
    ]);

    $run = fldigiFieldDay($this->config, fn (LoggerWire $wire) => fldigiLogOn($wire));

    expect(fldigiCell(fdserverLines($run)[2], '40 PHONE'))->toBe(['0', 'N1WEB']);
});

test('changing band logs off and on again, and the old band is freed', function () {
    $run = fldigiFieldDay($this->config, function (LoggerWire $wire) {
        $watcher = fldigiLogOn($wire, 'LOGON N1XYZ 80,CW');
        $fldigi = fldigiLogOn($wire);
        $watcher->readUntilText('{20 DIG 0 K3CPK}');
        $fldigi->write("LOGOFF\n");
        $fldigi->readUntilText('LOGOFF_OK');
        $fldigi->close();
        fldigiLogOn($wire, 'LOGON K3CPK 40,DIG');
        $watcher->readUntilText('{40 DIG 0 K3CPK}');
    });

    $worked = array_values(array_filter(fdserverLines($run), fn (string $line) => str_starts_with($line, 'WORKED')));

    expect(fldigiCell(end($worked), '20 DIG'))->toBe(['0', ''])
        ->and(array_slice(fdserverLines($run, 1), -2))->toBe(['LOGOFF_OK', 'close']);
});

test('a client that drops off without logging off leaves the grid', function () {
    $run = fldigiFieldDay($this->config, function (LoggerWire $wire) {
        $watcher = fldigiLogOn($wire, 'LOGON N1XYZ 80,CW');
        $fldigi = fldigiLogOn($wire);
        $watcher->readUntilText('{20 DIG 0 K3CPK}');
        $fldigi->close();
        $watcher->read(quietSeconds: 2.5);
    });

    $worked = array_values(array_filter(fdserverLines($run), fn (string $line) => str_starts_with($line, 'WORKED')));

    expect(fldigiCell(end($worked), '20 DIG'))->toBe(['0', '']);
});

test('clients are told when the server stops, or fldigi would keep writing to a dead connection', function () {
    WireHarness::run('external-logger:fdserver', $this->config, 'fdserver', 'tcp', function (LoggerWire $wire) {
        $fldigi = fldigiLogOn($wire);
        // The harness disconnects before it stops the listener, so stop it from here.
        posix_kill(posix_getppid(), SIGTERM);
        $fldigi->readUntilText('QUIT');
    });

    expect(ExternalLoggerSetting::where('listener_type', 'fdserver')->sole()->pid)->toBeNull();
});

test('a logon fdserver has no band, mode or operator for is denied', function (string $line) {
    $run = fldigiFieldDay($this->config, function (LoggerWire $wire) use ($line) {
        $client = $wire->connect();
        $client->write("{$line}\r\n");
        $client->readUntilText('LOGON_DENIED');
        $client->write("ADD W1AW CT 2A\r\n");
        $client->readUntilText('REJECT');
    });

    expect(fdserverLines($run))->toBe(['LOGON_DENIED', 'REJECT'])
        ->and(Contact::count())->toBe(0);
})->with([
    'unknown band' => 'LOGON K3CPK 30,DIG',
    'unknown mode' => 'LOGON K3CPK 40,SSTV',
    'no operator' => 'LOGON  40,DIG',
    'operator is not a callsign' => 'LOGON <b>Bob</b> 40,DIG',
    'nothing' => 'LOGON',
]);

test('a contact that cannot be saved is rejected and named on the External Loggers page', function (string $callsign, bool $eventOver, string $reason) {
    if ($eventOver) {
        $this->config->event->update(['start_time' => now()->subDays(9), 'end_time' => now()->subDays(8)]);
    }

    $run = fldigiFieldDay($this->config, function (LoggerWire $wire) use ($callsign) {
        $fldigi = fldigiLogOn($wire);
        $fldigi->write("ADD {$callsign} CT 2A\n");
        $fldigi->readUntilText('REJECT');
    });

    expect($run->exitCode)->toBe(0)
        ->and(Contact::count())->toBe(0)
        ->and(Cache::get("external-logger:fdserver:{$this->config->id}:last-log"))->toMatchArray(['accepted' => false, 'rejection_reason' => $reason]);
})->with([
    'bad callsign' => ['W1<AW>', false, 'invalid callsign'],
    'no callsign' => ['', false, 'invalid callsign'],
    'event is over' => ['W1AW', true, 'outside event window'],
]);

test('unknown commands, split writes and an endless line do not disturb other clients', function () {
    $run = fldigiFieldDay($this->config, function (LoggerWire $wire) {
        $fldigi = fldigiLogOn($wire);

        $noise = $wire->connect();
        $noise->write("GET / HTTP/1.1\r\nquit\r\nVIEW\n\n");
        $noise->write(str_repeat('A', 5000));
        $noise->read(quietSeconds: 0.3);

        $fldigi->write('ADD W1A');
        $wire->pause(50);
        $fldigi->write("W CT 2A\nDUPCHECK W1AW\n");
        $fldigi->readUntilText("\r\nDUP");
    });

    expect(Contact::sole()->callsign)->toBe('W1AW')
        ->and($run->reads[1])->toBe([]);
});
