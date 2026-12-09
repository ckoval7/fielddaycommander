<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\ChecklistType;
use App\Enums\NotificationCategory;
use App\Livewire\Components\EventContextBanner;
use App\Livewire\Gallery\GalleryIndex;
use App\Livewire\Gallery\GalleryShow;
use App\Livewire\Gallery\GalleryUpload;
use App\Livewire\Logging\StationSelect;
use App\Livewire\Relays\RelayEnrollment;
use App\Livewire\Safety\SiteSafetyChecklist;
use App\Livewire\SectionMap;
use App\Models\Band;
use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Image;
use App\Models\Mode;
use App\Models\OperatingSession;
use App\Models\SafetyChecklistItem;
use App\Models\Station;
use App\Models\User;
use App\Notifications\InAppNotification;
use App\Services\EventContextService;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\AggregateClub;

beforeEach(function () {
    foreach (['log-contacts', 'edit-contacts', 'edit-events'] as $permission) {
        Permission::firstOrCreate(['name' => $permission]);
    }

    $this->operatorRole = Role::firstOrCreate(['name' => 'Operator', 'guard_name' => 'web']);
    $this->operatorRole->givePermissionTo('log-contacts');

    $this->club = AggregateClub::create();
    $this->member = User::factory()->create(['call_sign' => 'K3CPK']);
    $this->member->assignRole($this->operatorRole);
    $this->entry = AggregateClub::join($this->club, $this->member);
});

describe('site safety checklist', function () {
    test('a member operating from home checks off their own list without a shift', function () {
        $this->actingAs($this->member);

        $component = Livewire::test(SiteSafetyChecklist::class)
            ->assertSee('K3CPK (home) · Field Day 2027')
            ->assertDontSee('Only volunteers');

        expect($component->instance()->canEdit)->toBeTrue()
            ->and($component->instance()->canEditGeneral)->toBeTrue();

        $item = SafetyChecklistItem::forEvent($this->entry->eventConfiguration->id)
            ->where('checklist_type', ChecklistType::SiteResponsibilities)
            ->first();

        $component->call('toggleItem', $item->id);

        expect($item->entry->fresh()->is_completed)->toBeTrue();
    });

    test('someone else viewing the home entry still needs a shift', function () {
        $manager = User::factory()->create();
        $manager->givePermissionTo('edit-events');
        $this->actingAs($manager);
        app(EventContextService::class)->setViewingEvent($this->entry->id);

        $component = Livewire::test(SiteSafetyChecklist::class);

        expect($component->instance()->canEdit)->toBeFalse();
    });
});

describe('site stations', function () {
    beforeEach(function () {
        $this->siteStation = Station::factory()->create([
            'event_configuration_id' => $this->club->eventConfiguration->id,
            'name' => 'Site HF 1',
            'is_gota' => false,
        ]);
        $this->band = Band::first() ?? Band::create(['name' => '20m', 'meters' => 20, 'frequency_mhz' => 14.175, 'allowed_fd' => true, 'sort_order' => 4]);
        $this->mode = Mode::first() ?? Mode::create(['name' => 'Phone', 'category' => 'Phone', 'points_fd' => 1, 'points_wfd' => 1]);
        $this->actingAs($this->member);
        app(EventContextService::class)->setViewingEvent($this->club->id);
    });

    test('picking a site station asks first and starts nothing', function () {
        Livewire::test(StationSelect::class)
            ->call('selectStation', $this->siteStation->id)
            ->assertSet('showSiteConfirmModal', true)
            ->assertSet('showSetupModal', false)
            ->set('selectedStationId', $this->siteStation->id)
            ->set('selectedBandId', $this->band->id)
            ->set('selectedModeId', $this->mode->id)
            ->call('startSession')
            ->assertHasErrors('selectedStationId');

        expect(OperatingSession::where('station_id', $this->siteStation->id)->exists())->toBeFalse();
    });

    test('a member at the site confirms and logs on the site station', function () {
        Livewire::test(StationSelect::class)
            ->call('selectStation', $this->siteStation->id)
            ->call('confirmAtSite')
            ->assertSet('showSetupModal', true)
            ->assertSet('selectedStationId', $this->siteStation->id)
            ->set('selectedBandId', $this->band->id)
            ->set('selectedModeId', $this->mode->id)
            ->call('startSession')
            ->assertHasNoErrors();

        expect(OperatingSession::where('station_id', $this->siteStation->id)->exists())->toBeTrue();
    });

    test('switching back puts the member on their home entry', function () {
        Livewire::test(StationSelect::class)
            ->call('switchToHomeEntry')
            ->assertRedirect(route('logging.station-select'));

        expect(app(EventContextService::class)->getContextEvent()->id)->toBe($this->entry->id);
    });

    test('club operators without a home entry are not asked', function () {
        $siteOperator = User::factory()->create();
        $siteOperator->assignRole($this->operatorRole);
        $this->actingAs($siteOperator);

        Livewire::test(StationSelect::class)
            ->call('selectStation', $this->siteStation->id)
            ->assertSet('showSiteConfirmModal', false)
            ->assertSet('showSetupModal', true);
    });
});

describe('notifications from a home log', function () {
    test('a new section at home reaches only the member, named by their call', function () {
        $bystander = User::factory()->create();
        $station = $this->entry->eventConfiguration->stations()->first();
        $session = OperatingSession::factory()->create(['station_id' => $station->id, 'operator_user_id' => $this->member->id]);

        Notification::fake();

        Contact::factory()->create([
            'event_configuration_id' => $this->entry->eventConfiguration->id,
            'operating_session_id' => $session->id,
            'logger_user_id' => $this->member->id,
            'is_duplicate' => false,
        ]);

        Notification::assertSentTo($this->member, InAppNotification::class, fn (InAppNotification $notification) => $notification->category === NotificationCategory::NewSection
            && str_ends_with($notification->message, 'for K3CPK'));
        Notification::assertNotSentTo($bystander, InAppNotification::class);
    });

    test('starting or ending a session at a home station notifies no one', function () {
        $bystander = User::factory()->create();
        $station = $this->entry->eventConfiguration->stations()->first();

        Notification::fake();

        $session = OperatingSession::factory()->create(['station_id' => $station->id, 'operator_user_id' => $this->member->id, 'end_time' => null]);
        $session->update(['end_time' => now()]);

        Notification::assertNotSentTo([$bystander, $this->member], InAppNotification::class, fn (InAppNotification $notification) => $notification->category === NotificationCategory::StationStatus);
    });

    test('a new section at the club site still reaches everyone', function () {
        $bystander = User::factory()->create();
        $station = Station::factory()->create(['event_configuration_id' => $this->club->eventConfiguration->id]);
        $session = OperatingSession::factory()->create(['station_id' => $station->id, 'operator_user_id' => $this->member->id]);

        Notification::fake();

        Contact::factory()->create([
            'event_configuration_id' => $this->club->eventConfiguration->id,
            'operating_session_id' => $session->id,
            'logger_user_id' => $this->member->id,
            'is_duplicate' => false,
        ]);

        Notification::assertSentTo($bystander, InAppNotification::class, fn (InAppNotification $notification) => $notification->category === NotificationCategory::NewSection);
    });
});

describe('home and site mode strip', function () {
    test('a member working their home entry sees home mode', function () {
        $this->actingAs($this->member);

        Livewire::test(EventContextBanner::class)
            ->assertSee('data-mode="home"', false)
            ->assertSee('K3CPK')
            ->call('switchToSite');

        expect(app(EventContextService::class)->getContextEvent()->id)->toBe($this->club->id);
    });

    test('a member who switched to the club site sees site mode and can switch back', function () {
        $this->actingAs($this->member);
        app(EventContextService::class)->setViewingEvent($this->club->id);

        Livewire::test(EventContextBanner::class)
            ->assertSee('data-mode="site"', false)
            ->assertSee('W1AW')
            ->call('switchToHome');

        expect(app(EventContextService::class)->getContextEvent()->id)->toBe($this->entry->id);
    });

    test('a member with a home session open is told to end it before switching to the site', function () {
        $this->actingAs($this->member);
        $station = $this->entry->eventConfiguration->stations()->first();
        OperatingSession::factory()->create(['station_id' => $station->id, 'operator_user_id' => $this->member->id, 'end_time' => null]);

        $component = Livewire::test(EventContextBanner::class)
            ->call('switchToSite')
            ->assertNoRedirect();

        expect(json_encode($component->effects['xjs'] ?? []))->toContain('still logging as K3CPK')
            ->and(app(EventContextService::class)->getContextEvent()->id)->toBe($this->entry->id);
    });

    test('a member with a site session open is told to end it before switching home', function () {
        $this->actingAs($this->member);
        app(EventContextService::class)->setViewingEvent($this->club->id);
        $station = Station::factory()->create(['event_configuration_id' => $this->club->eventConfiguration->id]);
        OperatingSession::factory()->create(['station_id' => $station->id, 'operator_user_id' => $this->member->id, 'end_time' => null]);

        $component = Livewire::test(EventContextBanner::class)
            ->call('switchToHome')
            ->assertNoRedirect();

        expect(json_encode($component->effects['xjs'] ?? []))->toContain('still logging as W1AW')
            ->and(app(EventContextService::class)->getContextEvent()->id)->toBe($this->club->id);
    });

    test('club operators without a home entry see no strip', function () {
        $this->actingAs(User::factory()->create());

        Livewire::test(EventContextBanner::class)
            ->assertDontSee('home-site-mode', false);
    });
});

describe('station callsign and picker', function () {
    test('the logbook header lists the club site and members at home, with the shown call picked', function () {
        AggregateClub::join($this->club, User::factory()->create(['call_sign' => 'N2ABC']));

        $html = $this->get(route('logbook.index', ['event' => $this->entry->id]))
            ->assertOk()
            ->assertSee('data-testid="station-picker"', false)
            ->assertSee('Operating from home')
            ->assertSee('Logbook Browser · K3CPK (home)')
            ->getContent();

        expect($html)->toContain('W1AW')
            ->toContain('N2ABC')
            ->toMatch('/<option value="[^"]*event='.$this->entry->id.'"\s+selected[^>]*>K3CPK<\/option>/');
    });

    test('the section map shows the picked call', function () {
        Livewire::withQueryParams(['event' => $this->entry->id])
            ->test(SectionMap::class)
            ->assertSet('event.id', $this->entry->id);

        $this->get(route('section-map', ['event' => $this->entry->id]))
            ->assertOk()
            ->assertSee('data-testid="station-picker"', false);
    });

    test('a site without home entries or other calls shows just its callsign', function () {
        $this->entry->forceDelete();

        $this->get(route('logbook.index', ['event' => $this->club->id]))
            ->assertOk()
            ->assertDontSee('data-testid="station-picker"', false)
            ->assertSee('Logbook Browser · W1AW');
    });

    test('the relays page names the call contacts go to', function () {
        Permission::firstOrCreate(['name' => 'enroll-relays']);
        $this->member->givePermissionTo('enroll-relays');
        $this->actingAs($this->member);

        Livewire::test(RelayEnrollment::class)
            ->assertSee('Relays · K3CPK (home)')
            ->assertSee('Contacts will go to K3CPK');
    });

    test('the station select header names the call being worked', function () {
        $this->actingAs($this->member);

        Livewire::test(StationSelect::class)
            ->assertSee('Select Station · K3CPK (home)');
    });
});

describe('shared gallery', function () {
    beforeEach(function () {
        $this->linked = Event::factory()->create([
            'linked_event_id' => $this->club->id,
            'start_time' => $this->club->start_time,
            'end_time' => $this->club->end_time,
        ]);
        $this->linkedConfig = EventConfiguration::factory()->create(['event_id' => $this->linked->id, 'callsign' => 'K1ABC']);
        $this->clubConfig = $this->club->eventConfiguration;
        $this->homeConfig = $this->entry->eventConfiguration;

        foreach ([$this->clubConfig, $this->linkedConfig, $this->homeConfig] as $config) {
            Image::factory()->create(['event_configuration_id' => $config->id, 'uploaded_by_user_id' => $this->member->id]);
        }
    });

    test('the site album shows photos from every call at the site and members at home', function () {
        expect($this->homeConfig->galleryConfiguration()->id)->toBe($this->clubConfig->id)
            ->and($this->linkedConfig->galleryConfiguration()->id)->toBe($this->clubConfig->id);

        Livewire::test(GalleryShow::class, ['eventConfiguration' => $this->clubConfig])
            ->assertCount('images', 3);
    });

    test('the gallery lists the site once with every photo counted', function () {
        $albums = Livewire::test(GalleryIndex::class)->instance()->events;

        expect($albums)->toHaveCount(1)
            ->and($albums->first()->id)->toBe($this->clubConfig->id)
            ->and($albums->first()->images_count)->toBe(3);
    });

    test('a home entry or linked call album opens the site album', function () {
        Livewire::test(GalleryShow::class, ['eventConfiguration' => $this->homeConfig])
            ->assertRedirect(route('gallery.show', $this->clubConfig));

        $this->actingAs($this->member);

        Livewire::test(GalleryUpload::class, ['eventConfiguration' => $this->linkedConfig])
            ->assertRedirect(route('gallery.upload', $this->clubConfig));
    });

    test('a member at home uploads to the site album', function () {
        $this->actingAs($this->member);

        expect(Livewire::test(GalleryIndex::class)->instance()->activeEventConfiguration->id)->toBe($this->clubConfig->id);
    });
});
