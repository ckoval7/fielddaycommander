<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use App\Support\UserAgent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Whether a newer Field Day Commander release is out, from the update
 * notice at fieldday.tools (services.updates.url), checked once a day by
 * updates:check. The last good answer is kept, so being offline (as at
 * many Field Day sites) changes nothing and shows nothing.
 */
class UpdateCheckService
{
    /** Admins' switch in System Preferences. */
    public const string SETTING_KEY = 'update_check';

    /** The last good answer: {version, notes_url, security_versions, checked_at}. */
    public const string LATEST_KEY = 'update_check.latest';

    /** Where a user's dismissal is kept in notification_preferences. */
    public const string DISMISSED_PREFERENCE = 'update_notice_dismissed';

    /** A dismissed security notice comes back after this many days. */
    public const int SECURITY_REMIND_DAYS = 7;

    public const int TIMEOUT_SECONDS = 5;

    /** A release version, as the notice and VERSION write it: 26.12.1, 26.12.1-rc.2. */
    private const string VERSION = '/^\d{1,4}\.\d{1,4}\.\d{1,4}(?:-(?:alpha|beta|rc)\.\d{1,4})?$/';

    /**
     * Whether the check runs: allowed by UPDATE_CHECK and not turned off by
     * an admin.
     */
    public static function isEnabled(): bool
    {
        return self::isAllowed() && Setting::getBoolean(self::SETTING_KEY, true);
    }

    /**
     * Whether UPDATE_CHECK allows it at all. Off, admins can't turn it on.
     */
    public static function isAllowed(): bool
    {
        return (bool) config('services.updates.enabled');
    }

    /**
     * Ask for the notice and keep the answer. Returns false, keeping the
     * last answer, when it's off, this isn't a release build, or the
     * notice can't be reached or read.
     */
    public function check(): bool
    {
        if (! self::isEnabled() || ! self::isRelease((string) config('app.version'))) {
            return false;
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(self::TIMEOUT_SECONDS)
                ->withUserAgent(UserAgent::value())
                ->acceptJson()
                ->get((string) config('services.updates.url'));
        } catch (Throwable $e) {
            Log::debug('Update check: the notice could not be reached.', ['error' => $e->getMessage()]);

            return false;
        }

        $notice = $response->successful() ? $this->parse($response->json()) : null;

        if ($notice === null) {
            Log::debug('Update check: the notice could not be read.', ['status' => $response->status()]);

            return false;
        }

        Setting::set(self::LATEST_KEY, [...$notice, 'checked_at' => now()->toIso8601String()]);

        return true;
    }

    /**
     * The newer release to tell admins about, or null: nothing newer, the
     * check is off, or it has never had an answer. security is true when
     * this install is missing any release marked as a security fix.
     *
     * @return array{version: string, notes_url: string, security: bool}|null
     */
    public static function available(): ?array
    {
        $installed = (string) config('app.version');

        if (! self::isEnabled() || ! self::isRelease($installed)) {
            return null;
        }

        $latest = Setting::get(self::LATEST_KEY);

        if (! is_array($latest) || ! is_string($latest['version'] ?? null) || ! version_compare($latest['version'], $installed, '>')) {
            return null;
        }

        $security = collect($latest['security_versions'] ?? [])
            ->contains(fn (mixed $version): bool => is_string($version) && version_compare($version, $installed, '>'));

        return [
            'version' => $latest['version'],
            'notes_url' => (string) ($latest['notes_url'] ?? ''),
            'security' => $security,
        ];
    }

    /**
     * Whether the user should see the banner for this release: not after
     * dismissing it, except that a security notice comes back after
     * SECURITY_REMIND_DAYS.
     *
     * @param  array{version: string, notes_url: string, security: bool}  $available
     */
    public static function shouldShow(User $user, array $available): bool
    {
        $dismissed = $user->notification_preferences[self::DISMISSED_PREFERENCE] ?? null;

        if (! is_array($dismissed) || ($dismissed['version'] ?? null) !== $available['version']) {
            return true;
        }

        if (! $available['security']) {
            return false;
        }

        $at = isset($dismissed['at']) ? Carbon::parse($dismissed['at']) : null;

        return $at === null || $at->lte(now()->subDays(self::SECURITY_REMIND_DAYS));
    }

    /**
     * Hide the banner for this release from the user.
     */
    public static function dismiss(User $user, string $version): void
    {
        $preferences = $user->notification_preferences ?? [];
        $preferences[self::DISMISSED_PREFERENCE] = ['version' => $version, 'at' => now()->toIso8601String()];
        $user->notification_preferences = $preferences;
        $user->save();
    }

    public static function isRelease(string $version): bool
    {
        return (bool) preg_match(self::VERSION, $version);
    }

    /**
     * The parts of the notice that are used, or null when it isn't one this
     * version can read. The release notes link must be https.
     *
     * @return array{version: string|null, notes_url: string|null, security_versions: list<string>}|null
     */
    private function parse(mixed $body): ?array
    {
        if (! is_array($body) || ($body['schema'] ?? null) !== 1 || ! array_key_exists('latest', $body)) {
            return null;
        }

        $latest = $body['latest'];

        if ($latest !== null && (! is_array($latest)
            || ! is_string($latest['version'] ?? null) || ! self::isRelease($latest['version'])
            || ! is_string($latest['notes_url'] ?? null) || ! str_starts_with($latest['notes_url'], 'https://'))) {
            return null;
        }

        $security = array_values(array_filter(
            is_array($body['security_versions'] ?? null) ? $body['security_versions'] : [],
            fn (mixed $version): bool => is_string($version) && self::isRelease($version),
        ));

        return [
            'version' => $latest['version'] ?? null,
            'notes_url' => $latest['notes_url'] ?? null,
            'security_versions' => $security,
        ];
    }
}
