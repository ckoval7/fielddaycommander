<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\BackupKind;
use App\Enums\SiteBackupError;
use App\Exceptions\SiteBackupException;
use App\Models\Checklist;
use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Services\PortableBackupFormat;
use App\Services\SiteBackupService;
use App\Services\SiteBackupSettings;
use App\Services\SqliteDatabaseCopier;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;
use Tests\Support\PortableBackupFixtures;

beforeEach(function () {
    $this->root = storage_path('framework/testing/portable-backup-'.Str::uuid());
    File::ensureDirectoryExists($this->root);

    $this->database = "{$this->root}/live.sqlite";
    PortableBackupFixtures::sqliteConnection('portable_live', $this->database);
    Config::set('database.default', 'portable_live');
    Config::set('backup.path', "{$this->root}/Backups");
    Config::set('app.version', '26.11.1');

    $this->files = "{$this->root}/app";
    File::ensureDirectoryExists("{$this->files}/private/gallery/1");
    File::ensureDirectoryExists("{$this->files}/public");
    File::put("{$this->files}/private/gallery/1/photo.jpg", 'photo');
    File::put("{$this->files}/public/logo.png", 'logo');

    $this->env = "APP_NAME=\"Field Day Commander\"\nAPP_KEY=base64:original\nMAIL_HOST=mail.example.org\nMAIL_PASSWORD=secret\n";
    File::put("{$this->root}/.env", $this->env);
    app()->useEnvironmentPath($this->root);

    $this->backups = new SiteBackupService(new SqliteDatabaseCopier, new SiteBackupSettings, null, $this->files);
    app()->instance(SiteBackupService::class, $this->backups);
});

afterEach(function () {
    Config::set('database.default', 'sqlite');
    DB::purge('portable_live');
    File::deleteDirectory($this->root);
});

/**
 * @return array<string, string>
 */
function portableZip(string $path): array
{
    $zip = new ZipArchive;
    $zip->open($path);
    $entries = [];

    for ($index = 0; $index < $zip->numFiles; $index++) {
        $entries[$zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
    }

    $zip->close();
    ksort($entries);

    return $entries;
}

/**
 * Replace (or add) entries in a backup, keeping the manifest's checksums in
 * step when $rehash is true.
 *
 * @param  array<string, string|null>  $entries
 */
function rewriteBackup(string $path, array $entries, bool $rehash = false): void
{
    $zip = new ZipArchive;
    $zip->open($path);

    foreach ($entries as $name => $contents) {
        $contents === null ? $zip->deleteName($name) : $zip->addFromString($name, $contents);
    }

    if ($rehash) {
        $manifest = json_decode($zip->getFromName('backup.json'), true);

        foreach ($entries as $name => $contents) {
            if ($contents !== null && str_starts_with($name, 'data/')) {
                $manifest['tables'][basename($name, '.jsonl')] = ['rows' => substr_count($contents, "\n"), 'sha256' => hash('sha256', $contents)];
            }
        }

        $zip->addFromString('backup.json', json_encode($manifest));
    }

    $zip->close();
}

function checkoutJson(): string
{
    return json_encode(['club' => 'narl', 'checkout_id' => (string) Str::uuid(), 'token' => str_repeat('ab', 32), 'hosted_url' => 'https://narl.fieldday.tools']);
}

test('a portable backup holds every carried table as JSON lines with checked counts', function () {
    Event::factory()->create(['name' => 'Field Day 2026']);
    Contact::factory()->count(3)->create();

    $path = $this->backups->create(portable: true);
    $entries = portableZip($path);
    $manifest = json_decode($entries['backup.json'], true);
    $tables = PortableBackupFormat::carriedTables(DB::connection());

    expect($manifest)->toMatchArray([
        'format' => 2,
        'app' => 'Field Day Commander',
        'version' => '26.11.1',
        'schema' => DB::table('migrations')->max('migration'),
        'kind' => 'manual',
        'includes_files' => true,
        'source' => ['driver' => 'sqlite'],
        'key_fingerprint' => substr(hash('sha256', 'fdc-backup-key:base64:original'), 0, 16),
        'summary' => ['event' => 'Field Day 2026', 'contacts' => 3],
    ])
        ->and(array_keys($manifest['tables']))->toBe($tables)
        ->and($manifest['tables']['contacts']['rows'])->toBe(3)
        ->and($entries)->not->toHaveKey('database.sqlite')
        ->and($entries)->toHaveKeys(['settings.env', 'files/private/gallery/1/photo.jpg', 'files/public/logo.png'])
        ->and(array_intersect(array_map(fn ($t) => "data/{$t}.jsonl", PortableBackupFormat::SKIPPED_TABLES), array_keys($entries)))->toBe([]);

    foreach ($manifest['tables'] as $table => $entry) {
        $data = $entries["data/{$table}.jsonl"];

        expect(hash('sha256', $data))->toBe($entry['sha256'])
            ->and(substr_count($data, "\n"))->toBe($entry['rows']);
    }

    $ids = array_map(fn (string $line): int => json_decode($line, true)['id'], array_filter(explode("\n", $entries['data/contacts.jsonl'])));

    expect($ids)->toBe(Contact::withTrashed()->orderBy('id')->pluck('id')->all());
});

test('a portable backup can leave out files and mail settings, and go to a given path', function () {
    $target = "{$this->root}/elsewhere/export.zip";

    $path = $this->backups->create(portable: true, path: $target, withFiles: false, withMailSettings: false);
    $entries = portableZip($path);

    expect($path)->toBe($target)
        ->and($entries['settings.env'])->toBe("APP_KEY=base64:original\n")
        ->and(json_decode($entries['backup.json'], true)['includes_files'])->toBeFalse()
        ->and(collect(array_keys($entries))->filter(fn ($name) => str_starts_with($name, 'files/'))->all())->toBe([])
        ->and(File::isDirectory(config('backup.path')) ? File::files(config('backup.path')) : [])->toBe([]);
});

test('a backup refuses to overwrite a file at the given path', function () {
    File::put("{$this->root}/taken.zip", 'already here');

    $this->artisan('backup:create', ['--portable' => true, '--path' => "{$this->root}/taken.zip", '--json' => true])
        ->expectsOutputToContain('"code":"failed"')
        ->assertFailed();

    expect(File::get("{$this->root}/taken.zip"))->toBe('already here');
});

test('the create and restore commands print one JSON object with the contract fields', function () {
    $target = "{$this->root}/export.zip";

    Artisan::call('backup:create', ['--portable' => true, '--path' => $target, '--json' => true]);
    $created = json_decode(trim(Artisan::output()), true);

    Artisan::call('backup:restore', ['file' => $target, '--inspect' => true, '--json' => true]);
    $inspected = json_decode(trim(Artisan::output()), true);

    // The restore runs migrate itself, which replaces Artisan::output().
    $output = new BufferedOutput;
    $exitCode = Artisan::call('backup:restore', ['file' => $target, '--force' => true, '--no-safety-backup' => true, '--no-settings' => true, '--json' => true], $output);
    $restored = json_decode(collect(explode("\n", trim($output->fetch())))->last(), true);

    expect($created)->toBe([
        'ok' => true,
        'path' => $target,
        'bytes' => filesize($target),
        'format' => 2,
        'version' => '26.11.1',
        'schema' => DB::table('migrations')->max('migration'),
        'includes_files' => true,
        'has_checkout' => false,
    ])
        ->and($inspected['ok'])->toBeTrue()
        ->and($inspected['backup'])->toHaveKeys(['format', 'schema', 'key_fingerprint', 'tables', 'summary', 'source'])
        ->and($inspected['backup']['has_checkout'])->toBeFalse()
        ->and($exitCode)->toBe(0)
        ->and($restored['ok'])->toBeTrue()
        ->and($restored['safety_backup'])->toBeNull()
        ->and($restored['backup']['format'])->toBe(2);
});

test('a portable restore on SQLite brings back the data and keeps counters past restored ids', function () {
    Contact::factory()->count(2)->create();
    $backup = $this->backups->create(portable: true);
    $highest = Contact::withTrashed()->max('id');

    Contact::factory()->count(5)->create();
    File::put("{$this->root}/.env", "APP_KEY=base64:new-server\n");

    $result = $this->backups->restore($backup);

    expect(Contact::count())->toBe(2)
        ->and(File::get("{$this->root}/.env"))->toContain('APP_KEY=base64:original')
        ->and($this->backups->inspect($result['safety_backup'])['summary']['contacts'])->toBe(7)
        ->and(Contact::factory()->create()->id)->toBe($highest + 1);
});

test('a backup from before checklist records restores and moves its safety checklist', function () {
    $config = EventConfiguration::factory()->create();
    $backup = $this->backups->create(portable: true);
    $manifest = json_decode(portableZip($backup)['backup.json'], true);

    // The last migration before the checklist records move, so the restore
    // loads the old safety checklist tables and then migrates them forward.
    $schema = '2026_11_23_000001_create_event_interests_table';
    $item = ['id' => 1, 'event_configuration_id' => $config->id, 'checklist_type' => 'safety_officer', 'label' => 'Fire extinguisher on site', 'help_text' => null, 'is_required' => true, 'is_default' => true, 'sort_order' => 1, 'created_at' => '2026-06-01 12:00:00', 'updated_at' => '2026-06-01 12:00:00', 'deleted_at' => null];
    $entry = ['id' => 1, 'safety_checklist_item_id' => 1, 'is_completed' => true, 'completed_by_user_id' => null, 'completed_at' => '2026-06-27 18:30:00', 'notes' => null, 'created_at' => '2026-06-27 18:30:00', 'updated_at' => '2026-06-27 18:30:00'];

    // Tables created after that schema can't be in a backup made at it.
    $newer = ['activity_log_notes', 'saved_locations'];
    $manifest['tables'] = array_diff_key($manifest['tables'], array_flip($newer));

    rewriteBackup($backup, ['backup.json' => json_encode([...$manifest, 'schema' => $schema])]);
    rewriteBackup($backup, array_fill_keys(array_map(fn (string $table) => "data/{$table}.jsonl", $newer), null));
    // Nor can columns added after it.
    $newerColumns = [
        'events' => ['linked_event_id'],
        'event_configurations' => ['saved_location_id'],
        'shifts' => ['reports_to_shift_role_id'],
        'shift_roles' => ['ics_position'],
    ];
    $entries = portableZip($backup);
    $olderData = [];

    foreach ($newerColumns as $table => $columns) {
        $data = $entries["data/{$table}.jsonl"] ?? '';
        $olderData["data/{$table}.jsonl"] = collect(explode("\n", trim($data)))
            ->filter()
            ->map(fn (string $line) => json_encode(array_diff_key(json_decode($line, true), array_flip($columns)))."\n")
            ->implode('');
    }

    rewriteBackup($backup, [
        ...$olderData,
        'data/safety_checklist_items.jsonl' => json_encode($item)."\n",
        'data/safety_checklist_entries.jsonl' => json_encode($entry)."\n",
    ], rehash: true);

    $this->backups->restore($backup);

    $checklist = Checklist::query()->where('event_configuration_id', $config->id)->sole();

    expect($checklist->bonus_code)->toBe('safety_officer')
        ->and($checklist->items()->pluck('label')->all())->toBe(['Fire extinguisher on site'])
        ->and(Schema::hasTable('safety_checklist_items'))->toBeFalse();
});

test('restore options skip the settings and the safety backup', function () {
    $backup = $this->backups->create(portable: true);
    File::put("{$this->root}/.env", "APP_KEY=base64:hosted\n");

    $result = $this->backups->restore($backup, applySettings: false, safetyBackup: false);

    expect($result['safety_backup'])->toBeNull()
        ->and(File::get("{$this->root}/.env"))->toBe("APP_KEY=base64:hosted\n")
        ->and(File::files(config('backup.path')))->toHaveCount(1);
});

test('--same-key refuses a backup from a server with another key, before changing anything', function () {
    Config::set('app.key', 'base64:this-server');
    $backup = $this->backups->create(portable: true);
    Contact::factory()->create();

    expect(fn () => $this->backups->restore($backup, sameKey: true))
        ->toThrow(fn (SiteBackupException $e) => expect($e->reason)->toBe(SiteBackupError::DifferentKey));

    expect(Contact::count())->toBe(1)
        ->and(File::files(config('backup.path')))->toHaveCount(1);

    Config::set('app.key', 'base64:original');

    expect($this->backups->restore($backup, sameKey: true, safetyBackup: false)['manifest']['format'])->toBe(2);
});

test('a data file that does not match its checksum is refused as damaged, changing nothing', function (bool $keepRowCount) {
    Contact::factory()->count(2)->create();
    $backup = $this->backups->create(portable: true);
    $data = portableZip($backup)['data/contacts.jsonl'];
    rewriteBackup($backup, ['data/contacts.jsonl' => $keepRowCount ? str_replace('"id":1', '"id":9', $data) : $data."{}\n"]);
    Contact::factory()->create();

    expect(fn () => $this->backups->restore($backup))
        ->toThrow(fn (SiteBackupException $e) => expect($e->reason)->toBe(SiteBackupError::Damaged)
            ->and($e->getMessage())->toContain('Nothing was restored or changed'));

    expect(Contact::count())->toBe(3)
        ->and(File::files(config('backup.path')))->toHaveCount(1);
})->with(['changed row' => [true], 'extra row' => [false]]);

test('data that does not load is refused as damaged and SQLite servers are left unchanged', function () {
    Contact::factory()->count(2)->create();
    $backup = $this->backups->create(portable: true);
    rewriteBackup($backup, ['data/contacts.jsonl' => "{\"id\":1,\"no_such_column\":\"x\"}\n"], rehash: true);

    expect(fn () => $this->backups->restore($backup))
        ->toThrow(fn (SiteBackupException $e) => expect($e->reason)->toBe(SiteBackupError::Damaged)
            ->and($e->getMessage())->toContain('no_such_column')
            ->and($e->getMessage())->toContain('Nothing on this server was changed'));

    expect(Contact::count())->toBe(2)
        ->and(File::files(config('backup.path')))->toHaveCount(1);
});

test('a backup with a data file it does not list, or missing one it does, is not a backup', function (string $change) {
    $backup = $this->backups->create(portable: true);

    rewriteBackup($backup, $change === 'extra' ? ['data/unlisted.jsonl' => ''] : ['data/contacts.jsonl' => null]);

    expect(fn () => $this->backups->inspect($backup))
        ->toThrow(fn (SiteBackupException $e) => expect($e->reason)->toBe(SiteBackupError::NotABackup));
})->with(['extra', 'missing']);

test('a backup with a schema this install does not have is refused as newer', function () {
    $backup = $this->backups->create(portable: true);
    $manifest = json_decode(portableZip($backup)['backup.json'], true);
    rewriteBackup($backup, ['backup.json' => json_encode([...$manifest, 'schema' => '2099_01_01_000000_from_the_future'])]);

    $this->artisan('backup:restore', ['file' => $backup, '--inspect' => true, '--json' => true])
        ->expectsOutputToContain('"code":"newer_version"')
        ->assertFailed();
});

test('a newer format is refused as newer', function () {
    $backup = $this->backups->create(portable: true);
    $manifest = json_decode(portableZip($backup)['backup.json'], true);
    rewriteBackup($backup, ['backup.json' => json_encode([...$manifest, 'format' => 3])]);

    expect(fn () => $this->backups->inspect($backup))
        ->toThrow(fn (SiteBackupException $e) => expect($e->reason)->toBe(SiteBackupError::NewerVersion));
});

test('a restore that fails partway on another engine says so and names the safety backup', function () {
    $backup = $this->backups->create(portable: true);
    $copier = new class extends SqliteDatabaseCopier
    {
        public function restoreFrom(Connection $connection, string $source): void
        {
            throw new RuntimeException('disk full');
        }
    };
    $backups = new SiteBackupService($copier, new SiteBackupSettings, null, $this->files);

    expect(fn () => $backups->restore($backup))
        ->toThrow(fn (SiteBackupException $e) => expect($e->reason)->toBe(SiteBackupError::FailedPartly)
            ->and($e->getMessage())->toContain('backup before restore')
            ->and($e->getMessage())->toContain('disk full'));
});

test('a check-out file keeps its checkout.json, and a check-in file carries it back unchanged', function () {
    $checkout = checkoutJson();
    $before = $this->backups->create(portable: true);
    $backup = $this->backups->create(portable: true);
    rewriteBackup($backup, ['checkout.json' => $checkout]);

    expect($this->backups->inspect($backup)['has_checkout'])->toBeTrue();

    $this->backups->restore($backup, safetyBackup: false);

    expect(File::get("{$this->files}/private/checkout.json"))->toBe($checkout);

    $checkIn = $this->backups->create(path: "{$this->root}/check-in.zip", forCheckIn: true);
    $entries = portableZip($checkIn);

    expect($entries['checkout.json'])->toBe($checkout)
        ->and(json_decode($entries['backup.json'], true)['format'])->toBe(2)
        ->and($entries)->not->toHaveKey('files/private/checkout.json');

    // Every backup made meanwhile carries it too, in format 2, so the
    // ordinary Back Up tool makes a file hosting can take back.
    $automatic = $this->backups->create(BackupKind::Automatic);
    $automaticEntries = portableZip($automatic);
    expect($automaticEntries['checkout.json'])->toBe($checkout)
        ->and(json_decode($automaticEntries['backup.json'], true)['format'])->toBe(2)
        ->and($automaticEntries)->not->toHaveKey('files/private/checkout.json');

    Artisan::call('backup:create', ['--json' => true]);
    expect(json_decode(trim(Artisan::output()), true))->toMatchArray(['ok' => true, 'format' => 2, 'has_checkout' => true]);

    // Restoring a backup from before the check-out unlinks the server.
    $this->backups->restore($before, safetyBackup: false);

    expect(File::exists("{$this->files}/private/checkout.json"))->toBeFalse();
});

test('a check-in file needs a kept checkout.json', function () {
    Artisan::call('backup:create', ['--portable' => true, '--for-check-in' => true, '--json' => true]);

    expect(json_decode(trim(Artisan::output()), true))->toMatchArray(['ok' => false, 'code' => 'no_checkout']);
});

test('a damaged checkout.json is refused before anything changes', function () {
    $backup = $this->backups->create(portable: true);
    rewriteBackup($backup, ['checkout.json' => '{"club": "narl"}']);

    expect(fn () => $this->backups->restore($backup))
        ->toThrow(fn (SiteBackupException $e) => expect($e->reason)->toBe(SiteBackupError::NotABackup));

    expect(File::files(config('backup.path')))->toHaveCount(1);
});

test('restoring a format 1 backup still works, and restoring onto a database in memory converts it', function () {
    Contact::factory()->count(2)->create();
    $backup = $this->backups->create();

    expect($this->backups->inspect($backup)['format'])->toBe(1);

    Config::set('database.default', 'sqlite');
    $memory = new SiteBackupService(new SqliteDatabaseCopier, new SiteBackupSettings, 'portable_memory', $this->files);
    Config::set('database.connections.portable_memory', [...config('database.connections.sqlite'), 'database' => ':memory:']);

    $result = $memory->restore($backup, applySettings: false, safetyBackup: false);

    expect(DB::connection('portable_memory')->table('contacts')->count())->toBe(2)
        ->and($result['manifest']['format'])->toBe(1);

    DB::purge('portable_memory');
    Config::set('database.default', 'portable_live');
});

test('automatic portable backups are pruned like other automatic backups', function () {
    Config::set('backup.keep_automatic', 1);

    $this->backups->create(BackupKind::Automatic, portable: true);
    $this->travel(1)->hours();
    $latest = $this->backups->create(BackupKind::Automatic, portable: true);

    expect(collect(File::files(config('backup.path')))->map->getFilename()->all())->toBe([basename($latest)])
        ->and(portableZip($latest))->not->toHaveKey('files/public/logo.png');
});

test('a portable backup can be written to a stream with nothing staged on disk', function () {
    Contact::factory()->count(2)->create();
    $stream = fopen('php://memory', 'w+b');

    $result = $this->backups->createToStream($stream, withMailSettings: false);

    rewind($stream);
    $zipPath = "{$this->root}/streamed.zip";
    File::put($zipPath, stream_get_contents($stream));

    expect($result['bytes'])->toBe(filesize($zipPath))
        ->and($result['manifest']['format'])->toBe(2)
        ->and($this->backups->inspect($zipPath)['summary']['contacts'])->toBe(2)
        ->and(portableZip($zipPath)['settings.env'])->toBe("APP_KEY=base64:original\n")
        ->and(File::isDirectory(config('backup.path')) ? File::files(config('backup.path')) : [])->toBe([])
        ->and(glob(storage_path('framework/backup-*')))->toBe([]);

    Contact::factory()->create();
    $this->backups->restore($zipPath, safetyBackup: false);

    expect(Contact::count())->toBe(2);
});

test('backup:create --stdout sends only the ZIP to stdout and the JSON to stderr', function () {
    Contact::factory()->count(2)->create();
    DB::purge('portable_live');

    $process = Process::fromShellCommandline(
        'php artisan backup:create --stdout --no-mail-settings --json',
        base_path(),
        ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->database, 'DEMO_MODE' => 'false', 'BACKUP_PATH' => config('backup.path'), 'APP_ENV' => 'local'],
    );
    $process->setTimeout(120)->run();

    // The child process reports the real version, not this test's.
    Config::set('app.version', 'dev');
    $zipPath = "{$this->root}/from-stdout.zip";
    File::put($zipPath, $process->getOutput());
    $lines = explode("\n", trim($process->getErrorOutput()));
    $result = json_decode((string) end($lines), true);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($result)->toMatchArray(['ok' => true, 'path' => null, 'bytes' => strlen($process->getOutput()), 'format' => 2, 'includes_files' => true])
        ->and($this->backups->inspect($zipPath)['summary']['contacts'])->toBe(2);
});

test('backup:create --stdout reports failures on stderr', function () {
    $process = Process::fromShellCommandline(
        'php artisan backup:create --stdout --for-check-in --json',
        base_path(),
        ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->database, 'DEMO_MODE' => 'false', 'APP_ENV' => 'local'],
    );
    $process->setTimeout(120)->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toBe('')
        ->and(json_decode(trim($process->getErrorOutput()), true))->toMatchArray(['ok' => false, 'code' => 'no_checkout']);
});
