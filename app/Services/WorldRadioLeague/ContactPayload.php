<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services\WorldRadioLeague;

use App\Models\Contact;
use App\Models\EventConfiguration;
use App\Services\AdifExporter;
use App\Services\BandResolverService;

/**
 * Turns a contact into the JSON World Radio League's POST /v1/contacts
 * takes. WRL rejects unknown fields, so only its own names are sent.
 *
 * WRL knows 2200m through 23cm. A satellite contact goes out on the band
 * its frequency falls in; anything WRL has no band for can't be sent.
 */
class ContactPayload
{
    /**
     * Our band names that WRL accepts, as WRL wants them.
     *
     * @var list<string>
     */
    public const array SUPPORTED_BANDS = [
        '2200m', '630m', '160m', '80m', '60m', '40m', '30m', '20m', '17m', '15m', '12m', '10m',
        '6m', '4m', '2m', '1.25m', '70cm', '33cm', '23cm',
    ];

    /** WRL's limit on `notes`. */
    private const int NOTES_MAX = 2000;

    public function __construct(
        private readonly AdifExporter $adif,
        private readonly BandResolverService $bands,
    ) {}

    /**
     * The band WRL should get for a contact, or null when WRL has none.
     */
    public function band(Contact $contact): ?string
    {
        $name = $contact->band?->name;

        if ($name === null || $contact->band?->is_satellite || strcasecmp($name, 'Satellite') === 0) {
            $name = $contact->frequency_hz !== null ? $this->bands->nameForFrequencyHz($contact->frequency_hz) : null;
        }

        if ($name === null) {
            return null;
        }

        $name = strtolower($name);

        return in_array($name, self::SUPPORTED_BANDS, true) ? $name : null;
    }

    /**
     * The request body for a contact, or null when WRL has no band for it.
     *
     * @return array<string, mixed>|null
     */
    public function build(EventConfiguration $config, Contact $contact): ?array
    {
        $band = $this->band($contact);

        if ($band === null) {
            return null;
        }

        $isGota = $contact->is_gota_contact && $config->gota_callsign;
        [$mode, $submode] = $this->adif->adifMode($contact->submode, $contact->mode?->category);
        $operator = $isGota ? $contact->gota_operator_callsign : $contact->logger?->call_sign;

        $payload = [
            'programId' => (string) config('services.world_radio_league.program_id'),
            'logbookId' => null,
            'call' => $contact->callsign,
            'timestamp' => $contact->qso_time->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'freq' => $this->frequencyMhz($contact, $band),
            'band' => $band,
            'mode' => $submode ?? $mode ?? 'SSB',
            'stationCallsign' => strtoupper((string) ($isGota ? $config->gota_callsign : $config->callsign)),
            'operator' => $operator ? strtoupper($operator) : null,
            'rstSent' => $contact->rst_sent,
            'rstRcvd' => $contact->rst_received,
            'txPwr' => $contact->power_watts ? (string) $contact->power_watts : null,
            'gridsquare' => $this->grid($contact->grid_square),
            'myGridsquare' => $this->grid($config->grid_square),
            'name' => $contact->contact_name,
            'notes' => $this->notes($contact),
        ];

        return array_filter($payload, fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * Fields to send when correcting a contact already in WRL: everything
     * except programId (create only) and logbookId (can't change).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function forUpdate(array $payload): array
    {
        unset($payload['programId'], $payload['logbookId']);

        return $payload;
    }

    private function frequencyMhz(Contact $contact, string $band): float
    {
        if ($contact->frequency_hz !== null && $contact->frequency_hz > 0) {
            return round($contact->frequency_hz / 1_000_000, 6);
        }

        if ($contact->band !== null && ! $contact->band->is_satellite && $contact->band->frequency_mhz !== null) {
            return (float) $contact->band->frequency_mhz;
        }

        return (float) (BandResolverService::BAND_RANGES_MHZ[$band][0] ?? 0);
    }

    /**
     * Ready a contact for the bulk ADIF file, in memory only (never save it
     * after this). WRL's ADIF import drops CLASS, ARRL_SECT and OPERATOR, so
     * the exchange goes in the comment as it does for live sync, and power
     * and our grid square go as TX_PWR and MY_GRIDSQUARE.
     */
    public function prepareForImport(EventConfiguration $config, Contact $contact): void
    {
        $contact->notes = $this->notes($contact);

        $contact->adif_fields = array_merge(array_filter([
            'TX_PWR' => $contact->power_watts ? (string) $contact->power_watts : null,
            'MY_GRIDSQUARE' => $this->grid($config->grid_square),
        ]), $contact->adif_fields ?? []);
    }

    /**
     * The exchange as worked ("2A EPA") ahead of the operator's notes. WRL
     * has no fields for a contest exchange.
     */
    public function notes(Contact $contact): ?string
    {
        $exchange = trim(($contact->exchange_class ?? '').' '.($contact->section?->code ?? ''));
        $notes = $contact->notes !== null ? trim((string) preg_replace('/\s+/', ' ', $contact->notes)) : '';

        $text = trim(($exchange !== '' ? 'Exchange: '.$exchange : '').($exchange !== '' && $notes !== '' ? '. ' : '').$notes);

        return $text === '' ? null : mb_substr($text, 0, self::NOTES_MAX);
    }

    /**
     * A Maidenhead locator WRL will take (2, 4, 6 or 8 characters), or null.
     */
    private function grid(?string $grid): ?string
    {
        $grid = trim((string) $grid);

        return preg_match('/^[A-Ra-r]{2}(?:[0-9]{2}(?:[A-Xa-x]{2}(?:[0-9]{2})?)?)?$/', $grid) === 1 ? $grid : null;
    }
}
