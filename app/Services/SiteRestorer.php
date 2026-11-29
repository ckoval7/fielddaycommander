<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Enums\SiteBackupError;
use App\Exceptions\SiteBackupException;
use App\Support\DirectorySink;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Restoring a whole-site backup of either format onto this server's
 * database engine. Used through SiteBackupService::restore().
 */
class SiteRestorer
{
    /**
     * @param  Closure(): string  $makeSafetyBackup  Makes the "backup before restore" and returns its path
     */
    public function __construct(
        private readonly SiteBackupDatabase $database,
        private readonly SiteBackupArchive $archive,
        private readonly SiteBackupFiles $files,
        private readonly SqliteDatabaseCopier $copier,
        private readonly SiteBackupSettings $settings,
        private readonly PortableBackupLoader $loader,
        private readonly PortableBackupWriter $writer,
        private readonly Closure $makeSafetyBackup,
    ) {}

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
        $manifest = $this->archive->inspect($path);
        $work = $this->workDirectory();
        $safetyBackupPath = null;
        $stage = 'checking';

        try {
            $this->archive->extract($path, $work, $manifest);

            $settings = (string) @file_get_contents($work.'/'.SiteBackupService::SETTINGS_ENTRY);
            $checkout = $this->files->readCheckout($work);

            if ($sameKey) {
                $this->ensureSameKey($settings);
            }

            $connection = $this->database->connection();
            $prepared = $this->prepareData($work, $manifest, $connection);

            $stage = 'loading';
            $staging = $this->stageSqliteFile($connection, $work, $prepared);

            $stage = 'safety-backup';

            if ($safetyBackup) {
                $safetyBackupPath = ($this->makeSafetyBackup)();
            }

            $stage = 'replacing';
            $this->replaceDatabase($connection, $work, $prepared, $staging);

            if ($manifest['includes_files']) {
                $this->files->replace($work.'/files');
            }

            if ($applySettings) {
                $this->settings->apply($settings);
            }

            $this->files->keep($checkout);
            $this->clearCache();
        } catch (Throwable $e) {
            throw $this->failure($e, $path, $stage, $safetyBackupPath);
        } finally {
            File::deleteDirectory($work);
        }

        Log::info('Site restored from backup', ['path' => $path, 'safety_backup' => $safetyBackupPath]);

        return ['manifest' => $manifest, 'safety_backup' => $safetyBackupPath];
    }

    /**
     * @throws SiteBackupException
     */
    private function ensureSameKey(string $settings): void
    {
        $key = $this->settings->keyIn($settings);

        if ($key === null || ! hash_equals((string) config('app.key'), $key)) {
            throw new SiteBackupException('This backup does not have a matching APP_KEY. Nothing was restored or changed.', SiteBackupError::DifferentKey);
        }
    }

    /**
     * Check the backup's data before anything changes, and get it into a
     * form that loads on this server's engine.
     *
     * @param  array<string, mixed>  $manifest
     * @return array{kind: 'sqlite-file'}|array{kind: 'portable', schema: string, tables: array<string, array{rows: int, sha256: string}>}
     *
     * @throws SiteBackupException
     */
    private function prepareData(string $work, array $manifest, Connection $connection): array
    {
        if ($manifest['format'] === SiteBackupService::SQLITE_FORMAT) {
            $database = $work.'/'.SiteBackupService::DATABASE_ENTRY;

            if (! $this->copier->isIntact($database)) {
                throw new SiteBackupException('The database in this backup is damaged. Nothing was restored or changed.', SiteBackupError::Damaged);
            }

            if ($this->database->isSqliteFile($connection)) {
                return ['kind' => 'sqlite-file'];
            }

            return $this->convertSqliteCopy($database, $work);
        }

        $this->archive->verifyDataFiles($work, $manifest['tables']);

        return ['kind' => 'portable', 'schema' => $manifest['schema'], 'tables' => $manifest['tables']];
    }

    /**
     * Turn a format 1 database copy into format 2 data files, for restoring
     * it on an engine other than SQLite.
     *
     * @return array{kind: 'portable', schema: string, tables: array<string, array{rows: int, sha256: string}>}
     *
     * @throws SiteBackupException
     */
    private function convertSqliteCopy(string $database, string $work): array
    {
        [$schema, $tables] = $this->database->withTemporaryConnection($database, fn (Connection $copy): array => [
            $this->database->schemaOf($copy),
            $this->writer->write($copy, new DirectorySink($work)),
        ]);

        if ($schema === null) {
            throw new SiteBackupException('The database in this backup is damaged. Nothing was restored or changed.', SiteBackupError::Damaged);
        }

        if (! in_array($schema, $this->loader->migrationNames(), true)) {
            throw new SiteBackupException("This backup has database changes this version of Field Day Commander doesn't. Update Field Day Commander, then try again.", SiteBackupError::NewerVersion);
        }

        return ['kind' => 'portable', 'schema' => $schema, 'tables' => $tables];
    }

    /**
     * Build the restored database in a separate file when this server runs
     * on a SQLite file, so a load that fails changes nothing. Returns the
     * file, or null when the data is loaded in place.
     *
     * @param  array{kind: string, schema?: string, tables?: array<string, array{rows: int, sha256: string}>}  $prepared
     *
     * @throws SiteBackupException
     */
    private function stageSqliteFile(Connection $connection, string $work, array $prepared): ?string
    {
        if ($prepared['kind'] !== 'portable' || ! $this->database->isSqliteFile($connection)) {
            return null;
        }

        $staging = $work.'/staging.sqlite';
        touch($staging);

        $this->database->withTemporaryConnection($staging, function (Connection $stage) use ($work, $prepared): void {
            $this->loader->migrateTo($stage, $prepared['schema']);
            $this->loader->load($stage, $work.'/data', $prepared['tables']);
            $this->migrateForward($stage->getName());
        });

        return $staging;
    }

    /**
     * Put the backup's data in place of this server's.
     *
     * A SQLite file database gets the staged file (or format 1's copy)
     * swapped in with SQLite's backup API. Other engines are emptied,
     * migrated to the backup's schema and loaded in place, so a failure there
     * leaves partial data, which the caller reports.
     *
     * @param  array{kind: string, schema?: string, tables?: array<string, array{rows: int, sha256: string}>}  $prepared
     *
     * @throws SiteBackupException
     */
    private function replaceDatabase(Connection $connection, string $work, array $prepared, ?string $staging): void
    {
        if ($prepared['kind'] === 'sqlite-file') {
            $this->copier->restoreFrom($connection, $work.'/'.SiteBackupService::DATABASE_ENTRY);
            $this->migrateForward($connection->getName());

            return;
        }

        if ($staging !== null) {
            $this->copier->restoreFrom($connection, $staging);

            return;
        }

        $connection->getSchemaBuilder()->dropAllTables();
        $this->loader->migrateTo($connection, $prepared['schema']);
        $this->loader->load($connection, $work.'/data', $prepared['tables']);
        $this->migrateForward($connection->getName());
    }

    private function migrateForward(string $connectionName): void
    {
        $exitCode = Artisan::call('migrate', ['--force' => true, '--database' => $connectionName]);

        if ($exitCode !== 0) {
            throw new SiteBackupException('The restored data could not be updated to this version: '.trim(Artisan::output()));
        }
    }

    /**
     * The cache lives in the database on SQLite installs, so a restore
     * brings back the backup's scheduler locks and listener heartbeats. The
     * data is already restored by now, so a cache that can't be cleared is
     * only logged.
     */
    private function clearCache(): void
    {
        try {
            Artisan::call('cache:clear');
        } catch (Throwable $e) {
            Log::warning('The cache could not be cleared after a restore', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Word a restore failure by how far the restore got, and pick the code
     * the caller acts on.
     *
     * @param  string  $stage  checking, loading, safety-backup or replacing
     */
    private function failure(Throwable $e, string $path, string $stage, ?string $safetyBackup): SiteBackupException
    {
        Log::error('Site restore failed', ['path' => $path, 'stage' => $stage, 'safety_backup' => $safetyBackup, 'error' => $e->getMessage()]);

        $reason = $e instanceof SiteBackupException ? $e->reason : SiteBackupError::Failed;

        // The checks before anything is loaded already say nothing changed.
        if ($e instanceof SiteBackupException && $stage === 'checking' && in_array($reason, [SiteBackupError::NotABackup, SiteBackupError::NewerVersion, SiteBackupError::DifferentKey, SiteBackupError::Damaged], true)) {
            return $e;
        }

        if ($stage !== 'replacing') {
            [$reason, $intro] = $stage === 'loading' && $reason === SiteBackupError::Damaged
                ? [SiteBackupError::Damaged, 'The data in this backup could not be loaded. Nothing on this server was changed.']
                : [SiteBackupError::FailedUnchanged, 'The restore failed. Nothing on this server was changed.'];

            return new SiteBackupException($intro.' Error: '.$e->getMessage(), $reason, $e);
        }

        $intro = $safetyBackup !== null
            ? 'The restore failed. The data may be partly restored. Restore the safety backup "'.basename($safetyBackup).'" to recover your previous data.'
            : 'The restore failed. The data may be partly restored. Restore the backup you made before this restore.';

        return new SiteBackupException($intro.' Error: '.$e->getMessage(), SiteBackupError::FailedPartly, $e);
    }

    private function workDirectory(): string
    {
        $work = storage_path('framework/backup-'.Str::random(12));

        File::ensureDirectoryExists($work);

        return $work;
    }
}
