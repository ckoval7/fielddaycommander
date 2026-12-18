<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services\WorldRadioLeague;

use App\Models\Contact;
use App\Models\EventConfiguration;
use App\Models\WorldRadioLeagueConnection;
use App\Models\WorldRadioLeagueContactSync;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Sends an event's new, changed and removed contacts to World Radio League.
 *
 * Contacts reach the log by many paths (the logging page, the offline queue,
 * external loggers, ADIF import, dupe re-checks), some without model events,
 * so this works from the log itself: a contact needs sending when its
 * updated_at differs from the one last sent. A scheduled pass runs every
 * minute and stops at the first sign the connection is down, so logging
 * never waits on it and it catches up once the internet is back.
 */
class LiveSync
{
    /** Writes per pass: WRL allows 60 a minute. */
    public const int WRITES_PER_PASS = 50;

    /** Seconds a pass may spend before leaving the rest for the next one. */
    public const int SECONDS_PER_PASS = 45;

    /** How long to stop trying after WRL refuses the key or account. */
    private const int ACCOUNT_PROBLEM_PAUSE_MINUTES = 15;

    /** Codes that mean the chosen logbook can't take contacts. */
    private const array LOGBOOK_CODES = ['LOGBOOK_REQUIRED', 'CONFLICT'];

    private int $sent = 0;

    private int $removed = 0;

    private int $refused = 0;

    public function __construct(private readonly ContactPayload $payloads) {}

    /**
     * One pass for one connection.
     *
     * @return array{sent: int, removed: int, refused: int, stopped: ?string}
     */
    public function run(WorldRadioLeagueConnection $connection, int $maxWrites = self::WRITES_PER_PASS): array
    {
        $this->sent = $this->removed = $this->refused = 0;
        $stopped = null;

        if (! $connection->live_sync_enabled || $connection->logbook_id === null || $connection->isPaused()) {
            return $this->result('not_ready');
        }

        $client = WorldRadioLeagueClient::for($connection);
        $config = $connection->eventConfiguration;
        $budget = $maxWrites;
        $deadline = microtime(true) + self::SECONDS_PER_PASS;

        try {
            foreach ($this->removals($connection)->limit($budget)->get() as $sync) {
                if (microtime(true) > $deadline) {
                    break;
                }

                $this->remove($client, $sync);
                $budget--;
            }

            if ($budget > 0) {
                foreach ($this->pending($connection)->limit($budget)->get() as $contact) {
                    if (microtime(true) > $deadline) {
                        break;
                    }

                    $this->send($client, $connection, $config, $contact);
                }
            }

            $connection->forceFill(['last_error_code' => null, 'last_error_message' => null]);
        } catch (WorldRadioLeagueException $e) {
            $stopped = $e->errorCode;
            $this->stop($connection, $e);
        }

        if ($this->sent + $this->removed > 0) {
            $connection->last_synced_at = now();
        }

        $connection->save();

        return $this->result($stopped);
    }

    /**
     * Contacts that aren't in WRL as they stand now: never sent, changed
     * since, or restored. Duplicates stay out; WRL would refuse them anyway.
     *
     * @return Builder<Contact>
     */
    public function pending(WorldRadioLeagueConnection $connection): Builder
    {
        return Contact::query()
            ->select('contacts.*')
            ->with(['band', 'mode', 'section', 'logger', 'worldRadioLeagueSync'])
            ->leftJoin('world_radio_league_contact_syncs as wrl', 'wrl.contact_id', '=', 'contacts.id')
            ->where('contacts.event_configuration_id', $connection->event_configuration_id)
            ->where('contacts.is_duplicate', false)
            ->where(fn (Builder $query) => $query
                ->whereNull('wrl.id')
                ->orWhereNull('wrl.contact_updated_at')
                ->orWhereColumn('contacts.updated_at', '!=', 'wrl.contact_updated_at'))
            ->orderBy('contacts.qso_time')
            ->orderBy('contacts.id');
    }

    /**
     * Contacts in WRL that have since been deleted here or turned out to be
     * duplicates.
     *
     * @return Builder<WorldRadioLeagueContactSync>
     */
    public function removals(WorldRadioLeagueConnection $connection): Builder
    {
        return WorldRadioLeagueContactSync::query()
            ->select('world_radio_league_contact_syncs.*')
            ->join('contacts', 'contacts.id', '=', 'world_radio_league_contact_syncs.contact_id')
            ->where('world_radio_league_contact_syncs.event_configuration_id', $connection->event_configuration_id)
            ->whereNotNull('world_radio_league_contact_syncs.wrl_contact_id')
            ->where(fn (Builder $query) => $query
                ->whereNotNull('contacts.deleted_at')
                ->orWhere('contacts.is_duplicate', true))
            ->with('contact');
    }

    private function send(WorldRadioLeagueClient $client, WorldRadioLeagueConnection $connection, EventConfiguration $config, Contact $contact): void
    {
        $sync = $contact->worldRadioLeagueSync ?? new WorldRadioLeagueContactSync([
            'contact_id' => $contact->id,
            'event_configuration_id' => $contact->event_configuration_id,
        ]);

        $payload = $this->payloads->build($config, $contact);

        if ($payload === null) {
            $this->settle($sync, $contact, skipped: WorldRadioLeagueContactSync::SKIPPED_BAND);

            return;
        }

        try {
            if ($sync->wrl_contact_id !== null) {
                $this->update($client, $connection, $sync, $payload);
            } else {
                $payload['logbookId'] = $connection->logbook_id;
                $sync->wrl_contact_id = (string) $client->createContact($payload)['id'];
            }
        } catch (WorldRadioLeagueException $e) {
            if ($e->errorCode === 'DUPLICATE_CONTACT' && $e->existingContactId !== null && $sync->wrl_contact_id === null) {
                // WRL already holds this QSO (a retry, or a bulk upload).
                $sync->wrl_contact_id = $e->existingContactId;
            } elseif ($this->isContactProblem($e)) {
                $this->refused++;
                $this->settle($sync, $contact, skipped: WorldRadioLeagueContactSync::SKIPPED_REFUSED, error: $e);

                return;
            } else {
                throw $e;
            }
        }

        $this->sent++;
        $sync->synced_at = now();
        $this->settle($sync, $contact);
    }

    /**
     * Correct a contact WRL already has. If it was deleted in WRL, log it
     * again instead.
     *
     * @param  array<string, mixed>  $payload
     */
    private function update(WorldRadioLeagueClient $client, WorldRadioLeagueConnection $connection, WorldRadioLeagueContactSync $sync, array $payload): void
    {
        try {
            $client->updateContact((string) $sync->wrl_contact_id, $this->payloads->forUpdate($payload));
        } catch (WorldRadioLeagueException $e) {
            if ($e->status !== 404) {
                throw $e;
            }

            $sync->wrl_contact_id = null;
            $payload['logbookId'] = $connection->logbook_id;
            $sync->wrl_contact_id = (string) $client->createContact($payload)['id'];
        }
    }

    private function remove(WorldRadioLeagueClient $client, WorldRadioLeagueContactSync $sync): void
    {
        try {
            $client->deleteContact((string) $sync->wrl_contact_id);
        } catch (WorldRadioLeagueException $e) {
            if ($e->status !== 404) {
                throw $e;
            }
        }

        $this->removed++;
        $sync->wrl_contact_id = null;
        $sync->synced_at = now();
        $sync->contact_updated_at = $sync->contact?->updated_at;
        $sync->save();
    }

    /**
     * Record that a contact is settled as it stands now: sent, or not
     * sendable until it changes.
     */
    private function settle(WorldRadioLeagueContactSync $sync, Contact $contact, ?string $skipped = null, ?WorldRadioLeagueException $error = null): void
    {
        $sync->contact_updated_at = $contact->updated_at;
        $sync->skipped_reason = $skipped;
        $sync->error_code = $error?->errorCode;
        $sync->error_message = $error !== null ? mb_substr($error->getMessage(), 0, 500) : null;
        $sync->save();
    }

    /**
     * Whether WRL refused this one contact (bad field, or a change that
     * collides with a QSO it holds), rather than the connection or logbook.
     */
    private function isContactProblem(WorldRadioLeagueException $e): bool
    {
        if ($e->isTemporary() || $e->isAccountProblem() || in_array($e->errorCode, self::LOGBOOK_CODES, true)) {
            return false;
        }

        return in_array($e->status, [400, 409, 422], true);
    }

    private function stop(WorldRadioLeagueConnection $connection, WorldRadioLeagueException $e): void
    {
        $connection->last_error_code = $e->errorCode;
        $connection->last_error_message = mb_substr($e->getMessage(), 0, 500);

        if ($e->isRateLimited()) {
            $connection->paused_until = now()->addSeconds($e->retryAfter ?? 60);
        } elseif ($e->isAccountProblem()) {
            $connection->paused_until = now()->addMinutes(self::ACCOUNT_PROBLEM_PAUSE_MINUTES);
        }

        if (! $e->isNetwork()) {
            Log::warning('World Radio League live sync stopped', [
                'event_configuration_id' => $connection->event_configuration_id,
                'code' => $e->errorCode,
                'status' => $e->status,
            ]);
        }
    }

    /**
     * @return array{sent: int, removed: int, refused: int, stopped: ?string}
     */
    private function result(?string $stopped): array
    {
        return ['sent' => $this->sent, 'removed' => $this->removed, 'refused' => $this->refused, 'stopped' => $stopped];
    }
}
