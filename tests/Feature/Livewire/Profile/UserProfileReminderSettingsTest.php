<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Profile\UserProfile;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
});

describe('bulletin reminder settings', function () {
    test('adding a bulletin reminder minute waits for the profile save', function () {
        $component = Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('bulletinReminderMinute', 5)
            ->call('addBulletinReminderMinute')
            ->assertHasNoErrors()
            ->assertSet('bulletinReminderMinutes', [5, 15])
            ->assertSee("Reminder changes aren't saved yet.", false);

        expect($this->user->fresh()->getBulletinReminderMinutes())->toBe([15]);

        $component->call('saveProfile')
            ->assertHasNoErrors()
            ->assertDontSee("Reminder changes aren't saved yet.", false);

        expect($this->user->fresh()->getBulletinReminderMinutes())->toBe([5, 15]);
    });

    test('a typed bulletin reminder minute that was not added is saved with the profile', function () {
        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('bulletinReminderMinute', 30)
            ->call('saveProfile')
            ->assertHasNoErrors()
            ->assertSet('bulletinReminderMinute', null);

        expect($this->user->fresh()->getBulletinReminderMinutes())->toBe([15, 30]);
    });

    test('saving rejects an out-of-range bulletin reminder list', function () {
        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('bulletinReminderMinutes', [5, 90])
            ->call('saveProfile')
            ->assertHasErrors(['bulletinReminderMinutes.1']);

        expect($this->user->fresh()->getBulletinReminderMinutes())->toBe([15]);
    });

    test('can remove a bulletin reminder minute', function () {
        $this->user->setBulletinReminderMinutes([5, 15]);

        $component = Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->call('removeBulletinReminderMinute', 15)
            ->assertSet('bulletinReminderMinutes', [5]);

        expect($this->user->fresh()->getBulletinReminderMinutes())->toBe([5, 15]);

        $component->call('saveProfile')->assertHasNoErrors();

        expect($this->user->fresh()->getBulletinReminderMinutes())->toBe([5]);
    });

    test('rejects duplicate bulletin reminder minute', function () {
        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('bulletinReminderMinute', 15)
            ->call('addBulletinReminderMinute')
            ->assertHasErrors(['bulletinReminderMinute']);
    });

    test('rejects bulletin reminder value below 1', function () {
        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('bulletinReminderMinute', 0)
            ->call('addBulletinReminderMinute')
            ->assertHasErrors(['bulletinReminderMinute']);
    });

    test('rejects bulletin reminder value above 60', function () {
        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('bulletinReminderMinute', 61)
            ->call('addBulletinReminderMinute')
            ->assertHasErrors(['bulletinReminderMinute']);
    });

    test('rejects more than 5 bulletin reminders', function () {
        $this->user->setBulletinReminderMinutes([1, 5, 10, 15, 30]);

        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('bulletinReminderMinute', 45)
            ->call('addBulletinReminderMinute')
            ->assertHasErrors(['bulletinReminderMinute']);

        expect($this->user->fresh()->getBulletinReminderMinutes())->toBe([1, 5, 10, 15, 30]);
    });
});

describe('shift reminder settings', function () {
    test('adding a shift reminder minute waits for the profile save', function () {
        $component = Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('shiftReminderMinute', 5)
            ->call('addShiftReminderMinute')
            ->assertHasNoErrors()
            ->assertSet('shiftReminderMinutes', [5, 15])
            ->assertSee("Reminder changes aren't saved yet.", false);

        expect($this->user->fresh()->getShiftReminderMinutes())->toBe([15]);

        $component->call('saveProfile')
            ->assertHasNoErrors()
            ->assertDontSee("Reminder changes aren't saved yet.", false);

        expect($this->user->fresh()->getShiftReminderMinutes())->toBe([5, 15]);
    });

    test('a typed shift reminder minute that was not added is saved with the profile', function () {
        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('shiftReminderMinute', 30)
            ->call('saveProfile')
            ->assertHasNoErrors()
            ->assertSet('shiftReminderMinute', null);

        expect($this->user->fresh()->getShiftReminderMinutes())->toBe([15, 30]);
    });

    test('saving rejects an out-of-range shift reminder list', function () {
        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('shiftReminderMinutes', [5, 90])
            ->call('saveProfile')
            ->assertHasErrors(['shiftReminderMinutes.1']);

        expect($this->user->fresh()->getShiftReminderMinutes())->toBe([15]);
    });

    test('can remove a shift reminder minute', function () {
        $this->user->setShiftReminderMinutes([5, 15]);

        $component = Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->call('removeShiftReminderMinute', 15)
            ->assertSet('shiftReminderMinutes', [5]);

        expect($this->user->fresh()->getShiftReminderMinutes())->toBe([5, 15]);

        $component->call('saveProfile')->assertHasNoErrors();

        expect($this->user->fresh()->getShiftReminderMinutes())->toBe([5]);
    });

    test('rejects duplicate shift reminder minute', function () {
        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('shiftReminderMinute', 15)
            ->call('addShiftReminderMinute')
            ->assertHasErrors(['shiftReminderMinute']);
    });

    test('rejects shift reminder value below 1', function () {
        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('shiftReminderMinute', 0)
            ->call('addShiftReminderMinute')
            ->assertHasErrors(['shiftReminderMinute']);
    });

    test('rejects shift reminder value above 60', function () {
        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('shiftReminderMinute', 61)
            ->call('addShiftReminderMinute')
            ->assertHasErrors(['shiftReminderMinute']);
    });

    test('rejects more than 5 shift reminders', function () {
        $this->user->setShiftReminderMinutes([1, 5, 10, 15, 30]);

        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('shiftReminderMinute', 45)
            ->call('addShiftReminderMinute')
            ->assertHasErrors(['shiftReminderMinute']);

        expect($this->user->fresh()->getShiftReminderMinutes())->toBe([1, 5, 10, 15, 30]);
    });
});

describe('reminder preservation on profile save', function () {
    test('saveProfile preserves bulletin reminder minutes', function () {
        $this->user->setBulletinReminderMinutes([5, 10, 30]);

        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('first_name', 'Updated')
            ->call('saveProfile')
            ->assertHasNoErrors();

        expect($this->user->fresh()->getBulletinReminderMinutes())->toBe([5, 10, 30]);
    });

    test('saveProfile preserves shift reminder minutes', function () {
        $this->user->setShiftReminderMinutes([5, 10, 30]);

        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->set('first_name', 'Updated')
            ->call('saveProfile')
            ->assertHasNoErrors();

        expect($this->user->fresh()->getShiftReminderMinutes())->toBe([5, 10, 30]);
    });
});

describe('shift category toggle and email', function () {
    test('shift check-in reminder category defaults to enabled', function () {
        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->assertSet('notify_shift_checkin_reminder', true);
    });

    test('shift reminder email defaults to disabled', function () {
        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->assertSet('shift_reminder_email', false);
    });

    test('toggleAllCategories includes shift check-in reminder', function () {
        Livewire::actingAs($this->user)
            ->test(UserProfile::class)
            ->call('toggleAllCategories', false)
            ->assertSet('notify_shift_checkin_reminder', false)
            ->call('toggleAllCategories', true)
            ->assertSet('notify_shift_checkin_reminder', true);
    });
});

test('the profile tab has a single save button', function () {
    $html = Livewire::actingAs($this->user)->test(UserProfile::class)->html();

    expect(substr_count($html, 'Save Changes'))->toBe(1);
});

test('reminder remove buttons are labelled tap targets', function () {
    $this->user->setBulletinReminderMinutes([5]);

    Livewire::actingAs($this->user)
        ->test(UserProfile::class)
        ->assertSeeHtml('aria-label="Remove 5-minute reminder"')
        ->assertDontSeeHtml('btn btn-ghost btn-xs p-0 min-h-0 h-auto')
        // The badge's own text colour, so the × reads on blue in both themes.
        ->assertSeeHtml('text-current border-0 hover:bg-current/20 active:bg-current/30 pointer-coarse:size-11');
});

test('the leave-page warning is armed only while reminder changes are unsaved', function () {
    $component = Livewire::actingAs($this->user)
        ->test(UserProfile::class)
        ->assertSeeHtml('x-data="leaveGuard"')
        ->assertSeeHtml('data-unsaved="false"')
        ->call('removeShiftReminderMinute', 15)
        ->assertSeeHtml('data-unsaved="true"')
        ->assertSeeHtml('data-leave-message="Your reminder changes aren\'t saved. Leave this page anyway?"');

    $component->call('saveProfile')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-unsaved="false"');
});
