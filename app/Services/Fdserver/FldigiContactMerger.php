<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services\Fdserver;

use App\DTOs\ExternalContactDto;
use App\Models\Contact;
use App\Models\EventConfiguration;
use App\Services\BandResolverService;
use App\Services\ExternalContactHandler;
use App\Services\ExternalLoggerManager;
use App\Services\ModeResolverService;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps one contact when fldigi sends it twice: as an ADIF record over UDP
 * and as an ADD to the Field Day server.
 *
 * The two reach separate listeners within moments of each other, in either
 * order. The UDP record has the frequency, time and reports, so its details
 * win; the ADD only fills in what that record left out. A contact that comes
 * over just one of them is stored as usual.
 */
class FldigiContactMerger
{
    public const UDP_SOURCE = 'udp-adif';

    /**
     * How far apart the two copies can arrive. A second contact with the
     * same station on the same band and mode this soon would be a dupe.
     */
    private const PAIR_WINDOW_SECONDS = 30;

    private const LOCK_SECONDS = 10;

    private const LOCK_WAIT_SECONDS = 3;

    private const LOCK_POLL_MILLISECONDS = 20;

    public function __construct(
        private ExternalContactHandler $handler,
        private ExternalLoggerManager $manager,
        private BandResolverService $bands,
        private ModeResolverService $modes,
    ) {}

    /**
     * Store a contact added through the Field Day server.
     */
    public function handleServerContact(ExternalContactDto $dto, EventConfiguration $config): Contact
    {
        return $this->oneAtATime($dto, $config, function () use ($dto, $config): Contact {
            $twin = $this->twinOf($dto, $config, self::UDP_SOURCE);

            if ($twin === null) {
                return $this->handler->handleContact($dto, $config);
            }

            $contact = $this->handler->fillMissingDetails($twin, $dto, $config);
            Cache::put($this->pairedKey($twin), true, self::PAIR_WINDOW_SECONDS * 2);

            return $contact;
        });
    }

    /**
     * Store a contact received as ADIF over UDP.
     */
    public function handleUdpContact(ExternalContactDto $dto, EventConfiguration $config): Contact
    {
        if (! $this->manager->isEnabled($config->id, FdserverServer::SOURCE)) {
            return $this->handler->handleContact($dto, $config);
        }

        return $this->oneAtATime($dto, $config, function () use ($dto, $config): Contact {
            $twin = $this->twinOf($dto, $config, FdserverServer::SOURCE);

            return $twin === null
                ? $this->handler->handleContact($dto, $config)
                : $this->handler->handleContactKnownAs($twin, $dto, $config);
        });
    }

    /**
     * The contact just stored from the other feed that $dto is a copy of. A
     * server contact that already took its UDP copy has that copy's external
     * id; a UDP contact that took its ADD is remembered in the cache.
     */
    private function twinOf(ExternalContactDto $dto, EventConfiguration $config, string $source): ?Contact
    {
        $bandId = ($dto->frequencyHz ? $this->bands->resolveByFrequencyHz($dto->frequencyHz) : null)
            ?? $this->bands->resolveByName($dto->bandName);
        $modeId = $this->modes->resolve($dto->modeName, $dto->parentModeName);

        return Contact::query()
            ->where('event_configuration_id', $config->id)
            ->where('external_source', $source)
            ->where('callsign', strtoupper(trim($dto->callsign)))
            ->where('created_at', '>=', now()->subSeconds(self::PAIR_WINDOW_SECONDS))
            ->when($source === FdserverServer::SOURCE, fn ($query) => $query->whereNull('external_id'))
            ->when($bandId !== null, fn ($query) => $query->where(fn ($query) => $query->where('band_id', $bandId)->orWhereNull('band_id')))
            ->when($modeId !== null, fn ($query) => $query->where(fn ($query) => $query->where('mode_id', $modeId)->orWhereNull('mode_id')))
            ->orderBy('id')
            ->get()
            ->first(fn (Contact $contact): bool => ! Cache::has($this->pairedKey($contact)));
    }

    /**
     * Run $store while the other listener can't store its copy, so neither
     * misses the other's. When the lock never frees up, store anyway: an
     * extra dupe is better than a lost contact.
     *
     * @param  Closure(): Contact  $store
     */
    private function oneAtATime(ExternalContactDto $dto, EventConfiguration $config, Closure $store): Contact
    {
        $callsign = hash('xxh128', strtoupper(trim($dto->callsign)));
        $lock = Cache::lock("external-logger:fldigi-pair:{$config->id}:{$callsign}", self::LOCK_SECONDS)
            ->betweenBlockedAttemptsSleepFor(self::LOCK_POLL_MILLISECONDS);

        try {
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            return $store();
        }

        try {
            return $store();
        } finally {
            $lock->release();
        }
    }

    private function pairedKey(Contact $contact): string
    {
        return "external-logger:fldigi-paired:{$contact->id}";
    }
}
