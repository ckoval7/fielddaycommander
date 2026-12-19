<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Jobs\UploadToWorldRadioLeague;
use App\Models\WorldRadioLeagueConnection;
use App\Models\WorldRadioLeagueUpload;
use Illuminate\Support\Facades\Queue;
use Tests\Browser\Support\FieldDayScene;

/*
 * The Upload log button once called an action named upload(), which Livewire's
 * browser code swaps for its own file upload helper, so the click threw a
 * TypeError and nothing reached the server. Only a real click shows that.
 */
it('queues a World Radio League upload when Upload log is clicked', function () {
    Queue::fake();
    $scene = FieldDayScene::create();
    $this->actingAs($scene->admin);

    WorldRadioLeagueConnection::factory()->create([
        'event_configuration_id' => $scene->config->id,
        'logbook_id' => 'book-1',
        'logbook_name' => '2027 ARRL Field Day - W1AW',
    ]);

    visit('/admin/world-radio-league')
        ->click('Upload log')
        ->assertVisible('[data-test="wrl-upload-stage"]')
        ->assertNoJavaScriptErrors();

    expect(WorldRadioLeagueUpload::count())->toBe(1);
    Queue::assertPushed(UploadToWorldRadioLeague::class);
});
