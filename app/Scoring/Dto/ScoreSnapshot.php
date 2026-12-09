<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Scoring\Dto;

use App\Models\EventConfiguration;

/**
 * One configuration's score worked out once: the ruleset's breakdown plus the
 * individual figures the Scoring page, My Field Day and the dashboard widgets
 * show beside it. ScoreCache keeps one per configuration for a few seconds.
 */
final class ScoreSnapshot
{
    public function __construct(
        public readonly ScoreBreakdown $breakdown,
        public readonly int $powerMultiplier,
        public readonly int $qsoScore,
        public readonly int $gotaBonus,
        public readonly int $gotaCoachBonus,
        public readonly int $bonusScore,
        public readonly int $youthBonus,
        public readonly int $emergencyPowerBonus,
        public readonly int $satelliteBonus,
    ) {}

    /**
     * Work out every figure for a configuration. The Field Day breakdown
     * already holds the multiplier, QSO, GOTA and bonus figures, so those are
     * read from it rather than worked out again.
     */
    public static function compute(EventConfiguration $config): self
    {
        // The breakdown's bonus total already works out the youth, emergency
        // power and satellite bonuses, so the figures below reuse them.
        return $config->withBonusesWorkedOutOnce(function () use ($config): self {
            $breakdown = $config->scoreBreakdown();

            return new self(
                breakdown: $breakdown,
                powerMultiplier: $breakdown->line('power_multiplier')?->value ?? (int) $config->calculatePowerMultiplier(),
                qsoScore: $breakdown->line('qso_score')?->value ?? $config->calculateQsoScore(),
                gotaBonus: $breakdown->line('gota_qso')?->value ?? $config->calculateGotaBonus(),
                gotaCoachBonus: $breakdown->line('gota_coach')?->value ?? $config->calculateGotaCoachBonus(),
                bonusScore: $breakdown->line('bonus_points')?->value ?? $config->calculateBonusScore(),
                youthBonus: $config->calculateYouthBonus(),
                emergencyPowerBonus: $config->calculateEmergencyPowerBonus(),
                satelliteBonus: $config->calculateSatelliteBonus(),
            );
        });
    }

    public function total(): int
    {
        return $this->breakdown->total;
    }

    /**
     * Plain values for the cache store, so no class has to be unserialized.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'breakdown' => [
                'total' => $this->breakdown->total,
                'formula' => $this->breakdown->formula,
                'lines' => array_map(fn (ScoreLine $line): array => [
                    'key' => $line->key,
                    'label' => $line->label,
                    'value' => $line->value,
                    'detail' => $line->detail,
                ], $this->breakdown->lines),
                'headline' => array_map(fn (ScoreTerm|string $part): array|string => $part instanceof ScoreTerm
                    ? ['label' => $part->label, 'value' => $part->value, 'anchor' => $part->anchor]
                    : $part, $this->breakdown->headline),
            ],
            'power_multiplier' => $this->powerMultiplier,
            'qso_score' => $this->qsoScore,
            'gota_bonus' => $this->gotaBonus,
            'gota_coach_bonus' => $this->gotaCoachBonus,
            'bonus_score' => $this->bonusScore,
            'youth_bonus' => $this->youthBonus,
            'emergency_power_bonus' => $this->emergencyPowerBonus,
            'satellite_bonus' => $this->satelliteBonus,
        ];
    }

    /**
     * @param  array<string, mixed>  $data  As returned by toArray().
     */
    public static function fromArray(array $data): self
    {
        $breakdown = $data['breakdown'];

        return new self(
            breakdown: new ScoreBreakdown(
                total: $breakdown['total'],
                lines: array_map(fn (array $line): ScoreLine => new ScoreLine(
                    $line['key'],
                    $line['label'],
                    $line['value'],
                    $line['detail'],
                ), $breakdown['lines']),
                formula: $breakdown['formula'],
                headline: array_map(fn (array|string $part): ScoreTerm|string => is_array($part)
                    ? new ScoreTerm($part['label'], $part['value'], $part['anchor'])
                    : $part, $breakdown['headline']),
            ),
            powerMultiplier: $data['power_multiplier'],
            qsoScore: $data['qso_score'],
            gotaBonus: $data['gota_bonus'],
            gotaCoachBonus: $data['gota_coach_bonus'],
            bonusScore: $data['bonus_score'],
            youthBonus: $data['youth_bonus'],
            emergencyPowerBonus: $data['emergency_power_bonus'],
            satelliteBonus: $data['satellite_bonus'],
        );
    }
}
