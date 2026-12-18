<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services\WorldRadioLeague;

use App\Models\EventConfiguration;
use App\Models\WorldRadioLeagueConnection;
use Illuminate\Support\Str;

/**
 * Connecting an event entry to a World Radio League account and choosing
 * the logbook its contacts go to.
 */
class WorldRadioLeagueAccount
{
    /**
     * Check a key with WRL and save it for the event entry. Throws when WRL
     * refuses the key or can't be reached, and nothing is saved.
     */
    public function connect(EventConfiguration $config, string $apiKey): WorldRadioLeagueConnection
    {
        $apiKey = trim($apiKey);
        $account = (new WorldRadioLeagueClient($apiKey))->me();

        $connection = WorldRadioLeagueConnection::firstOrNew(['event_configuration_id' => $config->id]);
        $keyChanged = ! $connection->exists || $connection->api_key !== $apiKey;

        $connection->fill([
            'api_key' => $apiKey,
            'account' => $this->summary($account),
            'checked_at' => now(),
            'paused_until' => null,
            'last_error_code' => null,
            'last_error_message' => null,
        ]);

        // A different account's logbook ids mean nothing to this one.
        if ($keyChanged && data_get($connection->getOriginal('account'), 'uid') !== ($account['uid'] ?? null)) {
            $connection->logbook_id = null;
            $connection->logbook_name = null;
            $connection->live_sync_enabled = false;
        }

        $connection->save();

        return $connection;
    }

    /**
     * Ask WRL again about the saved key (tier, limits, default logbook).
     */
    public function refresh(WorldRadioLeagueConnection $connection): WorldRadioLeagueConnection
    {
        $account = WorldRadioLeagueClient::for($connection)->me();

        $connection->update([
            'account' => $this->summary($account),
            'checked_at' => now(),
        ]);

        return $connection;
    }

    /**
     * The account's logbooks that can take contacts, as id => name.
     *
     * @return array<string, string>
     */
    public function logbooks(WorldRadioLeagueConnection $connection): array
    {
        $options = [];

        foreach (WorldRadioLeagueClient::for($connection)->logbooks() as $logbook) {
            if (! is_string($logbook['id'] ?? null) || ($logbook['isLocked'] ?? false) === true) {
                continue;
            }

            $options[$logbook['id']] = (string) ($logbook['name'] ?? $logbook['id']);
        }

        return $options;
    }

    public function useLogbook(WorldRadioLeagueConnection $connection, string $logbookId, string $name): void
    {
        $connection->update([
            'logbook_id' => $logbookId,
            'logbook_name' => Str::limit($name, 97),
        ]);
    }

    /**
     * Create a logbook for the event in WRL ("2027 Field Day - W1AW") with
     * the event callsign as its default, and send contacts to it.
     */
    public function createEventLogbook(WorldRadioLeagueConnection $connection): void
    {
        $config = $connection->eventConfiguration()->with('event')->firstOrFail();
        $callsign = strtoupper((string) $config->callsign);
        $name = $this->eventLogbookName($config);

        $logbook = WorldRadioLeagueClient::for($connection)->createLogbook(array_filter([
            'name' => $name,
            'description' => 'Contacts from '.$name.', sent by Field Day Commander.',
            'defaultCallSign' => $callsign !== '' ? Str::limit($callsign, 20, '') : null,
        ]));

        $this->useLogbook($connection, (string) $logbook['id'], (string) ($logbook['name'] ?? $name));
    }

    public function eventLogbookName(EventConfiguration $config): string
    {
        $eventName = (string) ($config->event?->name ?? 'Field Day');
        $callsign = strtoupper((string) $config->callsign);

        return Str::limit(trim($eventName.($callsign !== '' ? ' - '.$callsign : '')), 100, '');
    }

    /**
     * The parts of GET /v1/me worth keeping. The login email is left out.
     *
     * @param  array<string, mixed>  $account
     * @return array<string, mixed>
     */
    private function summary(array $account): array
    {
        return [
            'uid' => $account['uid'] ?? null,
            'environment' => $account['environment'] ?? null,
            'membershipTier' => $account['membershipTier'] ?? null,
            'scopes' => $account['scopes'] ?? [],
            'defaultLogbook' => $account['defaultLogbook'] ?? null,
            'limits' => $account['limits'] ?? [],
        ];
    }
}
