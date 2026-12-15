<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\BulletinScheduleEntry;
use App\Models\Dashboard;
use App\Models\Equipment;
use App\Models\EquipmentEvent;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventInterest;
use App\Models\EventType;
use App\Models\OperatingClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\Support\AggregateClub;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Mark system as set up
    DB::table('system_config')->insert([
        'key' => 'setup_completed',
        'value' => 'true',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

/**
 * Create an active event so the dashboard controller shows the widget grid.
 */
function createActiveEvent(): Event
{
    return Event::factory()->create([
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);
}

test('index shows public landing page for unauthenticated visitors', function () {
    $response = $this->get(route('dashboard'));

    $response->assertStatus(200);
    $response->assertViewIs('public-landing');
});

test('index loads user default dashboard', function () {
    createActiveEvent();
    $user = User::factory()->create();
    $dashboard = Dashboard::factory()->create([
        'user_id' => $user->id,
        'is_default' => true,
    ]);

    $response = $this->actingAs($user)->get(route('dashboard'));

    $response->assertStatus(200);
    $response->assertViewIs('dashboard.default');
    $response->assertViewHas('dashboard', $dashboard);
    $response->assertViewHas('widgets', collect($dashboard->config));
});

test('operator dashboard opens the selected board in a new kiosk tab', function () {
    createActiveEvent();
    $user = User::factory()->create();
    Dashboard::factory()->for($user)->create(['is_default' => true]);
    $selected = Dashboard::factory()->for($user)->create(['is_default' => false]);

    $response = $this->actingAs($user)->get(route('dashboard', ['dashboard' => $selected->id]))->assertOk();
    $dom = new DOMDocument;
    @$dom->loadHTML($response->getContent());
    $link = (new DOMXPath($dom))->query('//a[contains(normalize-space(.), "Open in Kiosk Mode")]')->item(0);
    expect($link)->not->toBeNull();
    expect($link->getAttribute('href'))->toBe(route('dashboard.tv', ['kiosk' => 1, 'dashboard' => $selected->id], false))
        ->and($link->getAttribute('target'))->toBe('_blank')
        ->and($link->getAttribute('rel'))->toContain('noopener');
});

test('index creates default dashboard for new user', function () {
    createActiveEvent();
    $user = User::factory()->create();

    expect(Dashboard::forUser($user)->count())->toBe(0);

    $response = $this->actingAs($user)->get(route('dashboard'));

    $response->assertStatus(200);
    $response->assertViewIs('dashboard.default');

    // Verify dashboard was created
    expect(Dashboard::forUser($user)->count())->toBe(1);

    $dashboard = Dashboard::forUser($user)->first();
    expect($dashboard->is_default)->toBeTrue();
    expect($dashboard->title)->toBe(config('dashboard.default_dashboards.user.title'));
    expect($dashboard->config)->toBe(config('dashboard.default_dashboards.user.widgets'));
});

test('tv dashboard is publicly accessible', function () {
    $response = $this->get(route('dashboard.tv'));

    $response->assertStatus(200);
    $response->assertViewIs('dashboard.tv');
});

test('tv dashboard loads config from file', function () {
    $response = $this->get(route('dashboard.tv'));

    $response->assertStatus(200);
    $response->assertViewHas('title', config('dashboard.default_dashboards.tv.title'));
    $response->assertViewHas('widgets', fn ($widgets) => $widgets->pluck('id')->all()
        === collect(config('dashboard.default_dashboards.tv.widgets'))->sortBy('order')->pluck('id')->values()->all());
    $response->assertViewHas('layout_type', 'tv');
});

test('tv dashboard default layout fills a 6 by 3 grid exactly', function () {
    $response = $this->get(route('dashboard.tv'));

    $response->assertViewHas('columns', 6);
    $response->assertViewHas('rows', 3);
    $response->assertViewHas('widgets', fn ($widgets) => $widgets->sum(fn ($widget) => $widget['col_span'] * $widget['row_span']) === 18);
});

test('tv dashboard honours spans, skips hidden widgets and sizes rows from them', function () {
    config(['dashboard.default_dashboards.tv.columns' => 4]);
    config(['dashboard.default_dashboards.tv.widgets' => [
        ['id' => 'b', 'type' => 'timer', 'config' => [], 'order' => 1, 'col_span' => 9, 'row_span' => 2],
        ['id' => 'a', 'type' => 'timer', 'config' => [], 'order' => 0],
        ['id' => 'hidden', 'type' => 'timer', 'config' => [], 'order' => 2, 'visible' => false],
    ]]);

    $response = $this->get(route('dashboard.tv'));

    $response->assertOk();
    $response->assertViewHas('widgets', fn ($widgets) => $widgets->pluck('id')->all() === ['a', 'b']
        && $widgets[1]['col_span'] === 4
        && $widgets[1]['row_span'] === 2
        && $widgets[0]['col_span'] === 1);
    // 1 cell + 4×2 cells = 9 cells over 4 columns → 3 rows
    $response->assertViewHas('rows', 3);
    $response->assertSee('--tv-col-span: 4; --tv-row-span: 2;', false);
});

test('tv dashboard reloads itself rather than leaving when the session expires', function () {
    $this->get(route('dashboard.tv'))->assertSee('data-reload-on-session-expiry', false);
});

test('tv dashboard handles kiosk query parameter', function () {
    $response = $this->get(route('dashboard.tv', ['kiosk' => 1]));

    $response->assertStatus(200);
    $response->assertViewHas('kiosk', true);
});

test('tv dashboard defaults kiosk to false', function () {
    $response = $this->get(route('dashboard.tv'));

    $response->assertStatus(200);
    $response->assertViewHas('kiosk', false);
});

test('dashboard.alt route also works', function () {
    createActiveEvent();
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(route('dashboard.alt'));

    $response->assertStatus(200);
    $response->assertViewIs('dashboard.default');
});

test('shows get-ready view when upcoming event exists', function () {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'start_time' => appNow()->addDays(7),
        'end_time' => appNow()->addDays(8),
    ]);

    $response = $this->actingAs($user)->get(route('dashboard'));

    $response->assertStatus(200);
    $response->assertViewIs('dashboard.get-ready');
});

test('get-ready countdown reloads into the dashboard when it reaches zero', function () {
    $user = User::factory()->create();
    Event::factory()->create([
        'start_time' => appNow()->addDays(7),
        'end_time' => appNow()->addDays(8),
    ]);

    $this->actingAs($user)->get(route('dashboard'))
        ->assertViewIs('dashboard.get-ready')
        ->assertSee('window.location.reload()', escape: false);
});

test('get-ready header shows the operating class once', function () {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'start_time' => appNow()->addDays(7),
        'end_time' => appNow()->addDays(8),
    ]);
    EventConfiguration::factory()->create(['event_id' => $event->id]);

    $response = $this->actingAs($user)->get(route('dashboard'));

    $response->assertViewIs('dashboard.get-ready');
    $response->assertSee('Class A');
    $response->assertDontSee('Class Class A');
});

test('get-ready header shows a winter field day class by its code', function () {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'start_time' => appNow()->addDays(7),
        'end_time' => appNow()->addDays(8),
    ]);
    $winterFieldDay = EventType::firstOrCreate(
        ['code' => 'WFD'],
        ['name' => 'Winter Field Day', 'description' => 'Winter Field Day'],
    );
    $homeClass = OperatingClass::create([
        'event_type_id' => $winterFieldDay->id,
        'code' => 'H',
        'name' => 'Home',
        'description' => 'Home station',
    ]);
    EventConfiguration::factory()->create([
        'event_id' => $event->id,
        'operating_class_id' => $homeClass->id,
    ]);

    $response = $this->actingAs($user)->get(route('dashboard'));

    $response->assertSee('Class H');
    $response->assertDontSee('Class Home');
});

test('get-ready checklist hides routes for unprivileged users', function () {
    Permission::create(['name' => 'view-events']);
    Permission::create(['name' => 'manage-event-equipment']);
    Permission::create(['name' => 'view-all-equipment']);
    Permission::create(['name' => 'view-stations']);
    Permission::create(['name' => 'manage-shifts']);
    Permission::create(['name' => 'manage-own-equipment']);

    $user = User::factory()->create();
    Event::factory()->create([
        'start_time' => appNow()->addDays(7),
        'end_time' => appNow()->addDays(8),
    ]);

    $response = $this->actingAs($user)->get(route('dashboard'));

    $response->assertStatus(200);
    $checklist = $response->viewData('checklist');

    // Items accessible to all users (no permission gating)
    $alwaysVisible = ['W1AW Bulletin schedule set up', 'Equipment inventoried'];

    // Items gated by permissions should have null routes for unprivileged users
    $gatedItems = array_filter($checklist, fn ($item) => ! in_array($item['label'], $alwaysVisible));
    foreach ($gatedItems as $item) {
        expect($item['route'])->toBeNull("Button for '{$item['label']}' should be hidden for unprivileged users");
    }

    // Equipment and W1AW bulletin schedule are accessible to all authenticated users
    foreach ($alwaysVisible as $label) {
        $item = collect($checklist)->firstWhere('label', $label);
        expect($item['route'])->not->toBeNull("Button for '{$label}' should be visible for all users");
    }
});

test('get-ready checklist shows routes for privileged users', function () {
    Permission::create(['name' => 'view-events']);
    Permission::create(['name' => 'manage-event-equipment']);
    Permission::create(['name' => 'view-all-equipment']);
    Permission::create(['name' => 'view-stations']);
    Permission::create(['name' => 'manage-shifts']);

    $user = User::factory()->create();
    $user->givePermissionTo(['view-events', 'manage-event-equipment', 'view-stations', 'manage-shifts']);
    Event::factory()->create([
        'start_time' => appNow()->addDays(7),
        'end_time' => appNow()->addDays(8),
    ]);

    $response = $this->actingAs($user)->get(route('dashboard'));

    $response->assertStatus(200);
    $checklist = $response->viewData('checklist');

    foreach ($checklist as $item) {
        expect($item['route'])->not->toBeNull("Button for '{$item['label']}' should be visible for privileged users");
    }
});

test('get-ready checklist marks the interest form done once it is open', function () {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'start_time' => appNow()->addDays(7),
        'end_time' => appNow()->addDays(8),
    ]);
    $config = EventConfiguration::factory()->create(['event_id' => $event->id]);

    $interestItem = fn () => collect($this->actingAs($user)->get(route('dashboard'))->viewData('checklist'))
        ->firstWhere('label', 'Interest form opened');

    expect($interestItem()['done'])->toBeFalse();

    $config->update(['interest_form_enabled' => true]);
    expect($interestItem()['done'])->toBeTrue();
});

test('get-ready checklist keeps the interest form done after it closes with responses', function () {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'start_time' => appNow()->addDays(7),
        'end_time' => appNow()->addDays(8),
    ]);
    $config = EventConfiguration::factory()->create(['event_id' => $event->id, 'interest_form_enabled' => false]);
    EventInterest::factory()->create(['event_configuration_id' => $config->id]);

    $item = collect($this->actingAs($user)->get(route('dashboard'))->viewData('checklist'))
        ->firstWhere('label', 'Interest form opened');

    expect($item['done'])->toBeTrue();
});

test('get-ready checklist on a linked event counts what the site shares with its primary', function () {
    $user = User::factory()->create();
    $primary = Event::factory()->create([
        'start_time' => appNow()->addDays(8),
        'end_time' => appNow()->addDays(9),
    ]);
    $primaryConfig = EventConfiguration::factory()->create([
        'event_id' => $primary->id,
        'interest_form_enabled' => true,
    ]);
    $linked = Event::factory()->create([
        'start_time' => appNow()->addDays(7),
        'end_time' => appNow()->addDays(9),
        'linked_event_id' => $primary->id,
    ]);
    EventConfiguration::factory()->create(['event_id' => $linked->id, 'interest_form_enabled' => false]);

    EquipmentEvent::factory()->create([
        'equipment_id' => Equipment::factory()->create(['owner_user_id' => $user->id])->id,
        'event_id' => $primary->id,
    ]);
    BulletinScheduleEntry::factory()->create(['event_id' => $primary->id]);

    $response = $this->actingAs($user)->get(route('dashboard'));

    expect($response->viewData('event')->id)->toBe($linked->id);

    $done = collect($response->viewData('checklist'))->pluck('done', 'label');

    expect($done['Interest form opened'])->toBeTrue()
        ->and($done['Equipment inventoried'])->toBeTrue()
        ->and($done->filter(fn ($value, $label) => str_ends_with($label, 'schedule set up'))->first())->toBeTrue();
});

test('get-ready interest form item opens the interest tab for shift managers', function () {
    Permission::create(['name' => 'manage-shifts']);
    $user = User::factory()->create();
    $user->givePermissionTo('manage-shifts');
    Event::factory()->create([
        'start_time' => appNow()->addDays(7),
        'end_time' => appNow()->addDays(8),
    ]);

    $item = collect($this->actingAs($user)->get(route('dashboard'))->viewData('checklist'))
        ->firstWhere('label', 'Interest form opened');

    expect($item['route'])->toBe(route('schedule.manage', ['tab' => 'interest']));
});

test('only creates one default dashboard per user', function () {
    createActiveEvent();
    $user = User::factory()->create();

    // First request creates dashboard
    $this->actingAs($user)->get(route('dashboard'));
    expect(Dashboard::forUser($user)->count())->toBe(1);

    // Second request should not create another
    $this->actingAs($user)->get(route('dashboard'));
    expect(Dashboard::forUser($user)->count())->toBe(1);
});

test('dashboard widgets config matches user default', function () {
    createActiveEvent();
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(route('dashboard'));

    $response->assertStatus(200);

    $widgets = $response->viewData('widgets');
    $expectedWidgets = config('dashboard.default_dashboards.user.widgets');

    expect($widgets->toArray())->toBe($expectedWidgets);
});

test('index loads specific dashboard by id query parameter', function () {
    createActiveEvent();
    $user = User::factory()->create();

    $default = Dashboard::factory()->create(['user_id' => $user->id, 'is_default' => true]);
    $other = Dashboard::factory()->create(['user_id' => $user->id, 'is_default' => false]);

    $response = $this->actingAs($user)->get(route('dashboard', ['dashboard' => $other->id]));

    $response->assertStatus(200);
    $response->assertViewIs('dashboard.default');
    $response->assertViewHas('dashboard', $other);
});

test('index falls back to default when dashboard id belongs to another user', function () {
    createActiveEvent();
    $user = User::factory()->create();
    $other = User::factory()->create();

    $myDefault = Dashboard::factory()->create(['user_id' => $user->id, 'is_default' => true]);
    $theirDashboard = Dashboard::factory()->create(['user_id' => $other->id, 'is_default' => true]);

    $response = $this->actingAs($user)->get(route('dashboard', ['dashboard' => $theirDashboard->id]));

    $response->assertStatus(200);
    $response->assertViewHas('dashboard', $myDefault);
});

test('index falls back to default when dashboard id does not exist', function () {
    createActiveEvent();
    $user = User::factory()->create();

    $default = Dashboard::factory()->create(['user_id' => $user->id, 'is_default' => true]);

    $response = $this->actingAs($user)->get(route('dashboard', ['dashboard' => 99999]));

    $response->assertStatus(200);
    $response->assertViewHas('dashboard', $default);
});

test('get-ready invite link wraps instead of running off a narrow screen', function () {
    $user = User::factory()->create();
    Event::factory()->create([
        'start_time' => appNow()->addDays(7),
        'end_time' => appNow()->addDays(8),
    ]);

    $this->actingAs($user)->get(route('dashboard'))
        ->assertViewIs('dashboard.get-ready')
        ->assertSee('class="min-w-0 break-all text-left text-sm bg-base-200 px-3 py-1.5 rounded-lg select-all" data-invite-link', escape: false);
});

test('get-ready leaves the club setup checklist and invite link off a member home entry', function () {
    $club = AggregateClub::create([
        'start_time' => appNow()->addDays(7),
        'end_time' => appNow()->addDays(8),
    ]);
    $member = User::factory()->create();
    AggregateClub::join($club, $member);

    $this->actingAs($member)->get(route('dashboard'))
        ->assertViewIs('dashboard.get-ready')
        ->assertDontSee('Setup Checklist')
        ->assertDontSee('Invite participants');
});
