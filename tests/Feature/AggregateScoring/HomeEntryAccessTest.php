<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Logging\StationSelect;
use App\Models\Band;
use App\Models\Contact;
use App\Models\Mode;
use App\Models\OperatingSession;
use App\Models\User;
use App\Policies\HomeEntryPolicy;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\AggregateClub;

beforeEach(function () {
    foreach (['log-contacts', 'edit-contacts', 'edit-events'] as $permission) {
        Permission::firstOrCreate(['name' => $permission]);
    }

    $operator = Role::firstOrCreate(['name' => 'Operator', 'guard_name' => 'web']);
    $operator->givePermissionTo('log-contacts');

    $this->club = AggregateClub::create();
    $this->member = User::factory()->create(['call_sign' => 'K1XYZ']);
    $this->member->assignRole($operator);
    $this->entry = AggregateClub::join($this->club, $this->member);

    $this->stranger = User::factory()->create();
    $this->stranger->assignRole($operator);

    $this->band = Band::first() ?? Band::create(['name' => '20m', 'meters' => 20, 'frequency_mhz' => 14.175, 'allowed_fd' => true, 'sort_order' => 4]);
    $this->mode = Mode::first() ?? Mode::create(['name' => 'Phone', 'category' => 'Phone', 'points_fd' => 1, 'points_wfd' => 1]);
});

test('only the owner and event managers can work in a home entry', function () {
    $manager = User::factory()->create();
    $manager->givePermissionTo('edit-events');
    $policy = new HomeEntryPolicy;

    expect($policy->use($this->member, $this->entry))->toBeTrue()
        ->and($policy->use($manager, $this->entry))->toBeTrue()
        ->and($policy->use($this->stranger, $this->entry))->toBeFalse()
        ->and($policy->use($this->stranger, $this->club))->toBeTrue();
});

test('a member can edit and delete contacts in their own entry only', function () {
    $station = $this->entry->eventConfiguration->stations()->first();
    $session = OperatingSession::factory()->create(['station_id' => $station->id, 'operator_user_id' => $this->member->id]);
    $own = Contact::factory()->create(['event_configuration_id' => $this->entry->eventConfiguration->id, 'operating_session_id' => $session->id]);
    $clubContact = Contact::factory()->create(['event_configuration_id' => $this->club->eventConfiguration->id]);

    expect($this->member->can('update', $own))->toBeTrue()
        ->and($this->member->can('delete', $own))->toBeTrue()
        ->and($this->member->can('update', $clubContact))->toBeFalse()
        ->and($this->stranger->can('update', $own))->toBeFalse();
});

test('a session can only start on a station of the event being worked', function () {
    $homeStation = $this->entry->eventConfiguration->stations()->first();

    // The stranger is on the club event, so the member's home station isn't theirs to use.
    Livewire::actingAs($this->stranger)
        ->test(StationSelect::class)
        ->set('selectedStationId', $homeStation->id)
        ->set('selectedBandId', $this->band->id)
        ->set('selectedModeId', $this->mode->id)
        ->set('powerWatts', 100)
        ->call('startSession')
        ->assertHasErrors('selectedStationId');

    expect(OperatingSession::where('station_id', $homeStation->id)->exists())->toBeFalse();
});
