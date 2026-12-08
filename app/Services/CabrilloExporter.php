<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Exceptions\CabrilloExportException;
use App\Models\Contact;
use App\Models\EventConfiguration;
use Illuminate\Support\Facades\Log;

class CabrilloExporter
{
    /**
     * Longest line the Cabrillo 3.0 spec allows.
     */
    private const MAX_LINE_LENGTH = 75;

    /**
     * Frequency field for a satellite contact logged without a dial frequency.
     * Cabrillo has no satellite designator, so the uplink band is used, and
     * most Field Day satellites (SO-50, the ISS, RS-44) take their uplink on 2m.
     */
    private const SATELLITE_FALLBACK_FREQUENCY = '144';

    /**
     * Build a Cabrillo 3.0 log file for the given event configuration.
     */
    public function export(EventConfiguration $config): string
    {
        $config->loadMissing(['section', 'operatingClass', 'event']);

        if (! $config->section || ! $config->operatingClass) {
            throw new CabrilloExportException('EventConfiguration is missing section or operating class.');
        }

        $lines = $this->isWinterFieldDay($config)
            ? $this->winterFieldDayHeader($config)
            : $this->fieldDayHeader($config);

        $contacts = $config->creditableContacts()
            ->when($config->event?->start_time && $config->event?->end_time, fn ($query) => $query
                ->whereBetween('qso_time', [$config->event->start_time, $config->event->operatingEndsAt()]))
            ->with(['band', 'mode', 'section'])
            ->orderBy('qso_time')
            ->get();

        // A QSO line needs a frequency and mode. External-logger contacts can
        // arrive without either; they score nothing until completed, so they
        // are left out rather than failing the whole export.
        [$complete, $incomplete] = $contacts->partition(
            fn (Contact $contact): bool => $contact->band !== null && $contact->mode !== null
        );

        if ($incomplete->isNotEmpty()) {
            Log::warning('Cabrillo export skipped contacts missing a band or mode', [
                'event_configuration_id' => $config->id,
                'contact_ids' => $incomplete->pluck('id')->all(),
            ]);
        }

        foreach ($complete as $contact) {
            $lines[] = $this->formatQso($config, $contact);
        }

        // The WFDA example log writes the tag with a trailing space.
        $lines[] = $this->isWinterFieldDay($config) ? 'END-OF-LOG: ' : 'END-OF-LOG:';

        return implode("\r\n", $lines)."\r\n";
    }

    /**
     * @return list<string>
     */
    private function fieldDayHeader(EventConfiguration $config): array
    {
        $lines = [
            'START-OF-LOG: 3.0',
            'CREATED-BY: Field Day Commander',
            'CONTEST: '.$config->cabrilloContestName(),
            'CALLSIGN: '.$config->callsign,
            'LOCATION: '.$config->section->code,
            'CATEGORY-OPERATOR: '.$this->operatorCategory($config),
            'CATEGORY-BAND: ALL',
            'CATEGORY-MODE: MIXED',
            'CATEGORY-POWER: '.$this->powerCategory($config->effectiveMaxPowerWatts()),
            'CATEGORY-STATION: '.$this->stationCategory($config->operatingClass->code),
            'CLAIMED-SCORE: '.$config->calculateFinalScore(),
        ];

        if ($config->club_name) {
            $lines[] = 'CLUB: '.$config->club_name;
        }

        // GOTA SOAPBOX lines
        if ($config->has_gota_station && $config->gota_callsign) {
            $gotaCount = $config->contacts()
                ->where('is_gota_contact', true)
                ->where('is_duplicate', false)
                ->count();

            $supervisedCount = $config->contacts()
                ->where('is_gota_contact', true)
                ->where('is_duplicate', false)
                ->whereHas('operatingSession', fn ($q) => $q->where('is_supervised', true))
                ->count();

            $lines[] = 'SOAPBOX: GOTA Station Callsign: '.$config->gota_callsign;
            $lines[] = 'SOAPBOX: GOTA Contacts: '.$gotaCount.' (Supervised: '.$supervisedCount.')';

            // List unique GOTA operators
            $gotaOperators = $config->contacts()
                ->where('is_gota_contact', true)
                ->where('is_duplicate', false)
                ->whereNotNull('gota_operator_first_name')
                ->select('gota_operator_first_name', 'gota_operator_last_name', 'gota_operator_callsign')
                ->distinct()
                ->get();

            if ($gotaOperators->isNotEmpty()) {
                $opList = $gotaOperators->map(function ($op) {
                    $name = trim($op->gota_operator_first_name.' '.$op->gota_operator_last_name);

                    return $op->gota_operator_callsign ? "{$name} ({$op->gota_operator_callsign})" : $name;
                })->all();
                array_push($lines, ...$this->wrappedListLines('SOAPBOX: GOTA Operators:', 'SOAPBOX:', $opList));
            }
        }

        return $lines;
    }

    /**
     * Header for a WFDA log, in the order the WFDA 2027 rules (page 10) show.
     * WFDA does not use SOAPBOX, so none is emitted.
     *
     * @return list<string>
     */
    private function winterFieldDayHeader(EventConfiguration $config): array
    {
        $config->loadMissing('createdBy');

        $lines = [
            'START-OF-LOG: 3.0',
            'CREATED-BY: Field Day Commander',
            'LOCATION: '.$config->section->code,
            'CALLSIGN: '.$config->callsign,
        ];

        if ($config->club_name) {
            $lines[] = 'CLUB: '.$config->club_name;
        }

        $lines[] = 'CONTEST: '.$config->cabrilloContestName();
        $lines[] = 'CATEGORY-POWER: '.$this->winterPowerCategory($config);
        $lines[] = 'CLAIMED-SCORE: '.$config->calculateFinalScore();

        $operators = $this->operatorCallsigns($config);
        if ($operators !== []) {
            array_push($lines, ...$this->wrappedListLines('OPERATORS:', 'OPERATORS:', $operators));
        }

        $contact = $config->createdBy;
        $name = $contact ? trim($contact->first_name.' '.$contact->last_name) : '';
        if ($name !== '') {
            $lines[] = 'NAME: '.$name;
        }

        $lines[] = 'X-EXCHANGE: '.$config->transmitter_count.$config->operatingClass->code;

        if ($contact?->email) {
            $lines[] = 'EMAIL: '.$contact->email;
        }

        return $lines;
    }

    /**
     * Spread a comma-separated list over as many lines as it takes to keep
     * each one within the spec's 75 characters. Lines that continue onto the
     * next end with a comma.
     *
     * @param  list<string>  $items
     * @return list<string>
     */
    private function wrappedListLines(string $firstPrefix, string $continuationPrefix, array $items): array
    {
        $lines = [];
        $current = $firstPrefix;
        $currentHasItems = false;

        foreach ($items as $item) {
            $candidate = $current.($currentHasItems ? ', ' : ' ').$item;

            if ($currentHasItems && mb_strlen($candidate) + 1 > self::MAX_LINE_LENGTH) {
                $lines[] = $current.',';
                $current = $continuationPrefix;
                $candidate = $current.' '.$item;
            }

            $current = $candidate;
            $currentHasItems = true;
        }

        $lines[] = $current;

        return array_map(
            fn (string $line): string => mb_strimwidth($line, 0, self::MAX_LINE_LENGTH),
            $lines,
        );
    }

    private function isWinterFieldDay(EventConfiguration $config): bool
    {
        return $config->cabrilloContestName() === 'WFD';
    }

    /**
     * QRP only when every non-duplicate contact stayed within WFD's ceilings
     * (Phone 10 W, CW/Digital 5 W), else LOW. Contacts without recorded power
     * fall back to the operation's configured maximum.
     */
    private function winterPowerCategory(EventConfiguration $config): string
    {
        $fallbackWatts = $config->plannedMaxPowerWatts();

        $exceeded = $config->contacts()
            ->notDuplicate()
            ->leftJoin('modes', 'modes.id', '=', 'contacts.mode_id')
            ->whereRaw(
                "COALESCE(contacts.power_watts, ?) > CASE WHEN modes.category = 'Phone' THEN 10 ELSE 5 END",
                [$fallbackWatts],
            )
            ->exists();

        if ($exceeded) {
            return 'LOW';
        }

        return $config->hasContacts() || $fallbackWatts <= 5 ? 'QRP' : 'LOW';
    }

    /**
     * Distinct callsigns of the operators who made this event's contacts.
     *
     * @return list<string>
     */
    /**
     * SINGLE-OP for a member's home entry run by one person (one operator in
     * the log and one participant), MULTI-OP otherwise. A club's own entry
     * is always a group effort.
     */
    private function operatorCategory(EventConfiguration $config): string
    {
        $single = $config->isHomeEntry()
            && ($config->participant_count_override ?? 1) <= 1
            && count($this->operatorCallsigns($config)) <= 1;

        return $single ? 'SINGLE-OP' : 'MULTI-OP';
    }

    private function operatorCallsigns(EventConfiguration $config): array
    {
        return $config->contacts()
            ->notDuplicate()
            ->with(['operatingSession.operator', 'logger'])
            ->get()
            ->map(fn (Contact $contact) => $contact->operatingSession?->operator?->call_sign ?? $contact->logger?->call_sign)
            ->filter()
            ->map(fn (string $callsign) => strtoupper($callsign))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Generate the download filename for the log.
     */
    public function filename(EventConfiguration $config): string
    {
        $config->loadMissing('event');

        if ($this->isWinterFieldDay($config)) {
            // WFDA requires the file be named for the callsign used; "/" cannot appear in a filename.
            return str_replace('/', '_', strtoupper($config->callsign)).'.log';
        }

        $callsign = strtolower(str_replace('/', '_', $config->callsign));

        return "{$callsign}-{$config->event->year}-{$config->logFilenameSlug()}.log";
    }

    private function powerCategory(int $watts): string
    {
        if ($watts <= 5) {
            return 'QRP';
        }

        if ($watts <= 100) {
            return 'LOW';
        }

        return 'HIGH';
    }

    private function formatQso(EventConfiguration $config, Contact $contact): string
    {
        // The logged dial frequency in kHz when there is one below 1 GHz;
        // above that Cabrillo uses band designators, which come from the band.
        $dialMhz = $contact->frequency_hz !== null ? $contact->frequency_hz / 1_000_000 : null;
        $freqKhz = $this->cabrilloFrequency(
            $dialMhz !== null && $dialMhz < 1000 ? $dialMhz : $contact->band->frequency_mhz
        );

        if ($freqKhz === 0 && ($contact->is_satellite || $contact->band->is_satellite)) {
            $freqKhz = self::SATELLITE_FALLBACK_FREQUENCY;
        }
        $mode = $this->cabrilloMode($contact->mode->category);
        $date = $contact->qso_time->format('Y-m-d');
        $time = $contact->qso_time->format('Hi');
        $sentClass = $config->transmitter_count.$config->operatingClass->code;
        $sentSection = $config->section->code;

        // Use GOTA callsign for GOTA contacts
        $sentCallsign = ($contact->is_gota_contact && $config->gota_callsign)
            ? $config->gota_callsign
            : $config->callsign;

        $rcvdClass = $contact->exchange_class ?? '';
        $rcvdSection = $contact->section?->code ?? '';

        return sprintf(
            'QSO: %5s %s %s %s %-13s %-4s %-5s %-13s %-4s %-5s',
            $freqKhz,
            $mode,
            $date,
            $time,
            $sentCallsign,
            $sentClass,
            $sentSection,
            $contact->callsign,
            $rcvdClass,
            $rcvdSection
        );
    }

    /**
     * Cabrillo frequency field: kHz below 1.2 GHz, band designators (1.2G, 10G, ...) above it.
     */
    private function cabrilloFrequency(float|string|null $frequencyMhz): int|string
    {
        if ($frequencyMhz === null) {
            return 0;
        }

        $frequencyMhz = (float) $frequencyMhz;

        if ($frequencyMhz < 1000) {
            return (int) round($frequencyMhz * 1000);
        }

        $designators = [
            1240 => '1.2G', 2300 => '2.3G', 3300 => '3.4G', 5650 => '5.7G', 10000 => '10G',
            24000 => '24G', 47000 => '47G', 76000 => '75G', 122250 => '122G', 134000 => '134G', 241000 => '241G',
        ];

        return $designators[(int) $frequencyMhz] ?? ((int) round($frequencyMhz / 1000)).'G';
    }

    private function cabrilloMode(string $category): string
    {
        return match ($category) {
            'CW' => 'CW',
            'Phone' => 'PH',
            default => 'DG',
        };
    }

    private function stationCategory(string $classCode): string
    {
        return match ($classCode) {
            'C', 'M' => 'MOBILE',
            'B', 'D', 'E', 'F', 'H', 'I' => 'FIXED',
            default => 'PORTABLE',
        };
    }
}
