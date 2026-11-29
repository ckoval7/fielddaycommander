<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Console\Commands;

use App\Enums\SiteBackupError;
use App\Exceptions\SiteBackupException;
use App\Services\SiteBackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Number;
use Throwable;

/**
 * With --json, the last line of output is one JSON object, as the Windows
 * backup tools and the hosting control plane expect:
 * {"ok": true, "backup": {...}} for --inspect,
 * {"ok": true, "backup": {...}, "safety_backup": "<path>"|null} for a restore,
 * or {"ok": false, "code", "error"}.
 */
class BackupRestoreCommand extends Command
{
    protected $signature = 'backup:restore
        {file : The backup ZIP file to restore}
        {--force : Restore without asking for confirmation}
        {--inspect : Check the backup and show its contents without restoring it}
        {--same-key : Require the backup\'s APP_KEY to match this server\'s}
        {--no-settings : Keep this server\'s APP_KEY and mail settings}
        {--no-safety-backup : Skip the safety backup if you\'ve already made your own}
        {--json : Print the result as JSON for the Windows backup tools and hosting}';

    protected $description = 'Restore a Field Day Commander backup. Stop the server first.';

    public function handle(SiteBackupService $backups): int
    {
        try {
            $result = $this->inspectOrRestore($backups, (string) $this->argument('file'));
        } catch (SiteBackupException $e) {
            $result = ['ok' => false, 'code' => $e->reason->value, 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            // The restore itself words its own failures; anything else
            // happened while reading the backup, before a change.
            report($e);
            $result = ['ok' => false, 'code' => SiteBackupError::FailedUnchanged->value, 'error' => 'The restore failed. Nothing on this server was changed. Error: '.$e->getMessage()];
        }

        if ($result === null) {
            return self::FAILURE;
        }

        return $this->report($result, $result['ok'] ? self::SUCCESS : self::FAILURE);
    }

    /**
     * @return array<string, mixed>|null The result, or null when the person said no
     *
     * @throws SiteBackupException
     */
    private function inspectOrRestore(SiteBackupService $backups, string $file): ?array
    {
        $manifest = $backups->inspect($file);

        if ($this->option('inspect')) {
            return ['ok' => true, 'backup' => $manifest];
        }

        if (! $this->option('json')) {
            $this->describe($manifest);
        }

        if (! $this->option('force') && ! $this->confirm('Replace all of this server\'s data with this backup?')) {
            return null;
        }

        $result = $backups->restore(
            $file,
            sameKey: (bool) $this->option('same-key'),
            applySettings: ! $this->option('no-settings'),
            safetyBackup: ! $this->option('no-safety-backup'),
        );

        // A cached config still holds the old APP_KEY and mail settings.
        if (! $this->option('no-settings') && app()->configurationIsCached()) {
            try {
                Artisan::call('config:cache');
            } catch (Throwable $e) {
                report($e);
            }
        }

        return ['ok' => true, 'backup' => $result['manifest'], 'safety_backup' => $result['safety_backup']];
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function describe(array $manifest): void
    {
        $this->line("Created:  {$manifest['created_at']} with Field Day Commander {$manifest['version']}");
        $this->line('Event:    '.($manifest['summary']['event'] ?? 'none'));
        $this->line('Contacts: '.Number::format((int) ($manifest['summary']['contacts'] ?? 0)));
        $this->line('Photos and files: '.($manifest['includes_files'] ? 'included' : 'not included (photos and files on this server will be kept)'));
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function report(array $result, int $exitCode): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } elseif (! $result['ok']) {
            $this->error($result['error']);
        } elseif (isset($result['safety_backup'])) {
            $this->info('Backup restored. To undo this restore, restore this file: '.$result['safety_backup']);
        } elseif (array_key_exists('safety_backup', $result)) {
            $this->info('Backup restored.');
        } else {
            $this->describe($result['backup']);
        }

        return $exitCode;
    }
}
