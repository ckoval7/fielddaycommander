<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Exceptions;

use RuntimeException;

/**
 * A stored file could not be read or copied out while hosting staff were
 * taking it down.
 */
class ContentTakedownException extends RuntimeException {}
