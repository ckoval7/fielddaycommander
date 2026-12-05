<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\User;

test('full name joins the first and last name', function () {
    $user = User::factory()->make(['first_name' => 'Jane', 'last_name' => 'Ham', 'call_sign' => 'K1RVR']);

    expect($user->full_name)->toBe('Jane Ham');
});

test('full name falls back to the call sign when no name is set', function () {
    $user = User::factory()->make(['first_name' => null, 'last_name' => '', 'call_sign' => 'K1RVR']);

    expect($user->full_name)->toBe('K1RVR');
});
