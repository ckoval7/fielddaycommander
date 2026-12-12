<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Support;

use App\Models\EventConfiguration;
use App\Models\Setting;
use Illuminate\Support\Facades\Storage;

/**
 * Finds and fits the logo printed on GOTA operator certificates.
 */
final class GotaCertificateLogo
{
    /** The logo's box on the certificate, in CSS px. */
    private const LOGO_MAX_WIDTH = 140;

    private const LOGO_MAX_HEIGHT = 115;

    private function __construct()
    {
        // Static helpers only; never instantiated.
    }

    /**
     * The logo for the certificate's logo box, inlined and fitted to it: the
     * club logo from Site Branding, else the event's own logo, else the Field
     * Day Commander logo, so the box is never empty. Same order as the public
     * page.
     *
     * dompdf can't read the storage disk (its chroot is the public folder),
     * so the image goes in as a data URI with explicit dimensions.
     *
     * @return array{src: string, width: int, height: int}|null
     */
    public static function forCertificate(EventConfiguration $config): ?array
    {
        foreach (self::candidates($config) as ['file' => $file]) {
            $logo = self::fitted($file);

            if ($logo !== null) {
                return $logo;
            }
        }

        return null;
    }

    /**
     * Public URL of the logo certificates use, for the Site Branding preview.
     */
    public static function url(?EventConfiguration $config): ?string
    {
        foreach (self::candidates($config) as ['file' => $file, 'url' => $url]) {
            if (self::size($file) !== null) {
                return $url;
            }
        }

        return null;
    }

    /**
     * Logo files to try in order, with their public URLs.
     *
     * @return list<array{file: string, url: string}>
     */
    private static function candidates(?EventConfiguration $config): array
    {
        $sitePath = Setting::get('site_logo_path');
        $disk = Storage::disk('public');
        $defaultLogo = '/'.ltrim((string) config('branding.default_logo', '/images/logo.png'), '/');

        $candidates = [
            $sitePath && $disk->exists($sitePath) ? ['file' => $disk->path($sitePath), 'url' => $disk->url($sitePath)] : null,
            $config?->logo_path ? ['file' => public_path(ltrim($config->logo_path, '/')), 'url' => asset(ltrim($config->logo_path, '/'))] : null,
            ['file' => public_path(ltrim($defaultLogo, '/')), 'url' => asset(ltrim($defaultLogo, '/'))],
            ['file' => public_path('images/logo.png'), 'url' => asset('images/logo.png')],
        ];

        return array_values(array_filter($candidates));
    }

    /**
     * A PNG or JPEG file as a data URI scaled to fit the logo box, or null
     * when the file is missing or isn't one of those.
     *
     * @return array{src: string, width: int, height: int}|null
     */
    private static function fitted(string $file): ?array
    {
        $size = self::size($file);

        if ($size === null) {
            return null;
        }

        [$width, $height] = $size;
        $scale = min(self::LOGO_MAX_WIDTH / $width, self::LOGO_MAX_HEIGHT / $height, 1);

        return [
            'src' => 'data:'.$size['mime'].';base64,'.base64_encode((string) file_get_contents($file)),
            'width' => max(1, (int) round($width * $scale)),
            'height' => max(1, (int) round($height * $scale)),
        ];
    }

    /**
     * A PNG or JPEG's getimagesize() result, or null for anything else.
     *
     * @return array{0: int, 1: int, mime: string}|null
     */
    private static function size(string $file): ?array
    {
        $size = is_file($file) ? @getimagesize($file) : false;

        if ($size === false || ! in_array($size['mime'], ['image/png', 'image/jpeg'], true)) {
            return null;
        }

        return $size;
    }
}
