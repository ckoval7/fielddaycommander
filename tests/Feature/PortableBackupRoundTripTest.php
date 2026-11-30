<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Exceptions\SiteBackupException;
use App\Services\SiteBackupService;
use App\Services\SiteBackupSettings;
use App\Services\SqliteDatabaseCopier;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\PortableBackupFixtures;

/*
 * Portable backups moving between MySQL and SQLite, comparing every table.
 *
 * These need a MySQL server the tests may wipe, so they're skipped unless
 * BACKUP_TEST_MYSQL_HOST is set (and optionally _PORT, _DATABASE, _USERNAME,
 * _PASSWORD). Never point them at a database with data in it. For example:
 *
 *   docker run -d --name fdc-backup-mysql -e MYSQL_ROOT_PASSWORD=test \
 *     -e MYSQL_DATABASE=fdc_backup_test mysql:8.4
 *   BACKUP_TEST_MYSQL_HOST=... BACKUP_TEST_MYSQL_PASSWORD=test \
 *     php artisan test --group=backup-mysql
 */

beforeEach(function () {
    $this->root = storage_path('framework/testing/portable-round-trip-'.Str::uuid());
    File::ensureDirectoryExists($this->root);
    Config::set('backup.path', "{$this->root}/Backups");
    Config::set('app.version', '26.11.1');

    $this->files = "{$this->root}/app";
    File::ensureDirectoryExists("{$this->files}/private/gallery/1");
    File::put("{$this->files}/private/gallery/1/photo.jpg", 'photo');
    File::put("{$this->root}/.env", "APP_KEY=base64:original\n");
    app()->useEnvironmentPath($this->root);

    $this->mysql = PortableBackupFixtures::mysqlConnection('round_trip_mysql');
});

afterEach(function () {
    Config::set('database.default', 'sqlite');
    DB::purge('round_trip_sqlite');
    DB::purge('round_trip_mysql');
    File::deleteDirectory($this->root);
});

/**
 * A backup service for one connection.
 */
function roundTripService(string $connection, string $files): SiteBackupService
{
    return new SiteBackupService(new SqliteDatabaseCopier, new SiteBackupSettings, $connection, $files);
}

/**
 * Seed a connection by making it the default for the factories.
 */
function seedOn(string $connection): void
{
    $previous = config('database.default');
    Config::set('database.default', $connection);

    try {
        PortableBackupFixtures::seedClub();
    } finally {
        Config::set('database.default', $previous);
    }
}

/**
 * Make a portable backup of one connection and restore it onto another.
 */
function moveBackup(string $from, string $to, string $files, string $root): string
{
    $path = roundTripService($from, $files)->create(portable: true, path: "{$root}/".Str::random(8).'.zip');
    roundTripService($to, $files)->restore($path, applySettings: false, safetyBackup: false);

    return $path;
}

test('MySQL to SQLite and back again keeps every table the same', function () {
    Artisan::call('migrate', ['--database' => 'round_trip_mysql', '--force' => true]);
    seedOn('round_trip_mysql');
    $original = PortableBackupFixtures::tables($this->mysql);

    $sqlite = PortableBackupFixtures::sqliteConnection('round_trip_sqlite', "{$this->root}/field.sqlite", migrated: false);

    moveBackup('round_trip_mysql', 'round_trip_sqlite', $this->files, $this->root);
    $onSqlite = PortableBackupFixtures::tables($sqlite);

    $this->mysql->getSchemaBuilder()->dropAllTables();
    moveBackup('round_trip_sqlite', 'round_trip_mysql', $this->files, $this->root);
    $backOnMysql = PortableBackupFixtures::tables($this->mysql);

    expect(array_filter(array_map('count', $original)))->not->toBeEmpty()
        ->and($original['contacts'])->not->toBeEmpty();

    foreach ($original as $table => $rows) {
        expect($onSqlite[$table])->toEqual($rows, "{$table} changed on SQLite")
            ->and($backOnMysql[$table])->toEqual($rows, "{$table} changed back on MySQL");
    }
})->group('backup-mysql')->skip(fn () => getenv('BACKUP_TEST_MYSQL_HOST') === false, 'Set BACKUP_TEST_MYSQL_HOST to run the MySQL round trips.');

test('SQLite to MySQL keeps every table the same, and new rows get new ids', function () {
    $sqlite = PortableBackupFixtures::sqliteConnection('round_trip_sqlite', "{$this->root}/windows.sqlite");
    seedOn('round_trip_sqlite');
    $original = PortableBackupFixtures::tables($sqlite);

    moveBackup('round_trip_sqlite', 'round_trip_mysql', $this->files, $this->root);
    $onMysql = PortableBackupFixtures::tables($this->mysql);

    foreach ($original as $table => $rows) {
        expect($onMysql[$table])->toEqual($rows, "{$table} changed on MySQL");
    }

    $highest = (int) $this->mysql->table('contacts')->max('id');
    $newId = $this->mysql->table('contacts')->insertGetId([...collect($original['contacts'][0])->except('id', 'uuid')->all(), 'uuid' => (string) Str::uuid()]);

    expect($newId)->toBe($highest + 1);
})->group('backup-mysql')->skip(fn () => getenv('BACKUP_TEST_MYSQL_HOST') === false, 'Set BACKUP_TEST_MYSQL_HOST to run the MySQL round trips.');

test('a format 1 SQLite backup restores onto MySQL', function () {
    $sqlite = PortableBackupFixtures::sqliteConnection('round_trip_sqlite', "{$this->root}/windows.sqlite");
    seedOn('round_trip_sqlite');
    $original = PortableBackupFixtures::tables($sqlite);

    $path = roundTripService('round_trip_sqlite', $this->files)->create();
    $result = roundTripService('round_trip_mysql', $this->files)->restore($path, applySettings: false, safetyBackup: false);

    expect($result['manifest']['format'])->toBe(1)
        ->and(PortableBackupFixtures::tables($this->mysql))->toEqual($original);
})->group('backup-mysql')->skip(fn () => getenv('BACKUP_TEST_MYSQL_HOST') === false, 'Set BACKUP_TEST_MYSQL_HOST to run the MySQL round trips.');

test('a MySQL restore that fails partway reports failed_partly', function () {
    $sqlite = PortableBackupFixtures::sqliteConnection('round_trip_sqlite', "{$this->root}/windows.sqlite");
    $path = roundTripService('round_trip_sqlite', $this->files)->create(portable: true, path: "{$this->root}/bad.zip");

    // Valid JSON with a matching checksum, but a column MySQL doesn't have.
    $zip = new ZipArchive;
    $zip->open($path);
    $manifest = json_decode($zip->getFromName('backup.json'), true);
    $data = "{\"id\":1,\"no_such_column\":1}\n";
    $zip->addFromString('data/bands.jsonl', $data);
    $manifest['tables']['bands'] = ['rows' => 1, 'sha256' => hash('sha256', $data)];
    $zip->addFromString('backup.json', json_encode($manifest));
    $zip->close();

    Artisan::call('migrate', ['--database' => 'round_trip_mysql', '--force' => true]);

    expect(fn () => roundTripService('round_trip_mysql', $this->files)->restore($path, safetyBackup: false))
        ->toThrow(fn (SiteBackupException $e) => expect($e->reason->value)->toBe('failed_partly')
            ->and($e->getMessage())->toContain('partly restored'));
})->group('backup-mysql')->skip(fn () => getenv('BACKUP_TEST_MYSQL_HOST') === false, 'Set BACKUP_TEST_MYSQL_HOST to run the MySQL round trips.');

test('the MySQL install backs up and restores with the plain commands', function () {
    Artisan::call('migrate', ['--database' => 'round_trip_mysql', '--force' => true]);
    Config::set('database.default', 'round_trip_mysql');
    app()->instance(SiteBackupService::class, roundTripService('round_trip_mysql', $this->files));

    $this->mysql->table('system_config')->insert(['key' => 'site_name', 'value' => 'Before']);

    Artisan::call('backup:create', ['--json' => true]);
    $created = json_decode(trim(Artisan::output()), true);

    $this->mysql->table('system_config')->where('key', 'site_name')->update(['value' => 'After']);

    expect($created)->toMatchArray(['ok' => true, 'format' => 2])
        ->and(Artisan::call('backup:restore', ['file' => $created['path'], '--force' => true, '--json' => true]))->toBe(0)
        ->and($this->mysql->table('system_config')->where('key', 'site_name')->value('value'))->toBe('Before');
})->group('backup-mysql')->skip(fn () => getenv('BACKUP_TEST_MYSQL_HOST') === false, 'Set BACKUP_TEST_MYSQL_HOST to run the MySQL round trips.');
