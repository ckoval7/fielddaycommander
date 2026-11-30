<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Enums;

/**
 * Why a backup could not be made or restored. The values are part of the
 * contract with the hosting control plane, which decides what to tell people
 * from the code and never shows the error text, so never rename them.
 */
enum SiteBackupError: string
{
    /** Not a Field Day Commander backup, or an entry is missing or unexpected. */
    case NotABackup = 'not_a_backup';

    /** Made by a newer app, format or schema than this install can read. */
    case NewerVersion = 'newer_version';

    /** --same-key was given and the backup's key isn't this server's. */
    case DifferentKey = 'different_key';

    /** The data didn't load cleanly, or the row counts or checksums don't match. Nothing was changed. */
    case Damaged = 'damaged';

    /** Failed before any data was replaced. */
    case FailedUnchanged = 'failed_unchanged';

    /** Failed after data started to be replaced. The caller must restore a backup. */
    case FailedPartly = 'failed_partly';

    /** --for-check-in was given but this install wasn't restored from a check-out file. */
    case NoCheckout = 'no_checkout';

    /** Anything else, when making a backup or a snapshot. */
    case Failed = 'failed';
}
