<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Livewire\Component;
use Symfony\Component\Finder\Finder;

/**
 * Livewire's browser code maps some bare names to its own $wire helpers, so
 * wire:click="upload" runs $wire.$upload (the file upload helper) instead of
 * a component method called upload(). Read that alias list from Livewire's JS
 * and make sure no component's public method uses one of those names.
 */
test('no Livewire component action shadows a $wire helper alias', function () {
    $js = file_get_contents(base_path('vendor/livewire/livewire/dist/livewire.esm.js'));

    expect(preg_match('/var aliases = \{(.*?)\};/s', $js, $block))->toBe(1);
    preg_match_all('/"(\w+)":\s*"\$\w+"/', $block[1], $matches);
    $reserved = $matches[1];

    expect($reserved)->toContain('upload');

    $clashes = [];

    foreach (Finder::create()->files()->in(app_path('Livewire'))->name('*.php') as $file) {
        $class = 'App\\Livewire\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());

        if (! class_exists($class) || ! is_subclass_of($class, Component::class)) {
            continue;
        }

        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            // Livewire's own traits (WithFileUploads) define some of these on purpose.
            $fromLivewire = str_contains((string) $method->getFileName(), DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR);

            if (! $fromLivewire && in_array($method->getName(), $reserved, true)) {
                $clashes[] = $class.'::'.$method->getName();
            }
        }
    }

    expect($clashes)->toBe([]);
});
