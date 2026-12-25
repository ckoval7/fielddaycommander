<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services\Fdserver;

/**
 * An operator logged on from one fdserver client: "LOGON W1AW 40,DIG".
 */
final readonly class FdserverLogon
{
    /**
     * fdserver's bands and Field Day Commander's names for them. fldigi logs
     * on to 1.25 meters as "222" but looks for "220" in the WORKED grid.
     *
     * @var array<int, string>
     */
    public const BANDS = [
        160 => '160m', 80 => '80m', 40 => '40m', 20 => '20m', 17 => '17m', 15 => '15m', 12 => '12m',
        10 => '10m', 6 => '6m', 2 => '2m', 220 => '1.25m', 222 => '1.25m', 440 => '70cm',
    ];

    /**
     * fdserver's mode groups and the mode names ModeResolverService knows
     * them by.
     *
     * @var array<string, string>
     */
    private const MODES = ['CW' => 'CW', 'DIG' => 'DIG', 'PHONE' => 'PH'];

    /**
     * The operator is held to the shape ExternalContactHandler links users by.
     */
    private const LINE_PATTERN = '~^LOGON +([A-Z0-9/]{3,12}) +(\d{1,3}),(CW|DIG|PHONE) *$~';

    private function __construct(
        public string $operator,
        public string $band,
        public string $mode,
        public string $modeGroup,
    ) {}

    /**
     * Read a LOGON line, or null when its operator, band or mode is not one
     * fdserver has.
     */
    public static function parse(string $line): ?self
    {
        if (preg_match(self::LINE_PATTERN, strtoupper($line), $match) !== 1 || ! isset(self::BANDS[(int) $match[2]])) {
            return null;
        }

        return new self($match[1], self::BANDS[(int) $match[2]], self::MODES[$match[3]], $match[3]);
    }
}
