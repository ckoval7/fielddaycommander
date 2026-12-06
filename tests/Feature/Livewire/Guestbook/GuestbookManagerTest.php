<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\PresenceType;
use App\Enums\VisitorCategory;
use App\Livewire\Guestbook\GuestbookManager;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\GuestbookEntry;
use App\Models\User;
use App\Scoring\DomainEvents\GuestbookEntryChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event as EventFacade;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\StreamedResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Create permissions
    Permission::create(['name' => 'manage-guestbook']);

    // Create event and configuration
    $this->event = Event::factory()->create([
        'name' => 'Field Day 2026',
        'start_time' => now()->addDays(7),
        'end_time' => now()->addDays(9),
    ]);

    $this->eventConfig = EventConfiguration::factory()->create([
        'event_id' => $this->event->id,
        'guestbook_enabled' => true,
    ]);

    // Create users with permissions
    $this->admin = User::factory()->create([
        'first_name' => 'Admin',
        'last_name' => 'User',
    ]);
    $this->admin->givePermissionTo('manage-guestbook');

    $this->regularUser = User::factory()->create([
        'first_name' => 'Regular',
        'last_name' => 'User',
    ]);
});

// =============================================================================
// Access Tests (3 tests)
// =============================================================================

describe('access control', function () {
    test('requires authentication', function () {
        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->assertForbidden();
    });

    test('requires manage-guestbook permission', function () {
        $this->actingAs($this->regularUser);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->assertForbidden();
    });

    test('allows users with manage-guestbook permission', function () {
        $this->actingAs($this->admin);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->assertStatus(200)
            ->assertSee($this->event->name);
    });
});

// =============================================================================
// List Display Tests (3 tests)
// =============================================================================

describe('list display', function () {
    test('displays guestbook entries for the event', function () {
        $this->actingAs($this->admin);

        $entry = GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'callsign' => 'W1AW',
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->assertSee('John Doe')
            ->assertSee('W1AW');
    });

    test('a linked event manages the guestbook it shares with its primary event', function () {
        $this->actingAs($this->admin);

        $linked = Event::factory()->create([
            'start_time' => $this->event->start_time,
            'end_time' => $this->event->end_time,
            'linked_event_id' => $this->event->id,
        ]);
        $linkedConfig = EventConfiguration::factory()->create([
            'event_id' => $linked->id,
            'guestbook_enabled' => false,
        ]);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Primary',
            'last_name' => 'Visitor',
        ]);
        GuestbookEntry::factory()->create([
            'event_configuration_id' => $linkedConfig->id,
            'first_name' => 'Linked',
            'last_name' => 'Visitor',
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $linked])
            ->assertSet('eventConfig.id', $this->eventConfig->id)
            ->assertSee('Primary Visitor')
            ->assertSee('Linked Visitor')
            ->assertDontSee('The guestbook is currently disabled');
    });

    test('does not show entries from other events', function () {
        $this->actingAs($this->admin);

        // Entry for this event
        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Current',
            'last_name' => 'Event',
        ]);

        // Entry for another event
        $otherEventConfig = EventConfiguration::factory()->create();
        GuestbookEntry::factory()->create([
            'event_configuration_id' => $otherEventConfig->id,
            'first_name' => 'Other',
            'last_name' => 'Event',
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->assertSee('Current Event')
            ->assertDontSee('Other Event');
    });

    test('paginates entries', function () {
        $this->actingAs($this->admin);

        // Create more than one page of entries (25 per page)
        GuestbookEntry::factory()->count(30)->create([
            'event_configuration_id' => $this->eventConfig->id,
        ]);

        $component = Livewire::test(GuestbookManager::class, ['event' => $this->event]);

        // First page should have 25 entries
        expect($component->get('entries')->count())->toBe(25);
        expect($component->get('entries')->total())->toBe(30);
    });
});

// =============================================================================
// Search and Filter Tests (4 tests)
// =============================================================================

describe('search and filters', function () {
    test('filters entries by search query', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'callsign' => 'W1AW',
        ]);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'callsign' => 'K2XYZ',
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('search', 'W1AW')
            ->assertSee('John Doe')
            ->assertDontSee('Jane Smith');
    });

    test('filters entries by presence type', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->inPerson()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'In',
            'last_name' => 'Person',
        ]);

        GuestbookEntry::factory()->online()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Online',
            'last_name' => 'User',
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('filterPresence', PresenceType::InPerson->value)
            ->assertSee('In Person')
            ->assertDontSee('Online User');
    });

    test('filters entries by visitor category', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->electedOfficial()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Mayor',
            'last_name' => 'Smith',
        ]);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Regular',
            'last_name' => 'Visitor',
            'visitor_category' => VisitorCategory::GeneralPublic,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('filterCategory', VisitorCategory::ElectedOfficial->value)
            ->assertSee('Mayor Smith')
            ->assertDontSee('Regular Visitor');
    });

    test('filters entries by verification status', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->verified()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Verified',
            'last_name' => 'User',
        ]);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Unverified',
            'last_name' => 'User',
            'is_verified' => false,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('filterVerified', 'verified')
            ->assertSee('Verified User')
            ->assertDontSee('Unverified User');
    });
});

// =============================================================================
// Verification Tests (3 tests)
// =============================================================================

describe('entry verification', function () {
    test('opens verify modal for entry', function () {
        $this->actingAs($this->admin);

        $entry = GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'visitor_category' => VisitorCategory::GeneralPublic,
            'is_verified' => false,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->call('openVerifyModal', $entry->id)
            ->assertSet('showVerifyModal', true)
            ->assertSet('editingEntryId', $entry->id)
            ->assertSet('editCategory', VisitorCategory::GeneralPublic->value)
            ->assertSet('editVerified', false);
    });

    test('updates entry verification', function () {
        $this->actingAs($this->admin);

        $entry = GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'visitor_category' => VisitorCategory::GeneralPublic,
            'is_verified' => false,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('editingEntryId', $entry->id)
            ->set('editCategory', VisitorCategory::ElectedOfficial->value)
            ->set('editVerified', true)
            ->call('saveVerification')
            ->assertSet('showVerifyModal', false)
            ->assertDispatched('toast');

        $entry->refresh();
        expect($entry->is_verified)->toBeTrue();
        expect($entry->visitor_category)->toBe(VisitorCategory::ElectedOfficial);
        expect($entry->verified_by)->toBe($this->admin->id);
        expect($entry->verified_at)->not->toBeNull();
    });
});

// =============================================================================
// Bulk Action Tests (3 tests)
// =============================================================================

describe('bulk actions', function () {
    test('selects all visible entries', function () {
        $this->actingAs($this->admin);

        $entries = GuestbookEntry::factory()->count(5)->create([
            'event_configuration_id' => $this->eventConfig->id,
        ]);

        $component = Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->call('toggleSelectAll');

        expect($component->get('selectedIds'))
            ->toHaveCount(5)
            ->toEqualCanonicalizing($entries->pluck('id')->toArray());
    });

    test('bulk verifies selected entries', function () {
        $this->actingAs($this->admin);

        $entries = GuestbookEntry::factory()->count(3)->create([
            'event_configuration_id' => $this->eventConfig->id,
            'is_verified' => false,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('selectedIds', $entries->pluck('id')->toArray())
            ->call('bulkVerify')
            ->assertSet('selectedIds', [])
            ->assertDispatched('toast');

        foreach ($entries as $entry) {
            $entry->refresh();
            expect($entry->is_verified)->toBeTrue();
            expect($entry->verified_by)->toBe($this->admin->id);
        }
    });

    test('bulk unverifies selected entries', function () {
        $this->actingAs($this->admin);

        $entries = GuestbookEntry::factory()->verified()->count(3)->create([
            'event_configuration_id' => $this->eventConfig->id,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('selectedIds', $entries->pluck('id')->toArray())
            ->call('bulkUnverify')
            ->assertSet('selectedIds', [])
            ->assertDispatched('toast');

        foreach ($entries as $entry) {
            $entry->refresh();
            expect($entry->is_verified)->toBeFalse();
            expect($entry->verified_by)->toBeNull();
            expect($entry->verified_at)->toBeNull();
        }
    });
});

// =============================================================================
// Delete Tests (2 tests)
// =============================================================================

describe('entry deletion', function () {
    test('soft deletes entry', function () {
        $this->actingAs($this->admin);

        $entry = GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('deletingEntryId', $entry->id)
            ->call('deleteEntry')
            ->assertSet('showDeleteModal', false)
            ->assertDispatched('toast');

        // Entry should be soft deleted (not visible in normal queries)
        expect(GuestbookEntry::find($entry->id))->toBeNull();
        // But should still exist with trashed entries
        expect(GuestbookEntry::withTrashed()->find($entry->id))->not->toBeNull();
        // And should have a deleted_at timestamp
        expect(GuestbookEntry::withTrashed()->find($entry->id)->deleted_at)->not->toBeNull();
    });

    test('removes deleted entry from the bulk selection', function () {
        $this->actingAs($this->admin);

        $entries = GuestbookEntry::factory()->count(2)->create([
            'event_configuration_id' => $this->eventConfig->id,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('selectedIds', $entries->pluck('id')->all())
            ->call('openDeleteModal', $entries[0]->id)
            ->call('deleteEntry')
            ->assertSet('selectedIds', [$entries[1]->id]);
    });

    test('cannot delete an entry from another event', function () {
        $this->actingAs($this->admin);

        $otherEntry = GuestbookEntry::factory()->create();

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('deletingEntryId', $otherEntry->id)
            ->call('deleteEntry')
            ->assertNotFound();

        expect(GuestbookEntry::find($otherEntry->id))->not->toBeNull();
    });
});

describe('bulk action scoping and scoring', function () {
    test('row checkboxes sync the selection live so the bulk actions bar appears', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
        ]);

        $html = Livewire::test(GuestbookManager::class, ['event' => $this->event])->html();

        expect($html)->toMatch("/entangle\\('selectedIds'\\)\\.live/");
    });

    test('bulk actions ignore entries from other events', function (string $action) {
        $this->actingAs($this->admin);

        $ownEntry = GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'is_verified' => $action === 'bulkUnverify',
        ]);
        $otherEntry = GuestbookEntry::factory()->create([
            'is_verified' => $action === 'bulkUnverify',
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('selectedIds', [$ownEntry->id, $otherEntry->id])
            ->call($action);

        $otherEntry->refresh();
        expect($otherEntry->trashed())->toBeFalse();
        expect($otherEntry->is_verified)->toBe($action === 'bulkUnverify');
    })->with(['bulkVerify', 'bulkUnverify', 'bulkDelete']);

    test('bulk actions trigger bonus scoring reconciliation', function (string $action) {
        $this->actingAs($this->admin);

        $entries = GuestbookEntry::factory()->electedOfficial()->count(2)->create([
            'event_configuration_id' => $this->eventConfig->id,
            'is_verified' => $action !== 'bulkVerify',
        ]);

        EventFacade::fake([GuestbookEntryChanged::class]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('selectedIds', $entries->pluck('id')->all())
            ->call($action);

        EventFacade::assertDispatchedTimes(GuestbookEntryChanged::class, 2);
    })->with(['bulkVerify', 'bulkUnverify', 'bulkDelete']);
});

// =============================================================================
// Additional Feature Tests (3 tests)
// =============================================================================

describe('additional features', function () {
    test('clear filters resets all filter values', function () {
        $this->actingAs($this->admin);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('search', 'test')
            ->set('filterPresence', PresenceType::InPerson->value)
            ->set('filterCategory', VisitorCategory::ElectedOfficial->value)
            ->set('filterVerified', 'verified')
            ->call('clearFilters')
            ->assertSet('search', '')
            ->assertSet('filterPresence', null)
            ->assertSet('filterCategory', null)
            ->assertSet('filterVerified', null);
    });

    test('entry stats are calculated correctly', function () {
        $this->actingAs($this->admin);

        // Create mix of entries
        GuestbookEntry::factory()->verified()->inPerson()->electedOfficial()->count(2)->create([
            'event_configuration_id' => $this->eventConfig->id,
        ]);

        GuestbookEntry::factory()->online()->count(3)->create([
            'event_configuration_id' => $this->eventConfig->id,
            'is_verified' => false,
        ]);

        $component = Livewire::test(GuestbookManager::class, ['event' => $this->event]);

        $stats = $component->get('entryStats');
        expect($stats['total'])->toBe(5);
        expect($stats['verified'])->toBe(2);
        expect($stats['unverified'])->toBe(3);
        expect($stats['in_person'])->toBe(2);
        expect($stats['online'])->toBe(3);
        expect($stats['bonus_eligible'])->toBe(2);
    });

    test('winter field day hides the guestbook visit bonuses', function () {
        $this->actingAs($this->admin);

        $this->event->update([
            'event_type_id' => EventType::firstOrCreate(['code' => 'WFD'], ['name' => 'Winter Field Day', 'is_active' => true])->id,
            'rules_version' => '2026',
        ]);

        GuestbookEntry::factory()->verified()->electedOfficial()->create([
            'event_configuration_id' => $this->eventConfig->id,
        ]);

        $component = Livewire::test(GuestbookManager::class, ['event' => $this->event->fresh()]);

        expect($component->get('bonusCategories'))->toBe([]);
        expect($component->get('entryStats')['bonus_eligible'])->toBe(0);
        $component->assertDontSee('Guestbook Bonuses')
            ->assertDontSee('Bonus Eligible')
            ->assertSee('Elected Official');
    });

    test('winter field day lays out the five stat tiles without an orphan on phones', function () {
        $this->actingAs($this->admin);

        $this->event->update([
            'event_type_id' => EventType::firstOrCreate(['code' => 'WFD'], ['name' => 'Winter Field Day', 'is_active' => true])->id,
            'rules_version' => '2026',
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event->fresh()])
            ->assertSeeHtml('grid grid-cols-2 md:grid-cols-5 gap-4')
            ->assertSeeHtml('stat bg-base-100 rounded-lg shadow col-span-2 md:col-span-1');
    });

    test('field day shows the guestbook visit bonuses', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->verified()->electedOfficial()->create([
            'event_configuration_id' => $this->eventConfig->id,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->assertSee('Guestbook Bonuses')
            ->assertSee('Bonus Eligible')
            ->assertSeeHtml('<span class="text-base-content/60">· Bonus Eligible</span>')
            ->assertSeeHtml('<div class="text-base-content/60">Bonus Eligible</div>');
    });

    test('entry rows show category, presence and callsign as plain text, not badges or code', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->verified()->electedOfficial()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'callsign' => 'K1ABC',
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->assertSee('K1ABC')
            ->assertSeeHtml('<span class="whitespace-nowrap">In Person</span>')
            ->assertDontSeeHtml('<code')
            ->assertDontSeeHtml('font-mono')
            ->assertDontSeeHtml('badge-warning')
            ->assertDontSeeHtml('badge-info');
    });

    test('search resets pagination', function () {
        $this->actingAs($this->admin);

        // Create enough entries to have multiple pages
        GuestbookEntry::factory()->count(30)->create([
            'event_configuration_id' => $this->eventConfig->id,
        ]);

        $component = Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->call('nextPage') // Go to page 2
            ->set('search', 'test'); // Trigger search

        // Should reset to page 1
        expect($component->get('entries')->currentPage())->toBe(1);
    });
});

// =============================================================================
// Bulk Action Edge Cases (2 tests)
// =============================================================================

describe('bulk action limits', function () {
    test('bulk verify respects 100 entry limit', function () {
        $this->actingAs($this->admin);

        $entries = GuestbookEntry::factory()->count(101)->create([
            'event_configuration_id' => $this->eventConfig->id,
            'is_verified' => false,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('selectedIds', $entries->pluck('id')->toArray())
            ->call('bulkVerify')
            ->assertDispatched('toast');

        // Should not verify any entries due to limit
        expect(GuestbookEntry::where('is_verified', true)->count())->toBe(0);
    });

    test('bulk delete respects 100 entry limit', function () {
        $this->actingAs($this->admin);

        $entries = GuestbookEntry::factory()->count(101)->create([
            'event_configuration_id' => $this->eventConfig->id,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('selectedIds', $entries->pluck('id')->toArray())
            ->call('bulkDelete')
            ->assertDispatched('toast');

        // Should not delete any entries due to limit
        expect(GuestbookEntry::count())->toBe(101);
    });
});

// =============================================================================
// CSV Export Tests (6 tests)
// =============================================================================

describe('csv export', function () {
    test('exports guestbook entries to CSV', function () {
        $this->actingAs($this->admin);

        $verifier = User::factory()->create([
            'first_name' => 'Admin',
            'last_name' => 'Verifier',
        ]);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'callsign' => 'W1ABC',
            'email' => 'john@example.com',
            'presence_type' => PresenceType::InPerson,
            'visitor_category' => VisitorCategory::ElectedOfficial,
            'is_verified' => true,
            'verified_by' => $verifier->id,
        ]);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'callsign' => 'KC1XYZ',
            'email' => 'jane@example.com',
            'presence_type' => PresenceType::Online,
            'visitor_category' => VisitorCategory::GeneralPublic,
            'is_verified' => false,
        ]);

        $component = new GuestbookManager;
        $component->mount($this->event);

        $response = $component->exportCsv();

        expect($response)->toBeInstanceOf(StreamedResponse::class);
        expect($response->headers->get('Content-Type'))->toBe('text/csv');
        expect($response->headers->get('Content-Disposition'))
            ->toContain('guestbook-field-day-2026-'.now()->format('Y-m-d').'.csv');
    });

    test('csv export includes correct headers', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
        ]);

        $component = new GuestbookManager;
        $component->mount($this->event);

        $response = $component->exportCsv();

        ob_start();
        $response->sendContent();
        $output = ob_get_clean();

        $lines = explode("\n", trim($output));
        $header = str_getcsv($lines[0]);

        expect($header)->toBe([
            'Name',
            'Callsign',
            'Email',
            'Category',
            'Presence',
            'Verified',
            'Verified By',
            'Signed At',
        ]);
    });

    test('csv export respects search filter', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'callsign' => 'W1ABC',
        ]);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'callsign' => 'KC1XYZ',
            'email' => 'jane@example.com',
        ]);

        $component = new GuestbookManager;
        $component->mount($this->event);
        $component->search = 'John';

        $response = $component->exportCsv();

        ob_start();
        $response->sendContent();
        $output = ob_get_clean();

        $lines = explode("\n", trim($output));
        expect(count($lines))->toBe(2);
        expect($lines[1])->toContain('John Doe');
        expect($lines[1])->not->toContain('Jane Smith');
    });

    test('csv export respects presence filter', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'In',
            'last_name' => 'Person',
            'presence_type' => PresenceType::InPerson,
        ]);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Online',
            'last_name' => 'User',
            'presence_type' => PresenceType::Online,
        ]);

        $component = new GuestbookManager;
        $component->mount($this->event);
        $component->filterPresence = PresenceType::InPerson->value;

        $response = $component->exportCsv();

        ob_start();
        $response->sendContent();
        $output = ob_get_clean();

        $lines = explode("\n", trim($output));
        expect(count($lines))->toBe(2);
        expect($lines[1])->toContain('In Person');
    });

    test('csv export respects verified filter', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Verified',
            'is_verified' => true,
        ]);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Unverified',
            'is_verified' => false,
        ]);

        $component = new GuestbookManager;
        $component->mount($this->event);
        $component->filterVerified = 'verified';

        $response = $component->exportCsv();

        ob_start();
        $response->sendContent();
        $output = ob_get_clean();

        $lines = explode("\n", trim($output));
        expect(count($lines))->toBe(2);
        expect($lines[1])->toContain('Verified');
        expect($lines[1])->not->toContain('Unverified');
    });

    test('csv export includes verified by name', function () {
        $this->actingAs($this->admin);

        $verifier = User::factory()->create([
            'first_name' => 'Admin',
            'last_name' => 'Verifier',
        ]);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Test',
            'is_verified' => true,
            'verified_by' => $verifier->id,
        ]);

        $component = new GuestbookManager;
        $component->mount($this->event);

        $response = $component->exportCsv();

        ob_start();
        $response->sendContent();
        $output = ob_get_clean();

        expect($output)->toContain('Admin Verifier');
    });
});

// =============================================================================
// Audit Logging Tests (6 tests)
// =============================================================================

describe('audit logging', function () {
    test('logs guestbook.entry.updated when saveVerification is called', function () {
        $this->actingAs($this->admin);

        $entry = GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'visitor_category' => VisitorCategory::GeneralPublic,
            'is_verified' => false,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->call('openVerifyModal', $entry->id)
            ->set('editCategory', VisitorCategory::Media->value)
            ->set('editVerified', true)
            ->call('saveVerification');

        $auditLog = AuditLog::where('action', 'guestbook.entry.updated')->first();

        expect($auditLog)->not->toBeNull();
        expect($auditLog->user_id)->toBe($this->admin->id);
        expect($auditLog->auditable_type)->toBe(GuestbookEntry::class);
        expect($auditLog->auditable_id)->toBe($entry->id);
        expect($auditLog->old_values)->toMatchArray([
            'visitor_category' => VisitorCategory::GeneralPublic->value,
            'is_verified' => false,
            'verified_by' => null,
            'verified_at' => null,
        ]);
        expect($auditLog->new_values)->toMatchArray([
            'visitor_category' => VisitorCategory::Media->value,
            'is_verified' => true,
            'verified_by' => $this->admin->id,
        ]);
    });

    test('logs guestbook.entry.updated when saveVerification unverifies an entry', function () {
        $this->actingAs($this->admin);

        $entry = GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'visitor_category' => VisitorCategory::Media,
            'is_verified' => true,
            'verified_by' => $this->admin->id,
            'verified_at' => now(),
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->call('openVerifyModal', $entry->id)
            ->set('editVerified', false)
            ->call('saveVerification');

        $auditLog = AuditLog::where('action', 'guestbook.entry.updated')->first();

        expect($auditLog)->not->toBeNull();
        expect($auditLog->old_values)->toMatchArray([
            'visitor_category' => VisitorCategory::Media->value,
            'is_verified' => true,
            'verified_by' => $this->admin->id,
        ]);
        expect($auditLog->new_values)->toMatchArray([
            'visitor_category' => VisitorCategory::Media->value,
            'is_verified' => false,
            'verified_by' => null,
            'verified_at' => null,
        ]);
    });

    test('logs guestbook.entry.deleted when deleteEntry is called', function () {
        $this->actingAs($this->admin);

        $entry = GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'callsign' => 'W1AW',
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->call('openDeleteModal', $entry->id)
            ->call('deleteEntry');

        $auditLog = AuditLog::where('action', 'guestbook.entry.deleted')->first();

        expect($auditLog)->not->toBeNull();
        expect($auditLog->user_id)->toBe($this->admin->id);
        expect($auditLog->auditable_type)->toBe(GuestbookEntry::class);
        expect($auditLog->auditable_id)->toBe($entry->id);
        expect($auditLog->old_values)->toMatchArray([
            'name' => 'John Doe',
            'callsign' => 'W1AW',
        ]);
        expect($auditLog->new_values)->toBeNull();
    });

    test('logs guestbook.entry.bulk_verified when bulkVerify is called', function () {
        $this->actingAs($this->admin);

        $entries = GuestbookEntry::factory()->count(3)->create([
            'event_configuration_id' => $this->eventConfig->id,
            'is_verified' => false,
        ]);
        $ids = $entries->pluck('id')->toArray();

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('selectedIds', $ids)
            ->call('bulkVerify');

        $auditLog = AuditLog::where('action', 'guestbook.entry.bulk_verified')->first();

        expect($auditLog)->not->toBeNull();
        expect($auditLog->user_id)->toBe($this->admin->id);
        expect($auditLog->new_values['count'])->toBe(3);
        expect($auditLog->new_values['entry_ids'])->toEqual($ids);
    });

    test('logs guestbook.entry.bulk_unverified when bulkUnverify is called', function () {
        $this->actingAs($this->admin);

        $entries = GuestbookEntry::factory()->count(2)->create([
            'event_configuration_id' => $this->eventConfig->id,
            'is_verified' => true,
            'verified_by' => $this->admin->id,
            'verified_at' => now(),
        ]);
        $ids = $entries->pluck('id')->toArray();

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('selectedIds', $ids)
            ->call('bulkUnverify');

        $auditLog = AuditLog::where('action', 'guestbook.entry.bulk_unverified')->first();

        expect($auditLog)->not->toBeNull();
        expect($auditLog->user_id)->toBe($this->admin->id);
        expect($auditLog->new_values['count'])->toBe(2);
        expect($auditLog->new_values['entry_ids'])->toEqual($ids);
    });

    test('logs guestbook.entry.bulk_deleted when bulkDelete is called', function () {
        $this->actingAs($this->admin);

        $entries = GuestbookEntry::factory()->count(4)->create([
            'event_configuration_id' => $this->eventConfig->id,
        ]);
        $ids = $entries->pluck('id')->toArray();

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('selectedIds', $ids)
            ->call('bulkDelete');

        $auditLog = AuditLog::where('action', 'guestbook.entry.bulk_deleted')->first();

        expect($auditLog)->not->toBeNull();
        expect($auditLog->user_id)->toBe($this->admin->id);
        expect($auditLog->new_values['count'])->toBe(4);
        expect($auditLog->new_values['entry_ids'])->toEqual($ids);
    });
});

describe('csv export safety', function () {
    test('csv export neutralizes spreadsheet formulas in visitor input', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => '=HYPERLINK("http://evil.example","click")',
            'last_name' => '',
            'callsign' => '@SUM(1+1)',
        ]);

        $component = new GuestbookManager;
        $component->mount($this->event);

        ob_start();
        $component->exportCsv()->sendContent();
        $output = ob_get_clean();

        $row = str_getcsv(explode("\n", trim($output))[1], escape: '\\');

        expect($row[0])->toBe('\'=HYPERLINK("http://evil.example","click")')
            ->and($row[1])->toBe("'@SUM(1+1)");
    });

    test('ignores unknown sort columns', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->create(['event_configuration_id' => $this->eventConfig->id]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('sortBy', ['column' => 'password', 'direction' => 'sideways'])
            ->assertOk();
    });
});

describe('mobile card list', function () {
    test('renders entries as cards with selection and row actions until the table fits at xl', function () {
        $this->actingAs($this->admin);

        $entry = GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'first_name' => 'Mobile',
            'last_name' => 'Visitor',
            'callsign' => 'KD9MOB',
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->assertSeeHtmlInOrder([
                'xl:hidden grid grid-cols-1 md:grid-cols-2 lg:grid-cols-1 gap-3',
                'wire:key="guestbook-card-'.$entry->id.'"',
                'value="'.$entry->id.'" wire:model.live="selectedIds"',
                'KD9MOB',
                'openVerifyModal('.$entry->id.')',
                'openDeleteModal('.$entry->id.')',
                'hidden xl:block overflow-x-auto',
            ]);
    });

    test('keeps the bonus panel beside the stats and filters only from xl', function () {
        $this->actingAs($this->admin);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->assertSeeHtmlInOrder([
                'grid grid-cols-1 xl:grid-cols-3 xl:grid-rows-[auto_1fr]',
                'xl:col-span-2',
                'Total',
                'xl:col-start-3 xl:row-start-1 xl:row-span-2',
                'Guestbook Bonuses',
                'xl:col-span-2',
                'Search name, callsign, email',
            ])
            ->assertDontSeeHtml('lg:grid-cols-4 gap-6');
    });

    test('shows presence under status until the presence column fits at 2xl', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'presence_type' => PresenceType::Online,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->assertSeeHtml('hidden 2xl:table-cell')
            ->assertSeeHtml('<div class="2xl:hidden text-base-content/60 whitespace-nowrap">Online</div>');
    });
});

test('an unscored event shows no guestbook bonuses', function () {
    $event = Event::factory()->publicService()->create();
    $config = EventConfiguration::factory()->publicService()->create(['event_id' => $event->id, 'guestbook_enabled' => true]);
    GuestbookEntry::factory()->create([
        'event_configuration_id' => $config->id,
        'visitor_category' => VisitorCategory::ElectedOfficial,
        'is_verified' => true,
    ]);

    Livewire::actingAs($this->admin)->test(GuestbookManager::class, ['event' => $event])
        ->assertOk()
        ->assertDontSee('Bonus Eligible')
        ->assertDontSee('(bonus)')
        ->assertDontSee('Guestbook Bonuses');
});

describe('online entries in in-person-only categories', function () {
    test('refuses to verify an online agency entry from the edit modal', function (VisitorCategory $category) {
        $this->actingAs($this->admin);

        $entry = GuestbookEntry::factory()->online()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'visitor_category' => VisitorCategory::GeneralPublic,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->call('openVerifyModal', $entry->id)
            ->set('editCategory', $category->value)
            ->set('editVerified', true)
            ->call('saveVerification')
            ->assertHasErrors(['editVerified'])
            ->assertSet('showVerifyModal', true);

        expect($entry->fresh()->is_verified)->toBeFalse();
        expect($entry->fresh()->visitor_category)->toBe(VisitorCategory::GeneralPublic);
    })->with([VisitorCategory::Agency, VisitorCategory::ElectedOfficial]);

    test('refuses to change an already verified online entry to a visit category', function () {
        $this->actingAs($this->admin);

        $entry = GuestbookEntry::factory()->online()->verified()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'visitor_category' => VisitorCategory::GeneralPublic,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->call('openVerifyModal', $entry->id)
            ->set('editCategory', VisitorCategory::Agency->value)
            ->call('saveVerification')
            ->assertHasErrors(['editVerified']);

        expect($entry->fresh()->visitor_category)->toBe(VisitorCategory::GeneralPublic);
    });

    test('allows verifying online entries in other categories and in-person visit entries', function () {
        $this->actingAs($this->admin);

        $online = GuestbookEntry::factory()->online()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'visitor_category' => VisitorCategory::Media,
        ]);
        $inPerson = GuestbookEntry::factory()->inPerson()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'visitor_category' => VisitorCategory::Agency,
        ]);

        foreach ([$online, $inPerson] as $entry) {
            Livewire::test(GuestbookManager::class, ['event' => $this->event])
                ->call('openVerifyModal', $entry->id)
                ->set('editVerified', true)
                ->call('saveVerification')
                ->assertHasNoErrors();

            expect($entry->fresh()->is_verified)->toBeTrue();
        }
    });

    test('bulk verify skips online visit entries and reports how many', function () {
        $this->actingAs($this->admin);

        $skipped = GuestbookEntry::factory()->online()->count(2)->create([
            'event_configuration_id' => $this->eventConfig->id,
            'visitor_category' => VisitorCategory::ElectedOfficial,
            'is_verified' => false,
        ]);
        $ok = GuestbookEntry::factory()->online()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'visitor_category' => VisitorCategory::GeneralPublic,
            'is_verified' => false,
        ]);

        Livewire::test(GuestbookManager::class, ['event' => $this->event])
            ->set('selectedIds', [...$skipped->pluck('id')->all(), $ok->id])
            ->call('bulkVerify')
            ->assertDispatched('toast', fn ($name, $params) => str_contains($params['description'], '2 online entries left unverified'));

        expect($ok->fresh()->is_verified)->toBeTrue();
        expect(GuestbookEntry::whereIn('id', $skipped->pluck('id'))->where('is_verified', true)->count())->toBe(0);
    });

    test('bonus eligible stat leaves out verified online visit entries', function () {
        $this->actingAs($this->admin);

        GuestbookEntry::factory()->online()->verified()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'visitor_category' => VisitorCategory::Agency,
        ]);
        GuestbookEntry::factory()->inPerson()->verified()->create([
            'event_configuration_id' => $this->eventConfig->id,
            'visitor_category' => VisitorCategory::Agency,
        ]);

        $component = Livewire::test(GuestbookManager::class, ['event' => $this->event]);

        expect($component->get('entryStats')['bonus_eligible'])->toBe(1);
    });
});
