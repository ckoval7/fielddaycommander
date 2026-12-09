{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{-- Shown while a lazy dashboard widget loads, at the loaded widget's size so nothing below it jumps. --}}
@props(['type', 'size' => 'normal'])

@php
    $tv = $size === 'tv';

    // The loaded widget's height where it sets its own: the public page, and
    // the TV view stacked on a phone. Dashboard editor tiles (.widget-item)
    // and the TV grid from sm up are a fixed size, so there the placeholder
    // only fills the tile.
    $minHeight = $tv
        ? match ($type) {
            'stat-card' => 'min-h-[12.375rem]',
            'progress-bar', 'info-card' => 'min-h-[10rem]',
            'chart' => 'min-h-[15rem]',
            'list-widget', 'feed' => 'min-h-[42rem]',
            'sections-worked' => 'min-h-[24.75rem]',
            default => 'min-h-[13rem]',
        }.' sm:min-h-0'
        : match ($type) {
            'stat-card' => 'min-h-[12rem] sm:min-h-[13rem]',
            'chart' => 'min-h-[19rem]',
            'progress-bar' => 'min-h-[11rem]',
            'list-widget', 'feed' => 'min-h-[12rem]',
            'info-card' => 'min-h-[10rem]',
            'sections-worked' => 'min-h-[39rem] sm:min-h-[40rem]',
            'band-mode-grid' => 'min-h-[14.5rem] sm:min-h-[15.5rem]',
            default => 'min-h-[10rem]',
        }.' in-[.widget-item]:min-h-0!';
@endphp

<div class="h-full" data-widget-placeholder="{{ $type }}">
    <div class="card bg-base-100 shadow h-full {{ $minHeight }}" aria-busy="true">
        <div class="card-body h-full flex flex-col gap-3 motion-safe:animate-pulse">
            <span class="sr-only">Loading</span>
            <div class="h-4 w-1/3 rounded bg-base-content/10"></div>
            <div class="flex-1 rounded bg-base-content/5"></div>
        </div>
    </div>
</div>
