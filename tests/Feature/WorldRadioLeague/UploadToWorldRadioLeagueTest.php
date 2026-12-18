<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Jobs\UploadToWorldRadioLeague;
use App\Models\Band;
use App\Models\Contact;
use App\Models\EventConfiguration;
use App\Models\Mode;
use App\Models\Section;
use App\Models\WorldRadioLeagueConnection;
use App\Models\WorldRadioLeagueUpload;
use App\Services\AdifExporter;
use App\Services\WorldRadioLeague\ContactPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->config = EventConfiguration::factory()->create(['callsign' => 'W1AW']);
    $this->band = Band::create(['name' => '20m', 'meters' => 20, 'frequency_mhz' => 14.0]);
    $this->mode = Mode::create(['name' => 'CW', 'category' => 'CW']);
    WorldRadioLeagueConnection::factory()->create(['event_configuration_id' => $this->config->id, 'logbook_id' => 'book-1']);
    $this->upload = WorldRadioLeagueUpload::factory()->create(['event_configuration_id' => $this->config->id]);
});

/**
 * Run the job in this process. Queue::fake() would swallow dispatchSync().
 */
function runUploadJob(): void
{
    (new UploadToWorldRadioLeague(test()->upload->id))->handle(app(AdifExporter::class), app(ContactPayload::class));
}

function uploadContact(array $attributes = []): Contact
{
    return Contact::factory()->create(array_merge([
        'event_configuration_id' => test()->config->id,
        'band_id' => test()->band->id,
        'mode_id' => test()->mode->id,
    ], $attributes));
}

test('the log is reserved, uploaded as ADIF and then checked on', function () {
    Queue::fake();
    Http::fake([
        'api.worldradioleague.com/v1/imports' => Http::response(['data' => [
            'id' => 'imp-1', 'status' => 'awaiting_upload', 'upload' => ['url' => 'https://storage.example.test/up?token=abc'],
        ]], 201),
        'storage.example.test/*' => Http::response('', 200),
    ]);
    uploadContact(['callsign' => 'K2ABC', 'exchange_class' => '3A', 'section_id' => Section::factory()->create(['code' => 'EPA'])->id, 'power_watts' => 50]);
    uploadContact(['callsign' => 'K2DUP', 'is_duplicate' => true]);
    uploadContact(['band_id' => Band::create(['name' => '13cm', 'frequency_mhz' => 2300.0])->id]);

    runUploadJob();

    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['logbookId'] === 'book-1' && $request['programId'] === 'FieldDayCommander');
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && ! $request->hasHeader('Authorization')
        && str_contains($request->body(), '<CALL:5>K2ABC')
        && str_contains($request->body(), '<COMMENT:16>Exchange: 3A EPA')
        && str_contains($request->body(), '<TX_PWR:2>50')
        && ! str_contains($request->body(), 'K2DUP'));

    expect($this->upload->fresh())
        ->import_id->toBe('imp-1')
        ->status->toBe('uploaded')
        ->contact_count->toBe(1)
        ->skipped_count->toBe(1);

    Queue::assertPushed(UploadToWorldRadioLeague::class);
});

test('checking on an import records WRL counts until it finishes', function () {
    Queue::fake();
    $this->upload->update(['import_id' => 'imp-1', 'status' => 'uploaded']);
    Http::fake(['api.worldradioleague.com/v1/imports/imp-1' => Http::response(['data' => [
        'id' => 'imp-1', 'status' => 'complete', 'counts' => ['total' => 3, 'imported' => 2, 'duplicates' => 1, 'failed' => 0],
    ]])]);

    runUploadJob();

    expect($this->upload->fresh())
        ->status->toBe('complete')
        ->succeeded()->toBeTrue()
        ->finished_at->not->toBeNull();
    expect($this->upload->fresh()->counts['imported'])->toBe(2);
    Queue::assertNothingPushed();
});

test('a dropped connection while WRL works on the file only delays the check', function () {
    Queue::fake();
    $this->upload->update(['import_id' => 'imp-1', 'status' => 'processing']);
    Http::fake(fn () => throw new ConnectionException('timed out'));

    runUploadJob();

    expect($this->upload->fresh()->isFinished())->toBeFalse();
    Queue::assertPushed(UploadToWorldRadioLeague::class);
});

test('a log with nothing WRL can take finishes without calling WRL', function () {
    Http::fake();

    runUploadJob();

    Http::assertNothingSent();
    expect($this->upload->fresh())->status->toBe('rejected')->error_code->toBe('NO_RECORDS');
});

test('WRL refusing to start the import ends the upload with its reason', function () {
    Http::fake(['api.worldradioleague.com/v1/imports' => Http::response(['error' => ['code' => 'CONFLICT', 'message' => 'An import is already running']], 409)]);
    uploadContact();

    runUploadJob();

    expect($this->upload->fresh())->status->toBe('failed')->error_code->toBe('CONFLICT')->error_message->toBe('An import is already running');
});
