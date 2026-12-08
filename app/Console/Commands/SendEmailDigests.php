<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Console\Commands;

use App\Services\EmailDigestSender;
use Illuminate\Console\Command;

class SendEmailDigests extends Command
{
    protected $signature = 'mail:send-digests';

    protected $description = 'Send held emails whose digest window has passed';

    public function handle(EmailDigestSender $sender): int
    {
        $sent = $sender->sendDue();

        if ($sent > 0) {
            $this->info("Sent {$sent} digest email(s).");
        }

        return self::SUCCESS;
    }
}
