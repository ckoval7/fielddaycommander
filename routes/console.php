<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Event;
use App\Models\WorldRadioLeagueConnection;
use App\Support\UpdateCheckSchedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule event auto-activation
Schedule::command('events:activate-by-date')->everyFifteenMinutes();

// Close operating sessions for events that have ended
Schedule::command('sessions:close-expired')->everyFifteenMinutes();

// Remove sessions that ended with no contacts once any queued contacts have had time to sync
Schedule::command('sessions:prune-empty')->hourly();

// Close idle external logger sessions
Schedule::command('external-logger:close-idle')->everyFiveMinutes();

// Send all scheduled reminders (bulletins, shift check-ins, etc.)
Schedule::command('reminders:send')->everyMinute();

// Send held emails as one digest per person once MAIL_DIGEST_MINUTES has passed
Schedule::command('mail:send-digests')->everyMinute()->withoutOverlapping();

// Clean up expired album exports
Schedule::command('exports:clean')->daily();

// Drop expired, idle and unused demo databases
Schedule::command('demo:cleanup')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->when(fn () => config('demo.enabled'));

// Keep migrated demo databases ready so new visitors only wait for seeding
Schedule::command('demo:fill-pool')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => config('demo.enabled'));

// Simulate live contacts in demo sessions
Schedule::command('demo:simulate-activity')
    ->everyMinute()
    ->when(fn () => config('demo.enabled'));

// Prune non-critical audit log entries older than AUDIT_RETENTION_DAYS
Schedule::command('audit:cleanup')->dailyAt('04:00');

// Monitor and restart crashed external logger listeners
Schedule::command('external-logger:monitor')->everyMinute();

// Ask fieldday.tools for a newer release once a day, at a time taken from
// APP_KEY so installs don't all ask at once.
Schedule::command('updates:check')->dailyAt(UpdateCheckSchedule::time((string) config('app.key')));

// Fetch weather forecast from Open-Meteo
Schedule::command('weather:fetch-forecast')->everyFifteenMinutes();

// Check NWS storm alerts and broadcast changes
Schedule::command('weather:check-alerts')->everyTwoMinutes();

// Send contacts to World Radio League for events with live sync on
Schedule::command('wrl:sync')->everyMinute()
    ->when(fn (): bool => WorldRadioLeagueConnection::query()->where('live_sync_enabled', true)->exists())
    ->withoutOverlapping(10)
    ->runInBackground();

// Automatic backups on SQLite installs (the Windows server turns these on):
// hourly while an event is in progress, daily otherwise.
if (config('backup.automatic')) {
    Schedule::command('backup:create --automatic')->hourly()
        ->when(fn (): bool => Event::query()->active()->exists())
        ->withoutOverlapping();

    Schedule::command('backup:create --automatic')->dailyAt('03:00')
        ->skip(fn (): bool => Event::query()->active()->exists())
        ->withoutOverlapping();
}
