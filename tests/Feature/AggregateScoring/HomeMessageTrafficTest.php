<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Livewire\Messages\MessageForm;
use App\Livewire\Messages\MessageTrafficIndex;
use App\Livewire\Messages\W1awBulletinForm;
use App\Models\BulletinScheduleEntry;
use App\Models\EventBonus;
use App\Models\Message;
use App\Models\OperatingSession;
use App\Models\User;
use Database\Seeders\BonusTypeSeeder;
use Database\Seeders\EventTypeSeeder;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\AggregateClub;

beforeEach(function () {
    $this->seed([EventTypeSeeder::class, BonusTypeSeeder::class]);

    foreach (['log-contacts', 'edit-events', 'manage-bulletins'] as $permission) {
        Permission::firstOrCreate(['name' => $permission]);
    }

    $operator = Role::firstOrCreate(['name' => 'Operator', 'guard_name' => 'web']);
    $operator->givePermissionTo('log-contacts');

    $this->club = AggregateClub::create();
    $this->member = User::factory()->create(['call_sign' => 'K1XYZ']);
    $this->member->assignRole($operator);
    $this->entry = AggregateClub::join($this->club, $this->member);

    $this->clubOperator = User::factory()->create(['call_sign' => 'N1CLB']);
    $this->clubOperator->assignRole($operator);
});

test('a member at home logs traffic on their own entry and it scores there', function () {
    $this->actingAs($this->member)
        ->get(route('events.messages.index', $this->entry))
        ->assertOk()
        ->assertSee('K1XYZ (home)');

    $message = Message::factory()->create([
        'event_configuration_id' => $this->entry->eventConfiguration->id,
        'user_id' => $this->member->id,
    ]);

    Livewire::actingAs($this->member)
        ->test(MessageTrafficIndex::class, ['event' => $this->entry])
        ->call('markAsSent', $message->id);

    $entryBonus = EventBonus::where('event_configuration_id', $this->entry->eventConfiguration->id)
        ->whereHas('bonusType', fn ($query) => $query->where('code', 'nts_message'))
        ->first();

    expect($entryBonus?->calculated_points)->toBe(10)
        ->and(EventBonus::where('event_configuration_id', $this->club->eventConfiguration->id)->exists())->toBeFalse();
});

test('club operators cannot open a member\'s home traffic', function () {
    $message = Message::factory()->create(['event_configuration_id' => $this->entry->eventConfiguration->id]);

    $this->actingAs($this->clubOperator)->get(route('events.messages.index', $this->entry))->assertForbidden();
    $this->actingAs($this->clubOperator)->get(route('events.messages.create', $this->entry))->assertForbidden();
    $this->actingAs($this->clubOperator)->get(route('events.messages.edit', [$this->entry, $message]))->assertForbidden();
    $this->actingAs($this->clubOperator)->get(route('events.messages.print-all', $this->entry))->assertForbidden();
    $this->actingAs($this->clubOperator)->get(route('events.messages.print', [$this->entry, $message]))->assertForbidden();

    $this->actingAs($this->clubOperator)->get(route('events.messages.index', $this->club))->assertOk();
});

test('event managers can still open a member\'s home traffic', function () {
    $manager = User::factory()->create();
    $manager->givePermissionTo(['log-contacts', 'edit-events']);

    $this->actingAs($manager)->get(route('events.messages.index', $this->entry))->assertOk();
});

test('the sent-by list at home is the member and their operators, not the club roster', function () {
    $guest = User::factory()->create(['call_sign' => 'KD2GST']);
    $station = $this->entry->eventConfiguration->stations()->first();
    OperatingSession::factory()->create(['station_id' => $station->id, 'operator_user_id' => $guest->id]);

    $ids = Livewire::actingAs($this->member)
        ->test(MessageTrafficIndex::class, ['event' => $this->entry])
        ->instance()
        ->operators
        ->pluck('id');

    expect($ids->all())->toEqualCanonicalizing([$this->member->id, $guest->id]);

    $clubIds = Livewire::actingAs($this->clubOperator)
        ->test(MessageTrafficIndex::class, ['event' => $this->club])
        ->instance()
        ->operators
        ->pluck('id');

    expect($clubIds)->toContain($this->clubOperator->id)->toContain($this->member->id);
});

test('a home message cannot be credited to someone from the club roster', function () {
    $message = Message::factory()->create(['event_configuration_id' => $this->entry->eventConfiguration->id]);

    Livewire::actingAs($this->member)
        ->test(MessageTrafficIndex::class, ['event' => $this->entry])
        ->call('editSentBy', $message->id)
        ->set('selectedSentByUserId', $this->clubOperator->id)
        ->call('saveSentBy')
        ->assertHasErrors('selectedSentByUserId');

    expect($message->fresh()->sent_by_user_id)->toBeNull();
});

test('the SM/SEC template at home names the member\'s call and their own station', function () {
    Livewire::withQueryParams(['template' => 'sm'])
        ->actingAs($this->member)
        ->test(MessageForm::class, ['event' => $this->entry])
        ->assertSet('stationOfOrigin', 'K1XYZ')
        ->assertSee('send it from your station')
        ->assertDontSee('send it from the event site')
        ->tap(function ($component) {
            expect($component->get('messageText'))
                ->toStartWith('K1XYZ FIELD DAY')
                ->toContain('OPERATING FROM HOME FOR Podunk Hollow Radio Club');
        });
});

test('a member at home sees the club site\'s bulletin schedule and keeps their own copy', function () {
    BulletinScheduleEntry::factory()->create([
        'event_id' => $this->club->id,
        'mode' => 'cw',
        'frequencies' => '7.0475, 14.0475',
        'scheduled_at' => now()->addHours(2),
    ]);

    session(['viewing_event_id' => $this->entry->id]);

    Livewire::actingAs($this->member)
        ->test(W1awBulletinForm::class)
        ->assertSet('event.id', $this->entry->id)
        ->assertSee('7.0475, 14.0475')
        ->assertSee('K1XYZ (home)')
        ->assertDontSee('Add Transmission');
});
