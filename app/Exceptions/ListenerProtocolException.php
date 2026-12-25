<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Exceptions;

use RuntimeException;

/**
 * A connection to a TCP listener sent something its protocol can't contain.
 */
class ListenerProtocolException extends RuntimeException {}
