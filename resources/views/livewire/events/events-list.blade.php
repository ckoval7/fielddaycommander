{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div class="space-y-6">
    <x-slot:title>Events</x-slot:title>

    <!-- Header -->
    <x-header use-h1 title="Events" subtitle="Manage Field Day, contest and public service events" separator progress-indicator>
        <x-slot:actions class="flex-wrap max-sm:w-full">
            @can('create-events')
                <x-button label="Saved Locations" icon="phosphor-map-pin" class="btn-ghost" link="{{ route('saved-locations.index') }}" wire:navigate />
                <x-button label="Create Event" icon="phosphor-plus" class="btn-primary" link="{{ route('events.create') }}" wire:navigate responsive />
            @endcan
        </x-slot:actions>
    </x-header>

    <!-- Controls -->
    <div class="flex items-center justify-between gap-4">
        <div class="flex flex-col">
            <label class="flex items-center gap-2 cursor-pointer py-2">
                <input type="checkbox" wire:model.live="showArchived" class="checkbox checkbox-sm" />
                <span class="text-sm">Show Archived Events</span>
            </label>
        </div>
    </div>

    {{-- Mobile Card View --}}
    <div class="xl:hidden space-y-3">
        @forelse($events as $event)
            <x-card wire:key="event-card-{{ $event->id }}" shadow class="{{ $event->deleted_at ? 'text-base-content/70' : '' }} !p-4">
                <div class="flex items-start justify-between gap-2">
                    <div class="flex-1 min-w-0">
                        <div class="flex flex-wrap items-center gap-1.5 mb-1">
                            @if($event->status === 'active')
                                <span class="badge badge-success badge-sm"><x-icon name="phosphor-play-circle" class="w-3 h-3 mr-1" />Active</span>
                            @elseif($event->status === 'setup')
                                <span class="badge badge-warning badge-sm"><x-icon name="phosphor-wrench" class="w-3 h-3 mr-1" />Setup</span>
                            @elseif($event->status === 'upcoming')
                                <span class="badge badge-info badge-sm"><x-icon name="phosphor-calendar" class="w-3 h-3 mr-1" />Upcoming</span>
                            @else
                                <span class="badge badge-neutral badge-sm"><x-icon name="phosphor-seal-check" class="w-3 h-3 mr-1" />Completed</span>
                            @endif
                            @if($event->deleted_at)
                                <span class="badge badge-error badge-sm"><x-icon name="phosphor-archive" class="w-3 h-3 mr-1" />Archived</span>
                            @endif
                        </div>
                        <div class="font-semibold">{{ $event->name }}</div>
                        <div class="text-xs opacity-60 mt-0.5">{{ $event->eventType->name ?? spoken('N/A', 'not available') }}</div>
                    </div>
                    <x-dropdown>
                        <x-slot:trigger class="btn btn-sm btn-ghost btn-square" aria-label="Actions for {{ $event->name }}">
                            <x-icon name="phosphor-dots-three-vertical" class="w-5 h-5" aria-hidden="true" />
                        </x-slot:trigger>
                        <x-menu-item title="View Details" icon="phosphor-eye" link="{{ route('events.show', $event) }}" wire:navigate />
                        @can('edit-events')
                            @if(!$event->deleted_at)
                                <x-menu-item title="Edit" icon="phosphor-pencil-simple" link="{{ route('events.edit', ['eventId' => $event->id]) }}" wire:navigate />
                            @endif
                        @endcan
                        @can('create-events')
                            @if(!$event->deleted_at)
                                <x-menu-item title="Clone Event" icon="phosphor-copy" link="{{ route('events.clone', ['eventId' => $event->id]) }}" wire:navigate />
                            @endif
                        @endcan
                        @can('delete-events')
                            @if(!$event->deleted_at)
                                @if($event->linked_events_count)
                                    <x-menu-item title="Delete" icon="phosphor-trash" class="text-error" wire:click="delete({{ $event->id }})" />
                                @else
                                    <x-menu-item title="Delete" icon="phosphor-trash" class="text-error" wire:click="delete({{ $event->id }})" wire:confirm="Delete '{{ $event->name }}'? {{ $event->eventConfiguration?->hasContacts() ? 'This event has contacts and will be archived.' : 'This event will be permanently deleted.' }}" />
                                @endif
                            @endif
                        @endcan
                    </x-dropdown>
                </div>

                <div class="mt-3 pt-3 border-t border-base-200 space-y-1.5">
                    <div class="flex items-center gap-2 text-sm">
                        <x-icon name="phosphor-clock" class="w-4 h-4 opacity-50 shrink-0" />
                        <div>
                            <span>{{ $event->start_time ? toLocalTime($event->start_time)->format('M j, Y H:i T') : 'Not set' }}</span>
                            <span class="opacity-60 text-xs"> to {{ $event->end_time ? toLocalTime($event->end_time)->format('M j, Y H:i T') : 'Not set' }}</span>
                        </div>
                    </div>
                    <div class="flex items-center gap-2 text-sm">
                        <x-icon name="phosphor-cell-signal-high" class="w-4 h-4 opacity-50 shrink-0" />
                        <span class="font-mono break-all">{{ collect([$event->eventConfiguration?->callsign])->merge($event->linkedEvents->pluck('eventConfiguration.callsign'))->filter()->implode(', ') ?: 'Not configured' }}</span>
                        @if($event->eventConfiguration?->operatingClass?->code)
                            <span class="badge badge-outline badge-xs">{{ $event->eventConfiguration->operatingClass->code }}</span>
                        @endif
                    </div>
                </div>

                <div class="flex items-center gap-4 mt-3 pt-3 border-t border-base-200 text-sm">
                    <div class="flex flex-col items-center flex-1">
                        <span class="font-semibold">{{ number_format($event->contacts_count) }}</span>
                        <span class="text-xs text-base-content/70">Contacts</span>
                    </div>
                    <div class="flex flex-col items-center flex-1">
                        <span class="font-semibold">{{ number_format($participantCounts[$event->eventConfiguration?->id] ?? 0) }}</span>
                        <span class="text-xs text-base-content/70">Participants</span>
                    </div>
                    <div class="flex flex-col items-center flex-1">
                        @if($event->isScored())
                            <span class="font-bold text-primary">{{ number_format($event->final_score) }}</span>
                        @else
                            <span class="font-semibold text-base-content/70">{{ spoken('—', 'not scored') }}</span>
                        @endif
                        <span class="text-xs text-base-content/70">Score</span>
                    </div>
                </div>
            </x-card>
        @empty
            <div class="text-center py-8 text-base-content/60">
                <div class="flex flex-col items-center gap-2">
                    <x-icon name="phosphor-calendar" class="w-12 h-12 opacity-50" />
                    <p>No events found</p>
                    @can('create-events')
                        <x-button label="Create Event" icon="phosphor-plus" class="btn-primary btn-sm mt-2" link="{{ route('events.create') }}" wire:navigate />
                    @endcan
                </div>
            </div>
        @endforelse

        @if($events->hasPages())
            <div class="pt-2">
                {{ $events->links() }}
            </div>
        @endif
    </div>

    {{-- Desktop Table View --}}
    <x-card shadow class="hidden xl:block">
        <div>
            <table class="table table-zebra">
                <thead>
                    <tr>
                        <th scope="col">
                            <button wire:click="sortBy('name')" class="flex items-center gap-1 hover:underline pointer-coarse:min-h-11 pointer-coarse:min-w-11">
                                Status & Name
                                @if($sortField === 'name')
                                    <x-icon :name="$sortDirection === 'asc' ? 'phosphor-caret-up' : 'phosphor-caret-down'" class="w-4 h-4" />
                                @endif
                            </button>
                        </th>
                        <th scope="col">Type</th>
                        <th scope="col">
                            <button wire:click="sortBy('start_time')" class="flex items-center gap-1 hover:underline pointer-coarse:min-h-11 pointer-coarse:min-w-11">
                                Dates
                                @if($sortField === 'start_time')
                                    <x-icon :name="$sortDirection === 'asc' ? 'phosphor-caret-up' : 'phosphor-caret-down'" class="w-4 h-4" />
                                @endif
                            </button>
                        </th>
                        <th scope="col">Callsign</th>
                        <th scope="col">Class</th>
                        <th scope="col" class="text-center">Contacts</th>
                        <th scope="col" class="text-center">Participants</th>
                        <th scope="col" class="text-center">Score</th>
                        <th scope="col" class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($events as $event)
                        <tr wire:key="event-{{ $event->id }}" class="{{ $event->deleted_at ? 'text-base-content/70' : '' }}">
                            <td>
                                <div class="flex flex-col gap-2">
                                    <div class="flex items-center gap-2">
                                        @if($event->status === 'active')
                                            <span class="badge badge-success badge-sm"><x-icon name="phosphor-play-circle" class="w-4 h-4 mr-2" />Active</span>
                                        @elseif($event->status === 'setup')
                                            <span class="badge badge-warning badge-sm"><x-icon name="phosphor-wrench" class="w-4 h-4 mr-2" />Setup</span>
                                        @elseif($event->status === 'upcoming')
                                            <span class="badge badge-info badge-sm"><x-icon name="phosphor-calendar" class="w-4 h-4 mr-2" />Upcoming</span>
                                        @else
                                            <span class="badge badge-neutral badge-sm"><x-icon name="phosphor-seal-check" class="w-4 h-4 mr-2" />Completed</span>
                                        @endif
                                        @if($event->deleted_at)
                                            <span class="badge badge-error badge-sm"><x-icon name="phosphor-archive" class="w-4 h-4 mr-2" />Archived</span>
                                        @endif
                                    </div>
                                    <span class="font-semibold">{{ $event->name }}</span>
                                </div>
                            </td>
                            <td>{{ $event->eventType->name ?? spoken('N/A', 'not available') }}</td>
                            <td>
                                <div class="text-sm">
                                    <div>{{ $event->start_time ? toLocalTime($event->start_time)->format('M j, Y H:i T') : 'Not set' }}</div>
                                    <div class="text-xs opacity-60">to {{ $event->end_time ? toLocalTime($event->end_time)->format('M j, Y H:i T') : 'Not set' }}</div>
                                </div>
                            </td>
                            <td>
                                <span class="font-mono text-sm">{{ collect([$event->eventConfiguration?->callsign])->merge($event->linkedEvents->pluck('eventConfiguration.callsign'))->filter()->implode(', ') ?: 'Not configured' }}</span>
                            </td>
                            <td>{{ $event->eventConfiguration?->operatingClass?->code ?? spoken('—', 'none') }}</td>
                            <td class="text-center">
                                <span class="font-semibold">{{ number_format($event->contacts_count) }}</span>
                            </td>
                            <td class="text-center">
                                <span class="font-semibold">{{ number_format($participantCounts[$event->eventConfiguration?->id] ?? 0) }}</span>
                            </td>
                            <td class="text-center">
                                @if($event->isScored())
                                    <span class="font-bold text-primary">{{ number_format($event->final_score) }}</span>
                                @else
                                    <span class="text-base-content/70" title="Not scored">{{ spoken('—', 'not scored') }}</span>
                                @endif
                            </td>
                            <td class="text-right">
                                <x-dropdown>
                                    <x-slot:trigger class="btn btn-sm btn-ghost btn-square" aria-label="Actions for {{ $event->name }}">
                                        <x-icon name="phosphor-dots-three-vertical" class="w-5 h-5" aria-hidden="true" />
                                    </x-slot:trigger>
                                    <x-menu-item title="View Details" icon="phosphor-eye" link="{{ route('events.show', $event) }}" wire:navigate />
                                    @can('edit-events')
                                        @if(!$event->deleted_at)
                                            <x-menu-item title="Edit" icon="phosphor-pencil-simple" link="{{ route('events.edit', ['eventId' => $event->id]) }}" wire:navigate />
                                        @endif
                                    @endcan
                                    @can('create-events')
                                        @if(!$event->deleted_at)
                                            <x-menu-item title="Clone Event" icon="phosphor-copy" link="{{ route('events.clone', ['eventId' => $event->id]) }}" wire:navigate />
                                        @endif
                                    @endcan
                                    @can('delete-events')
                                        @if(!$event->deleted_at)
                                            @if($event->linked_events_count)
                                                <x-menu-item title="Delete" icon="phosphor-trash" class="text-error" wire:click="delete({{ $event->id }})" />
                                            @else
                                                <x-menu-item title="Delete" icon="phosphor-trash" class="text-error" wire:click="delete({{ $event->id }})" wire:confirm="Delete '{{ $event->name }}'? {{ $event->eventConfiguration?->hasContacts() ? 'This event has contacts and will be archived.' : 'This event will be permanently deleted.' }}" />
                                            @endif
                                        @endif
                                    @endcan
                                </x-dropdown>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="text-center py-8 text-base-content/60">
                                <div class="flex flex-col items-center gap-2">
                                    <x-icon name="phosphor-calendar" class="w-12 h-12 opacity-50" />
                                    <p>No events found</p>
                                    @can('create-events')
                                        <x-button label="Create Event" icon="phosphor-plus" class="btn-primary btn-sm mt-2" link="{{ route('events.create') }}" wire:navigate />
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <!-- Pagination -->
        @if($events->hasPages())
            <div class="mt-4">
                {{ $events->links() }}
            </div>
        @endif
    </x-card>
    @include('livewire.events.partials.site-delete-modal')
</div>
