<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services\WorldRadioLeague;

use App\Models\WorldRadioLeagueConnection;
use App\Support\UserAgent;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * World Radio League's logbook API (v1), called only from the server: WRL
 * sends no CORS headers and the key must never reach a browser.
 *
 * Every call has short timeouts, since the field site's connection may be
 * slow or gone. Failures throw WorldRadioLeagueException.
 */
class WorldRadioLeagueClient
{
    /** Logbook list pages to read before giving up (100 logbooks each). */
    private const int MAX_LOGBOOK_PAGES = 5;

    public function __construct(private readonly string $apiKey) {}

    public static function for(WorldRadioLeagueConnection $connection): self
    {
        return new self((string) $connection->api_key);
    }

    /**
     * The key's account: environment, tier, limits and default logbook.
     *
     * @return array<string, mixed>
     */
    public function me(): array
    {
        return $this->data($this->send('get', '/v1/me'));
    }

    /**
     * The account's logbooks, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function logbooks(): array
    {
        $logbooks = [];
        $cursor = null;

        for ($page = 0; $page < self::MAX_LOGBOOK_PAGES; $page++) {
            $response = $this->send('get', '/v1/logbooks', array_filter(['limit' => 100, 'cursor' => $cursor]));
            array_push($logbooks, ...array_values((array) $response->json('data', [])));

            $cursor = $response->json('meta.nextCursor');
            if (! is_string($cursor) || $cursor === '') {
                break;
            }
        }

        return $logbooks;
    }

    /**
     * @param  array<string, string>  $attributes
     * @return array<string, mixed>
     */
    public function createLogbook(array $attributes): array
    {
        return $this->data($this->send('post', '/v1/logbooks', $attributes));
    }

    /**
     * Log one contact. Returns the stored contact (with its WRL id).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createContact(array $payload): array
    {
        return $this->data($this->send('post', '/v1/contacts', $payload));
    }

    /**
     * Correct a contact; only the fields sent change.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateContact(string $id, array $payload): array
    {
        return $this->data($this->send('patch', '/v1/contacts/'.rawurlencode($id), $payload));
    }

    public function deleteContact(string $id): void
    {
        $this->send('delete', '/v1/contacts/'.rawurlencode($id));
    }

    /**
     * Reserve a bulk ADIF import. Returns the import with `upload.url`.
     *
     * @return array<string, mixed>
     */
    public function startImport(?string $logbookId): array
    {
        return $this->data($this->send('post', '/v1/imports', array_filter([
            'programId' => config('services.world_radio_league.program_id'),
            'logbookId' => $logbookId,
        ])));
    }

    /**
     * PUT the ADIF file to the upload URL WRL handed out. That URL carries
     * its own token, so the API key is not sent.
     */
    public function uploadImportFile(string $url, string $adif): void
    {
        try {
            $response = Http::withUserAgent(UserAgent::value())
                ->connectTimeout(10)
                ->timeout(60)
                ->withBody($adif, 'text/plain')
                ->put($url);
        } catch (ConnectionException $e) {
            throw WorldRadioLeagueException::network($e->getMessage());
        }

        if ($response->failed()) {
            throw WorldRadioLeagueException::fromResponse($response);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function import(string $id): array
    {
        return $this->data($this->send('get', '/v1/imports/'.rawurlencode($id)));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function send(string $method, string $path, array $body = []): Response
    {
        $options = match (true) {
            $method === 'get' => ['query' => $body],
            $body === [] => [],
            default => ['json' => $body],
        };

        try {
            $response = $this->request()->send(strtoupper($method), $path, $options);
        } catch (ConnectionException $e) {
            throw WorldRadioLeagueException::network($e->getMessage());
        }

        if ($response->failed()) {
            throw WorldRadioLeagueException::fromResponse($response);
        }

        return $response;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl((string) config('services.world_radio_league.url'))
            ->withToken($this->apiKey)
            ->withUserAgent(UserAgent::value())
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(15);
    }

    /**
     * @return array<string, mixed>
     */
    private function data(Response $response): array
    {
        $data = $response->json('data');

        return is_array($data) ? $data : [];
    }
}
