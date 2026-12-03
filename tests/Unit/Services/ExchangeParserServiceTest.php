<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\EventType;
use App\Models\Section;
use App\Services\ExchangeParserService;
use Database\Seeders\EventTypeSeeder;
use Database\Seeders\OperatingClassSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Create test sections
    Section::create(['code' => 'CT', 'name' => 'Connecticut', 'region' => 'W1', 'is_active' => true]);
    Section::create(['code' => 'STX', 'name' => 'South Texas', 'region' => 'W5', 'is_active' => true]);
    Section::create(['code' => 'WWA', 'name' => 'Western Washington', 'region' => 'W7', 'is_active' => true]);
    Section::create(['code' => 'DX', 'name' => 'DX', 'region' => 'DX', 'is_active' => true]);

    $this->seed(EventTypeSeeder::class);
    $this->seed(OperatingClassSeeder::class);

    $this->parser = new ExchangeParserService;
});

test('parses a valid exchange', function () {
    $result = $this->parser->parse('W1AW 3A CT');

    expect($result['success'])->toBeTrue()
        ->and($result['callsign'])->toBe('W1AW')
        ->and($result['transmitter_count'])->toBe(3)
        ->and($result['class_code'])->toBe('A')
        ->and($result['section_code'])->toBe('CT')
        ->and($result['section_id'])->not->toBeNull()
        ->and($result['errors'])->toBeEmpty();
});

test('parses lowercase input', function () {
    $result = $this->parser->parse('w1aw 3a ct');

    expect($result['success'])->toBeTrue()
        ->and($result['callsign'])->toBe('W1AW')
        ->and($result['section_code'])->toBe('CT');
});

test('handles extra whitespace', function () {
    $result = $this->parser->parse('  W1AW   3A   CT  ');

    expect($result['success'])->toBeTrue()
        ->and($result['callsign'])->toBe('W1AW');
});

test('rejects empty input', function () {
    $result = $this->parser->parse('');

    expect($result['success'])->toBeFalse()
        ->and($result['errors'])->toContain('Enter callsign, class, and section');
});

test('rejects input with only one part', function () {
    $result = $this->parser->parse('W1AW');

    expect($result['success'])->toBeFalse()
        ->and($result['errors'][0])->toContain('callsign, class, and section');
});

test('rejects input with only two parts', function () {
    $result = $this->parser->parse('W1AW 3A');

    expect($result['success'])->toBeFalse()
        ->and($result['errors'][0])->toContain('callsign, class, and section');
});

test('rejects input with too many parts', function () {
    $result = $this->parser->parse('W1AW 3A CT EXTRA');

    expect($result['success'])->toBeFalse()
        ->and($result['errors'])->toContain('Use only callsign, class, and section');
});

test('rejects invalid callsign too short', function () {
    $result = $this->parser->parse('AB 3A CT');

    expect($result['success'])->toBeFalse()
        ->and($result['errors'][0])->toContain('Invalid callsign');
});

test('rejects callsign without digits', function () {
    $result = $this->parser->parse('ABCDEF 3A CT');

    expect($result['success'])->toBeFalse()
        ->and($result['errors'][0])->toContain('Invalid callsign');
});

test('rejects callsign without letters', function () {
    $result = $this->parser->parse('12345 3A CT');

    expect($result['success'])->toBeFalse()
        ->and($result['errors'][0])->toContain('Invalid callsign');
});

test('parses all FD class codes A through F', function (string $classCode) {
    $result = $this->parser->parse("W1AW 3{$classCode} CT");

    expect($result['success'])->toBeTrue()
        ->and($result['class_code'])->toBe($classCode);
})->with(['A', 'B', 'C', 'D', 'E', 'F']);

test('rejects invalid class code', function () {
    $result = $this->parser->parse('W1AW 3Z CT');

    expect($result['success'])->toBeFalse()
        ->and($result['errors'][0])->toContain('Invalid class');
});

test('parses double-digit transmitter count', function () {
    $result = $this->parser->parse('W1AW 15A CT');

    expect($result['success'])->toBeTrue()
        ->and($result['transmitter_count'])->toBe(15);
});

test('rejects unknown section', function () {
    $result = $this->parser->parse('W1AW 3A ZZZ');

    expect($result['success'])->toBeFalse()
        ->and($result['errors'][0])->toContain('Unknown section');
});

test('resolves Mexico exchange to the MX section', function () {
    Section::firstOrCreate(['code' => 'MX'], ['name' => 'Mexico', 'region' => 'DX', 'country' => 'MX', 'is_active' => true]);

    $result = $this->parser->parse('W1AW 1H MX');

    expect($result['success'])->toBeTrue()
        ->and($result['class_code'])->toBe('H')
        ->and($result['section_code'])->toBe('MX')
        ->and($result['section_id'])->toBe(Section::where('code', 'MX')->value('id'))
        ->and($result['errors'])->toBeEmpty();
});

test('parses multi-letter section code', function () {
    $result = $this->parser->parse('W1AW 3A STX');

    expect($result['success'])->toBeTrue()
        ->and($result['section_code'])->toBe('STX');
});

test('parses callsign with slash', function () {
    $result = $this->parser->parse('VE3/W1AW 3A CT');

    expect($result['success'])->toBeTrue()
        ->and($result['callsign'])->toBe('VE3/W1AW');
});

test('extractCallsign returns callsign from partial input', function () {
    $callsign = $this->parser->extractCallsign('W1AW');

    expect($callsign)->toBe('W1AW');
});

test('extractCallsign returns callsign with trailing text', function () {
    $callsign = $this->parser->extractCallsign('W1AW 3A');

    expect($callsign)->toBe('W1AW');
});

test('extractCallsign returns null for empty input', function () {
    $callsign = $this->parser->extractCallsign('');

    expect($callsign)->toBeNull();
});

test('extractCallsign returns null for invalid callsign', function () {
    $callsign = $this->parser->extractCallsign('ABC');

    expect($callsign)->toBeNull();
});

test('accepts Winter Field Day class codes', function (string $classCode) {
    $result = $this->parser->parse("W1AW 2{$classCode} CT");

    expect($result['success'])->toBeTrue()
        ->and($result['class_code'])->toBe($classCode)
        ->and($result['transmitter_count'])->toBe(2);
})->with(['H', 'I', 'O', 'M']);

test('still rejects letters that are not a class in any rulebook', function (string $classCode) {
    $result = $this->parser->parse("W1AW 3{$classCode} CT");

    expect($result['success'])->toBeFalse()
        ->and($result['errors'][0])->toContain('Invalid class');
})->with(['G', 'J', 'K', 'N', 'P', 'Z']);

test('rejects Winter Field Day classes when parsing for a Field Day event', function (string $classCode) {
    $eventType = EventType::where('code', 'FD')->firstOrFail();

    $result = $this->parser->parse("W1AW 2{$classCode} CT", $eventType->id);

    expect($result['success'])->toBeFalse()
        ->and($result['errors'][0])->toContain("Class {$classCode} is not valid");
})->with(['H', 'I', 'O', 'M']);

test('rejects Field Day classes when parsing for a Winter Field Day event', function (string $classCode) {
    $eventType = EventType::where('code', 'WFD')->firstOrFail();

    $result = $this->parser->parse("W1AW 2{$classCode} CT", $eventType->id);

    expect($result['success'])->toBeFalse()
        ->and($result['errors'][0])->toContain("Class {$classCode} is not valid");
})->with(['A', 'B', 'C', 'D', 'E', 'F']);

test('accepts each rulebook its own classes when an event type is given', function (string $eventCode, string $classCode) {
    $eventType = EventType::where('code', $eventCode)->firstOrFail();

    $result = $this->parser->parse("W1AW 2{$classCode} CT", $eventType->id);

    expect($result['success'])->toBeTrue()
        ->and($result['class_code'])->toBe($classCode);
})->with([
    ['FD', 'A'], ['FD', 'F'],
    ['WFD', 'H'], ['WFD', 'M'],
]);

test('accepts any known class when no event type is given', function (string $classCode) {
    $result = $this->parser->parse("W1AW 2{$classCode} CT");

    expect($result['success'])->toBeTrue();
})->with(['A', 'F', 'H', 'M']);

test('records YT and MX as TER and DX for a Field Day event', function (string $logged, string $counted) {
    Section::firstOrCreate(['code' => 'TER'], ['name' => 'Territories', 'region' => 'VE', 'is_active' => true]);
    Section::firstOrCreate(['code' => 'YT'], ['name' => 'Yukon', 'region' => 'VE', 'is_active' => true]);
    Section::firstOrCreate(['code' => 'MX'], ['name' => 'Mexico', 'region' => 'DX', 'is_active' => true]);
    $eventType = EventType::where('code', 'FD')->firstOrFail();

    $result = $this->parser->parse("W1AW 3A {$logged}", $eventType->id);

    expect($result['success'])->toBeTrue()
        ->and($result['section_code'])->toBe($counted)
        ->and($result['section_id'])->toBe(Section::where('code', $counted)->value('id'));
})->with([
    'Yukon' => ['YT', 'TER'],
    'Mexico' => ['MX', 'DX'],
    'lowercase' => ['yt', 'TER'],
]);

test('keeps YT and MX as logged for a Winter Field Day event', function (string $logged) {
    Section::firstOrCreate(['code' => 'TER'], ['name' => 'Territories', 'region' => 'VE', 'is_active' => true]);
    Section::firstOrCreate(['code' => 'YT'], ['name' => 'Yukon', 'region' => 'VE', 'is_active' => true]);
    Section::firstOrCreate(['code' => 'MX'], ['name' => 'Mexico', 'region' => 'DX', 'is_active' => true]);
    $eventType = EventType::where('code', 'WFD')->firstOrFail();

    $result = $this->parser->parse("W1AW 1H {$logged}", $eventType->id);

    expect($result['success'])->toBeTrue()
        ->and($result['section_code'])->toBe($logged)
        ->and($result['section_id'])->toBe(Section::where('code', $logged)->value('id'));
})->with(['YT', 'MX']);

test('accepts every callsign shape issued around the world', function (string $callsign) {
    $result = $this->parser->parse("{$callsign} 1D DX");

    expect($result['success'])->toBeTrue()
        ->and($result['callsign'])->toBe(strtoupper($callsign));
})->with([
    '1x1 special event' => 'K1D',
    'single-letter prefix' => 'B1Z',
    'no separating numeral' => 'D9K',
    'digit in prefix' => 'A22A',
    'digit-led prefix' => '4X4AAA',
    'three-character prefix' => '3DA0RS',
    'UK intermediate' => '2E0ABC',
    'United Nations' => '4U1UN',
    'two digits' => 'S59DSC',
    'digits in suffix' => 'I20000X',
    'trailing digits' => 'CD5846',
    'special event' => 'GB100RSGB',
    'ten-character special event' => 'VK100ANZAC',
    'portable' => 'W1AW/P',
    'maritime mobile' => 'W1AW/MM',
    'QRP' => 'W1AW/QRP',
    'call area' => 'W1AW/7',
    'foreign prefix' => 'F/G3ABC',
    'prefix and mobile' => 'DL/HB9ABC/M',
    'long DX portable' => 'VP2E/W1ABCD',
    'prefix and portable' => 'KH6/VE3ABC/P',
    'thirteen characters' => 'DL/HB9ABCD/MM',
    'lowercase compound' => 'dl/hb9abc/m',
]);

test('reads a slashed zero as zero', function () {
    $result = $this->parser->parse('AT15ØITU 1D DX');

    expect($result['success'])->toBeTrue()
        ->and($result['callsign'])->toBe('AT150ITU');
});

test('rejects a callsign longer than twenty characters', function () {
    $result = $this->parser->parse('KH6/VE3ABCD/ABCDEFGHI 1D DX');

    expect($result['success'])->toBeFalse()
        ->and($result['errors'])->toContain('Invalid callsign: KH6/VE3ABCD/ABCDEFGHI');
});

test('the incomplete-exchange hint uses a Winter Field Day example for WFD events', function () {
    $wfd = EventType::firstOrCreate(['code' => 'WFD'], ['name' => 'Winter Field Day', 'is_active' => true]);

    $result = app(ExchangeParserService::class)->parse('W1AW', $wfd->id);

    expect($result['errors'])->toContain('Enter callsign, class, and section (e.g. W1AW 1H CT)');
});
