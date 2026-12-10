<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Events\EventForm;
use App\Livewire\Events\EventsList;
use App\Models\BulletinScheduleEntry;
use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\GuestbookEntry;
use App\Models\OperatingClass;
use App\Models\Section;
use App\Models\Shift;
use App\Models\ShiftRole;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    foreach (['create-events', 'edit-events', 'delete-events', 'view-events'] as $permission) {
        Permission::create(['name' => $permission]);
    }
    $role = Role::create(['name' => 'Event Manager', 'guard_name' => 'web']);
    $role->givePermissionTo(['create-events', 'edit-events', 'delete-events', 'view-events']);

    $this->user = User::factory()->create();
    $this->user->assignRole($role);
    $this->actingAs($this->user);

    $this->primary = Event::factory()->create(['name' => 'Site Primary']);
    $this->primaryConfig = EventConfiguration::factory()->create([
        'event_id' => $this->primary->id,
        'callsign' => 'W1AW',
        'city' => 'Newington',
        'guestbook_enabled' => true,
    ]);

    $fieldDay = EventType::where('code', 'FD')->firstOrFail();
    $this->classA = OperatingClass::where('event_type_id', $fieldDay->id)->where('code', 'A')->firstOrFail();
    $this->classA->update(['allows_gota' => true]);
    $this->classD = OperatingClass::where('event_type_id', $fieldDay->id)->where('code', 'D')->firstOrFail();
});

function siteForm(Event $event): Testable
{
    return Livewire::test(EventForm::class, ['eventId' => $event->id, 'mode' => 'edit']);
}

/**
 * Add a callsign row to the main event's form and fill it in.
 */
function withSiteRow(Testable $form, string $callsign, int $classId, ?string $gota = null): Testable
{
    $index = count($form->get('siteCallsigns'));

    return $form->call('addSiteCallsign')
        ->set("siteCallsigns.{$index}.callsign", $callsign)
        ->set("siteCallsigns.{$index}.operating_class_id", $classId)
        ->set("siteCallsigns.{$index}.transmitter_count", 2)
        ->set("siteCallsigns.{$index}.gota_callsign", $gota);
}

function linkedEntry(Event $primary, string $callsign, array $config = []): Event
{
    $entry = Event::factory()->create([
        ...$primary->only(['name', 'event_type_id', 'year', 'start_time', 'end_time']),
        'linked_event_id' => $primary->id,
    ]);
    EventConfiguration::factory()->create(['event_id' => $entry->id, 'callsign' => $callsign, ...$config]);

    return $entry;
}

test('a callsign added in Station Configuration becomes a linked entry with the site settings', function () {
    withSiteRow(siteForm($this->primary), ' k1abc ', $this->classA->id, 'k1gota')
        ->call('save')
        ->assertHasNoErrors();

    $config = EventConfiguration::where('callsign', 'K1ABC')->firstOrFail();
    $entry = $config->event;

    expect($entry->linked_event_id)->toBe($this->primary->id)
        ->and($entry->name)->toBe('Site Primary')
        ->and($entry->event_type_id)->toBe($this->primary->event_type_id)
        ->and($entry->start_time->equalTo($this->primary->start_time))->toBeTrue()
        ->and($entry->end_time->equalTo($this->primary->end_time))->toBeTrue()
        ->and($config->transmitter_count)->toBe(2)
        ->and($config->has_gota_station)->toBeTrue()
        ->and($config->gota_callsign)->toBe('K1GOTA')
        ->and($config->section_id)->toBe($this->primaryConfig->section_id)
        ->and($config->city)->toBe('Newington')
        ->and($config->guestbook_enabled)->toBeTrue()
        ->and($config->max_power_watts)->toBe($this->primaryConfig->max_power_watts)
        ->and($config->club_name)->toBe($this->primaryConfig->club_name);
});

test('a new event can be created with a second callsign', function () {
    $type = EventType::where('code', 'FD')->firstOrFail();

    $form = Livewire::test(EventForm::class)
        ->set('name', 'Field Day 2027')
        ->set('event_type_id', $type->id)
        ->set('start_time', '2027-06-26 18:00:00')
        ->set('end_time', '2027-06-27 20:59:00')
        ->set('callsign', 'W1AW')
        ->set('section_id', $this->primaryConfig->section_id)
        ->set('operating_class_id', $this->classA->id)
        ->set('transmitter_count', 3)
        ->set('max_power_watts', 100)
        ->set('uses_generator', true);

    withSiteRow($form, 'K1ABC', $this->classD->id)->call('save')->assertHasNoErrors();

    $main = Event::where('name', 'Field Day 2027')->whereNull('linked_event_id')->firstOrFail();

    expect($main->linkedEvents()->with('eventConfiguration')->get()->pluck('eventConfiguration.callsign')->all())->toBe(['K1ABC']);
});

test('changing the main event\'s dates and location changes every callsign at the site', function () {
    $entry = linkedEntry($this->primary, 'K1ABC');

    siteForm($this->primary)
        ->set('end_time', $this->primary->end_time->copy()->addHour()->format('Y-m-d H:i:s'))
        ->set('city', 'Hartford')
        ->set('name', 'Renamed Site')
        ->call('save')
        ->assertHasNoErrors();

    $entry->refresh();

    expect($entry->end_time->equalTo($this->primary->fresh()->end_time))->toBeTrue()
        ->and($entry->name)->toBe('Renamed Site')
        ->and($entry->eventConfiguration->city)->toBe('Hartford');
});

test('existing callsigns at the site load as rows', function () {
    $entry = linkedEntry($this->primary, 'K1ABC', ['operating_class_id' => $this->classD->id, 'transmitter_count' => 2]);

    $rows = siteForm($this->primary)->get('siteCallsigns');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['event_id'])->toBe($entry->id)
        ->and($rows[0]['callsign'])->toBe('K1ABC')
        ->and($rows[0]['operating_class_id'])->toBe($this->classD->id);
});

test('a row\'s changes are saved to its entry', function () {
    $entry = linkedEntry($this->primary, 'K1ABC');

    siteForm($this->primary)
        ->set('siteCallsigns.0.callsign', 'k1abd')
        ->set('siteCallsigns.0.transmitter_count', 4)
        ->call('save')
        ->assertHasNoErrors();

    expect($entry->eventConfiguration->fresh()->callsign)->toBe('K1ABD')
        ->and($entry->eventConfiguration->fresh()->transmitter_count)->toBe(4);
});

test('a new row\'s Power and Stations button saves the event and opens the new callsign', function () {
    $form = withSiteRow(siteForm($this->primary), 'K1ABC', $this->classA->id)
        ->assertSee('Power and Stations');

    $key = $form->get('siteCallsigns.0.key');
    $form->call('configureSiteCallsign', $key)->assertHasNoErrors();

    $entry = Event::where('linked_event_id', $this->primary->id)->sole();

    $form->assertRedirect(route('events.edit', $entry->id));
    expect($entry->eventConfiguration->callsign)->toBe('K1ABC');
});

test('a new row\'s Power and Stations button stays on the form when the row is invalid', function () {
    $form = withSiteRow(siteForm($this->primary), 'W1AW', $this->classA->id);

    $form->call('configureSiteCallsign', $form->get('siteCallsigns.0.key'))
        ->assertHasErrors('siteCallsigns.0.callsign')
        ->assertNoRedirect();

    expect(Event::where('linked_event_id', $this->primary->id)->exists())->toBeFalse();
});

test('saving keeps the new entry on its row so a second save does not add it again', function () {
    $form = withSiteRow(siteForm($this->primary), 'K1ABC', $this->classA->id)->call('save');

    expect($form->get('siteCallsigns.0.event_id'))->not->toBeNull();
});

test('a row needs an operating class of the event\'s type', function () {
    $wfd = EventType::create(['code' => 'WFD', 'name' => 'Winter Field Day', 'description' => 'WFD', 'is_active' => true]);
    $wfdClass = OperatingClass::create(['event_type_id' => $wfd->id, 'code' => 'H', 'name' => 'Home', 'description' => 'Home']);

    withSiteRow(siteForm($this->primary), 'K1ABC', $wfdClass->id)
        ->call('save')
        ->assertHasErrors('siteCallsigns.0.operating_class_id');
});

test('a callsign can be used only once at the site', function (string $field, string $value) {
    $form = withSiteRow(siteForm($this->primary)->set('has_gota_station', true)->set('gota_callsign', 'W1GOT'), 'K1ABC', $this->classA->id);

    $form->set("siteCallsigns.0.{$field}", $value)
        ->call('save')
        ->assertHasErrors("siteCallsigns.0.{$field}");
})->with([
    'the main callsign' => ['callsign', 'W1AW'],
    'the main GOTA callsign' => ['callsign', 'W1GOT'],
    'its own callsign as GOTA' => ['gota_callsign', 'K1ABC'],
]);

test('two rows can\'t share a callsign', function () {
    $form = withSiteRow(siteForm($this->primary), 'K1ABC', $this->classA->id);

    withSiteRow($form, 'K1ABC', $this->classA->id)
        ->call('save')
        ->assertHasErrors(['siteCallsigns.0.callsign', 'siteCallsigns.1.callsign']);
});

test('the main callsign can\'t take a row\'s callsign', function () {
    linkedEntry($this->primary, 'K1ABC');

    siteForm($this->primary)
        ->set('callsign', 'K1ABC')
        ->call('save')
        ->assertHasErrors('callsign');
});

test('a row\'s GOTA callsign is dropped when its class has no GOTA', function () {
    $this->classD->update(['allows_gota' => false]);

    withSiteRow(siteForm($this->primary), 'K1ABC', $this->classA->id, 'K1GOT')
        ->set('siteCallsigns.0.operating_class_id', $this->classD->id)
        ->assertSet('siteCallsigns.0.gota_callsign', null)
        ->call('save')
        ->assertHasNoErrors();

    expect(EventConfiguration::where('callsign', 'K1ABC')->value('has_gota_station'))->toBeFalsy();
});

test('a row whose entry has contacts is locked like the event form', function () {
    $entry = linkedEntry($this->primary, 'K1ABC');
    Contact::factory()->create(['event_configuration_id' => $entry->eventConfiguration->id]);

    $form = siteForm($this->primary)
        ->assertSet('lockedSiteEntryIds', [$entry->id])
        ->set('siteCallsigns.0.callsign', 'K1ZZZ')
        ->set('siteCallsigns.0.transmitter_count', 5)
        ->call('save')
        ->assertHasNoErrors();

    expect($entry->eventConfiguration->fresh()->callsign)->toBe('K1ABC')
        ->and($entry->eventConfiguration->fresh()->transmitter_count)->toBe(1)
        ->and($form->instance()->siteLocked)->toBeTrue();
});

test('the start date stays put while another callsign at the site has contacts', function () {
    $entry = linkedEntry($this->primary, 'K1ABC');
    Contact::factory()->create(['event_configuration_id' => $entry->eventConfiguration->id]);
    $start = $this->primary->start_time->copy();

    siteForm($this->primary)
        ->set('start_time', $start->copy()->subHour()->format('Y-m-d H:i:s'))
        ->call('save');

    expect($this->primary->fresh()->start_time->equalTo($start))->toBeTrue()
        ->and($entry->fresh()->start_time->equalTo($start))->toBeTrue();
});

test('removing a row without contacts deletes its entry on save', function () {
    $entry = linkedEntry($this->primary, 'K1ABC');

    siteForm($this->primary)
        ->call('removeSiteCallsign', 'entry-'.$entry->id)
        ->assertSet('showRemoveSiteCallsignModal', false)
        ->assertSet('siteCallsigns', [])
        ->call('save')
        ->assertHasNoErrors();

    expect(Event::withTrashed()->find($entry->id))->toBeNull();
});

test('removing a row with contacts asks first, then archives it on save', function () {
    $entry = linkedEntry($this->primary, 'K1ABC');
    Contact::factory()->count(2)->create(['event_configuration_id' => $entry->eventConfiguration->id]);

    $form = siteForm($this->primary)
        ->call('removeSiteCallsign', 'entry-'.$entry->id)
        ->assertSet('showRemoveSiteCallsignModal', true)
        ->assertSee('has 2 contacts');

    expect($form->get('siteCallsigns'))->toHaveCount(1);

    $form->call('confirmRemoveSiteCallsign')
        ->assertSet('siteCallsigns', [])
        ->call('save')
        ->assertHasNoErrors();

    expect(Event::find($entry->id))->toBeNull()
        ->and(Event::withTrashed()->find($entry->id)?->trashed())->toBeTrue();
});

test('cloning an event brings its other callsigns as new entries', function () {
    linkedEntry($this->primary, 'K1ABC', ['operating_class_id' => $this->classD->id]);

    $rows = Livewire::test(EventForm::class, ['eventId' => $this->primary->id, 'mode' => 'clone'])->get('siteCallsigns');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['event_id'])->toBeNull()
        ->and($rows[0]['callsign'])->toBe('K1ABC');
});

describe('a linked callsign\'s own form', function () {
    beforeEach(function () {
        $this->entry = linkedEntry($this->primary, 'K1ABC');
    });

    test('points to the main event for the shared settings', function () {
        siteForm($this->entry)
            ->assertSeeHtml('data-testid="site-entry-note"')
            ->assertSee('K1ABC runs at the same site as W1AW')
            ->assertDontSee('Enable Guestbook')
            ->assertDontSee('Event Location')
            ->assertDontSeeHtml('data-testid="site-callsigns"');
    });

    test('has only the Station, Power and Review steps', function () {
        $form = siteForm($this->entry)->assertSet('step', 'station');

        expect(array_keys($form->instance()->setupSteps))->toBe(['station', 'power', 'review']);
    });

    test('saves its own settings but always keeps the main event\'s shared ones', function () {
        siteForm($this->entry)
            ->set('max_power_watts', 5)
            ->set('name', 'Tampered')
            ->set('city', 'Elsewhere')
            ->call('save')
            ->assertHasNoErrors();

        expect($this->entry->fresh()->name)->toBe('Site Primary')
            ->and($this->entry->eventConfiguration->fresh()->city)->toBe('Newington')
            ->and($this->entry->eventConfiguration->fresh()->max_power_watts)->toBe(5);
    });

    test('refuses a callsign used by another event at the site', function () {
        siteForm($this->entry)
            ->set('callsign', 'W1AW')
            ->call('save')
            ->assertHasErrors('callsign');
    });

    test('refuses a GOTA callsign used by another event at the site', function () {
        $this->entry->eventConfiguration->update(['operating_class_id' => $this->classA->id]);

        siteForm($this->entry)
            ->set('has_gota_station', true)
            ->set('gota_callsign', 'w1aw')
            ->call('save')
            ->assertHasErrors('gota_callsign');
    });
});

describe('deleting the main event', function () {
    beforeEach(function () {
        $this->entry = linkedEntry($this->primary, 'K1ABC');
    });

    test('can delete only the main event and hand the site to the next callsign', function () {
        $role = ShiftRole::factory()->create(['event_configuration_id' => $this->primaryConfig->id]);
        $shift = Shift::create([
            'event_configuration_id' => $this->primaryConfig->id,
            'shift_role_id' => $role->id,
            'start_time' => now()->addDays(30),
            'end_time' => now()->addDays(30)->addHours(2),
            'capacity' => 1,
        ]);
        $visitor = GuestbookEntry::factory()->create(['event_configuration_id' => $this->primaryConfig->id]);
        $bulletin = BulletinScheduleEntry::factory()->create(['event_id' => $this->primary->id]);
        $third = linkedEntry($this->primary, 'N1XYZ');
        $entryConfigId = $this->entry->eventConfiguration->id;

        Livewire::test(EventsList::class)
            ->call('delete', $this->primary->id)
            ->assertSet('showSiteDeleteModal', true)
            ->call('deleteMainEventOnly')
            ->assertSet('showSiteDeleteModal', false);

        expect(Event::withTrashed()->find($this->primary->id))->toBeNull()
            ->and($this->entry->fresh()->linked_event_id)->toBeNull()
            ->and($third->fresh()->linked_event_id)->toBe($this->entry->id)
            ->and($role->fresh()->event_configuration_id)->toBe($entryConfigId)
            ->and($shift->fresh()->event_configuration_id)->toBe($entryConfigId)
            ->and($visitor->fresh()->event_configuration_id)->toBe($entryConfigId)
            ->and($bulletin->fresh()->event_id)->toBe($this->entry->id);
    });

    test('deleting every callsign needs the box ticked', function () {
        $list = Livewire::test(EventsList::class)
            ->call('delete', $this->primary->id)
            ->call('deleteWholeSite')
            ->assertHasErrors('acknowledgeSiteWipe');

        expect(Event::find($this->primary->id))->not->toBeNull()
            ->and(Event::find($this->entry->id))->not->toBeNull();

        $list->set('acknowledgeSiteWipe', true)
            ->call('deleteWholeSite')
            ->assertHasNoErrors();

        expect(Event::withTrashed()->find($this->primary->id))->toBeNull()
            ->and(Event::withTrashed()->find($this->entry->id))->toBeNull();
    });

    test('callsigns with contacts are archived rather than deleted', function () {
        Contact::factory()->create(['event_configuration_id' => $this->entry->eventConfiguration->id]);

        Livewire::test(EventsList::class)
            ->call('delete', $this->primary->id)
            ->set('acknowledgeSiteWipe', true)
            ->call('deleteWholeSite');

        expect(Event::withTrashed()->find($this->entry->id)?->trashed())->toBeTrue()
            ->and(Event::withTrashed()->find($this->primary->id))->toBeNull();
    });

    test('an event with no other callsigns is deleted without the choices', function () {
        $this->entry->forceDelete();

        Livewire::test(EventsList::class)
            ->call('delete', $this->primary->id)
            ->assertSet('showSiteDeleteModal', false);

        expect(Event::withTrashed()->find($this->primary->id))->toBeNull();
    });
});

test('the events list shows every callsign on its site\'s row', function () {
    $entry = linkedEntry($this->primary, 'K1ABC');

    $events = Livewire::test(EventsList::class)->instance()->events;

    expect($events->pluck('id')->all())->toContain($this->primary->id)->not->toContain($entry->id);

    Livewire::test(EventsList::class)->assertSee('W1AW, K1ABC');
});

test('the Review step lists the other callsigns at the site after Station', function () {
    linkedEntry($this->primary, 'K1ABC', ['operating_class_id' => $this->classD->id, 'transmitter_count' => 1]);
    $form = withSiteRow(siteForm($this->primary), 'n1trd', $this->classA->id, 'n1gta');
    $section = Section::find($form->get('section_id'))->code;

    $review = collect($form->instance()->setupReview);
    $siteRow = $review->firstWhere('key', 'site-callsigns');

    expect($review->pluck('key')->all())->toBe(['event', 'station', 'site-callsigns', 'power', 'location', 'visitors'])
        ->and($siteRow['step'])->toBe('station')
        ->and($siteRow['lines'])->toBe(["K1ABC 1D {$section}", "N1TRD 2A {$section}, GOTA N1GTA"]);

    $form->call('goToStep', 'review')->assertSee('More callsigns')->assertSee("N1TRD 2A {$section}, GOTA N1GTA");
});

test('the Review step has no other callsigns row for a single callsign', function () {
    $review = collect(siteForm($this->primary)->instance()->setupReview);

    expect($review->pluck('key'))->not->toContain('site-callsigns');
});
