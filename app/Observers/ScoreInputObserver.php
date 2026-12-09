<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Observers;

use App\Models\EventBonus;
use App\Models\EventConfiguration;
use App\Models\Station;
use App\Services\ScoreCache;

/**
 * Clears the cached score when something besides a contact changes it: a
 * bonus claimed or verified, a station's power, or the event's settings.
 */
class ScoreInputObserver
{
    public function saved(EventBonus|EventConfiguration|Station $model): void
    {
        $this->forget($model);
    }

    public function deleted(EventBonus|EventConfiguration|Station $model): void
    {
        $this->forget($model);
    }

    private function forget(EventBonus|EventConfiguration|Station $model): void
    {
        if ($model instanceof EventConfiguration) {
            ScoreCache::forget($model->id, $model->event_id);

            return;
        }

        ScoreCache::forget($model->event_configuration_id);
    }
}
