<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Console\Commands\Concerns;

use App\Models\EventConfiguration;
use App\Models\ExternalLoggerSetting;
use App\Services\ExternalLoggerManager;
use Closure;

/**
 * Startup checks shared by the external logger listener commands.
 */
trait FindsEnabledListener
{
    /**
     * The event and its enabled listener setting, or null after printing why
     * the listener can't start: listeners are turned off on this server, no
     * event is active, or this listener isn't enabled for it.
     *
     * @param  Closure(): ?EventConfiguration  $resolveConfiguration
     * @return array{0: EventConfiguration, 1: ExternalLoggerSetting}|null
     */
    protected function findEnabledListener(ExternalLoggerManager $manager, Closure $resolveConfiguration, string $notEnabledMessage): ?array
    {
        if (! ExternalLoggerManager::listenersAllowed()) {
            $this->error('External logger listeners are turned off on this server (EXTERNAL_LOGGERS_ENABLED=false).');

            return null;
        }

        $config = $resolveConfiguration();
        $setting = $config ? $manager->getSetting($config->id, $this->getType()) : null;

        if (! $config || ! $setting?->is_enabled) {
            $this->error($config ? $notEnabledMessage : 'No active event configuration found.');

            return null;
        }

        return [$config, $setting];
    }
}
