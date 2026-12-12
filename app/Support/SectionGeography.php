<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <ckoval7@gmail.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Support;

/**
 * Rough geography for ARRL/RAC sections, for friendly distance figures such
 * as "farthest contact" on a GOTA certificate.
 *
 * Each section is placed at an approximate population centre, so distances
 * are good to within a section's width. That is fine for a certificate and
 * not meant for anything that scores. DX has no point because it is the
 * whole world outside the sections.
 */
final class SectionGeography
{
    private const EARTH_RADIUS_MILES = 3958.8;

    /**
     * Approximate [latitude, longitude] for each section code.
     *
     * @var array<string, array{0: float, 1: float}>
     */
    private const POINTS = [
        // W1
        'CT' => [41.6, -72.7], 'EMA' => [42.3, -71.2], 'ME' => [44.6, -69.5], 'NH' => [43.4, -71.6],
        'RI' => [41.7, -71.5], 'VT' => [44.2, -72.7], 'WMA' => [42.3, -72.6],
        // W2
        'ENY' => [42.4, -73.9], 'NLI' => [40.8, -73.4], 'NNJ' => [40.8, -74.4], 'NNY' => [44.2, -75.2],
        'SNJ' => [39.7, -74.9], 'WNY' => [42.9, -77.6],
        // W3
        'DE' => [39.0, -75.5], 'EPA' => [40.4, -75.8], 'MDC' => [39.0, -76.8], 'WPA' => [40.7, -79.6],
        // W4
        'AL' => [32.9, -86.8], 'GA' => [33.2, -83.9], 'KY' => [37.6, -85.3], 'NC' => [35.6, -79.4],
        'NFL' => [29.9, -83.0], 'SC' => [33.9, -80.9], 'SFL' => [26.4, -80.4], 'WCF' => [27.9, -82.2],
        'TN' => [35.9, -86.4], 'VA' => [37.6, -78.4], 'PR' => [18.2, -66.5], 'VI' => [18.3, -64.8],
        // W5
        'AR' => [34.9, -92.4], 'LA' => [30.9, -92.0], 'MS' => [32.6, -89.7], 'NM' => [34.6, -106.2],
        'NTX' => [32.8, -97.0], 'OK' => [35.6, -97.4], 'STX' => [29.6, -97.6], 'WTX' => [31.9, -102.2],
        // W6
        'EB' => [37.8, -122.1], 'LAX' => [34.1, -118.3], 'ORG' => [33.9, -117.2], 'SB' => [34.6, -120.0],
        'SCV' => [37.3, -121.9], 'SDG' => [32.9, -116.8], 'SF' => [38.3, -122.6], 'SJV' => [36.6, -119.6],
        'SV' => [39.2, -121.3], 'PAC' => [21.3, -157.8],
        // W7
        'AZ' => [33.7, -111.9], 'EWA' => [47.2, -118.6], 'ID' => [44.0, -115.5], 'MT' => [46.9, -110.4],
        'NV' => [37.2, -116.4], 'OR' => [44.6, -122.6], 'UT' => [40.5, -111.9], 'WWA' => [47.5, -122.3],
        'WY' => [42.9, -107.6],
        // W8
        'MI' => [43.3, -84.5], 'OH' => [40.3, -82.8], 'WV' => [38.6, -80.6],
        // W9
        'IL' => [41.0, -88.6], 'IN' => [39.9, -86.3], 'WI' => [44.0, -89.5],
        // W0
        'CO' => [39.5, -105.2], 'IA' => [41.9, -93.4], 'KS' => [38.5, -97.6], 'MN' => [45.6, -93.9],
        'MO' => [38.4, -92.2], 'NE' => [41.2, -98.0], 'ND' => [47.4, -99.8], 'SD' => [44.2, -99.4],
        // KL7
        'AK' => [61.2, -149.9],
        // VE
        'AB' => [52.3, -113.8], 'BC' => [49.3, -123.0], 'GH' => [43.5, -79.8], 'MB' => [49.9, -97.1],
        'NB' => [46.1, -66.1], 'NL' => [47.6, -52.7], 'NS' => [44.9, -63.6], 'ONE' => [45.4, -75.7],
        'ONN' => [47.0, -81.0], 'ONS' => [43.0, -81.2], 'PE' => [46.3, -63.1], 'QC' => [46.3, -72.5],
        'SK' => [51.5, -105.7], 'TER' => [62.5, -114.4], 'YT' => [60.7, -135.1],
        // DX
        'MX' => [21.0, -100.5],
    ];

    /**
     * The state or province of each section whose name doesn't say it, so a
     * certificate reads "Santa Clara Valley, California" rather than leaving
     * someone to guess.
     *
     * @var array<string, string>
     */
    private const STATES = [
        'NLI' => 'New York',
        'EB' => 'California', 'LAX' => 'California', 'ORG' => 'California', 'SB' => 'California',
        'SCV' => 'California', 'SDG' => 'California', 'SF' => 'California', 'SJV' => 'California',
        'SV' => 'California',
        'PAC' => 'Hawaii',
        'GH' => 'Ontario',
    ];

    private function __construct()
    {
        // Static helpers only; never instantiated.
    }

    /**
     * The state or province to add to a section's name, or null when the
     * name already says it or the section isn't tied to one.
     */
    public static function state(?string $sectionCode, ?string $sectionName): ?string
    {
        $state = self::STATES[strtoupper((string) $sectionCode)] ?? null;

        if ($state === null || str_contains((string) $sectionName, $state)) {
            return null;
        }

        return $state;
    }

    /**
     * A section's name for people to read, with its state or province added
     * when the name doesn't already include it.
     */
    public static function placeName(?string $sectionCode, ?string $sectionName): ?string
    {
        if ($sectionName === null || trim($sectionName) === '') {
            return null;
        }

        $state = self::state($sectionCode, $sectionName);

        return $state !== null ? "{$sectionName}, {$state}" : $sectionName;
    }

    /**
     * Approximate [latitude, longitude] of a section, or null when unknown.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function point(?string $sectionCode): ?array
    {
        if ($sectionCode === null) {
            return null;
        }

        return self::POINTS[strtoupper($sectionCode)] ?? null;
    }

    /**
     * Centre of a Maidenhead locator (4 or 6 characters), or null when invalid.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function gridPoint(?string $grid): ?array
    {
        $grid = strtoupper(trim((string) $grid));

        if (! preg_match('/^([A-R]{2})(\d{2})([A-X]{2})?$/', $grid, $m)) {
            return null;
        }

        $lon = (ord($m[1][0]) - 65) * 20 - 180 + (int) $m[2][0] * 2;
        $lat = (ord($m[1][1]) - 65) * 10 - 90 + (int) $m[2][1];

        if (isset($m[3])) {
            $lon += (ord($m[3][0]) - 65) * (5 / 60) + (2.5 / 60);
            $lat += (ord($m[3][1]) - 65) * (2.5 / 60) + (1.25 / 60);
        } else {
            $lon += 1;
            $lat += 0.5;
        }

        return [(float) $lat, (float) $lon];
    }

    /**
     * Six-character Maidenhead locator for a point, such as "FN31pr", or null
     * when the point is off the globe. The north pole and the antimeridian
     * fall in the last square rather than off the grid.
     */
    public static function gridFromPoint(?float $latitude, ?float $longitude): ?string
    {
        if ($latitude === null || $longitude === null
            || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            return null;
        }

        $lon = min($longitude + 180, 359.999999);
        $lat = min($latitude + 90, 179.999999);

        return chr(65 + (int) floor($lon / 20))
            .chr(65 + (int) floor($lat / 10))
            .(int) floor(fmod($lon, 20) / 2)
            .(int) floor(fmod($lat, 10))
            .chr(97 + min(23, (int) floor(fmod($lon, 2) * 12)))
            .chr(97 + min(23, (int) floor(fmod($lat, 1) * 24)));
    }

    /**
     * Great-circle distance between two [latitude, longitude] points, in miles.
     *
     * @param  array{0: float, 1: float}  $from
     * @param  array{0: float, 1: float}  $to
     */
    public static function miles(array $from, array $to): float
    {
        [$lat1, $lon1] = [deg2rad($from[0]), deg2rad($from[1])];
        [$lat2, $lon2] = [deg2rad($to[0]), deg2rad($to[1])];

        $a = sin(($lat2 - $lat1) / 2) ** 2
            + cos($lat1) * cos($lat2) * sin(($lon2 - $lon1) / 2) ** 2;

        return 2 * self::EARTH_RADIUS_MILES * asin(min(1.0, sqrt($a)));
    }
}
