<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A GOTA operator's certificate, emailed with the PDF attached.
 *
 * Sent straight away rather than queued, so the coach at the GOTA station
 * sees whether it went.
 */
class GotaCertificateMail extends Notification
{
    /**
     * @param  array{subject: string, greeting: string, lines: list<string>, sign_off: string, club: string}  $message
     */
    public function __construct(
        public readonly array $message,
        public readonly string $pdf,
        public readonly string $filename,
        public readonly ?string $replyTo = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->message['subject'])
            ->greeting($this->message['greeting'])
            ->salutation($this->message['sign_off']."\n\n".$this->message['club'])
            ->attachData($this->pdf, $this->filename, ['mime' => 'application/pdf']);

        foreach ($this->message['lines'] as $line) {
            $mail->line($line);
        }

        if ($this->replyTo) {
            $mail->replyTo($this->replyTo, $this->message['club']);
        }

        return $mail;
    }
}
