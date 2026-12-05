<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Enums\LicenseClass;
use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Looks up licensees on the Field Day Commander call sign mirror, or another
 * HamDB-compatible server set by HAMDB_URL, so forms can suggest a name and
 * license class. Field sites often have no internet,
 * so every failure returns null quickly and nothing waits on this service.
 */
class CallsignLookupService
{
    public const SETTING_KEY = 'callsign_lookup_enabled';

    /**
     * HamDB asks clients to name themselves in the URL. This is a generic
     * product name and never identifies the club or the person.
     */
    protected const APP_NAME = 'fielddaycommander';

    /**
     * The public mirror only answers clients that name themselves this way.
     * Like APP_NAME, it never identifies the club or the person.
     */
    protected const USER_AGENT_PRODUCT = 'FieldDayCommander';

    protected const USER_AGENT_URL = 'https://fieldday.tools';

    protected const FOUND_TTL_SECONDS = 7 * 24 * 3600;

    protected const NOT_FOUND_TTL_SECONDS = 24 * 3600;

    /**
     * The mirror answers in milliseconds. By the time a slower answer arrives
     * the person has usually typed the name, so a late answer isn't useful.
     */
    protected const RESPONSE_TIMEOUT_SECONDS = 3;

    /**
     * After the server can't be reached or answers with an error (a 404 or a
     * 429 rate limit included), skip lookups for
     * this long so an offline site doesn't wait on a timeout for every
     * callsign typed. A slow answer from a reachable server doesn't count.
     */
    protected const UNREACHABLE_TTL_SECONDS = 300;

    protected const UNREACHABLE_KEY = 'callsign_lookup.unreachable';

    /** @var array<string, LicenseClass> */
    protected const LICENSE_CLASSES = [
        'T' => LicenseClass::Technician,
        'G' => LicenseClass::General,
        'A' => LicenseClass::Advanced,
        'E' => LicenseClass::Extra,
    ];

    public static function isEnabled(): bool
    {
        return Setting::getBoolean(self::SETTING_KEY, true);
    }

    /**
     * The licensee for a callsign, or null when lookups are off, the call
     * isn't a plain individual license, it isn't found, or HamDB can't be
     * reached.
     *
     * The demo landing and join pages pass $ignorePreference: they run before
     * a visitor's database is chosen, so there is no System Preferences
     * setting to read.
     */
    public function lookup(string $callsign, bool $ignorePreference = false): ?CallsignLookupResult
    {
        $callsign = mb_strtoupper(trim($callsign));

        $baseUrl = rtrim((string) config('services.hamdb.url'), '/');

        if ($baseUrl === '' || (! $ignorePreference && ! self::isEnabled()) || ! self::isLookupable($callsign)) {
            return null;
        }

        $cached = Cache::get(self::cacheKey($callsign));

        if (is_array($cached)) {
            return $cached === [] ? null : CallsignLookupResult::fromArray($cached);
        }

        return Cache::has(self::UNREACHABLE_KEY) ? null : $this->fetchAndCache($baseUrl, $callsign);
    }

    /**
     * Ask the callbook server and cache the answer, or pause lookups for a
     * while when it can't be reached.
     */
    private function fetchAndCache(string $baseUrl, string $callsign): ?CallsignLookupResult
    {
        try {
            $result = $this->fetch($baseUrl, $callsign);
        } catch (ConnectionException $e) {
            if (self::isSlowResponse($e)) {
                Log::warning('Callsign lookup timed out waiting for the callbook server', ['callsign' => $callsign]);

                return null;
            }

            Log::warning('Callsign lookup could not reach the callbook server; pausing lookups for five minutes', ['error' => $e->getMessage()]);
            $result = false;
        }

        if ($result === false) {
            Cache::put(self::UNREACHABLE_KEY, true, self::UNREACHABLE_TTL_SECONDS);

            return null;
        }

        Cache::put(
            self::cacheKey($callsign),
            $result?->toArray() ?? [],
            $result ? self::FOUND_TTL_SECONDS : self::NOT_FOUND_TTL_SECONDS,
        );

        return $result;
    }

    private static function cacheKey(string $callsign): string
    {
        return "callsign_lookup.{$callsign}";
    }

    /**
     * Only plain calls are sent: no portable suffixes, and nothing that could
     * change the request path.
     */
    public static function isLookupable(string $callsign): bool
    {
        return preg_match('/^(?=.*\d)[A-Z0-9]{3,7}$/', $callsign) === 1;
    }

    /**
     * Whether HamDB was reached but didn't finish answering in time. cURL
     * reports a timeout while connecting as "Failed to connect ... Timeout
     * was reached" and one while waiting for the answer as "Operation timed out".
     */
    protected static function isSlowResponse(ConnectionException $e): bool
    {
        return str_contains($e->getMessage(), 'cURL error 28')
            && str_contains($e->getMessage(), 'Operation timed out');
    }

    /**
     * @return CallsignLookupResult|null|false null when not found, false when HamDB answered with an error
     *
     * @throws ConnectionException when HamDB can't be reached or doesn't answer in time
     */
    protected function fetch(string $baseUrl, string $callsign): CallsignLookupResult|null|false
    {
        $response = Http::connectTimeout(2)
            ->timeout(self::RESPONSE_TIMEOUT_SECONDS)
            ->acceptJson()
            ->withUserAgent(self::userAgent())
            ->get(sprintf('%s/v1/%s/json/%s', $baseUrl, strtolower($callsign), self::APP_NAME));

        $record = $response->successful() ? $response->json('hamdb.callsign') : null;

        if (! is_array($record)) {
            Log::warning('Callsign lookup failed; pausing lookups for five minutes', ['status' => $response->status()]);

            return false;
        }

        $found = $response->json('hamdb.messages.status') === 'OK' && ($record['call'] ?? null) === $callsign;

        return $found ? self::resultFromRecord($callsign, $record) : null;
    }

    /**
     * The licensee in a HamDB record, or null for a club or other
     * non-individual license.
     *
     * @param  array<string, mixed>  $record
     */
    protected static function resultFromRecord(string $callsign, array $record): ?CallsignLookupResult
    {
        $firstName = self::tidyName((string) ($record['fname'] ?? ''));
        $lastName = self::tidyName((string) ($record['name'] ?? ''));

        // Club and other non-individual licenses have no first name.
        if ($firstName === '') {
            return null;
        }

        // Canadian records hold the whole name, middle names included, in fname.
        if ($lastName === '' && str_contains($firstName, ' ')) {
            $parts = explode(' ', $firstName);
            $firstName = $parts[0];
            $lastName = end($parts);
        }

        return new CallsignLookupResult(
            callsign: $callsign,
            firstName: $firstName,
            lastName: $lastName,
            licenseClass: self::LICENSE_CLASSES[$record['class'] ?? ''] ?? null,
        );
    }

    /**
     * "FieldDayCommander/<version> (+https://fieldday.tools)".
     */
    protected static function userAgent(): string
    {
        return sprintf('%s/%s (+%s)', self::USER_AGENT_PRODUCT, config('app.version'), self::USER_AGENT_URL);
    }

    /**
     * FCC records are in capitals; title-case those and leave mixed case as is.
     */
    protected static function tidyName(string $name): string
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');

        if ($name === mb_strtoupper($name)) {
            $name = mb_convert_case(mb_strtolower($name), MB_CASE_TITLE);
        }

        return mb_substr($name, 0, 50);
    }
}
