<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services\Fdserver;

use App\Contracts\TcpMessageDecoder;
use App\Exceptions\ListenerProtocolException;

/**
 * Splits an fdserver connection into lines. fldigi ends them with LF, the
 * Tcl fdclient with CRLF.
 */
class FdserverLineDecoder implements TcpMessageDecoder
{
    /**
     * Longest line kept, in bytes. Real commands are well under 100.
     */
    public const MAX_LINE_BYTES = 4096;

    private string $buffer = '';

    /**
     * @return list<string>
     *
     * @throws ListenerProtocolException When a line is too long to be a command
     */
    public function feed(string $bytes): array
    {
        $lines = explode("\n", $this->buffer.$bytes);
        $this->buffer = (string) array_pop($lines);

        if (strlen($this->buffer) > self::MAX_LINE_BYTES) {
            $this->buffer = '';

            throw new ListenerProtocolException('Line exceeded '.self::MAX_LINE_BYTES.' bytes');
        }

        return array_values(array_filter(
            array_map(fn (string $line): string => rtrim($line, "\r"), $lines),
            fn (string $line): bool => $line !== '',
        ));
    }
}
