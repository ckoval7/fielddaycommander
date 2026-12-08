<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Enums;

/**
 * Where a member's home entry stands with the club it scores for. Only
 * approved entries count toward the club aggregate. Every status can log
 * and export: approval controls the club total, never the member's own entry.
 */
enum ClubMemberStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Removed = 'removed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending approval',
            self::Approved => 'Counts in total',
            self::Removed => 'Removed from total',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Approved => 'success',
            self::Removed => 'neutral',
        };
    }
}
