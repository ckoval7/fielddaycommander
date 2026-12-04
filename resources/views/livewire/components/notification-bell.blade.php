{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div wire:poll.30s="loadNotifications">
<div
    x-data="{ open: false }"
    @click.away="open = false"
    @keydown.escape="open = false"
    class="relative"
>
    {{-- Bell Button --}}
    <button
        type="button"
        @click="open = !open"
        class="btn btn-ghost btn-circle btn-md lg:btn-sm relative"
        title="Notifications"
        aria-haspopup="true"
        :aria-expanded="open.toString()"
        aria-expanded="false"
    >
        <span class="sr-only">Notifications</span>
        <x-icon name="phosphor-bell" class="w-6 h-6 lg:w-5 lg:h-5" aria-hidden="true" />
        @if($unreadCount > 0)
            <span class="sr-only">, {{ $unreadCount }} unread</span>
            <span aria-hidden="true" class="absolute -top-1 -right-1 badge badge-error badge-xs text-white font-bold min-w-[1.25rem] h-5 flex items-center justify-center">
                {{ $unreadCount > 99 ? '99+' : $unreadCount }}
            </span>
        @endif
    </button>

    {{-- Dropdown Panel --}}
    <div
        x-show="open"
        x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="opacity-0 scale-95"
        x-transition:enter-end="opacity-100 scale-100"
        x-transition:leave="transition ease-in duration-150"
        x-transition:leave-start="opacity-100 scale-100"
        x-transition:leave-end="opacity-0 scale-95"
        x-cloak
        class="fixed inset-x-0 top-[calc(4rem+env(safe-area-inset-top))] mx-auto w-[calc(100vw-2rem)] max-w-80 sm:absolute sm:inset-auto sm:right-0 sm:top-auto sm:mx-0 sm:mt-2 sm:w-80 bg-base-100 rounded-box shadow-xl border border-base-300 z-[100] overflow-hidden"
    >
        {{-- Header --}}
        <div class="flex items-center justify-between px-4 py-3 border-b border-base-300">
            <h3 class="font-bold text-sm">Notifications</h3>
            @if($unreadCount > 0)
                <button
                    wire:click="markAllAsRead"
                    class="text-xs text-primary hover:text-primary-focus font-medium cursor-pointer pointer-coarse:min-h-11 pointer-coarse:-my-3 pointer-coarse:px-2 pointer-coarse:-mr-2"
                >
                    Mark all as read
                </button>
            @endif
        </div>

        {{-- Notification List --}}
        <div class="max-h-80 overflow-y-auto">
            @forelse($notifications as $notification)
                <button
                    wire:click="openNotification('{{ $notification->id }}')"
                    class="w-full text-left px-4 py-3 hover:bg-base-200 transition-colors border-b border-base-300/50 last:border-b-0 flex items-start gap-3 cursor-pointer {{ is_null($notification->read_at) ? 'bg-primary/5' : '' }}"
                >
                    {{-- Icon --}}
                    <div class="flex-shrink-0 mt-0.5">
                        <x-icon
                            :name="$notification->data['icon'] ?? 'phosphor-bell'"
                            class="w-5 h-5 {{ is_null($notification->read_at) ? 'text-primary' : 'text-base-content/40' }}"
                        />
                    </div>

                    {{-- Content --}}
                    <div class="flex-1 min-w-0">
                        <div class="flex items-center gap-1.5">
                            <p class="text-sm font-medium {{ is_null($notification->read_at) ? 'text-base-content' : 'text-base-content/70' }} truncate">
                                {{ $notification->data['title'] ?? 'Notification' }}
                            </p>
                            @if(($notification->data['count'] ?? 1) > 1)
                                <span class="flex-shrink-0 text-xs font-bold text-primary bg-primary/10 rounded px-1 leading-5">
                                    ×{{ $notification->data['count'] }}
                                </span>
                            @endif
                        </div>
                        <p class="text-xs text-base-content/60 line-clamp-2 break-words mt-0.5">
                            {{ $notification->data['message'] ?? '' }}
                        </p>
                        <p class="text-xs text-base-content/70 mt-1">
                            {{ $notification->created_at->diffForHumans() }}
                        </p>
                    </div>

                    {{-- Unread dot --}}
                    @if(is_null($notification->read_at))
                        <div class="flex-shrink-0 mt-2">
                            <span class="block w-2 h-2 rounded-full bg-primary"></span>
                        </div>
                    @endif
                </button>
            @empty
                <div class="px-4 py-8 text-center">
                    <x-icon name="phosphor-bell-slash" class="w-8 h-8 mx-auto text-base-content/30 mb-2" />
                    <p class="text-sm text-base-content/70">No notifications yet</p>
                </div>
            @endforelse
        </div>

        {{-- Footer --}}
        <div class="border-t border-base-300 px-4 py-2">
            <a
                href="{{ route('profile') }}#notification-categories"
                wire:navigate
                class="text-xs text-primary hover:text-primary-focus font-medium"
            >
                Notification Settings
            </a>
        </div>
    </div>
</div>
</div>
