<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Console\Commands;

use App\Contracts\TcpMessageDecoder;
use App\Contracts\TcpSendQueue;
use App\Models\EventConfiguration;
use App\Services\ExternalContactHandler;
use App\Services\ExternalLoggerManager;
use App\Services\N3fjp\N3fjpContactMapper;
use App\Services\N3fjp\N3fjpFrameDecoder;
use App\Services\N3fjp\N3fjpLogSync;
use App\Services\N3fjp\N3fjpSendQueue;
use App\Services\N3fjp\N3fjpServer;

/**
 * Serves N3FJP's TCP network feature, so N3FJP Field Day and Winter Field
 * Day Contest Log stations log straight into the event as network clients.
 * A full log goes out as each client reads it.
 */
class N3fjpListenCommand extends BaseTcpListenerCommand
{
    protected $signature = 'external-logger:n3fjp {--event= : Event configuration ID (auto-detects active event if omitted)}';

    protected $description = 'Act as an N3FJP network server so N3FJP contest logs can log into the event';

    public function getType(): string
    {
        return 'n3fjp';
    }

    public function handle(ExternalLoggerManager $manager, ExternalContactHandler $handler, N3fjpContactMapper $mapper): int
    {
        return $this->runListener($manager, function (EventConfiguration $config) use ($handler, $mapper): N3fjpServer {
            $server = new N3fjpServer($config, new N3fjpLogSync($config, $mapper), $mapper, $handler);
            $server->boot();

            return $server;
        });
    }

    protected function serverLabel(): string
    {
        return 'N3FJP server';
    }

    protected function newDecoder(): TcpMessageDecoder
    {
        return new N3fjpFrameDecoder;
    }

    protected function newSendQueue(): TcpSendQueue
    {
        return new N3fjpSendQueue(self::MAX_PENDING_BYTES);
    }
}
