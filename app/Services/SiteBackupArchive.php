<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Enums\BackupKind;
use App\Enums\SiteBackupError;
use App\Exceptions\SiteBackupException;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Reading backup files: checking a manifest, unpacking only the entries a
 * backup may hold, and checking data files against their checksums.
 */
class SiteBackupArchive
{
    public function __construct(
        private readonly PortableBackupLoader $loader,
        private readonly SiteBackupFiles $files,
    ) {}

    /**
     * @throws SiteBackupException
     */
    public function open(string $path): ZipArchive
    {
        if (! File::isFile($path)) {
            throw new SiteBackupException("The backup file could not be found at {$path}.", SiteBackupError::NotABackup);
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new SiteBackupException('This file is not a Field Day Commander backup, or it is damaged.', SiteBackupError::NotABackup);
        }

        return $zip;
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
        $zip = $this->open($path);

        try {
            $manifest = json_decode((string) $zip->getFromName(SiteBackupService::MANIFEST_ENTRY), true);

            if (! is_array($manifest) || ! isset($manifest['format'], $manifest['version']) || ! is_int($manifest['format']) || ! is_string($manifest['version'])) {
                throw new SiteBackupException('This file is not a Field Day Commander backup.', SiteBackupError::NotABackup);
            }

            if ($manifest['format'] > SiteBackupService::FORMAT || $this->isNewerVersion($manifest['version'])) {
                throw new SiteBackupException("This backup was made by Field Day Commander {$manifest['version']}. Update Field Day Commander to that version or later, then try again.", SiteBackupError::NewerVersion);
            }

            $hasCheckout = $zip->locateName(SiteBackupService::CHECKOUT_ENTRY) !== false;

            return $manifest['format'] === SiteBackupService::SQLITE_FORMAT
                ? $this->inspectSqliteManifest($zip, $manifest, $hasCheckout)
                : $this->inspectPortableManifest($zip, $manifest, $hasCheckout);
        } finally {
            $zip->close();
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     *
     * @throws SiteBackupException
     */
    private function inspectSqliteManifest(ZipArchive $zip, array $manifest, bool $hasCheckout): array
    {
        if ($zip->locateName(SiteBackupService::DATABASE_ENTRY) === false) {
            throw new SiteBackupException('This file is not a Field Day Commander backup.', SiteBackupError::NotABackup);
        }

        return [
            'format' => SiteBackupService::SQLITE_FORMAT,
            'version' => $manifest['version'],
            'schema' => is_string($manifest['schema'] ?? null) ? $manifest['schema'] : null,
            'created_at' => (string) ($manifest['created_at'] ?? ''),
            'kind' => (string) ($manifest['kind'] ?? BackupKind::Manual->value),
            'includes_files' => (bool) ($manifest['includes_files'] ?? false),
            'source' => ['driver' => 'sqlite'],
            'key_fingerprint' => is_string($manifest['key_fingerprint'] ?? null) ? $manifest['key_fingerprint'] : null,
            'summary' => [
                'event' => $manifest['summary']['event'] ?? null,
                'contacts' => (int) ($manifest['summary']['contacts'] ?? 0),
            ],
            'has_checkout' => $hasCheckout,
        ];
    }

    /**
     * Check a format 2 manifest: its schema is one this install has, and its
     * table list matches the data files exactly.
     *
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     *
     * @throws SiteBackupException
     */
    private function inspectPortableManifest(ZipArchive $zip, array $manifest, bool $hasCheckout): array
    {
        $notABackup = new SiteBackupException('This file is not a Field Day Commander backup, or parts of it are missing.', SiteBackupError::NotABackup);

        if (! is_string($manifest['schema'] ?? null) || ! is_array($manifest['tables'] ?? null) || ! is_array($manifest['summary'] ?? null) || ! is_bool($manifest['includes_files'] ?? null)) {
            throw $notABackup;
        }

        foreach ($manifest['tables'] as $table => $entry) {
            if (! is_string($table) || ! PortableBackupFormat::isValidTableName($table)
                || ! is_array($entry) || ! is_int($entry['rows'] ?? null) || ! is_string($entry['sha256'] ?? null)
                || $zip->locateName(PortableBackupFormat::dataEntry($table)) === false) {
                throw $notABackup;
            }
        }

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);

            if (str_starts_with($name, PortableBackupFormat::DATA_PREFIX) && ! str_ends_with($name, '/')
                && ! array_key_exists(substr($name, strlen(PortableBackupFormat::DATA_PREFIX), -strlen(PortableBackupFormat::DATA_EXTENSION)), $manifest['tables'])) {
                throw $notABackup;
            }
        }

        if (! in_array($manifest['schema'], $this->loader->migrationNames(), true)) {
            throw new SiteBackupException("This backup was made by Field Day Commander {$manifest['version']}, which has database changes this version doesn't. Update Field Day Commander to that version or later, then try again.", SiteBackupError::NewerVersion);
        }

        return [...$manifest, 'has_checkout' => $hasCheckout];
    }

    /**
     * Whether a backup's version is newer than this install. Development
     * builds can restore anything.
     */
    private function isNewerVersion(string $backupVersion): bool
    {
        $current = (string) config('app.version');

        if (str_contains($current, 'dev') || str_contains($backupVersion, 'dev')) {
            return false;
        }

        return version_compare($backupVersion, $current, '>');
    }

    /**
     * Unpack only the entries a backup should contain, refusing any path
     * that could land outside the work folder.
     *
     * @param  array<string, mixed>  $manifest
     *
     * @throws SiteBackupException
     */
    public function extract(string $path, string $work, array $manifest): void
    {
        $zip = $this->open($path);
        $entries = [];

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);

                if (str_ends_with($name, '/')) {
                    continue;
                }

                if (! $this->isAllowedEntry($name, $manifest)) {
                    throw new SiteBackupException('This backup contains unexpected files. Nothing was restored or changed.', SiteBackupError::NotABackup);
                }

                $entries[] = $name;
            }

            if (! $zip->extractTo($work, $entries)) {
                throw new SiteBackupException('The backup could not be unpacked. Check the free disk space.', SiteBackupError::FailedUnchanged);
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function isAllowedEntry(string $name, array $manifest): bool
    {
        if (in_array($name, [SiteBackupService::MANIFEST_ENTRY, SiteBackupService::SETTINGS_ENTRY, SiteBackupService::CHECKOUT_ENTRY], true)) {
            return true;
        }

        if ($manifest['format'] === SiteBackupService::SQLITE_FORMAT) {
            if ($name === SiteBackupService::DATABASE_ENTRY) {
                return true;
            }
        } elseif (str_starts_with($name, PortableBackupFormat::DATA_PREFIX)) {
            $table = substr($name, strlen(PortableBackupFormat::DATA_PREFIX), -strlen(PortableBackupFormat::DATA_EXTENSION));

            return $name === PortableBackupFormat::dataEntry($table) && array_key_exists($table, $manifest['tables']);
        }

        return $this->files->isAllowedPath($name);
    }

    /**
     * Every data file's checksum and row count must match the manifest.
     *
     * @param  array<string, array{rows: int, sha256: string}>  $tables
     *
     * @throws SiteBackupException
     */
    public function verifyDataFiles(string $work, array $tables): void
    {
        foreach ($tables as $table => $expected) {
            $file = $work.'/'.PortableBackupFormat::dataEntry($table);
            $handle = @fopen($file, 'rb');

            if ($handle === false) {
                throw new SiteBackupException("The data for {$table} is missing from this backup. Nothing was restored or changed.", SiteBackupError::Damaged);
            }

            $hash = hash_init('sha256');
            $rows = 0;

            while (($line = fgets($handle)) !== false) {
                hash_update($hash, $line);
                $rows++;
            }

            fclose($handle);

            if (! hash_equals(strtolower($expected['sha256']), hash_final($hash)) || $rows !== $expected['rows']) {
                throw new SiteBackupException("The data for {$table} in this backup is damaged. Nothing was restored or changed.", SiteBackupError::Damaged);
            }
        }
    }
}
