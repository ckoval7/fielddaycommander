<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Concerns;

use App\Services\CallsignLookupService;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Suggests a name and license class from an online callbook when someone
 * leaves the call sign field.
 *
 * lookupCallsign() only returns suggestions and never changes the form. The
 * callsignPrefill Alpine component decides what to fill when the answer
 * arrives, so a name typed while the lookup was running is kept.
 */
trait PrefillsFromCallsign
{
    /**
     * Lookups per IP address per minute. A guestbook kiosk shares one address,
     * so this leaves room for a line of visitors.
     */
    public const CALLSIGN_LOOKUPS_PER_MINUTE = 30;

    /**
     * Which component property gets which part of the lookup.
     *
     * @return array<string, 'first_name'|'last_name'|'full_name'|'license_class'>
     */
    abstract protected function callsignPrefillFields(): array;

    /**
     * Whether this form wants suggestions right now.
     */
    protected function shouldLookUpCallsign(): bool
    {
        return true;
    }

    /**
     * Suggested values keyed by component property, or an empty array.
     *
     * @return array<string, string>
     */
    public function lookupCallsign(string $callsign): array
    {
        $allowed = $this->shouldLookUpCallsign()
            && RateLimiter::attempt('callsign-lookup:'.request()->ip(), self::CALLSIGN_LOOKUPS_PER_MINUTE, fn (): bool => true, 60);

        $result = $allowed ? app(CallsignLookupService::class)->lookup($callsign) : null;

        if ($result === null) {
            return [];
        }

        $values = [
            'first_name' => $result->firstName,
            'last_name' => $result->lastName,
            'full_name' => $result->fullName(),
            'license_class' => $result->licenseClass?->value,
        ];

        $suggestions = [];

        foreach ($this->callsignPrefillFields() as $property => $source) {
            if (($values[$source] ?? '') !== '') {
                $suggestions[$property] = $values[$source];
            }
        }

        return $suggestions;
    }
}
