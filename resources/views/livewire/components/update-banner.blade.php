{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div>
    @if($available !== null)
        <div @class([
            'alert grid-cols-1 rounded-none border-l-4 shadow-sm',
            'alert-warning border-warning-content/40' => $available['security'],
            'bg-info/15 border-info text-base-content' => ! $available['security'],
        ]) role="status">
            <div class="flex w-full items-start gap-3 sm:items-center">
                <x-icon :name="$available['security'] ? 'phosphor-shield-warning' : 'phosphor-arrow-circle-up'" class="h-5 w-5 shrink-0" />
                <div class="flex-1 text-sm sm:text-base">
                    @if($available['security'])
                        <strong>Field Day Commander {{ $available['version'] }} is available with security fixes.</strong>
                        You're running {{ $installed }}.
                    @else
                        <strong>Field Day Commander {{ $available['version'] }} is available.</strong>
                        You're running {{ $installed }}.
                    @endif
                    @if($available['notes_url'] !== '')
                        <a href="{{ $available['notes_url'] }}" class="link font-semibold whitespace-nowrap" target="_blank" rel="noopener noreferrer">What's new</a>
                    @endif
                </div>
                <button
                    type="button"
                    wire:click="dismiss"
                    class="btn btn-ghost btn-sm btn-square shrink-0 pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                    aria-label="Dismiss"
                >
                    <x-icon name="phosphor-x" class="h-5 w-5" />
                </button>
            </div>
        </div>
    @endif
</div>
