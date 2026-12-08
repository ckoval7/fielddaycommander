<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventConfiguration;
use App\Policies\HomeEntryPolicy;
use App\Services\AdifExporter;
use App\Services\CabrilloExporter;
use App\Services\EventContextService;
use App\Services\SubmissionReportService;
use App\Services\WfdEventSummaryService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Controller for generating and downloading Field Day report files.
 *
 * Handles Cabrillo and ADIF log export, the ARRL submission sheet and the
 * Winter Field Day event summary for the active event.
 */
class ReportController extends Controller
{
    public function __construct(
        protected CabrilloExporter $cabrilloExporter,
        protected AdifExporter $adifExporter,
        protected WfdEventSummaryService $wfdEventSummaryService,
        protected SubmissionReportService $submissionReportService,
        protected EventContextService $eventContextService,
    ) {}

    /**
     * Download the Cabrillo log file for the active event.
     */
    public function cabrillo(): StreamedResponse
    {
        return $this->cabrilloFor($this->eventContextService->getEventConfiguration());
    }

    /**
     * Download the Cabrillo log of a member's home entry.
     */
    public function homeEntryCabrillo(Event $event): StreamedResponse
    {
        return $this->cabrilloFor($this->homeEntryConfiguration($event));
    }

    private function cabrilloFor(?EventConfiguration $config): StreamedResponse
    {
        if ($config === null) {
            abort(404);
        }

        $content = $this->cabrilloExporter->export($config);
        $filename = $this->cabrilloExporter->filename($config);

        return response()->streamDownload(
            function () use ($content) {
                echo $content;
            },
            $filename,
            ['Content-Type' => 'text/plain; charset=UTF-8'],
        );
    }

    /**
     * Download the ADIF log for the active event.
     */
    public function adif(): StreamedResponse
    {
        return $this->adifFor($this->eventContextService->getEventConfiguration());
    }

    /**
     * Download the ADIF log of a member's home entry.
     */
    public function homeEntryAdif(Event $event): StreamedResponse
    {
        return $this->adifFor($this->homeEntryConfiguration($event));
    }

    private function adifFor(?EventConfiguration $config): StreamedResponse
    {
        if ($config === null) {
            abort(404);
        }

        $content = $this->adifExporter->export($config);
        $filename = $this->adifExporter->filename($config);

        return response()->streamDownload(
            function () use ($content) {
                echo $content;
            },
            $filename,
            ['Content-Type' => 'text/plain; charset=UTF-8'],
        );
    }

    /**
     * Download the Winter Field Day event summary PDF for the active event.
     *
     * The counterpart of the ARRL submission sheet for rulebooks that do not
     * use it; Field Day events have no such document.
     */
    public function wfdEventSummary(): Response
    {
        $config = $this->eventContextService->getEventConfiguration();

        if ($config === null || $config->usesArrlSubmissionSheet()) {
            abort(404);
        }

        $data = $this->wfdEventSummaryService->getData($config);

        $callsign = strtolower(str_replace('/', '_', $config->callsign));
        $filename = "{$callsign}-{$data['event_year']}-event-summary.pdf";

        return Pdf::loadView('reports.wfd-event-summary-pdf', $data)
            ->setPaper('letter', 'portrait')
            ->stream($filename);
    }

    /**
     * Open the ARRL submission sheet PDF for the active event.
     */
    public function submissionSheet(): Response
    {
        return $this->submissionSheetFor($this->eventContextService->getEventConfiguration());
    }

    /**
     * Open the ARRL submission sheet of a member's home entry.
     */
    public function homeEntrySubmissionSheet(Event $event): Response
    {
        return $this->submissionSheetFor($this->homeEntryConfiguration($event));
    }

    private function submissionSheetFor(?EventConfiguration $config): Response
    {
        if ($config === null) {
            abort(404);
        }

        // The sheet mirrors ARRL's Field Day entry form. Winter Field Day has
        // no paper equivalent — entrants upload a log and tick their objectives
        // on winterfieldday.org — so rendering it there would hand the operator
        // a form no one accepts.
        if (! $config->usesArrlSubmissionSheet()) {
            abort(404);
        }

        $data = $this->submissionReportService->getData($config);

        $callsign = strtolower(str_replace('/', '_', $config->callsign));
        $filename = "{$callsign}-{$config->event->year}-submission-sheet.pdf";

        $pdf = Pdf::loadView('reports.submission-sheet-pdf', $data)
            ->setPaper('letter', 'portrait');

        // The footer's "of N" comes from the expected page count; a long
        // bulletin copy can spill onto extra pages, so render again with
        // the real count when they differ.
        $pdf->render();
        $pageCount = $pdf->getDomPDF()->getCanvas()->get_page_count();

        if ($pageCount !== $data['total_pages']) {
            $pdf = Pdf::loadView('reports.submission-sheet-pdf', ['total_pages' => $pageCount] + $data)
                ->setPaper('letter', 'portrait');
        }

        return $pdf->stream($filename);
    }

    /**
     * The configuration of a home entry the signed-in user may work in (its
     * owner, or an event manager). Any other event is not found here.
     */
    private function homeEntryConfiguration(Event $event): EventConfiguration
    {
        abort_unless($event->isHomeEntry() && $event->eventConfiguration !== null, 404);
        abort_unless(app(HomeEntryPolicy::class)->use(request()->user(), $event), 403);

        return $event->eventConfiguration;
    }
}
