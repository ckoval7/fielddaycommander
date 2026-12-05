<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;

beforeEach(function () {
    $window = ['start_time' => now()->subHours(2), 'end_time' => now()->addHours(20)];

    $this->primary = Event::factory()->create($window);
    $this->linked = Event::factory()->create(['linked_event_id' => $this->primary->id] + $window);

    $this->primaryConfig = EventConfiguration::factory()->create(['event_id' => $this->primary->id]);
    $this->linkedConfig = EventConfiguration::factory()->create(['event_id' => $this->linked->id]);
});

test('the main callsign locks once its event starts', function () {
    expect($this->primaryConfig->fresh()->isLocked())->toBeTrue();
});

test('a callsign added to a site after it started stays editable until it has contacts', function () {
    expect($this->linkedConfig->fresh()->isLocked())->toBeFalse();
});

test('a callsign added to a site locks once it logs a contact', function () {
    Contact::factory()->create(['event_configuration_id' => $this->linkedConfig->id]);

    expect($this->linkedConfig->fresh()->isLocked())->toBeTrue();
});
