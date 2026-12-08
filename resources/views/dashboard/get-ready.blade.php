{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<x-layouts.app>
    <x-slot:title>Get Ready for {{ $event->name }}</x-slot:title>

    <div class="container mx-auto max-sm:px-0 px-4 sm:px-6 py-8">
        <div class="max-w-2xl mx-auto">
            {{-- Event Header --}}
            <div class="text-center mb-8">
                <h1 class="text-3xl font-black text-base-content mb-2">{{ $event->name }}</h1>
                <p class="text-lg text-base-content/70">
                    {{ $event->start_time->format('l, F j, Y') }} at {{ $event->start_time->format('g:i A T') }}
                </p>
                @if($event->eventConfiguration)
                    <div class="flex items-center justify-center gap-4 mt-3 text-sm text-base-content/60">
                        @if($event->eventConfiguration->operatingClass)
                            <span>Class {{ $event->eventConfiguration->operatingClass->code }}</span>
                        @endif
                        @if($event->eventConfiguration->section)
                            <span>Section {{ $event->eventConfiguration->section->name }}</span>
                        @endif
                    </div>
                @endif
            </div>

            <x-home-entry-invite dismissible class="mb-8 text-left" />

            {{-- Countdown --}}
            <div class="text-center mb-8"
                 x-data="{
                     endTime: new Date(@js($event->start_time->toIso8601String())),
                     now: new Date(@js(appNow()->toIso8601String())),
                     formattedTime: '--:--:--',
                     intervalId: null,
                     reloading: false,

                     init() {
                         this.updateCountdown();
                         this.intervalId = setInterval(() => {
                             this.now = new Date(this.now.getTime() + 1000);
                             this.updateCountdown();
                         }, 1000);
                     },

                     destroy() {
                         if (this.intervalId) clearInterval(this.intervalId);
                     },

                     updateCountdown() {
                         const diff = this.endTime - this.now;
                         if (diff <= 0) {
                             this.formattedTime = '00:00:00';
                             if (this.intervalId) clearInterval(this.intervalId);
                             if (!this.reloading) {
                                 this.reloading = true;
                                 // Spread reloads over a few seconds so many screens don't hit the server at once.
                                 setTimeout(() => window.location.reload(), 1000 + Math.random() * 4000);
                             }
                             return;
                         }
                         const totalSeconds = Math.floor(diff / 1000);
                         const days = Math.floor(totalSeconds / 86400);
                         const hours = Math.floor((totalSeconds % 86400) / 3600);
                         const minutes = Math.floor((totalSeconds % 3600) / 60);
                         const seconds = totalSeconds % 60;
                         const pad = n => String(n).padStart(2, '0');
                         this.formattedTime = days > 0
                             ? `${pad(days)}:${pad(hours)}:${pad(minutes)}:${pad(seconds)}`
                             : `${pad(hours)}:${pad(minutes)}:${pad(seconds)}`;
                     }
                 }">
                <div class="text-sm text-base-content/60 uppercase tracking-wide mb-1">Starts in</div>
                <div class="text-4xl font-mono font-black text-primary"
                     x-text="formattedTime">
                    --:--:--
                </div>
            </div>

            {{-- Setup Checklist --}}
            @if($checklist)
                <div class="card bg-base-100 shadow-lg">
                    <div class="card-body">
                        <h2 class="text-lg font-bold mb-4">Setup Checklist</h2>
                        <div class="space-y-3">
                            @foreach($checklist as $item)
                                <div class="flex items-center gap-3 p-3 rounded-lg {{ $item['done'] ? 'bg-success/5' : 'bg-base-200/50' }}">
                                    <div class="flex-shrink-0">
                                        @if($item['done'])
                                            <x-icon name="phosphor-check-circle" class="w-6 h-6 text-success" />
                                        @else
                                            <x-icon name="phosphor-warning-circle" class="w-6 h-6 text-base-content/30" />
                                        @endif
                                    </div>
                                    <div class="flex-1">
                                        <span class="{{ $item['done'] ? 'text-base-content/70' : 'font-medium' }}">
                                            {{ $item['label'] }}
                                        </span>
                                    </div>
                                    @if($item['route'])
                                        <a href="{{ $item['route'] }}" class="btn btn-ghost btn-sm">
                                            {{ $item['done'] ? 'Review' : 'Set Up' }}
                                        </a>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif
            {{-- Invite Participants CTA --}}
            @unless($event->isHomeEntry())
                <div class="card bg-primary/5 border border-primary/20 mt-6" x-data="{ copied: false, failed: false }">
                    <div class="card-body text-center py-6">
                        <h2 class="text-lg font-bold mb-1">Invite participants</h2>
                        <p class="text-sm text-base-content/60 mb-3">Share this link so operators can create accounts, claim shifts, and log contacts.</p>
                        {{-- min-w-0 and break-all let a long link wrap; centered overflow would be cut off on the left --}}
                        <div class="flex items-center gap-2 justify-center mb-4 max-w-full">
                            <code class="min-w-0 break-all text-left text-sm bg-base-200 px-3 py-1.5 rounded-lg select-all" data-invite-link>{{ route('register') }}</code>
                            <button
                                class="btn btn-ghost btn-sm btn-square shrink-0"
                                @click="if (await $copy(@js(route('register')))) { copied = true; failed = false; setTimeout(() => copied = false, 2000) } else { failed = true; setTimeout(() => failed = false, 4000) }"
                                aria-label="Copy registration link"
                                :title="copied ? 'Copied!' : (failed ? 'Could not copy' : 'Copy link')"
                            >
                                <x-icon x-show="!copied" name="phosphor-clipboard" class="w-4 h-4" />
                                <x-icon x-show="copied" x-cloak name="phosphor-check" class="w-4 h-4 text-success" />
                            </button>
                        </div>
                        <output x-show="failed" x-cloak class="block text-sm text-error -mt-2 mb-4">Could not copy automatically. Select the link above and copy it.</output>
                        @can('manage-users')
                            <a href="{{ route('users.index') }}" class="btn btn-ghost btn-sm text-base-content/60">
                                <x-icon name="phosphor-users" class="w-4 h-4" />
                                Manage Users
                            </a>
                        @endcan
                    </div>
                </div>
            @endunless
        </div>
    </div>
</x-layouts.app>
