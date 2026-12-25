<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services\Fdserver;

use App\Contracts\TcpSendQueue;

/**
 * Lines waiting to be written to one fdserver client, ended with CRLF as
 * fdserver's own Tcl sockets do.
 */
final class FdserverSendQueue implements TcpSendQueue
{
    /**
     * Bytes waiting for one client before it is dropped as stalled: hundreds
     * of score updates it hasn't read.
     */
    public const LIMIT_BYTES = 262_144;

    private string $waiting = '';

    public function push(string $message): void
    {
        $this->waiting .= $message."\r\n";
    }

    /**
     * @param  list<string>  $messages
     */
    public function pushFullLog(array $messages): void
    {
        foreach ($messages as $message) {
            $this->push($message);
        }
    }

    public function isEmpty(): bool
    {
        return $this->waiting === '';
    }

    public function isOverLimit(): bool
    {
        return strlen($this->waiting) > self::LIMIT_BYTES;
    }

    public function nextBytes(): string
    {
        return $this->waiting;
    }

    public function sent(int $bytes): void
    {
        $this->waiting = (string) substr($this->waiting, $bytes);
    }
}
