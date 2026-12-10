<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Support;

/**
 * Plain-language help shown on the event setup steps, to help someone pick
 * the right event type and operating class.
 */
final class EventSetupHints
{
    /**
     * One line about each event type, keyed by its code.
     *
     * @var array<string, string>
     */
    private const EVENT_TYPES = [
        'FD' => 'Fourth full weekend of June. Uses classes A to F and a power multiplier. Some classes allow GOTA.',
        'WFD' => 'Late January. Categories are Home, Indoor, Outdoor, and Mobile. Each station is capped at 100 W PEP. Objectives replace the power multiplier.',
    ];

    /**
     * A short title and a "pick this if" line for each operating class,
     * keyed by event type code, then class code.
     *
     * @var array<string, array<string, array{title: string, hint: string}>>
     */
    private const OPERATING_CLASSES = [
        'FD' => [
            'A' => ['title' => 'Club or group, portable', 'hint' => 'Set up at a temporary site with at least three operators.'],
            'B' => ['title' => 'One or two operators, portable', 'hint' => 'Set up away from home. Send 1B or 2B.'],
            'C' => ['title' => 'Mobile', 'hint' => 'Operate from a vehicle, boat, or other setup that can move while you transmit.'],
            'D' => ['title' => 'Home, commercial power', 'hint' => 'Run your home station on grid power.'],
            'E' => ['title' => 'Home, emergency power', 'hint' => 'Run your home station entirely on emergency power, such as a battery, generator, or solar.'],
            'F' => ['title' => 'Emergency Operations Center', 'hint' => 'Set up at an established EOC with the agency that runs it.'],
        ],
        'WFD' => [
            'H' => ['title' => 'Home', 'hint' => 'Operate inside a permanent home, yours or someone else\'s.'],
            'I' => ['title' => 'Indoor', 'hint' => 'Set up away from home in an insulated building on a permanent foundation.'],
            'O' => ['title' => 'Outdoor', 'hint' => 'Use a tent, pavilion, or other shelter without plumbing or HVAC.'],
            'M' => ['title' => 'Mobile', 'hint' => 'Operate from an RV, car, trailer, or other setup that can move.'],
        ],
    ];

    public static function eventType(?string $eventTypeCode): ?string
    {
        return self::EVENT_TYPES[$eventTypeCode] ?? null;
    }

    /**
     * Title and hint for an operating class, or null for a class with no help written.
     *
     * @return array{title: string, hint: string}|null
     */
    public static function operatingClass(?string $eventTypeCode, ?string $classCode): ?array
    {
        return self::OPERATING_CLASSES[$eventTypeCode][$classCode] ?? null;
    }
}
