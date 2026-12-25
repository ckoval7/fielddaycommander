<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services\Fdserver;

use App\Contracts\TcpLoggerServer;
use App\DTOs\ExternalContactDto;
use App\DTOs\ExternalRadioInfoDto;
use App\Exceptions\InvalidExternalContactException;
use App\Exceptions\OutOfPeriodContactException;
use App\Models\EventConfiguration;
use App\Services\BandResolverService;
use App\Services\DuplicateCheckService;
use App\Services\ExternalContactHandler;
use App\Services\ModeResolverService;
use App\Services\StationResolverService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The protocol of W1HKJ's fdserver.tcl, without the sockets. fldigi's Field
 * Day Logging window is its main client.
 *
 * Commands and answers are lines of text:
 *
 *   LOGON W1AW 40,DIG    LOGON_OK callsign class multiplier section
 *   DUPCHECK K1ABC       DUP or NODUP
 *   ADD K1ABC CT 2A      ACCEPT or REJECT
 *   LOGOFF               LOGOFF_OK
 *
 * and every client is sent SCORE and WORKED as they change. What fldigi
 * does with them (src/logbook/fd_logger.cxx) shapes this class:
 *
 * - It reads the answer to DUPCHECK 50 ms after asking and takes none as
 *   "not a dupe", so answers must not wait on anything else.
 * - It ignores ACCEPT and REJECT, and never sends a contact again.
 * - It only learns the server is gone from QUIT. Without it, fldigi keeps
 *   writing contacts to a dead connection.
 * - It needs LOGON_OK at the start of a read, so a client is sent nothing
 *   before it.
 *
 * Unlike fdserver, two operators can log on to the same band and mode: a
 * GOTA station or another program may well be there too.
 */
class FdserverServer implements TcpLoggerServer
{
    public const SOURCE = 'fdserver';

    /**
     * Seconds between telling the UDP ADIF listener who is operating, inside
     * the five minutes ExternalContactHandler remembers it.
     */
    private const OPERATOR_INTERVAL_SECONDS = 60;

    /** @var array<int, string> IP address of each connected client */
    private array $addresses = [];

    /** @var array<int, FdserverLogon> Logged-on clients */
    private array $logons = [];

    /** @var list<array{?int, string}> */
    private array $outbox = [];

    private ?string $sentScore = null;

    private ?string $sentWorked = null;

    private int $operatorsSharedAt = 0;

    private FdserverScoreboard $scoreboard;

    public function __construct(
        private EventConfiguration $config,
        private ExternalContactHandler $handler,
        private FldigiContactMerger $merger,
        private DuplicateCheckService $dupes,
        private BandResolverService $bands,
        private ModeResolverService $modes,
        private StationResolverService $stations,
    ) {
        $this->scoreboard = new FdserverScoreboard($config);
    }

    public function connect(int $clientId, string $peer): void
    {
        $address = trim((string) preg_replace('/:\d+$/', '', $peer), '[]');
        $this->addresses[$clientId] = (string) preg_replace('/^::ffff:/i', '', $address);
    }

    public function disconnect(int $clientId): void
    {
        $this->logOff($clientId);
        unset($this->addresses[$clientId]);
    }

    public function receive(int $clientId, string $raw): void
    {
        match (strtoupper(explode(' ', $raw)[0])) {
            'LOGON' => $this->logOn($clientId, $raw),
            'LOGOFF' => $this->answerLogOff($clientId),
            'DUPCHECK' => $this->checkDupe($clientId, $raw),
            'ADD' => $this->addContact($clientId, $raw),
            default => null,
        };
    }

    public function tick(): void
    {
        if ($this->logons === []) {
            return;
        }

        if (time() - $this->operatorsSharedAt >= self::OPERATOR_INTERVAL_SECONDS) {
            $this->shareOperators();
        }

        $this->scoreboard->refresh();
        $score = $this->scoreboard->scoreLine();
        $worked = $this->scoreboard->workedLine($this->logons);

        if ($score !== $this->sentScore) {
            $this->sendToLoggedOn($score);
            $this->sentScore = $score;
        }

        if ($worked !== $this->sentWorked) {
            $this->sendToLoggedOn($worked);
            $this->sentWorked = $worked;
        }
    }

    public function shutDown(): void
    {
        $this->outbox[] = [null, 'QUIT'];
    }

    /**
     * @return list<array{?int, string|list<string>}>
     */
    public function drainOutbox(): array
    {
        $outbox = $this->outbox;
        $this->outbox = [];

        return $outbox;
    }

    private function logOn(int $clientId, string $line): void
    {
        $logon = FdserverLogon::parse($line);

        if ($logon === null) {
            Log::info('fldigi Field Day server refused a logon', [
                'line' => mb_substr($line, 0, 80),
                'from' => $this->addresses[$clientId] ?? null,
            ]);
            $this->reply($clientId, 'LOGON_DENIED');

            return;
        }

        $this->logons[$clientId] = $logon;
        $this->shareOperators();

        $this->scoreboard->refresh();
        $this->reply($clientId, $this->logonAnswer());
        $this->reply($clientId, $this->scoreboard->scoreLine());
        $this->reply($clientId, $this->scoreboard->workedLine($this->logons));
    }

    /**
     * fldigi crashes on a missing call, class or multiplier, and takes what
     * it's sent as its own Field Day call, class and section.
     */
    private function logonAnswer(): string
    {
        $config = EventConfiguration::query()->with(['section', 'operatingClass'])->findOrFail($this->config->id);

        return implode(' ', array_map($this->word(...), [
            'LOGON_OK',
            $config->callsign,
            $config->transmitter_count.$config->operatingClass?->code,
            $config->calculatePowerMultiplier(),
            $config->section?->code,
        ]));
    }

    private function word(?string $value): string
    {
        $value = (string) preg_replace('/\s+/', '', (string) $value);

        return $value !== '' ? $value : '-';
    }

    private function answerLogOff(int $clientId): void
    {
        if (! isset($this->logons[$clientId])) {
            $this->reply($clientId, 'LOGOFF_NOP');

            return;
        }

        $this->logOff($clientId);
        $this->reply($clientId, 'LOGOFF_OK');
        // fdclient closes its end when it reads this; fldigi does without it.
        $this->reply($clientId, 'close');
    }

    private function logOff(int $clientId): void
    {
        if (! isset($this->logons[$clientId])) {
            return;
        }

        unset($this->logons[$clientId]);
        $this->shareOperator($this->stationFor($clientId));
    }

    private function checkDupe(int $clientId, string $line): void
    {
        $logon = $this->logons[$clientId] ?? null;
        $callsign = strtoupper(trim(explode(' ', $line)[1] ?? ''));
        $isDupe = $logon !== null && $callsign !== '' && $this->isDupe($clientId, $logon, $callsign);

        $this->reply($clientId, $isDupe ? 'DUP' : 'NODUP');
    }

    private function isDupe(int $clientId, FdserverLogon $logon, string $callsign): bool
    {
        $bandId = $this->bands->resolveByName($logon->band);
        $modeId = $this->modes->resolve($logon->mode);

        if ($bandId === null || $modeId === null) {
            return false;
        }

        $isGota = (bool) $this->stations->find($this->stationFor($clientId), $this->config->id)?->is_gota;

        return $this->dupes->check($callsign, $bandId, $modeId, $this->config->id, $isGota)['is_duplicate'];
    }

    /**
     * Save a contact: "ADD call section class". Band, mode and operator come
     * from the logon and the time is now, since fldigi sends none of them.
     *
     * A dupe is saved and flagged like any other, so ACCEPT means saved.
     */
    private function addContact(int $clientId, string $line): void
    {
        $logon = $this->logons[$clientId] ?? null;

        if ($logon === null) {
            Log::warning('fldigi Field Day server refused a contact from a client that is not logged on', [
                'line' => mb_substr($line, 0, 80),
                'from' => $this->addresses[$clientId] ?? null,
            ]);
            $this->reply($clientId, 'REJECT');

            return;
        }

        // Split on single spaces: fldigi leaves an empty section as two in a row.
        [, $callsign, $section, $class] = array_pad(array_map(trim(...), explode(' ', strtoupper($line))), 4, '');

        $dto = new ExternalContactDto(
            callsign: $callsign,
            timestamp: Carbon::now('UTC'),
            source: self::SOURCE,
            bandName: $logon->band,
            modeName: $logon->mode,
            operatorCallsign: $logon->operator,
            stationIdentifier: $this->stationFor($clientId),
            exchangeClass: $class !== '' ? $class : null,
            sectionCode: $section !== '' ? $section : null,
            modeIsGroup: true,
        );

        $rejectionReason = $this->store($dto);

        $this->recordLastContact($dto, $rejectionReason);
        $this->reply($clientId, $rejectionReason === null ? 'ACCEPT' : 'REJECT');
    }

    /**
     * @return string|null Why the contact was refused, or null when it was saved
     */
    private function store(ExternalContactDto $dto): ?string
    {
        try {
            $this->merger->handleServerContact($dto, $this->config);

            return null;
        } catch (OutOfPeriodContactException) {
            $reason = 'outside event window';
        } catch (InvalidExternalContactException $exception) {
            $reason = $exception->rejectionReason;
        }

        Log::warning('fldigi Field Day server refused a contact', [
            'callsign' => mb_substr($dto->callsign, 0, 40),
            'reason' => $reason,
        ]);

        return $reason;
    }

    /**
     * The station a client logs at, named the way the UDP ADIF listener
     * names fldigi PCs, so both of a PC's feeds land on one station.
     */
    private function stationFor(int $clientId): string
    {
        return mb_substr((string) $this->config->callsign, 0, 30).' @ '.($this->addresses[$clientId] ?? 'unknown');
    }

    private function shareOperators(): void
    {
        $this->operatorsSharedAt = time();

        foreach (array_unique(array_map($this->stationFor(...), array_keys($this->logons))) as $station) {
            $this->shareOperator($station);
        }
    }

    /**
     * Tell the UDP ADIF listener who is operating at a PC, for contacts
     * fldigi sends without an operator. Nobody is named when operators share
     * an address, as they can behind NAT.
     */
    private function shareOperator(string $station): void
    {
        $operators = [];

        foreach ($this->logons as $clientId => $logon) {
            if ($this->stationFor($clientId) === $station) {
                $operators[$logon->operator] = $logon->operator;
            }
        }

        $this->handler->handleRadioInfo(new ExternalRadioInfoDto(
            stationIdentifier: $station,
            source: FldigiContactMerger::UDP_SOURCE,
            operatorCallsign: count($operators) === 1 ? reset($operators) : null,
        ), $this->config);
    }

    /**
     * Show the contact on the External Loggers page as the last one received.
     */
    private function recordLastContact(ExternalContactDto $dto, ?string $rejectionReason): void
    {
        Cache::put('external-logger:'.self::SOURCE.":{$this->config->id}:last-log", [
            'callsign' => mb_substr($dto->callsign, 0, 40),
            'band' => $dto->bandName,
            'mode' => $dto->modeName,
            'qso_time' => $dto->timestamp->toIso8601String(),
            'section' => $dto->sectionCode,
            'source' => self::SOURCE,
            'received_at' => now()->toIso8601String(),
            'accepted' => $rejectionReason === null,
            'rejection_reason' => $rejectionReason,
        ], now()->addDay());
    }

    private function reply(int $clientId, string $line): void
    {
        $this->outbox[] = [$clientId, $line];
    }

    private function sendToLoggedOn(string $line): void
    {
        foreach (array_keys($this->logons) as $clientId) {
            $this->reply($clientId, $line);
        }
    }
}
