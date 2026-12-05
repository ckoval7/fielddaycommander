<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Enums\BackupKind;
use App\Enums\SiteBackupError;
use App\Exceptions\SiteBackupException;
use App\Support\ZipStreamWriter;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SplFileInfo;
use Throwable;

/**
 * Whole-site backups: one zip file holding the database, uploaded photos and
 * files, and the settings a new server needs to read the data (APP_KEY,
 * which two-factor secrets are encrypted with, and mail settings). The same
 * settings restore.sh carries over with --new-server.
 *
 * Two formats:
 *
 * - Format 1 holds a copy of the SQLite database file. It's fast and exact,
 *   and only SQLite installs (the Windows server) make it.
 * - Format 2, "portable", holds every table as JSON Lines (see
 *   PortableBackupFormat), so it moves between database engines: from a
 *   Docker MySQL install to the Windows server, or between hosting and a
 *   club's own server. Installs on other engines always make format 2.
 *
 * Both restore on any engine.
 */
class SiteBackupService
{
    /**
     * The newest layout this version can read. Bumped when the layout inside
     * the zip changes.
     */
    public const int FORMAT = PortableBackupFormat::FORMAT;

    public const int SQLITE_FORMAT = 1;

    public const string MANIFEST_ENTRY = 'backup.json';

    public const string DATABASE_ENTRY = 'database.sqlite';

    public const string SETTINGS_ENTRY = 'settings.env';

    public const string CHECKOUT_ENTRY = 'checkout.json';

    public const string FILES_PREFIX = 'files/';

    /**
     * Where a restored check-out file's checkout.json is kept, under the
     * files folder. Never backed up as a file or replaced by a restore of
     * files; restores manage it themselves.
     */
    public const string KEPT_CHECKOUT = 'private/checkout.json';

    private readonly PortableBackupWriter $writer;

    private readonly SiteBackupDatabase $database;

    private readonly SiteBackupFiles $files;

    private readonly SiteBackupArchive $archive;

    private readonly SiteRestorer $restorer;

    /**
     * @param  string|null  $connectionName  The database connection to back up; null for the default
     * @param  string|null  $filesRoot  The folder holding private/ and public/; null for storage/app
     */
    public function __construct(
        private readonly SqliteDatabaseCopier $copier,
        private readonly SiteBackupSettings $settings,
        ?string $connectionName = null,
        ?string $filesRoot = null,
        ?PortableBackupWriter $writer = null,
        ?PortableBackupLoader $loader = null,
    ) {
        $this->writer = $writer ?? new PortableBackupWriter;
        $loader ??= new PortableBackupLoader(app('migrator'));
        $this->database = new SiteBackupDatabase($copier, $connectionName);
        $this->files = new SiteBackupFiles($filesRoot ?? storage_path('app'));
        $this->archive = new SiteBackupArchive($loader, $this->files);
        $this->restorer = new SiteRestorer(
            $this->database,
            $this->archive,
            $this->files,
            $copier,
            $settings,
            $loader,
            $this->writer,
            fn (): string => $this->create(BackupKind::BeforeRestore),
        );
    }

    /**
     * Whether this install's own backups are format 1 (a copy of the SQLite
     * file). Other engines, and in-memory SQLite, always make format 2.
     */
    public function makesSqliteCopies(): bool
    {
        return $this->database->isSqliteFile($this->database->connection());
    }

    /**
     * Make a backup and return its full path.
     *
     * @param  bool  $portable  Make format 2 even on SQLite
     * @param  string|null  $path  Write to exactly this file, which must not exist, instead of the backups folder
     * @param  bool  $withFiles  False to leave out uploaded files, whatever the kind
     * @param  bool  $withMailSettings  False to leave MAIL_* out of settings.env
     * @param  bool  $forCheckIn  Fail with NoCheckout unless the file can carry a kept checkout.json
     *
     * @throws SiteBackupException
     */
    public function create(
        BackupKind $kind = BackupKind::Manual,
        bool $portable = false,
        ?string $path = null,
        bool $withFiles = true,
        bool $withMailSettings = true,
        bool $forCheckIn = false,
    ): string {
        $checkout = $this->checkoutFor($forCheckIn);
        $inBackupsFolder = $path === null;
        $portable = $portable || $checkout !== null;

        if ($path !== null) {
            if (File::exists($path)) {
                throw new SiteBackupException("A file already exists at {$path}.");
            }

            File::ensureDirectoryExists(dirname($path));
            $directory = dirname($path);
        } else {
            $directory = $this->directory();
            $path = $this->uniquePath($directory, $kind, now());
        }

        $partial = "{$path}.part";
        $handle = null;

        try {
            $handle = fopen($partial, 'wb');

            if ($handle === false) {
                throw new SiteBackupException("The backup file could not be created in {$directory}.");
            }

            $manifest = $this->writeBackup(new ZipStreamWriter($handle), $kind, $portable, $withFiles, $withMailSettings, $checkout)['manifest'];

            if (! fclose($handle)) {
                throw new SiteBackupException("The backup could not be saved. Check the free disk space for {$directory}.");
            }

            $handle = null;
            File::move($partial, $path);
        } catch (Throwable $e) {
            Log::error('Site backup failed', ['path' => $path, 'error' => $e->getMessage()]);

            throw $e instanceof SiteBackupException ? $e : new SiteBackupException('The backup could not be saved: '.$e->getMessage(), previous: $e);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }

            File::delete($partial);
        }

        Log::info('Site backup created', ['path' => $path, 'kind' => $kind->value, 'format' => $manifest['format']]);

        if ($kind === BackupKind::Automatic && $inBackupsFolder) {
            $this->pruneAutomatic();
        }

        return $path;
    }

    /**
     * Make a portable backup and write it to a stream as it's made, such as
     * stdout, so the server needs no disk space for it. If this fails partway
     * the stream holds an unfinished ZIP, which no tool will open.
     *
     * @param  resource  $stream
     * @return array{bytes: int, manifest: array<string, mixed>}
     *
     * @throws SiteBackupException
     */
    public function createToStream(
        $stream,
        BackupKind $kind = BackupKind::Manual,
        bool $withFiles = true,
        bool $withMailSettings = true,
        bool $forCheckIn = false,
    ): array {
        $checkout = $this->checkoutFor($forCheckIn);

        try {
            $result = $this->writeBackup(new ZipStreamWriter($stream), $kind, true, $withFiles, $withMailSettings, $checkout);
        } catch (Throwable $e) {
            Log::error('Site backup to a stream failed', ['error' => $e->getMessage()]);

            throw $e instanceof SiteBackupException ? $e : new SiteBackupException('The backup could not be sent: '.$e->getMessage(), previous: $e);
        }

        Log::info('Site backup streamed', ['bytes' => $result['bytes'], 'kind' => $kind->value]);

        return $result;
    }

    /**
     * Read and check a backup's manifest without changing anything. Format 1
     * gives the fields below; format 2 gives its whole manifest. Both add
     * has_checkout.
     *
     * @return array{format: int, version: string, created_at: string, kind: string, includes_files: bool, summary: array{event: string|null, contacts: int}, has_checkout: bool}&array<string, mixed>
     *
     * @throws SiteBackupException If the file isn't a backup this version can restore
     */
    public function inspect(string $path): array
    {
        return $this->archive->inspect($path);
    }

    /**
     * Replace this server's data with a backup. A backup of the current data
     * is made first, so a restore can be undone by restoring that one.
     * Run it with the web server, queue worker, scheduler and Reverb stopped.
     *
     * @param  bool  $sameKey  Refuse a backup whose APP_KEY isn't this server's
     * @param  bool  $applySettings  False to leave this server's .env alone
     * @param  bool  $safetyBackup  False when the caller made its own backup first
     * @return array{manifest: array<string, mixed>, safety_backup: string|null}
     *
     * @throws SiteBackupException
     */
    public function restore(string $path, bool $sameKey = false, bool $applySettings = true, bool $safetyBackup = true): array
    {
        return $this->restorer->restore($path, $sameKey, $applySettings, $safetyBackup);
    }

    /**
     * The checkout.json kept from the hosting check-out file this server was
     * restored from, exactly as it came, or null if there isn't one.
     */
    public function keptCheckout(): ?string
    {
        return $this->files->keptCheckout();
    }

    /**
     * Where backups are written.
     */
    public function directory(): string
    {
        $directory = rtrim((string) config('backup.path'), '/\\');

        File::ensureDirectoryExists($directory);

        return $directory;
    }

    /**
     * Delete the oldest automatic backups beyond the configured number.
     */
    public function pruneAutomatic(): void
    {
        $prefix = 'Field Day Commander '.BackupKind::Automatic->fileLabel().' ';

        collect(File::files($this->directory()))
            ->filter(fn (SplFileInfo $file): bool => str_starts_with($file->getFilename(), $prefix) && $file->getExtension() === 'zip')
            // Names carry a sortable UTC time, which survives copies that reset file times.
            // The copy number is padded so "1405Z (2).zip" sorts after "1405Z.zip".
            ->sortByDesc(fn (SplFileInfo $file): string => preg_replace_callback(
                '/(?: \((\d+)\))?\.zip$/',
                fn (array $match): string => sprintf('#%06d', (int) ($match[1] ?? 1) ?: 1),
                $file->getFilename(),
            ))
            // Never delete the backup that was just made.
            ->slice(max(1, (int) config('backup.keep_automatic')))
            ->each(fn (SplFileInfo $file) => File::delete($file->getPathname()));
    }

    /**
     * The kept checkout.json, which goes into every backup while there is
     * one, so any backup made after restoring a hosting check-out file can
     * be uploaded to bring the club back to hosting. Such a backup is
     * always format 2, which is what hosting loads.
     *
     * @throws SiteBackupException With NoCheckout when a check-in file was asked for and there isn't one
     */
    private function checkoutFor(bool $forCheckIn): ?string
    {
        $checkout = $this->keptCheckout();

        if ($checkout === null && $forCheckIn) {
            throw new SiteBackupException('This server was not set up from a hosting check-out file, so there is nothing to check in.', SiteBackupError::NoCheckout);
        }

        return $checkout;
    }

    /**
     * Write a whole backup into a ZIP, front to back. The manifest goes last,
     * once every table's count and checksum is known.
     *
     * @return array{bytes: int, manifest: array<string, mixed>}
     */
    private function writeBackup(ZipStreamWriter $zip, BackupKind $kind, bool $portable, bool $withFiles, bool $withMailSettings, ?string $checkout): array
    {
        $portable = $portable || ! $this->makesSqliteCopies();
        $includesFiles = $withFiles && $kind->includesFiles();
        $settings = $this->settings->current($withMailSettings);

        $manifest = $portable
            ? $this->addPortableDatabase($zip, $kind, $includesFiles, $settings)
            : $this->addSqliteDatabase($zip, $kind, $includesFiles, $settings);

        $zip->addString(self::SETTINGS_ENTRY, $settings);

        if ($checkout !== null) {
            $zip->addString(self::CHECKOUT_ENTRY, $checkout);
        }

        if ($includesFiles) {
            $this->files->addTo($zip);
        }

        $zip->addString(self::MANIFEST_ENTRY, (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return ['bytes' => $zip->finish(), 'manifest' => $manifest];
    }

    /**
     * @return array<string, mixed> The manifest
     */
    private function addSqliteDatabase(ZipStreamWriter $zip, BackupKind $kind, bool $includesFiles, string $settings): array
    {
        $databaseCopy = storage_path('framework/backup-copy-'.Str::random(12).'.sqlite');

        try {
            $this->copier->copyTo($this->database->connection(), $databaseCopy);
            $zip->addFile(self::DATABASE_ENTRY, $databaseCopy);

            return $this->database->withTemporaryConnection($databaseCopy, fn (Connection $copy): array => $this->manifest($copy, self::SQLITE_FORMAT, $kind, $includesFiles, $settings));
        } finally {
            File::delete($databaseCopy);
        }
    }

    /**
     * Write every table from one consistent snapshot of the database,
     * straight into the ZIP.
     *
     * @return array<string, mixed> The manifest
     */
    private function addPortableDatabase(ZipStreamWriter $zip, BackupKind $kind, bool $includesFiles, string $settings): array
    {
        return $this->database->withSnapshot(function (Connection $snapshot) use ($zip, $kind, $includesFiles, $settings): array {
            $tables = $this->writer->write($snapshot, $zip);

            return [...$this->manifest($snapshot, PortableBackupFormat::FORMAT, $kind, $includesFiles, $settings), 'tables' => $tables];
        });
    }

    /**
     * A file name like "Field Day Commander backup 2026-06-28 1405Z.zip".
     * Times are UTC, like the log.
     */
    private function uniquePath(string $directory, BackupKind $kind, Carbon $time): string
    {
        $base = $directory.DIRECTORY_SEPARATOR."Field Day Commander {$kind->fileLabel()} ".$time->copy()->utc()->format('Y-m-d Hi').'Z';
        $path = "{$base}.zip";

        for ($copy = 2; File::exists($path); $copy++) {
            $path = "{$base} ({$copy}).zip";
        }

        return $path;
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(Connection $connection, int $format, BackupKind $kind, bool $includesFiles, string $settings): array
    {
        $key = $this->settings->keyIn($settings);

        return [
            'format' => $format,
            'app' => 'Field Day Commander',
            'version' => (string) config('app.version'),
            'schema' => $this->database->schemaOf($connection),
            'created_at' => now()->toIso8601String(),
            'kind' => $kind->value,
            'includes_files' => $includesFiles,
            'source' => ['driver' => $this->database->connection()->getDriverName()],
            'key_fingerprint' => $key === null ? null : SiteBackupSettings::keyFingerprint($key),
            'summary' => [
                'event' => $connection->table('events')->whereNull('deleted_at')->orderByDesc('start_time')->value('name'),
                'contacts' => $connection->table('contacts')->whereNull('deleted_at')->count(),
            ],
        ];
    }
}
