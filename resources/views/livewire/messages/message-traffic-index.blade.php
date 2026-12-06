{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div class="space-y-6">
    <x-slot:title>Message Traffic</x-slot:title>

    {{-- Header --}}
    <x-header use-h1
        title="Message Traffic"
        subtitle="Track {{ $ics213Enabled ? 'radiograms, ICS-213 messages, and' : 'radiograms and' }} NTS message handling"
        separator
        progress-indicator
    >
        <x-slot:actions class="flex-wrap max-sm:w-full">
            <x-button
                label="Log Message"
                icon="phosphor-plus"
                class="btn-primary"
                link="{{ route('events.messages.create', $event) }}"
                responsive
            />
            <div class="hidden sm:contents">
                <x-button
                    label="SM/SEC Message"
                    icon="phosphor-star"
                    class="btn-outline btn-sm"
                    link="{{ route('events.messages.create', ['event' => $event, 'template' => 'sm']) }}"
                />
                <x-button
                    label="Print All Messages"
                    icon="phosphor-printer"
                    class="btn-ghost btn-sm"
                    link="{{ route('events.messages.print-all', $event) }}"
                    external
                />
            </div>
        </x-slot:actions>
    </x-header>

    {{-- Bonus Summary Cards --}}
    @if($scoresMessageBonuses)
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 lg:gap-4">
        {{-- SM/SEC Message --}}
        <x-card class="shadow-sm">
            <div class="flex items-center gap-2 lg:gap-3">
                @if($this->bonusSummary['sm_message'])
                    <x-icon name="phosphor-check-circle" class="w-6 h-6 lg:w-8 lg:h-8 text-success shrink-0" />
                @else
                    <x-icon name="phosphor-x-circle" class="w-6 h-6 lg:w-8 lg:h-8 text-base-content/30 shrink-0" />
                @endif
                <div class="min-w-0">
                    <div class="text-xs text-base-content/60 uppercase tracking-wide truncate">SM/SEC</div>
                    <div class="text-base lg:text-lg font-bold">{{ $this->bonusSummary['sm_points'] }} <x-points-unit /></div>
                </div>
            </div>
        </x-card>

        {{-- Message Handling --}}
        <x-card class="shadow-sm">
            <div class="flex items-center gap-2 lg:gap-3">
                <x-icon name="phosphor-envelope" class="w-6 h-6 lg:w-8 lg:h-8 text-info shrink-0" />
                <div class="min-w-0">
                    <div class="text-xs text-base-content/60 uppercase tracking-wide truncate">Message Handling</div>
                    <div class="text-base lg:text-lg font-bold">{{ $this->bonusSummary['traffic_count'] }}/10</div>
                    <div class="text-xs text-base-content/60">{{ $this->bonusSummary['traffic_points'] }} <x-points-unit /></div>
                </div>
            </div>
        </x-card>

        {{-- W1AW Bulletin --}}
        <x-card class="shadow-sm">
            <div class="flex items-center gap-2 lg:gap-3">
                @if($this->bonusSummary['w1aw_bulletin'])
                    <x-icon name="phosphor-check-circle" class="w-6 h-6 lg:w-8 lg:h-8 text-success shrink-0" />
                @else
                    <x-icon name="phosphor-x-circle" class="w-6 h-6 lg:w-8 lg:h-8 text-base-content/30 shrink-0" />
                @endif
                <div class="min-w-0">
                    <div class="text-xs text-base-content/60 uppercase tracking-wide truncate">{{ spoken('W1AW', spokenAbbreviations('W1AW')) }}</div>
                    <div class="text-base lg:text-lg font-bold">{{ $this->bonusSummary['w1aw_points'] }} <x-points-unit /></div>
                </div>
            </div>
        </x-card>

        {{-- Total --}}
        <x-card class="shadow-sm bg-primary/5 border border-primary/20">
            <div class="flex items-center gap-2 lg:gap-3">
                <x-icon name="phosphor-trophy" class="w-6 h-6 lg:w-8 lg:h-8 text-primary shrink-0" />
                <div class="min-w-0">
                    <div class="text-xs text-base-content/60 uppercase tracking-wide">Total</div>
                    <div class="text-xl lg:text-2xl font-bold text-primary">{{ $this->bonusSummary['total'] }} <x-points-unit /></div>
                </div>
            </div>
        </x-card>
    </div>
    @elseif($event->isScored())
    {{-- Unscored events score nothing, so there's nothing to explain --}}
    <x-alert icon="phosphor-info" class="alert-info">
        This event does not award message traffic points. You can still log messages here.
    </x-alert>
    @endif

    {{-- Role Filter Tabs --}}
    <div class="flex gap-2 flex-wrap">
        <x-button
            label="All"
            aria-pressed="{{ $roleFilter === null ? 'true' : 'false' }}"
            class="{{ $roleFilter === null ? 'btn-primary btn-sm' : 'btn-ghost btn-sm' }}"
            wire:click="$set('roleFilter', null)"
        />
        <x-button
            label="Originated"
            aria-pressed="{{ $roleFilter === 'originated' ? 'true' : 'false' }}"
            class="{{ $roleFilter === 'originated' ? 'btn-primary btn-sm' : 'btn-ghost btn-sm' }}"
            wire:click="$set('roleFilter', 'originated')"
        />
        <x-button
            label="Relayed"
            aria-pressed="{{ $roleFilter === 'relayed' ? 'true' : 'false' }}"
            class="{{ $roleFilter === 'relayed' ? 'btn-primary btn-sm' : 'btn-ghost btn-sm' }}"
            wire:click="$set('roleFilter', 'relayed')"
        />
        <x-button
            label="Received & Delivered"
            aria-pressed="{{ $roleFilter === 'received_delivered' ? 'true' : 'false' }}"
            class="{{ $roleFilter === 'received_delivered' ? 'btn-primary btn-sm' : 'btn-ghost btn-sm' }}"
            wire:click="$set('roleFilter', 'received_delivered')"
        />
    </div>

    {{-- Messages --}}
    <x-card shadow>
        @if($this->messages->isEmpty())
            <div class="text-center py-10 text-base-content/60">
                <div class="flex flex-col items-center gap-2">
                    <x-icon name="phosphor-envelope" class="w-12 h-12 opacity-30" />
                    <p class="font-medium">No messages found</p>
                    @if($roleFilter)
                        <p class="text-sm">Select All to see every message, or log a new message.</p>
                    @else
                        <p class="text-sm">Log your first message to get started.</p>
                    @endif
                    <x-button
                        label="Log Message"
                        icon="phosphor-plus"
                        class="btn-primary btn-sm mt-2"
                        link="{{ route('events.messages.create', $event) }}"
                    />
                </div>
            </div>
        @else
            {{-- Desktop Table View --}}
            <div class="hidden lg:block overflow-x-auto">
                <table class="table table-zebra">
                    <thead>
                        <tr>
                            <th scope="col">#</th>
                            @if($ics213Enabled)
                                <th scope="col">Format</th>
                            @endif
                            <th scope="col">Role</th>
                            <th scope="col">Station of Origin</th>
                            <th scope="col">Addressee</th>
                            <th scope="col">Date Filed</th>
                            <th scope="col">Frequency</th>
                            <th scope="col">Mode</th>
                            <th scope="col">Sent / Delivered</th>
                            <th scope="col" class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($this->messages as $message)
                            @php
                                $roleLabel = match($message->role->value) {
                                    'originated' => 'Originated',
                                    'relayed' => 'Relayed',
                                    'received_delivered' => 'Received & Delivered',
                                    default => $message->role->value,
                                };
                                $roleBadge = match($message->role->value) {
                                    'originated' => 'badge-info',
                                    'relayed' => 'badge-warning',
                                    'received_delivered' => 'badge-success',
                                    default => 'badge-neutral',
                                };
                            @endphp
                            <tr wire:key="message-{{ $message->id }}">
                                <td>
                                    <span class="font-mono font-semibold">{{ $message->message_number }}</span>
                                    @if($message->is_sm_message)
                                        <x-badge value="SM/SEC" class="badge-warning badge-sm ml-1" />
                                    @endif
                                </td>
                                @if($ics213Enabled)
                                    <td>
                                        <span class="text-sm">{{ $message->format->value === 'radiogram' ? 'Radiogram' : 'ICS-213' }}</span>
                                    </td>
                                @endif
                                <td>
                                    <x-badge :value="$roleLabel" class="{{ $roleBadge }} badge-sm" />
                                </td>
                                <td>
                                    <span class="font-mono text-sm">{{ $message->station_of_origin ?? '—' }}</span>
                                </td>
                                <td>
                                    <div class="font-medium">{{ $message->addressee_name }}</div>
                                    @if($message->addressee_city)
                                        <div class="text-xs text-base-content/60">{{ $message->addressee_city }}@if($message->addressee_state), {{ $message->addressee_state }}@endif</div>
                                    @endif
                                </td>
                                <td>
                                    <span class="text-sm">{{ $message->filed_at?->format('M j, Y') ?? '—' }}</span>
                                </td>
                                <td>
                                    <span class="font-mono text-sm">{{ $message->frequency ?? '' }}</span>
                                </td>
                                <td>
                                    <span class="text-sm">{{ $message->mode_category ?? '' }}</span>
                                </td>
                                <td>
                                    @if($message->sent_at)
                                        <div class="flex items-center gap-1">
                                            <x-icon name="phosphor-check-circle" class="w-4 h-4 text-success" />
                                            <div>
                                                <div class="text-xs">{{ toLocalTime($message->sent_at)?->format('M j, ' . timeFormat() . ' T') }}</div>
                                                @if($message->sentByUser)
                                                    <button
                                                        class="text-xs text-base-content/60 hover:text-primary hover:underline cursor-pointer pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                                                        wire:click="editSentBy({{ $message->id }})"
                                                        title="Change sender"
                                                    >{{ $message->sentByUser->call_sign ?? trim($message->sentByUser->first_name . ' ' . $message->sentByUser->last_name) }}<span class="sr-only">, change sender</span></button>
                                                @endif
                                            </div>
                                            <x-button aria-label="Clear {{ $message->role->value === 'received_delivered' ? 'delivered' : 'sent' }} status for message {{ $message->message_number }}"
                                                icon="phosphor-x"
                                                class="btn-ghost btn-xs"
                                                tooltip="Clear {{ $message->role->value === 'received_delivered' ? 'delivered' : 'sent' }} status"
                                                wire:click="unmarkAsSent({{ $message->id }})"
                                            />
                                        </div>
                                    @else
                                        <div class="flex flex-wrap items-center gap-1">
                                            <x-badge value="{{ $message->role->value === 'received_delivered' ? 'Not delivered' : 'Not sent' }}" class="badge-warning badge-outline badge-sm" />
                                            <x-button
                                                label="Mark {{ $message->role->value === 'received_delivered' ? 'Delivered' : 'Sent' }}"
                                                icon="phosphor-paper-plane-tilt"
                                                class="btn-ghost btn-xs"
                                                wire:click="openSentByModal({{ $message->id }})"
                                            />
                                        </div>
                                    @endif
                                </td>
                                <td class="text-right">
                                    <div class="flex items-center justify-end gap-1">
                                        <x-button aria-label="Edit message {{ $message->message_number }}"
                                            icon="phosphor-pencil-simple"
                                            class="btn-ghost btn-xs"
                                            tooltip="Edit"
                                            link="{{ route('events.messages.edit', [$event, $message]) }}"
                                        />
                                        <x-button aria-label="Print message {{ $message->message_number }}"
                                            icon="phosphor-printer"
                                            class="btn-ghost btn-xs"
                                            tooltip="Print"
                                            link="{{ route('events.messages.print', [$event, $message]) }}"
                                            external
                                        />
                                        @if($message->format === \App\Enums\MessageFormat::Ics213)
                                            <x-button
                                                icon="phosphor-file-pdf"
                                                class="btn-ghost btn-xs"
                                                tooltip="ICS-213 (FEMA PDF)"
                                                aria-label="Open ICS-213 FEMA PDF"
                                                x-data="icsPdf('{{ route('events.messages.ics-213', [$event, $message]) }}')"
                                                x-on:click="openPdf()"
                                                x-bind:disabled="busy"
                                            />
                                        @endif
                                        @can('delete', $message)
                                            <x-button aria-label="Delete message {{ $message->message_number }}"
                                                icon="phosphor-trash"
                                                class="btn-ghost btn-xs text-error"
                                                tooltip="Delete"
                                                wire:click="deleteMessage({{ $message->id }})"
                                                wire:confirm="Delete message #{{ $message->message_number }}?"
                                            />
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- Mobile Card View --}}
            <div class="lg:hidden grid grid-cols-1 gap-3">
                @foreach($this->messages as $message)
                    @php
                        $roleLabel = match($message->role->value) {
                            'originated' => 'Originated',
                            'relayed' => 'Relayed',
                            'received_delivered' => 'Received & Delivered',
                            default => $message->role->value,
                        };
                        $roleBadge = match($message->role->value) {
                            'originated' => 'badge-info',
                            'relayed' => 'badge-warning',
                            'received_delivered' => 'badge-success',
                            default => 'badge-neutral',
                        };
                    @endphp
                    <x-card wire:key="message-mobile-{{ $message->id }}" class="shadow-sm">
                        <div class="flex flex-col gap-2">
                            {{-- Header: Number, Role, Badges --}}
                            <div class="flex items-start justify-between gap-2">
                                <div class="flex items-center gap-2 min-w-0">
                                    <span class="font-mono font-bold text-lg">{{ $message->message_number }}</span>
                                    @if($message->is_sm_message)
                                        <x-badge value="SM/SEC" class="badge-warning badge-sm" />
                                    @endif
                                    @if($ics213Enabled)
                                        <span class="text-xs text-base-content/60">{{ $message->format->value === 'radiogram' ? 'Radiogram' : 'ICS-213' }}</span>
                                    @endif
                                </div>
                                <x-badge :value="$roleLabel" class="{{ $roleBadge }} badge-sm shrink-0" />
                            </div>

                            {{-- Origin & Addressee --}}
                            <div class="flex items-center gap-2 text-sm flex-wrap">
                                @if($message->station_of_origin)
                                    <div class="flex items-center gap-1">
                                        <span class="text-xs text-base-content/60">From:</span>
                                        <span class="font-mono">{{ $message->station_of_origin }}</span>
                                    </div>
                                    <span class="text-base-content/70">&rarr;</span>
                                @endif
                                <div class="flex items-center gap-1">
                                    <span class="text-xs text-base-content/60">To:</span>
                                    <span class="font-medium">{{ $message->addressee_name }}</span>
                                    @if($message->addressee_city)
                                        <span class="text-xs text-base-content/60">({{ $message->addressee_city }}@if($message->addressee_state), {{ $message->addressee_state }}@endif)</span>
                                    @endif
                                </div>
                            </div>

                            {{-- Frequency & Mode --}}
                            @if($message->frequency || $message->mode_category)
                                <div class="flex items-center gap-2 text-sm">
                                    @if($message->frequency)
                                        <span class="font-mono">{{ $message->frequency }}</span>
                                    @endif
                                    @if($message->mode_category)
                                        <x-badge :value="$message->mode_category" class="badge-sm badge-outline" />
                                    @endif
                                </div>
                            @endif

                            {{-- Date & Sent Status --}}
                            <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-base-300 text-sm">
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                    <span class="text-xs text-base-content/60">{{ $message->filed_at?->format('M j, Y') ?? '—' }}</span>
                                    @if($message->sent_at)
                                        <div class="flex items-center gap-1">
                                            <x-icon name="phosphor-check-circle" class="w-4 h-4 text-success" />
                                            <span class="text-xs">{{ toLocalTime($message->sent_at)?->format('M j, ' . timeFormat() . ' T') }}</span>
                                            @if($message->sentByUser)
                                                <button
                                                    class="text-xs text-base-content/60 hover:text-primary hover:underline cursor-pointer pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                                                    wire:click="editSentBy({{ $message->id }})"
                                                >{{ $message->sentByUser->call_sign ?? trim($message->sentByUser->first_name . ' ' . $message->sentByUser->last_name) }}</button>
                                            @endif
                                        </div>
                                    @else
                                        <div class="flex items-center gap-1">
                                            <x-badge value="{{ $message->role->value === 'received_delivered' ? 'Not delivered' : 'Not sent' }}" class="badge-warning badge-outline badge-sm" />
                                            <x-button
                                                label="Mark {{ $message->role->value === 'received_delivered' ? 'Delivered' : 'Sent' }}"
                                                icon="phosphor-paper-plane-tilt"
                                                class="btn-ghost btn-xs"
                                                wire:click="openSentByModal({{ $message->id }})"
                                            />
                                        </div>
                                    @endif
                                </div>
                                <div class="flex items-center gap-1">
                                    @if($message->sent_at)
                                        <x-button aria-label="Clear {{ $message->role->value === 'received_delivered' ? 'delivered' : 'sent' }} status for message {{ $message->message_number }}"
                                            icon="phosphor-x"
                                            class="btn-ghost btn-xs"
                                            tooltip="Clear status"
                                            wire:click="unmarkAsSent({{ $message->id }})"
                                        />
                                    @endif
                                    <x-button aria-label="Edit message {{ $message->message_number }}"
                                        icon="phosphor-pencil-simple"
                                        class="btn-ghost btn-xs"
                                        link="{{ route('events.messages.edit', [$event, $message]) }}"
                                    />
                                    <x-button aria-label="Print message {{ $message->message_number }}"
                                        icon="phosphor-printer"
                                        class="btn-ghost btn-xs"
                                        link="{{ route('events.messages.print', [$event, $message]) }}"
                                        external
                                    />
                                    @if($message->format === \App\Enums\MessageFormat::Ics213)
                                        <x-button
                                            icon="phosphor-file-pdf"
                                            class="btn-ghost btn-xs"
                                            aria-label="Open ICS-213 FEMA PDF"
                                            x-data="icsPdf('{{ route('events.messages.ics-213', [$event, $message]) }}')"
                                            x-on:click="openPdf()"
                                            x-bind:disabled="busy"
                                        />
                                    @endif
                                    @can('delete', $message)
                                        <x-button aria-label="Delete message {{ $message->message_number }}"
                                            icon="phosphor-trash"
                                            class="btn-ghost btn-xs text-error"
                                            wire:click="deleteMessage({{ $message->id }})"
                                            wire:confirm="Delete message #{{ $message->message_number }}?"
                                        />
                                    @endcan
                                </div>
                            </div>
                        </div>
                    </x-card>
                @endforeach
            </div>
        @endif
    </x-card>

    {{-- Sent By Modal --}}
    <x-modal wire:model="showSentByModal" :title="$isDeliveryModal ? 'Mark as Delivered' : 'Mark as Sent'" class="backdrop-blur">
        <div class="space-y-4">
            <x-select
                :label="$isDeliveryModal ? 'Delivered by' : 'Sent by'"
                wire:model="selectedSentByUserId"
                :options="$this->operators"
                option-value="id"
                option-label="name"
                icon="phosphor-user"
                placeholder="Select operator"
            />

            @unless($isDeliveryModal)
                <div class="grid grid-cols-2 gap-4">
                    <x-input
                        label="Frequency"
                        wire:model="sentFrequency"
                        inputmode="decimal"
                        icon="phosphor-cell-signal-high"
                        placeholder="e.g., 7.228"
                        maxlength="15"
                    />

                    <x-select
                        label="Mode"
                        wire:model="sentModeCategory"
                        :options="[
                            ['id' => '', 'name' => '—'],
                            ['id' => 'CW', 'name' => 'CW'],
                            ['id' => 'Phone', 'name' => 'Phone'],
                            ['id' => 'Digital', 'name' => 'Digital'],
                        ]"
                        option-value="id"
                        option-label="name"
                        icon="phosphor-radio"
                    />
                </div>
            @endunless
        </div>

        <x-slot:actions class="flex-wrap max-sm:w-full">
            <x-button
                label="Cancel"
                wire:click="$set('showSentByModal', false)"
            />
            <x-button
                label="Save Status"
                class="btn-primary"
                wire:click="saveSentBy"
            />
        </x-slot:actions>
    </x-modal>
</div>
