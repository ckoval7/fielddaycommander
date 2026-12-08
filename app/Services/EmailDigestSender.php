<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Models\PendingDigestMail;
use App\Notifications\Digest\DigestEntry;
use App\Notifications\Digest\DigestGroup;
use App\Notifications\Digest\Digestible;
use App\Notifications\Digest\EmailDigest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends held emails once the digest window has passed since the first one.
 *
 * Each person gets one email per digest group: the original email when only
 * one is waiting, or a digest listing all of them.
 */
class EmailDigestSender
{
    /**
     * Send every digest whose first email has waited out the window.
     *
     * @return int The number of emails sent
     */
    public function sendDue(): int
    {
        $cutoff = now()->subMinutes((int) config('mail.digest_minutes'));

        $due = PendingDigestMail::query()
            ->select(['notifiable_type', 'notifiable_id', 'digest_group'])
            ->groupBy(['notifiable_type', 'notifiable_id', 'digest_group'])
            ->havingRaw('MIN(created_at) <= ?', [$cutoff])
            ->get();

        $sent = 0;

        foreach ($due as $group) {
            $rows = $this->claim($group->notifiable_type, $group->notifiable_id, $group->digest_group);

            try {
                $sent += $this->send($rows) ? 1 : 0;
            } catch (Throwable $e) {
                Log::error('Failed to send email digest', [
                    'notifiable_type' => $group->notifiable_type,
                    'notifiable_id' => $group->notifiable_id,
                    'digest_group' => $group->digest_group,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    /**
     * Take one person's held emails for a group off the table.
     *
     * Emails held while this runs either make it into this batch or wait for
     * the next one; none are lost.
     *
     * @return Collection<int, PendingDigestMail>
     */
    private function claim(string $notifiableType, int $notifiableId, string $digestGroup): Collection
    {
        return DB::transaction(function () use ($notifiableType, $notifiableId, $digestGroup): Collection {
            $rows = PendingDigestMail::query()
                ->where('notifiable_type', $notifiableType)
                ->where('notifiable_id', $notifiableId)
                ->where('digest_group', $digestGroup)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            PendingDigestMail::query()->whereKey($rows->modelKeys())->delete();

            return $rows;
        });
    }

    /**
     * @param  Collection<int, PendingDigestMail>  $rows
     */
    private function send(Collection $rows): bool
    {
        $notifiable = $rows->first()?->notifiable;

        if (! $notifiable instanceof Model) {
            return false;
        }

        if ($rows->count() === 1) {
            $original = $this->restore($rows->first());

            if ($original !== null) {
                $original->sendImmediately = true;
                $notifiable->notify($original);

                return true;
            }
        }

        $entries = $rows->map(fn (PendingDigestMail $row): DigestEntry => new DigestEntry($row->section, $row->line, $row->url))->all();

        $notifiable->notify(new EmailDigest(DigestGroup::from($rows->first()->digest_group), $entries));

        return true;
    }

    /**
     * Rebuild a held notification, or null when its records are gone.
     *
     * A lone email whose records were deleted since still goes out, as a
     * one-line digest from the line saved when it was held.
     */
    private function restore(PendingDigestMail $row): ?Digestible
    {
        try {
            $notification = unserialize($row->notification);
        } catch (Throwable) {
            return null;
        }

        return $notification instanceof Digestible ? $notification : null;
    }
}
