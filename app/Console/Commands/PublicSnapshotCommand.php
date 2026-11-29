<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Console\Commands;

use App\Enums\SiteBackupError;
use App\Exceptions\PublicSnapshotException;
use App\Services\PublicSnapshotService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * With --json, the last line of output is one JSON object:
 * {"ok": true, "path", "bytes"} or {"ok": false, "code": "failed", "error"}.
 */
class PublicSnapshotCommand extends Command
{
    protected $signature = 'public:snapshot
        {--path= : The HTML file to write}
        {--json : Print the result as JSON for hosting}';

    protected $description = 'Save the public page\'s branding and event details as one self-contained HTML file';

    public function handle(PublicSnapshotService $snapshots): int
    {
        $path = (string) $this->option('path');

        try {
            if ($path === '') {
                throw new PublicSnapshotException('Give the file to write with --path.');
            }

            $html = $snapshots->render();

            if (strlen($html) > PublicSnapshotService::MAX_BYTES) {
                throw new PublicSnapshotException('The page came out larger than 2 MB.');
            }

            File::ensureDirectoryExists(dirname($path));

            if (File::put("{$path}.part", $html) === false || ! File::move("{$path}.part", $path)) {
                throw new PublicSnapshotException("The page could not be saved to {$path}.");
            }
        } catch (Throwable $e) {
            File::delete("{$path}.part");

            return $this->report(['ok' => false, 'code' => SiteBackupError::Failed->value, 'error' => 'The public page could not be saved: '.$e->getMessage()], self::FAILURE);
        }

        return $this->report(['ok' => true, 'path' => $path, 'bytes' => strlen($html)], self::SUCCESS);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function report(array $result, int $exitCode): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } elseif ($result['ok']) {
            $this->info("Public page saved to {$result['path']}");
        } else {
            $this->error($result['error']);
        }

        return $exitCode;
    }
}
