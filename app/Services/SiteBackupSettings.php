<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * The .env settings a whole-site backup carries to the server it's restored
 * on: APP_KEY, which two-factor secrets are encrypted with, and mail
 * settings. The same ones restore.sh carries over with --new-server.
 */
class SiteBackupSettings
{
    private const string CARRIED = '/^(APP_KEY|APP_PREVIOUS_KEYS|MAIL_[A-Z0-9_]+)$/';

    private const string MAIL = '/^MAIL_[A-Z0-9_]+$/';

    private const string KEY_PREFIX = 'APP_KEY=';

    /**
     * The carried .env lines from this server, so a new server can read the data.
     *
     * @param  bool  $withMail  False to leave out MAIL_*, as hosting does: its mail settings belong to hosting, not the club
     */
    public function current(bool $withMail = true): string
    {
        $lines = collect(preg_split('/\R/', (string) @file_get_contents(app()->environmentFilePath())))
            ->filter(fn (string $line): bool => preg_match(self::CARRIED, Str::before($line, '=')) === 1)
            ->reject(fn (string $line): bool => ! $withMail && preg_match(self::MAIL, Str::before($line, '=')) === 1);

        if (! $lines->contains(fn (string $line): bool => str_starts_with($line, self::KEY_PREFIX))) {
            $lines->prepend(self::KEY_PREFIX.config('app.key'));
        }

        return $lines->implode("\n")."\n";
    }

    /**
     * The APP_KEY in a backup's settings, or null if it has none.
     */
    public function keyIn(string $settings): ?string
    {
        foreach (preg_split('/\R/', $settings) as $line) {
            if (str_starts_with($line, self::KEY_PREFIX)) {
                $key = trim(substr($line, strlen(self::KEY_PREFIX)));

                // .env values may be quoted.
                return $key === '' ? null : trim($key, '"\'');
            }
        }

        return null;
    }

    /**
     * A short, one-way fingerprint of an APP_KEY, so a backup's key can be
     * checked without opening settings.env. Part of the hosting contract:
     * the first 16 hex characters of sha256("fdc-backup-key:" . APP_KEY).
     */
    public static function keyFingerprint(string $key): string
    {
        return substr(hash('sha256', 'fdc-backup-key:'.$key), 0, 16);
    }

    /**
     * Write the backup's carried settings into this server's .env, replacing
     * the lines already there and adding any that are missing.
     */
    public function apply(string $settings): void
    {
        $envPath = app()->environmentFilePath();

        if ($settings === '' || ! File::exists($envPath)) {
            return;
        }

        $env = File::get($envPath);

        foreach (preg_split('/\R/', $settings) as $line) {
            $key = Str::before($line, '=');

            if ($line === '' || ! str_contains($line, '=') || preg_match(self::CARRIED, $key) !== 1) {
                continue;
            }

            $pattern = '/^'.preg_quote($key, '/').'=.*$/m';

            $env = preg_match($pattern, $env) === 1
                ? (string) preg_replace_callback($pattern, fn (): string => $line, $env, 1)
                : rtrim($env, "\r\n")."\n{$line}\n";
        }

        File::put($envPath, $env);
    }
}
