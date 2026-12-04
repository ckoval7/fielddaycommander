<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\InterestAvailability;
use App\Enums\LicenseClass;
use App\Livewire\Interest\InterestForm;
use App\Livewire\Schedule\InterestResponses;
use App\Livewire\Schedule\ScheduleTimeline;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventInterest;
use App\Models\Shift;
use App\Models\User;
use App\Services\EventContextService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    DB::table('system_config')->insert([
        'key' => 'setup_completed',
        'value' => 'true',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    config(['auth-security.registration_mode' => 'open']);
    RateLimiter::clear('event-interest:127.0.0.1');

    $this->event = Event::factory()->create([
        'name' => 'Field Day 2027',
        'start_time' => now()->addMonths(3),
        'end_time' => now()->addMonths(3)->addDay(),
    ]);

    $this->eventConfig = EventConfiguration::factory()->create([
        'event_id' => $this->event->id,
        'interest_form_enabled' => true,
    ]);
});

/**
 * Fill in a valid response on the form.
 */
function fillInterestForm(mixed $component, array $overrides = []): mixed
{
    $values = array_merge([
        'firstName' => 'Pat',
        'lastName' => 'Smith',
        'callsign' => 'k1abc',
        'email' => 'Pat@Example.com',
        'licenseClass' => LicenseClass::General->value,
        'availability' => [InterestAvailability::Setup->value, InterestAvailability::Overnight->value],
        'notes' => 'I can bring a generator.',
    ], $overrides);

    foreach ($values as $field => $value) {
        $component->set($field, $value);
    }

    return $component;
}

describe('public form', function () {
    test('says shift sign-ups are not open while the schedule has no open shifts', function () {
        Shift::factory()->create(['event_configuration_id' => $this->eventConfig->id, 'is_open' => false]);

        Livewire::test(InterestForm::class)
            ->assertSee("Shift sign-ups aren't open yet.", false)
            ->assertDontSee('View the Schedule');
    });

    test('points people at the schedule once shifts are open', function () {
        Shift::factory()->create(['event_configuration_id' => $this->eventConfig->id, 'is_open' => true]);

        Livewire::test(InterestForm::class)
            ->assertSee('Shift sign-ups are open')
            ->assertDontSee("Shift sign-ups aren't open yet.", false)
            ->assertSee('View the Schedule')
            ->assertSee(route('schedule.index'))
            // The button sits under the text, not beside it, so the text keeps its width on phones.
            ->assertSeeHtml('<div class="flex flex-col items-start gap-3">');
    });

    test('a linked event never takes responses of its own', function () {
        $this->eventConfig->update(['interest_form_enabled' => false]);
        $linked = Event::factory()->create([
            'start_time' => $this->event->start_time,
            'end_time' => $this->event->end_time,
            'linked_event_id' => $this->event->id,
        ]);
        EventConfiguration::factory()->create(['event_id' => $linked->id, 'interest_form_enabled' => true]);

        expect(app(EventContextService::class)->getOpenInterestEvent())->toBeNull();
    });

    test('the schedule asks people to count themselves in only until shifts are open', function () {
        session(['viewing_event_id' => $this->event->id]);
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(ScheduleTimeline::class)
            ->assertSee('Count Me In');

        Shift::factory()->create(['event_configuration_id' => $this->eventConfig->id, 'is_open' => true]);

        Livewire::actingAs($user)->test(ScheduleTimeline::class)
            ->assertDontSee('Count Me In');
    });

    test('the page loads for visitors without an account', function () {
        $this->get(route('interest.form'))
            ->assertOk()
            ->assertSee('Field Day 2027')
            ->assertSee('autocapitalize="characters"', false)
            ->assertSee('autocomplete="email"', false);
    });

    test('saves a response for the next event', function () {
        fillInterestForm(Livewire::test(InterestForm::class))
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('submitted', true);

        $interest = EventInterest::sole();

        expect($interest->event_configuration_id)->toBe($this->eventConfig->id)
            ->and($interest->email)->toBe('pat@example.com')
            ->and($interest->callsign)->toBe('K1ABC')
            ->and($interest->license_class)->toBe(LicenseClass::General)
            ->and($interest->availability->all())->toBe([InterestAvailability::Setup, InterestAvailability::Overnight])
            ->and($interest->user_id)->toBeNull()
            ->and(AuditLog::where('action', 'interest.response.sent')->where('auditable_id', $interest->id)->exists())->toBeTrue();
    });

    test('requires a name, an email and at least one time', function () {
        Livewire::test(InterestForm::class)
            ->call('save')
            ->assertHasErrors(['firstName', 'lastName', 'email', 'availability']);

        expect(EventInterest::count())->toBe(0);
    });

    test('call sign and license class are optional', function () {
        fillInterestForm(Livewire::test(InterestForm::class), ['callsign' => '', 'licenseClass' => ''])
            ->call('save')
            ->assertHasNoErrors();

        expect(EventInterest::sole())
            ->callsign->toBeNull()
            ->license_class->toBeNull();
    });

    test('sending again with the same email updates the earlier response', function () {
        fillInterestForm(Livewire::test(InterestForm::class))->call('save');

        fillInterestForm(Livewire::test(InterestForm::class), [
            'email' => 'pat@example.com',
            'availability' => [InterestAvailability::Teardown->value],
        ])
            ->call('save')
            ->assertSet('updatedExisting', true);

        expect(EventInterest::sole()->availability->all())->toBe([InterestAvailability::Teardown]);
    });

    test('a visitor cannot overwrite a response tied to an account', function () {
        $owner = User::factory()->create(['email' => 'pat@example.com']);
        EventInterest::factory()->for($this->eventConfig)->create([
            'email' => 'pat@example.com',
            'user_id' => $owner->id,
            'notes' => 'original',
        ]);

        fillInterestForm(Livewire::test(InterestForm::class), ['notes' => 'replaced'])
            ->call('save')
            ->assertHasErrors('form');

        expect(EventInterest::sole()->notes)->toBe('original');
    });

    test('is closed when the form is turned off', function () {
        $this->eventConfig->update(['interest_form_enabled' => false]);

        Livewire::test(InterestForm::class)
            ->assertSet('eventId', null)
            ->assertDontSee('wire:submit="save"', false);
    });

    test('never takes responses for an event that has ended', function () {
        $this->event->update(['start_time' => now()->subDays(3), 'end_time' => now()->subDays(2)]);

        Livewire::test(InterestForm::class)->assertSet('eventId', null);
    });

    test('quietly drops a filled-in honeypot', function () {
        fillInterestForm(Livewire::test(InterestForm::class), ['honeypot' => 'spam'])
            ->call('save')
            ->assertSet('submitted', true);

        expect(EventInterest::count())->toBe(0);
    });

    test('limits how often one network can send responses', function () {
        foreach (range(1, InterestForm::RATE_LIMIT) as $i) {
            fillInterestForm(Livewire::test(InterestForm::class), ['email' => "person{$i}@example.com"])->call('save');
        }

        fillInterestForm(Livewire::test(InterestForm::class), ['email' => 'one-more@example.com'])
            ->call('save')
            ->assertHasErrors('form');

        expect(EventInterest::count())->toBe(InterestForm::RATE_LIMIT);
    });
});

describe('accounts', function () {
    test('fills in a signed-in user\'s details and links the response', function () {
        $user = User::factory()->create([
            'first_name' => 'Pat',
            'last_name' => 'Smith',
            'call_sign' => 'K1ABC',
            'email' => 'pat@example.com',
            'license_class' => 'Extra',
        ]);

        $this->actingAs($user);

        Livewire::test(InterestForm::class)
            ->assertSet('firstName', 'Pat')
            ->assertSet('lastName', 'Smith')
            ->assertSet('callsign', 'K1ABC')
            ->assertSet('email', 'pat@example.com')
            ->assertSet('licenseClass', 'Extra')
            ->set('availability', [InterestAvailability::Daytime->value])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('submitted', true)
            ->assertDontSee(route('register'));

        expect(EventInterest::sole()->user_id)->toBe($user->id);
    });

    test('a signed-in user sees their earlier answers', function () {
        $user = User::factory()->create(['email' => 'pat@example.com']);
        EventInterest::factory()->for($this->eventConfig)->create([
            'email' => 'pat@example.com',
            'user_id' => $user->id,
            'availability' => [InterestAvailability::Evening],
            'notes' => 'Only Saturday',
        ]);

        $this->actingAs($user);

        Livewire::test(InterestForm::class)
            ->assertSet('availability', ['evening'])
            ->assertSet('notes', 'Only Saturday');
    });

    test('invites a visitor to create an account when registration is open', function () {
        fillInterestForm(Livewire::test(InterestForm::class))
            ->call('save')
            ->assertSee(route('register'));
    });

    test('does not invite a visitor to register when registration is disabled', function () {
        config(['auth-security.registration_mode' => 'disabled']);

        fillInterestForm(Livewire::test(InterestForm::class))
            ->call('save')
            ->assertDontSee(route('register'));
    });

    test('keeps a two-word first name whole for registration', function () {
        fillInterestForm(Livewire::test(InterestForm::class), ['firstName' => 'Mary Ann', 'lastName' => 'Smith'])
            ->call('save')
            ->assertHasNoErrors();

        expect(session(InterestForm::PREFILL_SESSION_KEY))
            ->toMatchArray(['first_name' => 'Mary Ann', 'last_name' => 'Smith'])
            ->and(EventInterest::sole()->full_name)->toBe('Mary Ann Smith');
    });

    test('the registration page starts with the visitor\'s details', function () {
        session()->put(InterestForm::PREFILL_SESSION_KEY, [
            'first_name' => 'Pat',
            'last_name' => 'Smith',
            'call_sign' => 'K1ABC',
            'email' => 'pat@example.com',
            'license_class' => 'General',
            'saved_at' => now()->getTimestamp(),
        ]);

        $this->get('/register')
            ->assertOk()
            ->assertSee('value="K1ABC"', false)
            ->assertSee('value="Pat"', false)
            ->assertSee('value="Smith"', false)
            ->assertSee('value="pat@example.com"', false)
            ->assertSee('name="license_class" value="General"', false);
    });

    test('the registration page drops details left by an earlier visitor', function () {
        session()->put(InterestForm::PREFILL_SESSION_KEY, [
            'first_name' => 'Pat',
            'email' => 'pat@example.com',
            'saved_at' => now()->subMinutes(InterestForm::PREFILL_MINUTES + 1)->getTimestamp(),
        ]);

        $this->get('/register')
            ->assertOk()
            ->assertDontSee('value="pat@example.com"', false)
            ->assertSessionMissing(InterestForm::PREFILL_SESSION_KEY);
    });

    test('registering claims the visitor\'s responses and keeps the license class', function () {
        Role::firstOrCreate(['name' => 'Operator', 'guard_name' => 'web']);
        EventInterest::factory()->for($this->eventConfig)->create(['email' => 'pat@example.com']);

        $this->post('/register', [
            'call_sign' => 'K1ABC',
            'first_name' => 'Pat',
            'last_name' => 'Smith',
            'email' => 'Pat@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'license_class' => 'General',
        ]);

        $user = User::where('call_sign', 'K1ABC')->sole();

        expect($user->license_class)->toBe('General')
            ->and(EventInterest::sole()->user_id)->toBe($user->id);
    });

    test('when accounts need approval, a pending registration leaves the response editable from the form', function () {
        config(['auth-security.registration_mode' => 'approval_required']);
        Role::firstOrCreate(['name' => 'Operator', 'guard_name' => 'web']);
        EventInterest::factory()->for($this->eventConfig)->create(['email' => 'pat@example.com']);

        $this->post('/register', [
            'call_sign' => 'K1ABC',
            'first_name' => 'Pat',
            'last_name' => 'Smith',
            'email' => 'pat@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);
        auth()->logout();

        expect(User::where('call_sign', 'K1ABC')->sole()->account_locked_at)->not->toBeNull()
            ->and(EventInterest::sole()->user_id)->toBeNull();

        fillInterestForm(Livewire::test(InterestForm::class), ['email' => 'pat@example.com', 'notes' => 'Changed while waiting'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('updatedExisting', true);

        expect(EventInterest::sole()->notes)->toBe('Changed while waiting');
    });

    test('when emails must be verified, responses stay unclaimed until the email is verified', function () {
        config(['auth-security.registration_mode' => 'email_verification_required']);
        Role::firstOrCreate(['name' => 'Operator', 'guard_name' => 'web']);
        EventInterest::factory()->for($this->eventConfig)->create(['email' => 'pat@example.com']);

        $this->withSession([InterestForm::PREFILL_SESSION_KEY => ['email' => 'pat@example.com']])
            ->post('/register', [
                'call_sign' => 'K1ABC',
                'first_name' => 'Pat',
                'last_name' => 'Smith',
                'email' => 'Pat@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'license_class' => 'General',
            ])
            ->assertSessionMissing(InterestForm::PREFILL_SESSION_KEY);

        $user = User::where('call_sign', 'K1ABC')->sole();

        expect(EventInterest::sole()->user_id)->toBeNull();

        $user->markEmailAsVerified();
        event(new Verified($user));

        expect(EventInterest::sole()->user_id)->toBe($user->id);
    });

    test('a signed-in user with an unverified email cannot take over a response sent under it', function () {
        config(['auth-security.registration_mode' => 'email_verification_required']);
        $interest = EventInterest::factory()->for($this->eventConfig)->create(['email' => 'pat@example.com', 'notes' => 'Only Saturday']);
        $user = User::factory()->unverified()->create(['email' => 'pat@example.com']);

        $this->actingAs($user);

        Livewire::test(InterestForm::class)
            ->assertSet('notes', '')
            ->set('availability', [InterestAvailability::Daytime->value])
            ->call('save')
            ->assertHasErrors('form');

        expect($interest->fresh()->user_id)->toBeNull()
            ->and($interest->fresh()->notes)->toBe('Only Saturday');
    });

    test('a signed-in user always updates their own response, whatever email is typed', function () {
        $user = User::factory()->create(['email' => 'pat@example.com']);
        EventInterest::factory()->for($this->eventConfig)->create(['email' => 'pat@example.com', 'user_id' => $user->id]);
        $other = EventInterest::factory()->for($this->eventConfig)->create(['email' => 'sam@example.com', 'notes' => 'Sam']);

        $this->actingAs($user);

        Livewire::test(InterestForm::class)
            ->set('email', 'sam@example.com')
            ->set('availability', [InterestAvailability::Daytime->value])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('updatedExisting', true);

        expect(EventInterest::count())->toBe(2)
            ->and($other->fresh()->user_id)->toBeNull()
            ->and($other->fresh()->notes)->toBe('Sam');
    });

    test('shows the same sign-in prompt whether or not the email has an account', function () {
        User::factory()->create(['email' => 'pat@example.com']);

        fillInterestForm(Livewire::test(InterestForm::class))
            ->call('save')
            ->assertSee(route('register'))
            ->assertSee(route('login'));
    });
});

describe('organizer view', function () {
    beforeEach(function () {
        Permission::firstOrCreate(['name' => 'manage-shifts']);
        $this->manager = User::factory()->create();
        $this->manager->givePermissionTo('manage-shifts');
    });

    test('needs the manage-shifts permission', function () {
        $this->actingAs(User::factory()->create());

        Livewire::test(InterestResponses::class, ['eventConfigId' => $this->eventConfig->id])
            ->assertForbidden();
    });

    test('lists responses with counts for each time', function () {
        EventInterest::factory()->for($this->eventConfig)->create([
            'first_name' => 'Pat',
            'last_name' => 'Smith',
            'availability' => [InterestAvailability::Setup, InterestAvailability::Overnight],
        ]);
        EventInterest::factory()->for($this->eventConfig)->create([
            'first_name' => 'Sam',
            'last_name' => 'Jones',
            'availability' => [InterestAvailability::Setup],
        ]);

        $this->actingAs($this->manager);

        $component = Livewire::test(InterestResponses::class, ['eventConfigId' => $this->eventConfig->id])
            ->assertSee('Pat Smith')
            ->assertSee('Sam Jones')
            ->assertSee(route('interest.form'));

        expect(collect($component->instance()->availabilityTally)->pluck('count', 'label')->all())->toMatchArray([
            'Setup' => 2,
            'Overnight' => 1,
            'Daytime' => 0,
        ]);
    });

    test('turns the public form on and off', function () {
        $this->actingAs($this->manager);

        Livewire::test(InterestResponses::class, ['eventConfigId' => $this->eventConfig->id])
            ->set('formEnabled', false);

        expect($this->eventConfig->fresh()->interest_form_enabled)->toBeFalse()
            ->and(AuditLog::where('action', 'interest.form.closed')->exists())->toBeTrue();
    });

    test('cannot open the form for an event that has ended', function () {
        $this->eventConfig->update(['interest_form_enabled' => false]);
        $this->event->update(['start_time' => now()->subDays(3), 'end_time' => now()->subDays(2)]);

        $this->actingAs($this->manager);

        Livewire::test(InterestResponses::class, ['eventConfigId' => $this->eventConfig->id])
            ->set('formEnabled', true)
            ->assertSet('formEnabled', false);

        expect($this->eventConfig->fresh()->interest_form_enabled)->toBeFalse();
    });

    test('deletes a response', function () {
        $interest = EventInterest::factory()->for($this->eventConfig)->create();

        $this->actingAs($this->manager);

        Livewire::test(InterestResponses::class, ['eventConfigId' => $this->eventConfig->id])
            ->call('deleteResponse', $interest->id);

        expect(EventInterest::count())->toBe(0)
            ->and(AuditLog::where('action', 'interest.response.deleted')->exists())->toBeTrue();
    });

    test('cannot delete a response from another event', function () {
        $other = EventInterest::factory()->create();

        $this->actingAs($this->manager);

        Livewire::test(InterestResponses::class, ['eventConfigId' => $this->eventConfig->id])
            ->call('deleteResponse', $other->id)
            ->assertNotFound();

        expect(EventInterest::count())->toBe(1);
    });
});
