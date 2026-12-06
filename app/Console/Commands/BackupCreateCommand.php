<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Console\Commands;

use App\Enums\BackupKind;
use App\Enums\SiteBackupError;
use App\Exceptions\SiteBackupException;
use App\Services\SiteBackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * With --json, the last line of output is one JSON object, as the Windows
 * backup tools and the hosting control plane expect:
 * {"ok": true, "path", "bytes", "format", "version", "schema", "includes_files"}
 * or {"ok": false, "code", "error"}.
 *
 * With --stdout, the ZIP itself is written to stdout as it's made, so the
 * server needs no room for it, and everything else (the JSON included, as
 * the last line) goes to stderr. "path" is then null. A failure partway
 * leaves an unfinished ZIP on stdout: trust it only when the exit code is 0.
 */
class BackupCreateCommand extends Command
{
    protected $signature = 'backup:create
        {--automatic : Back up the database and settings without uploaded files, and delete older automatic backups}
        {--portable : Create a portable backup (format 2) for SQLite or MySQL. MySQL always uses this format}
        {--path= : Save to a new file at this path. Skip deleting older backups}
        {--stdout : Stream a portable backup ZIP to standard output. Messages and JSON go to standard error. Use without --path}
        {--without-files : Leave out uploaded photos and files}
        {--no-mail-settings : Leave the mail settings out of the backup}
        {--for-check-in : Fail unless the backup carries check-out details for hosting (every backup does after restoring a check-out file)}
        {--json : Print the result as JSON for the Windows backup tools and hosting}';

    protected $description = 'Back up the Field Day Commander database, uploaded photos and files, and settings to a ZIP file';

    public function handle(SiteBackupService $backups): int
    {
        $kind = $this->option('automatic') ? BackupKind::Automatic : BackupKind::Manual;
        $path = is_string($this->option('path')) && $this->option('path') !== '' ? $this->option('path') : null;

        [$result, $exitCode] = $this->option('stdout')
            ? $this->streamToStdout($backups, $kind, $path !== null)
            : $this->saveToFile($backups, $kind, $path);

        return $this->report($result, $exitCode);
    }

    /**
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function saveToFile(SiteBackupService $backups, BackupKind $kind, ?string $path): array
    {
        try {
            $path = $backups->create(
                $kind,
                portable: (bool) $this->option('portable'),
                path: $path,
                withFiles: ! $this->option('without-files'),
                withMailSettings: ! $this->option('no-mail-settings'),
                forCheckIn: (bool) $this->option('for-check-in'),
            );

            $manifest = $backups->inspect($path);
        } catch (SiteBackupException $e) {
            return [['ok' => false, 'code' => $e->reason->value, 'error' => $e->getMessage()], self::FAILURE];
        } catch (Throwable $e) {
            report($e);

            return [['ok' => false, 'code' => SiteBackupError::Failed->value, 'error' => 'The backup could not be saved: '.$e->getMessage()], self::FAILURE];
        }

        return [[
            'ok' => true,
            'path' => $path,
            'bytes' => File::size($path),
            'format' => $manifest['format'],
            'version' => $manifest['version'],
            'schema' => $manifest['schema'] ?? null,
            'includes_files' => $manifest['includes_files'],
            'has_checkout' => $manifest['has_checkout'],
        ], self::SUCCESS];
    }

    /**
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function streamToStdout(SiteBackupService $backups, BackupKind $kind, bool $hasPath): array
    {
        // Nothing but the ZIP may reach stdout, PHP's own notices included.
        ini_set('display_errors', 'stderr');

        try {
            if ($hasPath) {
                throw new SiteBackupException('Use --stdout or --path, not both.');
            }

            $stdout = fopen('php://stdout', 'wb');

            if ($stdout === false) {
                throw new SiteBackupException('Standard output could not be opened.');
            }

            $result = $backups->createToStream(
                $stdout,
                $kind,
                withFiles: ! $this->option('without-files'),
                withMailSettings: ! $this->option('no-mail-settings'),
                forCheckIn: (bool) $this->option('for-check-in'),
            );

            fflush($stdout);
        } catch (SiteBackupException $e) {
            return [['ok' => false, 'code' => $e->reason->value, 'error' => $e->getMessage()], self::FAILURE];
        } catch (Throwable $e) {
            report($e);

            return [['ok' => false, 'code' => SiteBackupError::Failed->value, 'error' => 'The backup could not be sent: '.$e->getMessage()], self::FAILURE];
        }

        return [[
            'ok' => true,
            'path' => null,
            'bytes' => $result['bytes'],
            'format' => $result['manifest']['format'],
            'version' => $result['manifest']['version'],
            'schema' => $result['manifest']['schema'],
            'includes_files' => $result['manifest']['includes_files'],
            'has_checkout' => $backups->keptCheckout() !== null,
        ], self::SUCCESS];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function report(array $result, int $exitCode): int
    {
        if ($this->option('stdout')) {
            $message = $result['ok'] ? "Backup sent ({$result['bytes']} bytes)" : $result['error'];
            $this->writeToStderr($this->option('json') ? (string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $message);

            return $exitCode;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } elseif ($result['ok']) {
            $this->info("Backup saved to {$result['path']}");
        } else {
            $this->error($result['error']);
        }

        return $exitCode;
    }

    private function writeToStderr(string $line): void
    {
        $output = $this->output->getOutput();

        if ($output instanceof ConsoleOutputInterface) {
            $output->getErrorOutput()->writeln($line, OutputInterface::OUTPUT_RAW);

            return;
        }

        fwrite(STDERR, $line.PHP_EOL);
    }
}
