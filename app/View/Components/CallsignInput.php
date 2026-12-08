<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\View\Components;

/**
 * An <x-input> for a call sign: `<x-callsign-input label="GOTA Callsign" wire:model="gota_callsign" />`.
 *
 * It shows what's typed in capitals (the `callsign-caps` rule in app.css),
 * asks phones for a capitals keyboard and turns off autocorrect, spell check
 * and autofill suggestions. Any of those attributes passed in wins. Saving
 * the value in upper case is still the server's job.
 */
class CallsignInput extends Input
{
    /**
     * The attributes every call sign field gets unless the view sets its own.
     *
     * @var array<string, string>
     */
    public const DEFAULT_ATTRIBUTES = [
        'autocomplete' => 'off',
        'autocapitalize' => 'characters',
        'autocorrect' => 'off',
        'spellcheck' => 'false',
    ];

    /**
     * Blade hands the template this bag before it fills it, so the defaults
     * are added to the same bag here rather than in render().
     *
     * @param  array<string, mixed>  $attributes
     */
    public function withAttributes(array $attributes): static
    {
        parent::withAttributes($attributes);

        $this->attributes->setAttributes(
            $this->attributes
                ->class('callsign-caps')
                ->merge(self::DEFAULT_ATTRIBUTES, escape: false)
                ->getAttributes()
        );

        return $this;
    }
}
