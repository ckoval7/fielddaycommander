<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services\WorldRadioLeague;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A World Radio League request that didn't succeed: WRL's stable error code
 * (or NETWORK when WRL couldn't be reached), the HTTP status, and the extras
 * some codes carry.
 */
class WorldRadioLeagueException extends RuntimeException
{
    public const string NETWORK = 'NETWORK';

    /**
     * Codes that mean the key or account can't be used until someone fixes
     * it in WRL, so retrying is pointless.
     *
     * @var list<string>
     */
    public const array ACCOUNT_CODES = [
        'MISSING_CREDENTIALS',
        'INVALID_KEY',
        'KEY_REVOKED',
        'MEMBERSHIP_REQUIRED',
        'INSUFFICIENT_SCOPE',
        'IP_NOT_ALLOWED',
        'API_DISABLED',
    ];

    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 0,
        public readonly ?int $retryAfter = null,
        public readonly ?string $existingContactId = null,
        public readonly ?string $field = null,
    ) {
        parent::__construct($message);
    }

    public static function network(string $message): self
    {
        return new self(self::NETWORK, $message);
    }

    public static function fromResponse(Response $response): self
    {
        $error = $response->json('error');
        $error = is_array($error) ? $error : [];

        $retryAfter = $response->header('Retry-After');

        return new self(
            errorCode: is_string($error['code'] ?? null) ? $error['code'] : 'HTTP_'.$response->status(),
            message: is_string($error['message'] ?? null) ? $error['message'] : 'World Radio League answered HTTP '.$response->status().'.',
            status: $response->status(),
            retryAfter: is_numeric($retryAfter) ? max(1, (int) $retryAfter) : null,
            existingContactId: is_string($error['existingContactId'] ?? null) ? $error['existingContactId'] : null,
            field: is_string($error['field'] ?? null) ? $error['field'] : null,
        );
    }

    /**
     * What a code means for the person at the screen, or the fallback (WRL's
     * own message) for codes we don't explain.
     */
    public static function describe(?string $code, ?string $fallback = null): string
    {
        return match ($code) {
            self::NETWORK => 'This server couldn\'t reach World Radio League. Check the internet connection and try again.',
            'MISSING_CREDENTIALS', 'INVALID_KEY' => 'World Radio League didn\'t accept the key. Check that you copied the whole key.',
            'KEY_REVOKED' => 'This key was revoked. Create a new key in World Radio League under Integrations > Developer API.',
            'MEMBERSHIP_REQUIRED' => 'This World Radio League membership doesn\'t include the Developer API.',
            'INSUFFICIENT_SCOPE' => 'This key can\'t write contacts. Create a key with write access.',
            'IP_NOT_ALLOWED' => 'This key doesn\'t allow connections from this server. Add the server\'s IP address to the key\'s allowed addresses in World Radio League.',
            'API_DISABLED' => 'The World Radio League API is disabled.',
            'RATE_LIMITED' => 'You\'ve reached the World Radio League rate limit. Try again shortly.',
            'LOGBOOK_REQUIRED', 'NOT_FOUND' => 'World Radio League couldn\'t find that logbook. Choose a logbook from the list.',
            'CONFLICT' => 'This logbook is locked. Unlock it in World Radio League or choose another logbook.',
            'NO_RECORDS' => 'There are no contacts to upload after skipping dupes and contacts without a supported band.',
            'FILE_TOO_LARGE' => 'The ADIF file exceeds the 10 MB upload limit.',
            'EXCEEDS_DAILY_LIMIT' => 'This log has more contacts than your account can import in a day.',
            'IMPORT_QUOTA_EXHAUSTED' => 'You\'ve reached your daily import limit. Try again after 00:00 UTC.',
            'QUOTA_EXCEEDED' => 'The import stopped when you reached your membership\'s import limit.',
            'LOGBOOK_DELETED' => 'The logbook was deleted before the import started. Choose another logbook.',
            default => $fallback ?? 'World Radio League reported an error'.($code !== null ? ' ('.$code.')' : '').'.',
        };
    }

    public function isNetwork(): bool
    {
        return $this->errorCode === self::NETWORK;
    }

    public function isRateLimited(): bool
    {
        return $this->status === 429 || $this->errorCode === 'RATE_LIMITED';
    }

    /**
     * Whether the key or account is the problem, not this one request.
     */
    public function isAccountProblem(): bool
    {
        return in_array($this->errorCode, self::ACCOUNT_CODES, true) || $this->status === 401;
    }

    /**
     * Whether WRL itself had trouble, so the same request may work later.
     */
    public function isTemporary(): bool
    {
        return $this->isNetwork() || $this->isRateLimited() || $this->status >= 500 || $this->errorCode === 'POLICY_UNAVAILABLE';
    }
}
