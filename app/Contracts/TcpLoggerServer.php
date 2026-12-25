<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Contracts;

/**
 * A logging program's network server protocol, without the sockets. The
 * listener command moves the bytes and drains what the server wants to send.
 */
interface TcpLoggerServer
{
    /**
     * A client connected from $peer ("address:port").
     */
    public function connect(int $clientId, string $peer): void;

    public function disconnect(int $clientId): void;

    /**
     * Handle one message from a client.
     */
    public function receive(int $clientId, string $raw): void;

    /**
     * Called about once a second, to send clients what changed elsewhere.
     */
    public function tick(): void;

    /**
     * The listener is stopping: queue anything clients should hear first.
     */
    public function shutDown(): void;

    /**
     * Take the messages waiting to be sent.
     *
     * @return list<array{?int, string|list<string>}> [client id or null for everyone, message or full log]
     */
    public function drainOutbox(): array;
}
