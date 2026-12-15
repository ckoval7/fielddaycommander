<?php

// SPDX-FileCopyrightText: 2026 deltabrav0
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\Dashboard;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    DB::table('system_config')->insert(['key' => 'setup_completed', 'value' => 'true']);
    $this->withoutVite();
});

it('requires login for custom dashboards on the TV route', function () {
    $this->get('/dashboard/tv?dashboard=1')->assertRedirect(route('login'));
});

it('does not distinguish another user’s dashboard from a missing one', function () {
    $dashboard = Dashboard::factory()->create();
    $this->actingAs(User::factory()->create());
    $this->get('/dashboard/tv?dashboard='.$dashboard->id)->assertNotFound();
    $this->get('/dashboard/tv?dashboard='.($dashboard->id + 1))->assertNotFound();
});

it('renders the owner’s visible ordered widgets with enough rows', function () {
    $widget = fn ($id, $order, $height, $visible = true) => [
        'id' => $id, 'type' => 'stat_card', 'config' => [], 'order' => $order,
        'visible' => $visible, 'col_span' => 3, 'row_span' => $height,
    ];
    $dashboard = Dashboard::factory()->create(['title' => 'Private board', 'description' => 'Private description',
        'config' => [$widget('second', 2, 2), $widget('hidden', 0, 6, false), $widget('first', 1, 3)]]);
    $response = $this->actingAs($dashboard->user)->get('/dashboard/tv?kiosk=1&columns=4&dashboard='.$dashboard->id)
        ->assertOk()->assertSee('Private board')->assertSee('Private description')
        ->assertViewHas('kiosk', true)->assertViewHas('columns', 4)->assertViewHas('rows', 5);
    expect($response->headers->get('Cache-Control'))->toContain('no-store', 'private');
    expect($response->viewData('widgets')->pluck('id')->all())->toBe(['first', 'second']);
    $dashboard->update(['title' => 'Updated board']);
    $this->get('/dashboard/tv?dashboard='.$dashboard->id)->assertOk()->assertSee('Updated board')->assertViewHas('columns', 6);
});

it('keeps the public TV dashboard available', function () {
    $this->get('/dashboard/tv?kiosk=1')->assertOk()->assertViewHas('kiosk', true);
});

it('passes the theme override to early initialization', function (string $theme) {
    $this->get('/dashboard/tv?theme='.$theme)->assertOk()->assertSeeHtml('name="theme-override" content="'.$theme.'"');
})->with(['light', 'dark', 'auto']);

it('rejects malformed query parameters', function (string $query) {
    $this->actingAs(User::factory()->create())->get('/dashboard/tv?'.$query)->assertStatus(422);
})->with(['columns=0', 'columns=13', 'columns=2.5', 'columns[]=4', 'theme=blue', 'theme=', 'theme[]=dark', 'dashboard[]=1']);
