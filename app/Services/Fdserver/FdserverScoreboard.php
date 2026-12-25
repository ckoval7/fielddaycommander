<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services\Fdserver;

use App\Models\Contact;
use App\Models\EventConfiguration;
use App\Models\OperatingSession;
use Illuminate\Support\Carbon;

/**
 * The score and the grid of contacts and operators by band and mode that
 * fdserver pushes to its clients, for the whole event.
 */
class FdserverScoreboard
{
    /**
     * Seconds the score and counts are kept while no contact changes, so a
     * power change still shows up without rescoring every second.
     */
    private const REFRESH_SECONDS = 30;

    /**
     * fdserver's grid, in its order.
     *
     * @var list<int>
     */
    private const GRID_BANDS = [160, 80, 40, 20, 17, 15, 12, 10, 6, 2, 220, 440];

    /** @var array<string, string> Mode name => fdserver's mode group */
    private const MODE_GROUPS = ['CW' => 'CW', 'Digital' => 'DIG', 'Phone' => 'PHONE'];

    private ?string $contactsVersion = null;

    private int $refreshedAt = 0;

    private int $score = 0;

    /** @var array<string, int> Contact count by "band|group" */
    private array $counts = [];

    public function __construct(private EventConfiguration $config) {}

    /**
     * Read the event again if its contacts changed.
     */
    public function refresh(): void
    {
        $version = $this->contactsVersion();

        if ($version === $this->contactsVersion && time() - $this->refreshedAt < self::REFRESH_SECONDS) {
            return;
        }

        // A fresh copy: the listener runs for days and models remember relations.
        $this->score = EventConfiguration::query()->findOrFail($this->config->id)->calculateQsoScore();
        $this->counts = $this->countContacts();
        $this->contactsVersion = $version;
        $this->refreshedAt = time();
    }

    /**
     * The QSO points times the power multiplier, which is what fdserver
     * calls the score. Bonus points aren't in it.
     */
    public function scoreLine(): string
    {
        return "SCORE {$this->score}";
    }

    /**
     * Every band and mode with its contact count and operators.
     *
     * fldigi finds the operator by the space after the count, so the space
     * is sent even when nobody is there.
     *
     * @param  iterable<FdserverLogon>  $logons  Operators logged on through this server
     */
    public function workedLine(iterable $logons): string
    {
        $operators = $this->sessionOperators();

        foreach ($logons as $logon) {
            $operators["{$logon->band}|{$logon->modeGroup}"][$logon->operator] = $logon->operator;
        }

        $cells = [];

        foreach (self::GRID_BANDS as $band) {
            foreach (self::MODE_GROUPS as $group) {
                $key = FdserverLogon::BANDS[$band].'|'.$group;
                $cells[] = sprintf('{%d %s %d %s}', $band, $group, $this->counts[$key] ?? 0, implode(',', $operators[$key] ?? []));
            }
        }

        return 'WORKED '.implode(' ', $cells);
    }

    /**
     * A value that changes whenever a contact is added, edited or deleted.
     */
    private function contactsVersion(): string
    {
        $contacts = Contact::withTrashed()
            ->where('event_configuration_id', $this->config->id)
            ->toBase()
            ->selectRaw('COUNT(*) as total, COUNT(deleted_at) as deleted, MAX(updated_at) as changed_at')
            ->first();

        // Timestamps are whole seconds, so an edit in the same second as the
        // last one looks the same until that second has passed.
        $isRecent = $contacts->changed_at !== null && Carbon::parse($contacts->changed_at)->gte(now()->subSecond());

        return implode('|', [$contacts->total, $contacts->deleted, $contacts->changed_at, $isRecent ? 'recent' : 'settled']);
    }

    /**
     * @return array<string, int>
     */
    private function countContacts(): array
    {
        $rows = Contact::query()
            ->where('contacts.event_configuration_id', $this->config->id)
            ->where('contacts.is_duplicate', false)
            ->join('bands', 'bands.id', '=', 'contacts.band_id')
            ->join('modes', 'modes.id', '=', 'contacts.mode_id')
            ->groupBy('bands.name', 'modes.name')
            ->toBase()
            ->selectRaw('bands.name as band, modes.name as mode, COUNT(*) as total')
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $counts[$row->band.'|'.(self::MODE_GROUPS[$row->mode] ?? '')] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * Who is operating elsewhere in Field Day Commander. Sessions this
     * server's own contacts opened are left out: the logons cover them.
     *
     * @return array<string, array<string, string>> Callsigns by "band|group"
     */
    private function sessionOperators(): array
    {
        $sessions = OperatingSession::query()
            ->active()
            ->where('is_transcription', false)
            ->where(fn ($query) => $query->whereNull('external_source')->orWhere('external_source', '!=', FdserverServer::SOURCE))
            ->whereNotNull('operator_user_id')
            ->whereHas('station', fn ($query) => $query->where('event_configuration_id', $this->config->id))
            ->with(['band', 'mode', 'operator'])
            ->orderBy('id')
            ->get();

        $operators = [];

        foreach ($sessions as $session) {
            $callsign = (string) preg_replace('~[^A-Z0-9/]~', '', strtoupper((string) $session->operator?->call_sign));

            if ($callsign !== '') {
                $operators[$session->band?->name.'|'.(self::MODE_GROUPS[$session->mode?->name] ?? '')][$callsign] = $callsign;
            }
        }

        return $operators;
    }
}
