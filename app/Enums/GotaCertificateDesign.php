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
     * Where the logo box sits on this design, as percentages of the sheet
     * (1056 × 816 px), so the Site Branding preview can lay the club logo
     * over the artwork. Keep in step with the .logo rules in
     * reports/gota-certificate-pdf.blade.php.
     *
     * The template fits the logo inside 140 × 115 px within the box, so the
     * image's own limits are given as percentages of the box.
     *
     * @return array{top: float, left: float, width: float, height: float, image_width: float, image_height: float}
     */
    public function logoBox(): array
    {
        [$top, $left, $width, $height] = match ($this) {
            self::RadioShack => [62, 40, 155, 140],
            self::Patriotic => [58, 50, 144, 124],
            self::Woodland => [70, 105, 150, 125],
        };

        return [
            'top' => round($top / 816 * 100, 3),
            'left' => round($left / 1056 * 100, 3),
            'width' => round($width / 1056 * 100, 3),
            'height' => round($height / 816 * 100, 3),
            'image_width' => round(140 / $width * 100, 3),
            'image_height' => round(115 / $height * 100, 3),
        ];
    }

    /**
     * Public URL of the preview shown in Site Branding: the artwork with a
     * sample certificate drawn on it, but no logo, which the page adds.
     */
    public function previewUrl(): string
    {
        return asset("images/certificates/gota-{$this->value}-preview.jpg");
    }
}
