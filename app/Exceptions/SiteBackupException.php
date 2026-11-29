<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Exceptions;

use App\Enums\SiteBackupError;
use RuntimeException;
use Throwable;

/**
 * A backup could not be made or restored. The message is shown to the person
 * running the backup, so it says what went wrong in plain words. The reason
 * is what scripts and the hosting control plane act on.
 */
class SiteBackupException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly SiteBackupError $reason = SiteBackupError::Failed,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
