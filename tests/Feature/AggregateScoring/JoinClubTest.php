<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\ClubMemberStatus;
use App\Enums\NotificationCategory;
use App\Livewire\Aggregate\JoinClub;
use App\Models\Section;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\AggregateClub;

beforeEach(function () {
    Permission::firstOrCreate(['name' => 'log-contacts']);
    Permission::firstOrCreate(['name' => 'edit-events']);
    Role::firstOrCreate(['name' => 'Operator', 'guard_name' => 'web'])->givePermissionTo('log-contacts');

    $this->club = AggregateClub::create();
    $this->section = Section::query()->first();
    AggregateClub::classId('E');
});

function guestJoin(string $token, array $overrides = []): Testable
{
    $test = Livewire::test(JoinClub::class, ['token' => $token]);

    foreach ([
        'entryCallsign' => 'k1new',
        'firstName' => 'Jane',
        'lastName' => 'Smith',
        'email' => 'jane@example.com',
        'password' => 'correct-horse-battery',
        'password_confirmation' => 'correct-horse-battery',
        'classCode' => 'D',
        'power' => 'low',
        ...$overrides,
    ] as $field => $value) {
        $test->set($field, $value);
    }

    return $test->call('join');
}

test('the join page renders the club it scores for', function () {
    $this->get(route('home-entry.join', $this->club->aggregate_join_token))
        ->assertOk()
        ->assertSee('Podunk Hollow Radio Club')
        ->assertSee('autocapitalize="characters"', false);
});

test('a bad or closed link says it is not taking members', function () {
    $this->get(route('home-entry.join', 'nope'))
        ->assertOk()
        ->assertSee('isn\'t taking new members', false);
});

test('someone without an account joins in one step and is signed in', function () {
    config(['auth-security.registration_mode' => 'disabled']);

    guestJoin($this->club->aggregate_join_token)
        ->assertHasNoErrors()
        ->assertRedirect(route('home-entry.show'));

    $user = User::where('call_sign', 'K1NEW')->firstOrFail();
    $entry = $this->club->homeEntries()->with('eventConfiguration')->sole();

    expect(Auth::id())->toBe($user->id)
        ->and($user->hasRole('Operator'))->toBeTrue()
        ->and($user->account_locked_at)->toBeNull()
        ->and($entry->eventConfiguration->callsign)->toBe('K1NEW')
        ->and($entry->eventConfiguration->owner_user_id)->toBe($user->id)
        ->and($entry->eventConfiguration->section_id)->toBe($this->club->eventConfiguration->section_id);
});

test('a placeholder account a logger made for the call is taken over', function () {
    $ghost = User::factory()->create(['call_sign' => 'K1NEW', 'is_ghost' => true, 'account_locked_at' => now(), 'email' => 'k1new@imported.local']);

    guestJoin($this->club->aggregate_join_token)->assertHasNoErrors();

    $ghost->refresh();

    expect($ghost->is_ghost)->toBeFalse()
        ->and($ghost->account_locked_at)->toBeNull()
        ->and($ghost->email)->toBe('jane@example.com')
        ->and(Auth::id())->toBe($ghost->id)
        ->and(User::where('call_sign', 'K1NEW')->count())->toBe(1);
});

test('a call that already has a real account must sign in first', function () {
    User::factory()->create(['call_sign' => 'K1NEW']);

    guestJoin($this->club->aggregate_join_token)->assertHasErrors('entryCallsign');

    expect($this->club->homeEntries()->count())->toBe(0);
});

test('the club call and its variants are refused', function () {
    guestJoin($this->club->aggregate_join_token, ['entryCallsign' => 'w1aw/2'])->assertHasErrors('entryCallsign');

    expect($this->club->homeEntries()->count())->toBe(0);
});

test('a signed-in member joins with their call already filled in', function () {
    $member = User::factory()->create(['call_sign' => 'K1MEM']);

    Livewire::actingAs($member)
        ->test(JoinClub::class, ['token' => $this->club->aggregate_join_token])
        ->assertSet('entryCallsign', 'K1MEM')
        ->set('classCode', 'E')
        ->set('powerSource', 'solar')
        ->set('power', 'qrp')
        ->call('join')
        ->assertHasNoErrors()
        ->assertRedirect(route('home-entry.show'));

    $config = $this->club->homeEntries()->sole()->eventConfiguration;

    expect($config->operatingClass->code)->toBe('E')
        ->and($config->max_power_watts)->toBe(5)
        ->and($config->uses_solar)->toBeTrue();
});

test('a member who already joined goes straight to their entry', function () {
    $member = User::factory()->create(['call_sign' => 'K1MEM']);
    AggregateClub::join($this->club, $member);

    Livewire::actingAs($member)
        ->test(JoinClub::class, ['token' => $this->club->aggregate_join_token])
        ->assertRedirect(route('home-entry.show'));
});

test('with approvals on, the entry waits and managers are told', function () {
    $club = AggregateClub::create(requiresApproval: true);
    $manager = User::factory()->create();
    $manager->givePermissionTo('edit-events');

    guestJoin($club->aggregate_join_token)->assertHasNoErrors();

    $config = $club->homeEntries()->sole()->eventConfiguration;
    $notification = $manager->notifications()->sole();

    expect($config->club_status)->toBe(ClubMemberStatus::Pending)
        ->and($notification->data['category'])->toBe(NotificationCategory::HomeMembers->value)
        ->and($notification->data['message'])->toContain('K1NEW')
        ->and($notification->data['url'])->toBe(route('events.home-members', $club));
});
