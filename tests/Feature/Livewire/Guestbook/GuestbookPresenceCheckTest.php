<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\PresenceType;
use App\Enums\VisitorCategory;
use App\Livewire\Guestbook\GuestbookForm;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\GuestbookEntry;
use App\Models\SavedLocation;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Tests run with a client address of 127.0.0.1, so 127.0.0.0/8 puts the
 * visitor on the event network and 10.0.0.0/8 leaves them off it.
 */

beforeEach(function () {
    $this->event = Event::factory()->create([
        'is_active' => true,
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
    $this->eventConfig = EventConfiguration::factory()->create([
        'event_id' => $this->event->id,
        'guestbook_enabled' => true,
        'latitude' => null,
        'longitude' => null,
        'guestbook_local_subnets' => null,
        'guestbook_detection_radius' => 500,
    ]);

    RateLimiter::clear('guestbook-entry:127.0.0.1');
    RateLimiter::clear('guestbook-kiosk-entry:127.0.0.1');
});

/**
 * Fill the required fields and try to sign In Person.
 */
function signGuestbookInPerson(Testable $component): Testable
{
    return $component
        ->set('name', 'Pat Visitor')
        ->set('visitor_category', VisitorCategory::GeneralPublic->value)
        ->set('presence_type', PresenceType::InPerson->value)
        ->call('save');
}

describe('no coordinates and no subnets', function () {
    test('anyone may sign in person, as before', function () {
        signGuestbookInPerson(Livewire::test(GuestbookForm::class))->assertHasNoErrors();

        expect(GuestbookEntry::sole()->presence_type)->toBe(PresenceType::InPerson);
    });

    test('the kiosk takes in-person entries, as before', function () {
        signGuestbookInPerson(Livewire::test(GuestbookForm::class, ['kiosk' => true]))->assertHasNoErrors();

        expect(GuestbookEntry::count())->toBe(1);
    });
});

describe('local subnets', function () {
    test('a visitor on a listed subnet signs in person without sharing location', function () {
        $this->eventConfig->update(['guestbook_local_subnets' => ['10.0.0.0/8', '127.0.0.0/8']]);

        $component = Livewire::test(GuestbookForm::class)
            ->assertSet('presence_type', PresenceType::InPerson->value)
            ->assertSet('onEventNetwork', true)
            ->call('locationUnavailable');

        signGuestbookInPerson($component)->assertHasNoErrors();

        expect(GuestbookEntry::sole()->presence_type)->toBe(PresenceType::InPerson);
    });

    test('a visitor off the listed subnets is refused in person with a clear message', function () {
        $this->eventConfig->update(['guestbook_local_subnets' => ['10.0.0.0/8']]);

        signGuestbookInPerson(Livewire::test(GuestbookForm::class))
            ->assertHasErrors(['presence_type'])
            ->assertSee('Connect to the event network to sign in person, or choose Online.');

        expect(GuestbookEntry::count())->toBe(0);
    });

    test('a visitor off the listed subnets can still sign online', function () {
        $this->eventConfig->update(['guestbook_local_subnets' => ['10.0.0.0/8']]);

        Livewire::test(GuestbookForm::class)
            ->set('name', 'Pat Visitor')
            ->set('visitor_category', VisitorCategory::GeneralPublic->value)
            ->set('presence_type', PresenceType::Online->value)
            ->call('save')
            ->assertHasNoErrors();

        expect(GuestbookEntry::sole()->presence_type)->toBe(PresenceType::Online);
    });

    test('blank and invalid saved lines are ignored rather than matched', function () {
        $this->eventConfig->update(['guestbook_local_subnets' => ['', 'not a network', '127.0.0.0/99', '10.0.0.0/8']]);

        expect($this->eventConfig->fresh()->guestbookSubnets())->toBe(['10.0.0.0/8']);

        signGuestbookInPerson(Livewire::test(GuestbookForm::class))->assertHasErrors(['presence_type']);
    });

    test('a kiosk on a listed subnet takes in-person entries', function () {
        $this->eventConfig->update(['guestbook_local_subnets' => ['127.0.0.0/8']]);

        signGuestbookInPerson(Livewire::test(GuestbookForm::class, ['kiosk' => true]))->assertHasNoErrors();

        expect(GuestbookEntry::count())->toBe(1);
    });

    test('a kiosk off the listed subnets refuses in-person entries', function () {
        $this->eventConfig->update(['guestbook_local_subnets' => ['10.0.0.0/8']]);

        signGuestbookInPerson(Livewire::test(GuestbookForm::class, ['kiosk' => true]))
            ->assertHasErrors(['presence_type'])
            ->assertSee('This kiosk is off the event network');

        expect(GuestbookEntry::count())->toBe(0);
    });

    test('a linked event uses the primary event\'s guestbook subnets', function () {
        $this->event->forceDelete();

        $primary = Event::factory()->create([
            'start_time' => now()->addDays(3),
            'end_time' => now()->addDays(4),
        ]);
        $primaryConfig = EventConfiguration::factory()->create([
            'event_id' => $primary->id,
            'guestbook_enabled' => true,
            'guestbook_local_subnets' => ['127.0.0.0/8'],
        ]);
        $linked = Event::factory()->create([
            'start_time' => now()->subHours(12),
            'end_time' => now()->addHours(12),
            'linked_event_id' => $primary->id,
        ]);
        EventConfiguration::factory()->create([
            'event_id' => $linked->id,
            'guestbook_enabled' => true,
            'guestbook_local_subnets' => ['10.0.0.0/8'],
        ]);

        signGuestbookInPerson(Livewire::test(GuestbookForm::class))->assertHasNoErrors();

        expect(GuestbookEntry::sole()->event_configuration_id)->toBe($primaryConfig->id);
    });
});

describe('event coordinates', function () {
    beforeEach(function () {
        $this->eventConfig->update(['latitude' => 39.7392, 'longitude' => -104.9903]);
        URL::forceScheme('https');
    });

    test('a visitor the browser places within the radius signs in person', function () {
        $component = Livewire::test(GuestbookForm::class);

        // About 110 m north of the event
        $component->call('reportPosition', 39.7402, -104.9903)
            ->assertReturned(fn (?array $result): bool => $result['near'] === true && $result['distance'] > 100 && $result['distance'] < 120)
            ->assertSet('presence_type', PresenceType::InPerson->value);

        signGuestbookInPerson($component)->assertHasNoErrors();

        expect(GuestbookEntry::sole()->presence_type)->toBe(PresenceType::InPerson);
    });

    test('a visitor the browser places outside the radius is refused in person', function () {
        $component = Livewire::test(GuestbookForm::class)
            ->call('reportPosition', 40.0150, -105.2705)
            ->assertSet('presence_type', PresenceType::Online->value)
            ->assertSet('nearEvent', false);

        signGuestbookInPerson($component)
            ->assertHasErrors(['presence_type'])
            ->assertSee('To sign in person, allow location access and tap Check location again.');
    });

    test('a visitor who blocks location is refused in person over HTTPS', function () {
        $component = Livewire::test(GuestbookForm::class)->call('locationUnavailable');

        signGuestbookInPerson($component)->assertHasErrors(['presence_type']);

        expect(GuestbookEntry::count())->toBe(0);
    });

    test('blocking location after a nearby reading clears it', function () {
        $component = Livewire::test(GuestbookForm::class)
            ->call('reportPosition', 39.7392, -104.9903)
            ->assertSet('nearEvent', true)
            ->call('locationUnavailable')
            ->assertSet('nearEvent', false);

        signGuestbookInPerson($component)->assertHasErrors(['presence_type']);
    });

    test('the browser cannot mark itself near the event', function () {
        Livewire::test(GuestbookForm::class)->set('nearEvent', true);
    })->throws(CannotUpdateLockedPropertyException::class);

    test('a visitor on a listed subnet signs in person with location blocked', function () {
        $this->eventConfig->update(['guestbook_local_subnets' => ['127.0.0.0/8']]);

        $component = Livewire::test(GuestbookForm::class)->call('locationUnavailable');

        signGuestbookInPerson($component)->assertHasNoErrors();
    });

    test('the refusal mentions the event Wi-Fi when subnets are listed', function () {
        $this->eventConfig->update(['guestbook_local_subnets' => ['10.0.0.0/8']]);

        signGuestbookInPerson(Livewire::test(GuestbookForm::class))
            ->assertSee('To sign in person, connect to the event network or allow location access and tap Check location again.');
    });

    test('a kiosk with coordinates but no subnets takes in-person entries, as before', function () {
        signGuestbookInPerson(Livewire::test(GuestbookForm::class, ['kiosk' => true]))->assertHasNoErrors();
    });

    test('out-of-range coordinates are ignored', function () {
        Livewire::test(GuestbookForm::class)
            ->call('reportPosition', 120.0, -104.9903)
            ->assertSet('nearEvent', false);
    });
});

test('on plain HTTP with coordinates and no subnets, the visitor\'s choice stands as before', function () {
    $this->eventConfig->update(['latitude' => 39.7392, 'longitude' => -104.9903]);
    URL::forceScheme('http');

    signGuestbookInPerson(Livewire::test(GuestbookForm::class))->assertHasNoErrors();
});

describe('subnet matching', function () {
    test('matches IPv4 and IPv6 networks and single addresses', function (string $ip, bool $expected) {
        $config = new EventConfiguration([
            'guestbook_local_subnets' => ['192.168.1.0/24', 'fd00:abcd::/32', '2001:db8::5'],
        ]);

        expect($config->guestbookSubnetsInclude($ip))->toBe($expected);
    })->with([
        'IPv4 inside' => ['192.168.1.42', true],
        'IPv4 outside' => ['192.168.2.42', false],
        'IPv4-mapped IPv6 inside' => ['::ffff:192.168.1.42', true],
        'IPv6 inside' => ['fd00:abcd:1::7', true],
        'IPv6 outside' => ['fd00:abce::7', false],
        'IPv6 single address' => ['2001:db8::5', true],
        'IPv6 neighbor of single address' => ['2001:db8::6', false],
        'empty' => ['', false],
    ]);

    test('no subnets matches nobody', function () {
        expect((new EventConfiguration)->guestbookSubnetsInclude('127.0.0.1'))->toBeFalse();
    });
});

describe('subnet validation', function () {
    test('accepts IPv4 and IPv6 networks', function (string $text) {
        expect(SavedLocation::invalidSubnetMessage($text))->toBeNull();
    })->with([
        "192.168.1.0/24\n10.0.0.0/8",
        'fd00::/64',
        "2001:db8::/32\n\n  192.168.0.0/16  ",
        '192.168.1.10',
        '::1',
    ]);

    test('rejects invalid networks', function (string $text) {
        expect(SavedLocation::invalidSubnetMessage($text))->toContain("isn't a valid network");
    })->with([
        'not-a-network',
        '192.168.256.0/24',
        '192.168.1.0/33',
        'fd00::/129',
        '192.168.1.0/',
        '192.168.1.0/-1',
        'fd00::/abc',
    ]);
});
