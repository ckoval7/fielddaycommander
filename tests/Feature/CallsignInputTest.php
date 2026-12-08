<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\Finder\Finder;

beforeEach(function () {
    view()->share('errors', new ViewErrorBag);
});

test('a call sign field shows capitals and asks for a capitals keyboard', function () {
    $html = Blade::render('<x-callsign-input label="GOTA Callsign" wire:model="gota_callsign" icon="phosphor-student" hint="Usually different" />');

    expect($html)
        ->toContain('callsign-caps')
        ->toContain('autocapitalize="characters"')
        ->toContain('autocorrect="off"')
        ->toContain('spellcheck="false"')
        ->toContain('autocomplete="off"')
        ->toContain('wire:model="gota_callsign"')
        ->toContain('GOTA Callsign')
        ->toContain('Usually different')
        ->toContain('aria-labelledby=');
});

test('a call sign field keeps the classes and attributes a view passes', function () {
    $html = Blade::render('<x-callsign-input label="Callsign" name="call_sign" class="input-sm" autocomplete="username" />');

    expect($html)
        ->toContain('input-sm')
        ->toContain('callsign-caps')
        ->toContain('autocomplete="username"')
        ->not->toContain('autocomplete="off"');
});

test('views use x-callsign-input instead of hand-building a call sign field', function () {
    $offenders = [];

    foreach ((new Finder)->files()->in(resource_path('views'))->name('*.blade.php') as $file) {
        preg_match_all('/<x-(?:mary-)?input\b(?:[^>]|->)*?\/?>/s', $file->getContents(), $matches);

        foreach ($matches[0] as $tag) {
            if (str_contains($tag, 'callsign-caps') || preg_match('/(?:wire:model[.\w]*|name)="(?:[^"]*\.)?[^".]*call_?sign[^".]*"/i', $tag) === 1) {
                $offenders[] = $file->getRelativePathname();
            }
        }
    }

    expect($offenders)->toBe([]);
});
