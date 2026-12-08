<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Enums;

use App\Models\Setting;

/**
 * The artwork behind a GOTA certificate, chosen in Site Branding.
 *
 * Each design is a full-page letter landscape background (3300 × 2550 px,
 * 300 dpi JPEG, which dompdf embeds without decoding) in
 * public/images/certificates. The template places the text for each one.
 */
enum GotaCertificateDesign: string
{
    case RadioShack = 'radio-shack';
    case Patriotic = 'patriotic';
    case Woodland = 'woodland';

    public const SETTING_KEY = 'gota_certificate_design';

    /**
     * The design saved in Site Branding, or the default.
     */
    public static function current(): self
    {
        return self::tryFrom((string) Setting::get(self::SETTING_KEY)) ?? self::RadioShack;
    }

    public function label(): string
    {
        return match ($this) {
            self::RadioShack => 'Radio shack',
            self::Patriotic => 'Red, white, and blue',
            self::Woodland => 'Woodland',
        };
    }

    /**
     * Absolute path to the full-page background, inside dompdf's chroot.
     */
    public function backgroundPath(): string
    {
        return public_path("images/certificates/gota-{$this->value}.jpg");
    }

    /**
     * Public URL of the small preview shown in Site Branding.
     */
    public function previewUrl(): string
    {
        return asset("images/certificates/gota-{$this->value}-preview.jpg");
    }
}
