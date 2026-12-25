<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Contracts;

use App\Exceptions\ListenerProtocolException;

/**
 * Splits one client's byte stream into messages.
 */
interface TcpMessageDecoder
{
    /**
     * Add bytes read from the connection and return every message they complete.
     *
     * @return list<string>
     *
     * @throws ListenerProtocolException When the bytes can't be this protocol's traffic
     */
    public function feed(string $bytes): array;
}
