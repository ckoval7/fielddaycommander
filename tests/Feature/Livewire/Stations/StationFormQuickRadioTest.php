<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Stations\StationForm;
use App\Models\AuditLog;
use App\Models\Band;
use App\Models\Equipment;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Organization;
use App\Models\Setting;
use App\Models\Station;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    foreach (['manage-stations', 'manage-own-equipment', 'edit-any-equipment'] as $permission) {
        Permission::firstOrCreate(['name' => $permission]);
    }

    $this->user = User::factory()->create();
    $this->user->givePermissionTo(['manage-stations', 'manage-own-equipment']);
    $this->actingAs($this->user);

    $event = Event::factory()->create([
        'is_active' => true,
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    $this->eventConfig = EventConfiguration::factory()->create(['event_id' => $event->id]);
});

test('shows the add a radio button to users who can add equipment', function () {
    Livewire::test(StationForm::class)
        ->assertSee('Add a Radio')
        ->assertSeeHtml('wire:click="openQuickRadioModal"');
});

test('hides the add a radio button from users who cannot add equipment', function () {
    $this->user->revokePermissionTo('manage-own-equipment');

    Livewire::test(StationForm::class)
        ->assertDontSeeHtml('wire:click="openQuickRadioModal"')
        ->call('openQuickRadioModal')
        ->assertForbidden();
});

test('adds a radio owned by the user and makes it the primary radio', function () {
    $bands = [Band::factory()->create(['name' => '20m']), Band::factory()->create(['name' => '40m'])];

    $component = Livewire::test(StationForm::class)
        ->set('event_configuration_id', $this->eventConfig->id)
        ->call('openQuickRadioModal')
        ->assertSet('showQuickRadioModal', true)
        ->set('quickRadioMake', 'Icom')
        ->set('quickRadioModel', 'IC-7300')
        ->set('quickRadioPowerWatts', 100)
        ->set('quickRadioSerialNumber', 'ABC123')
        ->set('quickRadioBands', [$bands[0]->id])
        ->call('saveQuickRadio')
        ->assertHasNoErrors()
        ->assertSet('showQuickRadioModal', false)
        ->assertSet('quickRadioMake', '')
        ->assertDispatched('toast');

    $radio = Equipment::where('model', 'IC-7300')->sole();

    expect($radio->make)->toBe('Icom')
        ->and($radio->type)->toBe('radio')
        ->and($radio->power_output_watts)->toBe(100)
        ->and($radio->serial_number)->toBe('ABC123')
        ->and($radio->owner_user_id)->toBe($this->user->id)
        ->and($radio->owner_organization_id)->toBeNull()
        ->and($radio->bands->pluck('id')->all())->toBe([$bands[0]->id])
        ->and(AuditLog::where('action', 'equipment.created')->where('auditable_id', $radio->id)->exists())->toBeTrue();

    $component
        ->assertSet('radio_equipment_id', $radio->id)
        ->assertSet('max_power_watts', 100)
        ->assertSee('Finish its equipment record')
        ->assertSee(route('equipment.edit', $radio->id), false);

    expect(collect($component->get('availableRadios'))->pluck('id'))->toContain($radio->id);
});

test('bands are optional', function () {
    Livewire::test(StationForm::class)
        ->call('openQuickRadioModal')
        ->set('quickRadioMake', 'Yaesu')
        ->set('quickRadioModel', 'FT-891')
        ->call('saveQuickRadio')
        ->assertHasNoErrors();

    expect(Equipment::where('model', 'FT-891')->sole()->bands)->toBeEmpty();
});

test('requires make and model', function () {
    Livewire::test(StationForm::class)
        ->call('openQuickRadioModal')
        ->call('saveQuickRadio')
        ->assertHasErrors(['quickRadioMake' => 'required', 'quickRadioModel' => 'required'])
        ->assertSet('showQuickRadioModal', true);

    expect(Equipment::count())->toBe(0);
});

test('ignores a chosen owner for users who can only add their own equipment', function () {
    $other = User::factory()->create();

    Livewire::test(StationForm::class)
        ->call('openQuickRadioModal')
        ->assertDontSee('Club equipment')
        ->set('quickRadioOwner', (string) $other->id)
        ->set('quickRadioMake', 'Yaesu')
        ->set('quickRadioModel', 'FT-710')
        ->call('saveQuickRadio')
        ->assertHasNoErrors();

    expect(Equipment::where('model', 'FT-710')->sole()->owner_user_id)->toBe($this->user->id);
});

test('equipment managers can add a radio for another user', function () {
    $this->user->givePermissionTo('edit-any-equipment');
    $other = User::factory()->create();

    Livewire::test(StationForm::class)
        ->call('openQuickRadioModal')
        ->assertSet('quickRadioOwner', (string) $this->user->id)
        ->set('quickRadioOwner', (string) $other->id)
        ->set('quickRadioMake', 'Elecraft')
        ->set('quickRadioModel', 'K4')
        ->call('saveQuickRadio')
        ->assertHasNoErrors();

    expect(Equipment::where('model', 'K4')->sole()->owner_user_id)->toBe($other->id);
});

test('equipment managers can add a club radio', function () {
    $this->user->givePermissionTo('edit-any-equipment');
    $organization = Organization::factory()->create();
    Setting::set('default_organization_id', $organization->id);

    Livewire::test(StationForm::class)
        ->call('openQuickRadioModal')
        ->assertSee('Club equipment')
        ->set('quickRadioOwner', 'club')
        ->set('quickRadioMake', 'Kenwood')
        ->set('quickRadioModel', 'TS-590SG')
        ->call('saveQuickRadio')
        ->assertHasNoErrors();

    $radio = Equipment::where('model', 'TS-590SG')->sole();

    expect($radio->owner_organization_id)->toBe($organization->id)
        ->and($radio->owner_user_id)->toBeNull();
});

test('rejects an owner that is not on the list', function () {
    $this->user->givePermissionTo('edit-any-equipment');

    Livewire::test(StationForm::class)
        ->call('openQuickRadioModal')
        ->set('quickRadioOwner', 'club')
        ->set('quickRadioMake', 'Kenwood')
        ->set('quickRadioModel', 'TS-890S')
        ->call('saveQuickRadio')
        ->assertHasErrors(['quickRadioOwner' => 'in']);
});

test('a quick-added radio can be saved as the new station primary radio', function () {
    Livewire::test(StationForm::class)
        ->set('name', 'CW Tent')
        ->set('event_configuration_id', $this->eventConfig->id)
        ->call('openQuickRadioModal')
        ->set('quickRadioMake', 'Icom')
        ->set('quickRadioModel', 'IC-705')
        ->set('quickRadioPowerWatts', 10)
        ->call('saveQuickRadio')
        ->call('save')
        ->assertHasNoErrors();

    $station = Station::where('name', 'CW Tent')->sole();

    expect($station->primaryRadio->model)->toBe('IC-705')
        ->and($station->max_power_watts)->toBe(10);
});

test('the modal fits a phone screen and its fields use the right keyboards', function () {
    Livewire::test(StationForm::class)
        ->call('openQuickRadioModal')
        ->assertSeeHtml('max-h-[90dvh] overflow-y-auto overscroll-contain')
        ->assertSeeHtml('inputmode="numeric"')
        ->assertSeeHtml('form="quick-radio-form"');
});
