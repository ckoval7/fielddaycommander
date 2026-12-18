<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Jobs;

use App\Models\Band;
use App\Models\Contact;
use App\Models\WorldRadioLeagueConnection;
use App\Models\WorldRadioLeagueUpload;
use App\Services\AdifExporter;
use App\Services\WorldRadioLeague\ContactPayload;
use App\Services\WorldRadioLeague\WorldRadioLeagueClient;
use App\Services\WorldRadioLeague\WorldRadioLeagueException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Upload an event's log to World Radio League as one ADIF file: reserve an
 * import, PUT the file, then check back every few seconds (a fresh job each
 * time) until WRL has finished with it.
 */
class UploadToWorldRadioLeague implements ShouldQueue
{
    use Queueable;

    /** WRL's limit on one import file. */
    public const int MAX_BYTES = 10 * 1024 * 1024;

    /** Seconds between status checks. */
    public const int POLL_SECONDS = 5;

    /** Stop checking after this long; WRL's upload window is two hours. */
    public const int GIVE_UP_MINUTES = 180;

    public int $tries = 1;

    public int $timeout = 85;

    public function __construct(public int $uploadId) {}

    public function handle(AdifExporter $adif, ContactPayload $payloads): void
    {
        $upload = WorldRadioLeagueUpload::find($this->uploadId);

        if ($upload === null || $upload->isFinished()) {
            return;
        }

        $connection = WorldRadioLeagueConnection::where('event_configuration_id', $upload->event_configuration_id)->first();

        if ($connection === null) {
            $this->finish($upload, 'failed', 'NOT_CONNECTED', 'Connect this event to World Radio League before uploading.');

            return;
        }

        try {
            if ($upload->import_id === null) {
                $this->start($upload, $connection, $adif, $payloads);
            } else {
                $this->check($upload, $connection);
            }
        } catch (WorldRadioLeagueException $e) {
            $this->handleError($upload, $e);
        } catch (Throwable $e) {
            Log::error('World Radio League upload failed', ['upload_id' => $upload->id, 'exception' => $e]);
            $this->finish($upload, 'failed', 'INTERNAL', 'Field Day Commander couldn\'t prepare the upload.');
        }
    }

    private function start(WorldRadioLeagueUpload $upload, WorldRadioLeagueConnection $connection, AdifExporter $adif, ContactPayload $payloads): void
    {
        $config = $connection->eventConfiguration;

        $contacts = Contact::query()
            ->where('event_configuration_id', $config->id)
            ->where('is_duplicate', false)
            ->with(['band', 'mode', 'section', 'logger'])
            ->orderBy('qso_time')
            ->orderBy('id')
            ->get();

        $sendable = $contacts->filter(function (Contact $contact) use ($payloads, $config): bool {
            $band = $payloads->band($contact);
            $payloads->prepareForImport($config, $contact);

            if ($band !== null && ($contact->band === null || $contact->band->is_satellite)) {
                // ADIF has no satellite band: give the file the band the
                // frequency falls in. In memory only; never saved.
                $contact->setRelation('band', new Band(['name' => $band]));
            }

            return $band !== null;
        });

        $upload->contact_count = $sendable->count();
        $upload->skipped_count = $contacts->count() - $sendable->count();

        if ($sendable->isEmpty()) {
            $this->finish($upload, 'rejected', 'NO_RECORDS', 'There are no contacts to upload after skipping dupes and contacts without a supported band.');

            return;
        }

        $file = $adif->exportContacts($config, $sendable);

        if (strlen($file) > self::MAX_BYTES) {
            $this->finish($upload, 'rejected', 'FILE_TOO_LARGE', 'The ADIF file exceeds the 10 MB upload limit.');

            return;
        }

        $client = WorldRadioLeagueClient::for($connection);
        $import = $client->startImport($connection->logbook_id);

        $upload->import_id = (string) $import['id'];
        $upload->status = (string) ($import['status'] ?? 'awaiting_upload');
        $upload->save();

        $client->uploadImportFile((string) data_get($import, 'upload.url'), $file);

        $upload->update(['status' => 'uploaded']);
        $this->checkAgain($upload);
    }

    private function check(WorldRadioLeagueUpload $upload, WorldRadioLeagueConnection $connection): void
    {
        $import = WorldRadioLeagueClient::for($connection)->import((string) $upload->import_id);

        $upload->fill([
            'status' => (string) ($import['status'] ?? $upload->status),
            'counts' => is_array($import['counts'] ?? null) ? $import['counts'] : $upload->counts,
            'error_code' => $import['errorCode'] ?? null,
        ]);

        if ($upload->isFinished()) {
            $upload->finished_at = now();
            $upload->save();

            return;
        }

        $upload->save();
        $this->checkAgain($upload);
    }

    private function handleError(WorldRadioLeagueUpload $upload, WorldRadioLeagueException $e): void
    {
        // Once the file is with WRL, a dropped connection only delays the
        // status check.
        if ($upload->import_id !== null && $e->isTemporary()) {
            $this->checkAgain($upload);

            return;
        }

        $this->finish($upload, 'failed', $e->errorCode, $e->getMessage());
    }

    private function checkAgain(WorldRadioLeagueUpload $upload): void
    {
        if ($upload->created_at !== null && $upload->created_at->lt(now()->subMinutes(self::GIVE_UP_MINUTES))) {
            $this->finish($upload, 'failed', 'TIMED_OUT', 'World Radio League hasn\'t confirmed the import. Check the logbook before you upload again.');

            return;
        }

        self::dispatch($upload->id)->delay(now()->addSeconds(self::POLL_SECONDS));
    }

    private function finish(WorldRadioLeagueUpload $upload, string $status, ?string $code, ?string $message): void
    {
        $upload->fill([
            'status' => $status,
            'error_code' => $code,
            'error_message' => $message !== null ? mb_substr($message, 0, 500) : null,
            'finished_at' => now(),
        ])->save();
    }
}
