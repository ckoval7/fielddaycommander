{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{--
    Invites a signed-in operator to add their own home entry to each club
    event taking them, without needing the join link. With "dismissible",
    each invite can be hidden on this device (dashboards); without, it stays.
--}}
@props(['clubs' => null, 'dismissible' => false])
@php
    $clubs ??= app(\App\Services\AggregateEntryService::class)->joinableClubsFor(auth()->user());
@endphp
@foreach($clubs as $club)
    <div
        @if($dismissible)
            x-data="{ key: 'home-entry-invite-{{ $club->id }}', hidden: false, init() { try { this.hidden = localStorage.getItem(this.key) === '1' } catch (e) {} }, dismiss() { this.hidden = true; try { localStorage.setItem(this.key, '1') } catch (e) {} } }"
            x-show="!hidden"
        @endif
        {{ $attributes->class('rounded-box border border-primary/30 bg-primary/5 p-3 sm:p-4') }}
        data-home-entry-invite="{{ $club->id }}"
    >
        <div class="flex flex-wrap items-center gap-3">
            <x-icon name="phosphor-house-line" class="w-8 h-8 text-primary shrink-0" />
            <div class="min-w-0 flex-1 basis-48">
                <p class="font-semibold">Operating from home for {{ $club->name }}?</p>
                <p class="text-sm text-base-content/70 break-words">You can add your entry to the {{ $club->eventConfiguration->club_name }} score and submit under your own call.</p>
            </div>
            <div class="flex flex-wrap gap-2 max-sm:w-full">
                <x-button label="Join from home" icon="phosphor-house-line" class="btn-primary btn-sm max-sm:grow" :link="route('home-entry.join', $club->aggregate_join_token)" />
                @if($dismissible)
                    <x-button label="Not now" class="btn-ghost btn-sm max-sm:grow" x-on:click="dismiss()" />
                @endif
            </div>
        </div>
    </div>
@endforeach
