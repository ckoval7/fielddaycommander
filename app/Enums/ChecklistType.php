<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Enums;

enum ChecklistType: string
{
    case SafetyOfficer = 'safety_officer';
    case SiteResponsibilities = 'site_responsibilities';
    case General = 'general';

    /**
     * Get the human-readable label for the checklist type.
     */
    public function label(): string
    {
        return match ($this) {
            self::SafetyOfficer => 'Safety Officer',
            self::SiteResponsibilities => 'Site Responsibilities',
            self::General => 'General Safety',
        };
    }

    /**
     * Get the bonus points awarded for completing this checklist type.
     */
    public function bonusPoints(): int
    {
        return match ($this) {
            self::SafetyOfficer => 100,
            self::SiteResponsibilities => 50,
            self::General => 0,
        };
    }

    /**
     * The code of the bonus this checklist earns, or null for a checklist
     * that doesn't earn one.
     */
    public function bonusTypeCode(): ?string
    {
        return match ($this) {
            self::SafetyOfficer => 'safety_officer',
            self::SiteResponsibilities => 'site_responsibilities',
            self::General => null,
        };
    }

    /**
     * Whether completing this checklist earns a bonus.
     */
    public function earnsBonus(): bool
    {
        return $this->bonusTypeCode() !== null;
    }
}
