<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Services\PortableBackupFormat;

test('values are written so they load the same on any engine', function (string $kind, mixed $stored, mixed $written) {
    $line = PortableBackupFormat::encodeRow(['value' => $stored], ['value' => $kind]);

    expect(json_decode($line, true)['value'])->toBe($written)
        ->and($line)->toEndWith("}\n")
        ->and(substr_count($line, "\n"))->toBe(1);
})->with([
    'null' => ['plain', null, null],
    'integer' => ['plain', 42, 42],
    'float keeps its fraction' => ['plain', 1.0, 1.0],
    'boolean as 0/1' => ['plain', true, 1],
    'text with a new line' => ['plain', "two\nlines 📻", "two\nlines 📻"],
    'JSON column text stays text' => ['plain', '{"a":1}', '{"a":1}'],
    'MySQL decimal string' => ['decimal', '41.714775', '41.714775'],
    'SQLite decimal float' => ['decimal', 41.714775, '41.714775'],
    'tiny decimal float' => ['decimal', 0.00001, '0.00001'],
    'integer decimal' => ['decimal', 5, '5'],
    'datetime as stored' => ['datetime', '2026-06-28 14:05:00', '2026-06-28 14:05:00'],
    'ISO datetime' => ['datetime', '2026-06-28T14:05:00+00:00', '2026-06-28 14:05:00'],
    'ISO datetime with an offset' => ['datetime', '2026-06-28T10:05:00-04:00', '2026-06-28 14:05:00'],
    'datetime fractions kept' => ['datetime', '2026-06-28 14:05:00.123456', '2026-06-28 14:05:00.123456'],
    'datetime without seconds' => ['datetime', '2026-06-28 14:05', '2026-06-28 14:05:00'],
    'unparseable datetime kept' => ['datetime', 'soon', 'soon'],
    'midnight datetime in a date column' => ['date', '2026-06-28 00:00:00', '2026-06-28'],
    'date' => ['date', '2026-06-28', '2026-06-28'],
]);

test('binary values and text that is not UTF-8 are base64 with a marker, and decode back', function (string $kind, string $stored) {
    $line = PortableBackupFormat::encodeRow(['value' => $stored], ['value' => $kind]);

    expect(json_decode($line, true)['value'])->toBe(['$base64' => base64_encode($stored)])
        ->and(PortableBackupFormat::decodeRow($line))->toBe(['value' => $stored]);
})->with([
    'binary column' => ['binary', "\x00\x01\xff"],
    'invalid UTF-8 in text' => ['plain', "caf\xe9"],
]);

test('only the columns the table has are written, in its order', function () {
    $line = PortableBackupFormat::encodeRow(['b' => 2, 'a' => 1, 'gone' => 3], ['a' => 'plain', 'b' => 'plain']);

    expect($line)->toBe("{\"a\":1,\"b\":2}\n");
});

test('lines that are not rows, or hold objects other than the marker, are refused', function (string $line) {
    PortableBackupFormat::decodeRow($line);
})->throws(JsonException::class)->with([
    'not JSON' => ['{"id": '],
    'a list' => ['[1, 2]'],
    'another object' => ['{"id": {"x": 1}}'],
    'bad base64' => ['{"id": {"$base64": "!!!"}}'],
]);
