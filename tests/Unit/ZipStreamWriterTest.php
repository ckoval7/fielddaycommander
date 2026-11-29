<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Support\ZipStreamWriter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->directory = storage_path('framework/testing/zip-stream-'.Str::uuid());
    File::ensureDirectoryExists($this->directory);
});

afterEach(function () {
    File::deleteDirectory($this->directory);
});

test('a streamed ZIP opens with ZipArchive and holds every entry exactly', function () {
    $big = random_bytes(200_000).str_repeat('compressible ', 50_000);
    File::put("{$this->directory}/photo.jpg", $big);

    $stream = fopen('php://memory', 'w+b');
    $zip = new ZipStreamWriter($stream);
    $zip->addString('backup.json', '{"format":2}');
    $zip->addString('data/empty.jsonl', '');
    $zip->beginEntry('data/rows.jsonl');
    foreach (range(1, 2000) as $row) {
        $zip->write("{\"id\":{$row},\"name\":\"Zoë 📻\"}\n");
    }
    $zip->endEntry();
    $zip->addFile('files/private/photo.jpg', "{$this->directory}/photo.jpg", compress: false);
    $bytes = $zip->finish();

    rewind($stream);
    $contents = stream_get_contents($stream);
    File::put("{$this->directory}/out.zip", $contents);

    $archive = new ZipArchive;

    expect($bytes)->toBe(strlen($contents))
        ->and($archive->open("{$this->directory}/out.zip", ZipArchive::CHECKCONS))->toBeTrue()
        ->and($archive->numFiles)->toBe(4)
        ->and($archive->getFromName('backup.json'))->toBe('{"format":2}')
        ->and($archive->getFromName('data/empty.jsonl'))->toBe('')
        ->and(substr_count($archive->getFromName('data/rows.jsonl'), "\n"))->toBe(2000)
        ->and($archive->getFromName('files/private/photo.jpg'))->toBe($big)
        ->and($archive->statName('files/private/photo.jpg')['comp_method'])->toBe(ZipArchive::CM_STORE)
        ->and($archive->statName('data/rows.jsonl')['comp_method'])->toBe(ZipArchive::CM_DEFLATE)
        ->and($archive->extractTo("{$this->directory}/extracted"))->toBeTrue();

    $archive->close();
});

test('the unzip tool accepts a streamed ZIP', function () {
    $stream = fopen("{$this->directory}/out.zip", 'wb');
    $zip = new ZipStreamWriter($stream);
    $zip->addString('a.txt', str_repeat('hello ', 1000));
    $zip->addString('b/c.txt', 'stored', compress: false);
    $zip->finish();
    fclose($stream);

    exec('unzip -tq '.escapeshellarg("{$this->directory}/out.zip").' 2>&1', $output, $exitCode);

    expect($exitCode)->toBe(0, implode("\n", $output));
})->skip(fn () => trim((string) shell_exec('command -v unzip')) === '', 'unzip is not installed');

test('an entry must be closed before the next one or the end', function () {
    $zip = new ZipStreamWriter(fopen('php://memory', 'w+b'));
    $zip->beginEntry('a.txt');

    expect(fn () => $zip->beginEntry('b.txt'))->toThrow(RuntimeException::class)
        ->and(fn () => $zip->finish())->toThrow(RuntimeException::class);
});
