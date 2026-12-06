<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Console\Commands;

use App\Services\UpdateCheckService;
use Illuminate\Console\Command;

class CheckForUpdates extends Command
{
    protected $signature = 'updates:check';

    protected $description = 'Check fieldday.tools for a newer Field Day Commander release';

    public function handle(UpdateCheckService $updates): int
    {
        if (! UpdateCheckService::isEnabled()) {
            $this->comment('The update check is turned off.');

            return self::SUCCESS;
        }

        if (! $updates->check()) {
            // Offline is normal at a Field Day site: nothing to fail over.
            $this->comment('No answer from the update notice. Nothing changed.');

            return self::SUCCESS;
        }

        $available = UpdateCheckService::available();
        $this->info($available === null
            ? 'Field Day Commander is up to date.'
            : "Field Day Commander {$available['version']} is available.");

        return self::SUCCESS;
    }
}
