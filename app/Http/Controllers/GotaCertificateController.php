<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <ckoval7@gmail.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Http\Controllers;

use App\Enums\GotaCertificateDesign;
use App\Models\EventConfiguration;
use App\Models\OperatingSession;
use App\Services\EventContextService;
use App\Services\GotaCertificateService;
use App\Support\StationMode;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GOTA operator certificates, from Reports (everyone, or one operator) and
 * from the GOTA logging screen (the operator at the radio).
 */
class GotaCertificateController extends Controller
{
    public function __construct(
        protected GotaCertificateService $certificates,
        protected EventContextService $eventContextService,
    ) {}

    /**
     * Certificates for the active event, one per page. An `operator` query
     * value (a key from the operator list) limits it to that person, and a
     * `design` value previews another design than the one in Site Branding.
     */
    public function index(Request $request): Response
    {
        $config = $this->eventContextService->getEventConfiguration();

        if ($config === null) {
            abort(404);
        }

        return $this->stream(
            $config,
            $request->string('operator')->toString() ?: null,
            GotaCertificateDesign::tryFrom($request->string('design')->toString()),
        );
    }

    /**
     * One operator's certificate, opened from a GOTA logging session.
     *
     * Only the session's own operator, on a browser allowed to use the
     * station, can open it; the certificate covers that operator's GOTA
     * contacts across the whole event.
     */
    public function session(Request $request, OperatingSession $operatingSession): Response
    {
        if ($operatingSession->operator_user_id !== $request->user()->id
            || ! StationMode::allowsStation($operatingSession->station_id)) {
            abort(403);
        }

        $station = $operatingSession->station;
        $operator = $request->string('operator')->toString();

        if (! $station->is_gota || $operator === '' || $station->eventConfiguration === null) {
            abort(404);
        }

        return $this->stream($station->eventConfiguration, $operator);
    }

    private function stream(EventConfiguration $config, ?string $operatorKey, ?GotaCertificateDesign $design = null): Response
    {
        $rendered = $this->certificates->pdf($config, $operatorKey, $design);

        if ($rendered === null) {
            abort(404);
        }

        return $rendered['pdf']->stream($rendered['filename']);
    }
}
