<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Enums;

enum NotificationCategory: string
{
    case NewSection = 'new_section';
    case Guestbook = 'guestbook';
    case Photos = 'photos';
    case StationStatus = 'station_status';
    case QsoMilestone = 'qso_milestone';
    case Equipment = 'equipment';
    case BulletinReminder = 'bulletin_reminder';
    case ShiftCheckinReminder = 'shift_checkin_reminder';
    case ShiftCheckoutReminder = 'shift_checkout_reminder';
    case WeatherAlert = 'weather_alert';
    case ShiftConfirmation = 'shift_confirmation';
    case HomeMembers = 'home_members';

    /**
     * Get the human-readable label for the category.
     */
    public function label(): string
    {
        return match ($this) {
            self::NewSection => 'New Section',
            self::Guestbook => 'Guestbook',
            self::Photos => 'Photos',
            self::StationStatus => 'Station Status',
            self::QsoMilestone => 'QSO Milestone',
            self::Equipment => 'Equipment',
            self::BulletinReminder => 'Bulletin Reminder',
            self::ShiftCheckinReminder => 'Shift Check-in Reminders',
            self::ShiftCheckoutReminder => 'Shift Check-out Reminders',
            self::WeatherAlert => 'Weather Alerts',
            self::ShiftConfirmation => 'Shift Confirmations',
            self::HomeMembers => 'Members Operating From Home',
        };
    }

    /**
     * Get the icon name for the category.
     */
    public function icon(): string
    {
        return match ($this) {
            self::NewSection => 'phosphor-globe',
            self::Guestbook => 'phosphor-book-open',
            self::Photos => 'phosphor-image',
            self::StationStatus => 'phosphor-cell-signal-high',
            self::QsoMilestone => 'phosphor-trophy',
            self::Equipment => 'phosphor-wrench',
            self::BulletinReminder => 'phosphor-radio',
            self::ShiftCheckinReminder => 'phosphor-clock',
            self::ShiftCheckoutReminder => 'phosphor-sign-out',
            self::WeatherAlert => 'phosphor-cloud-lightning-duotone',
            self::ShiftConfirmation => 'phosphor-seal-check',
            self::HomeMembers => 'phosphor-house-line',
        };
    }

    /**
     * Get the debounce window in seconds for the category.
     */
    public function debounceSeconds(): int
    {
        return match ($this) {
            self::NewSection => 120,
            self::Guestbook => 180,
            self::Photos => 300,
            self::StationStatus => 120,
            self::QsoMilestone => 0,
            self::Equipment => 300,
            self::BulletinReminder => 0,
            self::ShiftCheckinReminder => 0,
            self::ShiftCheckoutReminder => 0,
            self::WeatherAlert => 0,
            self::ShiftConfirmation => 300,
            self::HomeMembers => 300,
        };
    }

    /**
     * Get the batched title for this category when count exceeds 1, or null to keep the original.
     */
    public function batchedTitle(int $count): ?string
    {
        return match ($this) {
            self::NewSection => "{$count} New Sections Worked!",
            self::ShiftConfirmation => "{$count} Shift Check-ins to Confirm",
            self::HomeMembers => "{$count} Members Joined From Home",
            default => null,
        };
    }

    /**
     * Get a description of what this notification category is about.
     */
    public function description(): string
    {
        return match ($this) {
            self::NewSection => 'When a new ARRL/RAC section is worked',
            self::Guestbook => 'New guestbook entries',
            self::Photos => 'New photos uploaded to gallery',
            self::StationStatus => 'Station becomes available or occupied',
            self::QsoMilestone => 'QSO count milestones (every 50)',
            self::Equipment => 'Equipment status changes',
            self::BulletinReminder => 'Bulletin transmission reminders',
            self::ShiftCheckinReminder => 'Reminders before your scheduled shifts',
            self::ShiftCheckoutReminder => 'Reminders when you forget to check out of a shift',
            self::WeatherAlert => 'NWS and manual weather alerts',
            self::ShiftConfirmation => 'Volunteer check-ins waiting for manager confirmation',
            self::HomeMembers => 'Members joining the club score from home',
        };
    }
}
