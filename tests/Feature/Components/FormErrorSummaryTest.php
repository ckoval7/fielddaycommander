<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Support\Facades\Blade;

test('error messages line up with their bullets on touch screens', function () {
    $html = Blade::render('<x-form-error-summary />');

    // A min-height on the message button centres its text below the bullet, so
    // the 44px target comes from padding that the bullet shares instead.
    expect($html)
        ->toContain('<span aria-hidden="true" class="pointer-coarse:py-3">&bull;</span>')
        ->toMatch('/<button type="button" class="[^"]*pointer-coarse:py-3[^"]*" x-on:click="\$store\.formErrors\.focusField/')
        ->not->toContain('pointer-coarse:min-h-11');
});
