<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\EventConfiguration;
use Illuminate\Support\Facades\DB;

test('the GOTA callsign reads back in capitals, even when stored in lower case', function () {
    $configuration = EventConfiguration::factory()->create();
    DB::table('event_configurations')->where('id', $configuration->id)->update(['gota_callsign' => 'k1got']);

    $configuration->refresh();

    expect($configuration->gota_callsign)->toBe('K1GOT');
});

test('the GOTA callsign is saved in capitals', function () {
    $configuration = EventConfiguration::factory()->create(['gota_callsign' => 'k1got']);

    expect(DB::table('event_configurations')->where('id', $configuration->id)->first())
        ->gota_callsign->toBe('K1GOT');
});
