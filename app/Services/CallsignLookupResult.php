<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Enums\LicenseClass;

/**
 * A licensee's details from an online callbook, used only to pre-fill forms.
 */
final readonly class CallsignLookupResult
{
    public function __construct(
        public string $callsign,
        public string $firstName,
        public string $lastName,
        public ?LicenseClass $licenseClass,
    ) {}

    public function fullName(): string
    {
        return trim($this->firstName.' '.$this->lastName);
    }

    /**
     * @return array{callsign: string, first_name: string, last_name: string, license_class: ?string}
     */
    public function toArray(): array
    {
        return [
            'callsign' => $this->callsign,
            'first_name' => $this->firstName,
            'last_name' => $this->lastName,
            'license_class' => $this->licenseClass?->value,
        ];
    }

    /**
     * @param  array{callsign: string, first_name: string, last_name: string, license_class: ?string}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            $data['callsign'],
            $data['first_name'],
            $data['last_name'],
            LicenseClass::tryFrom((string) $data['license_class']),
        );
    }
}
