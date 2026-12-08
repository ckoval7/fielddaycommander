<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Notifications\Digest;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Several held emails sent to one person as a single message.
 */
class EmailDigest extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<int, DigestEntry>  $entries  In the order they happened
     */
    public function __construct(
        public DigestGroup $group,
        public array $entries,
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
        $count = count($this->entries);

        $message = (new MailMessage)
            ->subject($this->group->subject($count))
            ->greeting("Hello {$notifiable->first_name},")
            ->line($this->group->intro($count));

        foreach ($this->sections() as $section => $lines) {
            $message->line("**{$section}**");

            foreach ($lines as $line) {
                $message->line("- {$line}");
            }
        }

        $url = collect($this->entries)->pluck('url')->filter()->last();

        if ($url !== null) {
            $message->action($this->group->actionLabel(), $url);
        }

        return $message;
    }

    /**
     * Lines grouped under their section, sections in the order first seen.
     *
     * @return array<string, array<int, string>>
     */
    private function sections(): array
    {
        $sections = [];

        foreach ($this->entries as $entry) {
            $sections[$entry->section][] = $entry->line;
        }

        return $sections;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'group' => $this->group->value,
            'count' => count($this->entries),
        ];
    }
}
