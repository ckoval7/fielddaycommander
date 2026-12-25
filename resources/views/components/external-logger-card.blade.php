{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{--
    A collapsible listener card for the External Loggers page. The switch and the status slot
    stay on screen when the card is closed, so put anything people must not miss in that slot.
    Cards start closed, and each browser remembers which ones were left open.
--}}
@props([
    'listener',
    'title',
    'description',
    'switchLabel',
    'portField',
    'enabled' => false,
    'listenersOff' => false,
])

<div
    x-data="{ open: $persist(false).as('external-logger-{{ $listener }}-open') }"
    wire:key="external-logger-{{ $listener }}"
    class="bg-white dark:bg-gray-800 shadow sm:rounded-lg p-3 sm:p-6"
>
    <div class="flex items-center justify-between gap-3 mb-4">
        {{-- The button's ::after covers this whole block, so tapping the description works too. --}}
        <div class="relative flex-1 min-w-0">
            <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">
                <button
                    type="button"
                    @click="open = ! open"
                    aria-expanded="false"
                    :aria-expanded="open.toString()"
                    aria-controls="external-logger-{{ $listener }}-details"
                    class="flex items-center gap-1.5 text-left cursor-pointer after:absolute after:inset-0 pointer-coarse:min-h-11"
                >
                    <x-icon name="phosphor-caret-right" class="w-4 h-4 shrink-0 transition-transform duration-150 motion-reduce:transition-none" x-bind:class="open ? 'rotate-90' : ''" />
                    <span>{{ $title }}</span>
                </button>
            </h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $description }}</p>
        </div>
        <button
            type="button"
            role="switch" aria-checked="{{ $enabled ? 'true' : 'false' }}"
            wire:click="toggleListener('{{ $listener }}')"
            wire:loading.attr="disabled"
            wire:target="toggleListener('{{ $listener }}')"
            @disabled($listenersOff)
            class="group inline-flex w-11 shrink-0 items-center focus:outline-none pointer-coarse:min-h-11 {{ $listenersOff ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer' }}"
        >
            <span class="sr-only">{{ $switchLabel }}</span>
            {{-- The track is its own element so the taller touch target doesn't stretch it into a circle. --}}
            <span class="pointer-events-none inline-flex h-6 w-11 rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out group-focus:ring-2 group-focus:ring-blue-500 group-focus:ring-offset-2 {{ $enabled ? 'bg-blue-600' : 'bg-gray-200 dark:bg-gray-600' }}">
                <span class="inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out {{ $enabled ? 'translate-x-5' : 'translate-x-0' }}"></span>
            </span>
        </button>
    </div>

    <div class="space-y-4">
        {{ $status }}

        {{-- A bad port stops the switch from working, so say why even when the port field is hidden. --}}
        @error($portField)
            <p x-show="! open" class="text-sm text-red-600">{{ $message }}</p>
        @enderror
    </div>

    <div id="external-logger-{{ $listener }}-details" x-show="open" x-collapse x-cloak>
        <div class="pt-4">
            {{ $slot }}
        </div>
    </div>
</div>
