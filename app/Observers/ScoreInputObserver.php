<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Observers;

use App\Models\Event;
use App\Models\EventBonus;
use App\Models\EventConfiguration;
use App\Models\Station;
use App\Services\ScoreCache;

/**
 * Clears the cached score when something besides a contact changes it: a
 * bonus claimed or verified, a station's power, an entry's settings, or the
 * event itself (its rules version or dates).
 */
class ScoreInputObserver
{
    public function saved(Event|EventBonus|EventConfiguration|Station $model): void
    {
        if ($model instanceof EventConfiguration) {
            ScoreCache::rememberEventId($model);
        }

        $this->forget($model);
    }

    public function deleted(Event|EventBonus|EventConfiguration|Station $model): void
    {
        $this->forget($model);
    }

    private function forget(Event|EventBonus|EventConfiguration|Station $model): void
    {
        match (true) {
            $model instanceof Event => ScoreCache::forgetEvent($model->id),
            $model instanceof EventConfiguration => ScoreCache::forget($model->id, $model->event_id),
            default => ScoreCache::forget($model->event_configuration_id),
        };
    }
}
