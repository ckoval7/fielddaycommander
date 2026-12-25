<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Console\Commands;

use App\Contracts\TcpMessageDecoder;
use App\Contracts\TcpSendQueue;
use App\Models\EventConfiguration;
use App\Services\ExternalLoggerManager;
use App\Services\Fdserver\FdserverLineDecoder;
use App\Services\Fdserver\FdserverSendQueue;
use App\Services\Fdserver\FdserverServer;

/**
 * Serves the protocol of W1HKJ's fdserver, so fldigi's Field Day Logging
 * window and W1HKJ's fdclient can log into the event.
 */
class FdserverListenCommand extends BaseTcpListenerCommand
{
    protected $signature = 'external-logger:fdserver {--event= : Event configuration ID (auto-detects active event if omitted)}';

    protected $description = 'Act as the fdserver Field Day server so fldigi can log into the event';

    public function getType(): string
    {
        return FdserverServer::SOURCE;
    }

    public function handle(ExternalLoggerManager $manager): int
    {
        return $this->runListener(
            $manager,
            fn (EventConfiguration $config): FdserverServer => app()->makeWith(FdserverServer::class, ['config' => $config]),
        );
    }

    protected function serverLabel(): string
    {
        return 'fldigi Field Day server';
    }

    protected function newDecoder(): TcpMessageDecoder
    {
        return new FdserverLineDecoder;
    }

    protected function newSendQueue(): TcpSendQueue
    {
        return new FdserverSendQueue;
    }
}
