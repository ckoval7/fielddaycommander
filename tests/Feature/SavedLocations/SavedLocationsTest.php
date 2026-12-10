<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Events\EventForm;
use App\Livewire\SavedLocations\SavedLocationsList;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\SavedLocation;
use App\Models\Section;
use App\Models\Setting;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Setting::set('setup_completed', 'true');
    Permission::create(['name' => 'create-events']);
    Permission::create(['name' => 'edit-events']);
    $role = Role::create(['name' => 'Event Manager', 'guard_name' => 'web']);
    $role->givePermissionTo(['create-events', 'edit-events']);

    $this->user = User::factory()->create();
    $this->user->assignRole($role);
    $this->actingAs($this->user);

    $this->event = Event::factory()->create(['name' => 'Field Day 2027']);
    $this->config = EventConfiguration::factory()->create([
        'event_id' => $this->event->id,
        'grid_square' => null,
        'latitude' => null,
        'longitude' => null,
        'city' => null,
        'state' => null,
    ]);
    $this->section = Section::create(['code' => 'WMA', 'name' => 'Western Massachusetts', 'region' => 'W1', 'is_active' => true]);

    $this->location = SavedLocation::factory()->create([
        'name' => 'Riverside Park',
        'grid_square' => 'FN31PR',
        'latitude' => 41.7146,
        'longitude' => -72.7275,
        'city' => 'Newington',
        'state' => 'CT',
        'section_id' => $this->section->id,
        'talk_in_frequency' => '146.52 MHz FM',
        'public_directions' => 'Follow the signs to the pavilion.',
        'guestbook_detection_radius' => 750,
        'guestbook_local_subnets' => ['192.168.1.0/24'],
    ]);
});

function editEvent(Event $event): Testable
{
    return Livewire::test(EventForm::class, ['eventId' => $event->id, 'mode' => 'edit']);
}

test('picking a saved location fills in the location fields', function () {
    editEvent($this->event)
        ->set('saved_location_id', $this->location->id)
        ->assertSet('gridSquare', 'FN31PR')
        ->assertSet('latitude', 41.7146)
        ->assertSet('longitude', -72.7275)
        ->assertSet('city', 'Newington')
        ->assertSet('state', 'CT')
        ->assertSet('section_id', $this->section->id)
        ->assertSet('talk_in_frequency', '146.52 MHz FM')
        ->assertSet('public_directions', 'Follow the signs to the pavilion.')
        ->assertSet('guestbook_detection_radius', 750)
        ->assertSet('guestbook_local_subnets', '192.168.1.0/24');
});

test('saving a picked location unchanged records it and offers nothing', function () {
    $form = editEvent($this->event)->set('saved_location_id', $this->location->id);

    expect($form->instance()->locationOffer)->toBeNull();

    $form->call('save')->assertHasNoErrors();

    $config = $this->config->fresh();
    expect($config->saved_location_id)->toBe($this->location->id)
        ->and($config->city)->toBe('Newington')
        ->and($config->guestbook_detection_radius)->toBe(750)
        ->and(SavedLocation::count())->toBe(1);
});

test('a typed location that matches no saved location is offered for saving with the city as its name', function () {
    $form = editEvent($this->event)
        ->set('gridSquare', 'EM12')
        ->set('city', 'Plano')
        ->set('state', 'TX');

    expect($form->instance()->locationOffer)->toBe('new');

    $form->set('saveNewLocation', true)
        ->assertSet('newLocationName', 'Plano')
        ->assertSee('Save this location for next time')
        ->call('save')
        ->assertHasNoErrors();

    $saved = SavedLocation::where('name', 'Plano')->firstOrFail();
    expect($saved->grid_square)->toBe('EM12')
        ->and($saved->state)->toBe('TX')
        ->and($this->config->fresh()->saved_location_id)->toBe($saved->id);
});

test('declining the offer saves nothing new', function () {
    editEvent($this->event)
        ->set('city', 'Plano')
        ->call('save')
        ->assertHasNoErrors();

    expect(SavedLocation::count())->toBe(1)
        ->and($this->config->fresh()->saved_location_id)->toBeNull();
});

test('a new saved location needs a name', function () {
    editEvent($this->event)
        ->set('gridSquare', 'EM12')
        ->set('saveNewLocation', true)
        ->set('newLocationName', '')
        ->call('save')
        ->assertHasErrors('newLocationName');
});

test('changing a picked location offers to update it', function () {
    $form = editEvent($this->event)
        ->set('saved_location_id', $this->location->id)
        ->set('talk_in_frequency', '147.555 MHz FM');

    expect($form->instance()->locationOffer)->toBe('changed');

    $form->assertSee('Also update Riverside Park')
        ->set('changedLocationChoice', 'update')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->location->fresh()->talk_in_frequency)->toBe('147.555 MHz FM')
        ->and(SavedLocation::count())->toBe(1);
});

test('changing a picked location can save it as a new one', function () {
    editEvent($this->event)
        ->set('saved_location_id', $this->location->id)
        ->set('city', 'Wethersfield')
        ->set('changedLocationChoice', 'new')
        ->assertSet('newLocationName', 'Wethersfield')
        ->call('save')
        ->assertHasNoErrors();

    $new = SavedLocation::where('name', 'Wethersfield')->firstOrFail();
    expect($this->location->fresh()->city)->toBe('Newington')
        ->and($new->grid_square)->toBe('FN31pr')
        ->and($this->config->fresh()->saved_location_id)->toBe($new->id);
});

test('keeping changes for this event only leaves the saved location alone', function () {
    editEvent($this->event)
        ->set('saved_location_id', $this->location->id)
        ->set('city', 'Wethersfield')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->location->fresh()->city)->toBe('Newington')
        ->and($this->config->fresh()->city)->toBe('Wethersfield')
        ->and(SavedLocation::count())->toBe(1);
});

test('editing a saved location later leaves past events unchanged', function () {
    editEvent($this->event)
        ->set('saved_location_id', $this->location->id)
        ->call('save')
        ->assertHasNoErrors();

    Livewire::test(SavedLocationsList::class)
        ->call('edit', $this->location->id)
        ->set('city', 'Hartford')
        ->set('talk_in_frequency', '145.11 MHz')
        ->call('save')
        ->assertHasNoErrors();

    $config = $this->config->fresh();
    expect($this->location->fresh()->city)->toBe('Hartford')
        ->and($config->city)->toBe('Newington')
        ->and($config->talk_in_frequency)->toBe('146.52 MHz FM');
});

test('deleting a saved location keeps the event location', function () {
    $this->config->update(['saved_location_id' => $this->location->id, 'city' => 'Newington']);

    Livewire::test(SavedLocationsList::class)
        ->call('delete', $this->location->id)
        ->assertHasNoErrors();

    expect(SavedLocation::count())->toBe(0)
        ->and($this->config->fresh()->city)->toBe('Newington');
});

test('the list page shows saved locations to event managers', function () {
    $this->get(route('saved-locations.index'))
        ->assertOk()
        ->assertSee('Riverside Park');
});

test('the list page and actions need the create-events permission', function () {
    $operator = User::factory()->create();
    $this->actingAs($operator);

    $this->get(route('saved-locations.index'))->assertForbidden();

    Livewire::test(SavedLocationsList::class)->assertForbidden();
});

test('users without create-events see no picker and get no save offer', function () {
    $editor = User::factory()->create();
    $role = Role::create(['name' => 'Editor', 'guard_name' => 'web']);
    $role->givePermissionTo('edit-events');
    $editor->assignRole($role);
    $this->actingAs($editor);

    $form = editEvent($this->event)
        ->assertDontSeeHtml('data-testid="saved-location-picker"')
        ->set('city', 'Plano');

    expect($form->instance()->locationOffer)->toBeNull();

    $form->set('saveNewLocation', true)->call('save')->assertHasNoErrors();

    expect(SavedLocation::count())->toBe(1);
});

test('adds a saved location from the list page', function () {
    Livewire::test(SavedLocationsList::class)
        ->call('create')
        ->set('name', 'Club Shack')
        ->set('grid_square', 'FN31')
        ->set('guestbook_local_subnets', "10.0.0.0/8\n")
        ->call('save')
        ->assertHasNoErrors();

    $location = SavedLocation::where('name', 'Club Shack')->firstOrFail();
    expect($location->guestbook_local_subnets)->toBe(['10.0.0.0/8'])
        ->and($location->guestbook_detection_radius)->toBe(500);
});

test('an existing event\'s unsaved location is offered for saving on load', function () {
    $this->config->update(['city' => 'Plano', 'grid_square' => 'EM12', 'saved_location_id' => null]);

    $form = editEvent($this->event)
        ->assertSee('Save this location for next time');

    expect($form->instance()->locationOffer)->toBe('new');

    $form->set('saveNewLocation', true)
        ->assertSet('newLocationName', 'Plano')
        ->call('save')
        ->assertHasNoErrors();

    $saved = SavedLocation::where('name', 'Plano')->firstOrFail();
    expect($saved->grid_square)->toBe('EM12')
        ->and($this->config->fresh()->saved_location_id)->toBe($saved->id);
});

test('the save offer sits in the Event Location card, not at the end of the form', function () {
    $this->config->update(['city' => 'Plano', 'grid_square' => 'EM12', 'saved_location_id' => null]);

    $html = editEvent($this->event)->html();
    $offer = strpos($html, 'data-testid="saved-location-offer"');

    expect($offer)->toBeGreaterThan(strpos($html, 'Event Location'))
        ->and($offer)->toBeGreaterThan(strpos($html, 'Talk-in Frequency'))
        ->and($offer)->toBeLessThan(strpos($html, 'data-step="visitors"'));
});

test('an existing event whose location is already saved shows no offer on load', function () {
    $this->config->update([
        'city' => 'Newington',
        'grid_square' => 'FN31PR',
        'latitude' => 41.7146,
        'longitude' => -72.7275,
        'state' => 'CT',
        'section_id' => $this->section->id,
        'talk_in_frequency' => '146.52 MHz FM',
        'public_directions' => 'Follow the signs to the pavilion.',
        'guestbook_detection_radius' => 750,
        'guestbook_local_subnets' => ['192.168.1.0/24'],
        'saved_location_id' => null,
    ]);

    expect(editEvent($this->event)->instance()->locationOffer)->toBeNull();
});

test('an existing event that started from a saved location shows no offer on load', function () {
    $this->config->update(['city' => 'Somewhere Else', 'saved_location_id' => $this->location->id]);

    expect(editEvent($this->event)->instance()->locationOffer)->toBeNull();
});

test('an existing event with no location shows no offer', function () {
    expect(editEvent($this->event)->instance()->locationOffer)->toBeNull();
});

test('a cleared location name stays cleared and asks for a name', function () {
    editEvent($this->event)
        ->set('city', 'Plano')
        ->set('saveNewLocation', true)
        ->assertSet('newLocationName', 'Plano')
        ->set('newLocationName', '   ')
        ->set('latitude', 33.0)
        ->call('save')
        ->assertHasErrors('newLocationName');

    expect(SavedLocation::where('name', 'Plano')->exists())->toBeFalse();
});

test('a new saved location can\'t reuse an existing name', function () {
    editEvent($this->event)
        ->set('city', 'Plano')
        ->set('saveNewLocation', true)
        ->set('newLocationName', 'Riverside Park')
        ->call('save')
        ->assertHasErrors('newLocationName');
});

test('the list page refuses a duplicate name but lets a location keep its own', function () {
    Livewire::test(SavedLocationsList::class)
        ->call('create')
        ->set('name', 'Riverside Park')
        ->call('save')
        ->assertHasErrors('name');

    Livewire::test(SavedLocationsList::class)
        ->call('edit', $this->location->id)
        ->call('save')
        ->assertHasNoErrors();
});

test('saved location names are tidied and compared without case', function () {
    Livewire::test(SavedLocationsList::class)
        ->call('create')
        ->set('name', '  riverside   PARK ')
        ->call('save')
        ->assertHasErrors('name');

    Livewire::test(SavedLocationsList::class)
        ->call('create')
        ->set('name', '  Hilltop   Park ')
        ->call('save')
        ->assertHasNoErrors();

    expect(SavedLocation::where('name', 'Hilltop Park')->exists())->toBeTrue();
});

test('a failed save does not make an untouched location look edited', function () {
    editEvent($this->event)
        ->set('name', '')
        ->set('latitude', '')
        ->set('public_directions', '')
        ->call('save')
        ->assertHasErrors('name')
        ->assertSet('locationEdited', false);
});

test('a grid square is shown and saved with a lower-case subsquare', function () {
    $form = editEvent($this->event)->set('gridSquare', 'fn31PR')->assertSet('gridSquare', 'FN31pr');
    expect(collect($form->instance()->setupReview)->firstWhere('key', 'location')['lines'])->toContain('Grid FN31pr');

    $form->call('save')->assertHasNoErrors();
    expect($this->config->fresh()->grid_square)->toBe('FN31pr');
});

test('typed coordinates fill in a blank grid square and keep it in step', function () {
    editEvent($this->event)
        ->set('latitude', 41.714775)
        ->assertSet('gridSquare', null)
        ->set('longitude', -72.727260)
        ->assertSet('gridSquare', 'FN31pr')
        ->assertSeeHtml('Filled in from your latitude and longitude.')
        ->set('latitude', 39.7392)
        ->set('longitude', -104.9903)
        ->assertSet('gridSquare', 'DM79mr')
        ->set('longitude', null)
        ->assertSet('gridSquare', null);
});

test('a typed grid square fills in blank coordinates and keeps them in step', function () {
    editEvent($this->event)
        ->set('gridSquare', 'fn31')
        ->assertSet('gridSquare', 'FN31')
        ->assertSet('latitude', 41.5)
        ->assertSet('longitude', -73.0)
        ->assertSeeHtml('Grid square center. Enter your exact spot for guestbook check-in.')
        ->set('gridSquare', 'FN31pr')
        ->assertSet('latitude', 41.7292)
        ->assertSet('longitude', -72.7083)
        ->set('gridSquare', '')
        ->assertSet('latitude', null)
        ->assertSet('longitude', null);
});

test('filled-in values are sent to the page for the field that has focus', function () {
    editEvent($this->event)
        ->set('gridSquare', 'FN31')
        ->assertDispatched('location-suggested', fn (string $event, array $params) => $params['values'] == ['latitude' => 41.5, 'longitude' => -73]);

    editEvent($this->event)
        ->set('latitude', 41.714775)
        ->assertNotDispatched('location-suggested')
        ->set('longitude', -72.727260)
        ->assertDispatched('location-suggested', values: ['gridSquare' => 'FN31pr']);
});

test('a suggestion never replaces a value someone typed', function () {
    editEvent($this->event)
        ->set('gridSquare', 'EM12')
        ->set('latitude', 41.714775)
        ->set('longitude', -72.727260)
        ->assertSet('gridSquare', 'EM12')
        ->assertSet('latitude', 41.714775);

    $form = editEvent($this->event)
        ->set('latitude', 41.714775)
        ->set('gridSquare', 'EM12')
        ->assertSet('latitude', 41.714775)
        ->assertSet('longitude', -97.0);

    expect($form->instance()->isLocationSuggestion('latitude'))->toBeFalse()
        ->and($form->instance()->isLocationSuggestion('longitude'))->toBeTrue();
});

test('a corrected suggestion is kept when the other field changes', function () {
    editEvent($this->event)
        ->set('gridSquare', 'FN31')
        ->set('latitude', 41.714775)
        ->set('longitude', -72.727260)
        ->set('gridSquare', 'DM79')
        ->assertSet('latitude', 41.714775)
        ->assertSet('longitude', -72.727260);
});

test('a saved location is never replaced by suggestions', function () {
    editEvent($this->event)
        ->set('saved_location_id', $this->location->id)
        ->set('latitude', 39.7392)
        ->set('longitude', -104.9903)
        ->assertSet('gridSquare', 'FN31PR')
        ->set('gridSquare', 'DM79')
        ->assertSet('latitude', 39.7392);
});

test('suggested location values are saved with the event', function () {
    editEvent($this->event)
        ->set('latitude', 39.7392)
        ->set('longitude', -104.9903)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->config->fresh()->grid_square)->toBe('DM79mr');
});

test('the list page fills grid square and coordinates from each other', function () {
    Livewire::test(SavedLocationsList::class)
        ->call('create')
        ->set('name', 'Club Shack')
        ->set('latitude', 41.714775)
        ->set('longitude', -72.727260)
        ->assertSet('grid_square', 'FN31pr')
        ->assertSeeHtml('Filled in from your latitude and longitude.')
        ->call('save')
        ->assertHasNoErrors()
        ->call('create')
        ->assertSet('locationSuggestions', [])
        ->set('name', 'Hilltop')
        ->set('grid_square', 'fm19')
        ->assertSet('grid_square', 'FM19')
        ->assertSet('latitude', 39.5)
        ->assertSet('longitude', -77.0)
        ->assertSeeHtml('Grid square center. Enter your exact spot for guestbook check-in.')
        ->call('save')
        ->assertHasNoErrors();

    expect(SavedLocation::where('name', 'Club Shack')->value('grid_square'))->toBe('FN31pr')
        ->and((float) SavedLocation::where('name', 'Hilltop')->value('latitude'))->toBe(39.5);
});

test('the list page never replaces a saved location\'s values with suggestions', function () {
    Livewire::test(SavedLocationsList::class)
        ->call('edit', $this->location->id)
        ->set('latitude', 39.7392)
        ->set('longitude', -104.9903)
        ->assertSet('grid_square', 'FN31PR')
        ->set('grid_square', 'DM79')
        ->assertSet('latitude', 39.7392);
});
