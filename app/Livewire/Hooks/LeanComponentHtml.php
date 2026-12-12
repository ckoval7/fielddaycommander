<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Hooks;

use App\Support\HtmlMinifier;
use App\Support\IconSprite;

use function Livewire\after;

/**
 * Trims each Livewire component's HTML, on the first page load and on every
 * update alike so morphs compare like with like.
 *
 * Icons rendered by the component share one sprite placed inside its root,
 * so references survive any morph of that component; and template
 * whitespace and comments are stripped (see HtmlMinifier).
 *
 * This is a render listener registered after Livewire's own rather than a
 * component hook: component hooks each get a copy of the original HTML, so
 * one that runs later (such as the one adding `@event` listeners from a
 * parent) would replace the HTML again and drop the sprite.
 */
class LeanComponentHtml
{
    public static function register(): void
    {
        after('render', function (): callable {
            $sprite = app(IconSprite::class);
            $sprite->begin();

            return fn (string $html): string => HtmlMinifier::minify(IconSprite::appendToRoot($html, $sprite->end()));
        });
    }
}
