<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Contracts;

/**
 * What is waiting to be written to one client of a TCP listener.
 */
interface TcpSendQueue
{
    public function push(string $message): void;

    /**
     * @param  list<string>  $messages
     */
    public function pushFullLog(array $messages): void;

    public function isEmpty(): bool;

    /**
     * Whether more is waiting than a client that is reading would leave.
     */
    public function isOverLimit(): bool;

    /**
     * The encoded bytes to write next.
     */
    public function nextBytes(): string;

    /**
     * Drop bytes the client has been sent.
     */
    public function sent(int $bytes): void;
}
