{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div>
    <x-slot:title>ICS-214 Activity Log</x-slot:title>

    <div class="p-6 max-sm:px-0 space-y-6">
        <x-header use-h1 title="ICS-214 Activity Log" :subtitle="$this->config?->event?->name" separator>
            <x-slot:actions class="flex-wrap max-sm:w-full">
                <x-button label="Reports" icon="phosphor-arrow-left" link="{{ route('reports.index') }}" class="btn-ghost max-sm:w-full" />
            </x-slot:actions>
        </x-header>

        @if(! $this->config)
            <x-alert icon="phosphor-info" class="alert-info">
                Select an event to open an activity log.
            </x-alert>
        @else
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 max-w-3xl">
                <x-select-group
                    label="Log for"
                    wire:model.live="subject"
                    :options="$this->subjectOptions"
                    placeholder="Select a person or station"
                    data-testid="activity-log-subject"
                />

                @if($this->periods->isNotEmpty())
                    <x-select
                        label="Operational period"
                        wire:model.live="period"
                        :options="$this->periods"
                        data-testid="activity-log-period"
                    />
                @endif
            </div>

            @if($this->selected)
                <x-card class="border border-base-300" shadow>
                    <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
                        <div class="min-w-0">
                            <h2 class="text-lg font-semibold break-words">
                                {{ $this->selected instanceof \App\Models\Station ? $this->stationName($this->selected) : app(\App\Services\IcsFormBuilder::class)->personName($this->selected) }}
                            </h2>
                            <p class="text-sm text-base-content/70">{{ $this->operationalPeriod->name }} · {{ $this->operationalPeriod->timeRange() }}</p>
                        </div>

                        <button
                            type="button"
                            wire:key="{{ $this->pdfUrl }}"
                            x-data="icsPdf('{{ $this->pdfUrl }}')"
                            x-on:click="openPdf()"
                            x-bind:disabled="busy"
                            class="btn btn-primary max-sm:w-full"
                            data-testid="ics-214"
                        >
                            <x-icon name="phosphor-file-pdf" class="w-5 h-5" />
                            <span x-show="!busy">Open ICS-214</span><span x-show="busy" x-cloak>Preparing PDF&hellip;</span>
                        </button>
                    </div>

                    @if($this->entries->isEmpty())
                        <p class="text-base-content/70 py-4" data-activity-empty>
                            No entries in this log yet. You can add a note below.
                        </p>
                    @else
                        <ol class="divide-y divide-base-300" data-activity-entries>
                            @foreach($this->entries as $entry)
                                <li wire:key="activity-{{ $loop->index }}-{{ $entry['note']?->id }}" class="flex items-start gap-3 py-2">
                                    <time datetime="{{ $entry['at']->toIso8601String() }}" class="font-mono text-sm text-base-content/70 shrink-0 w-24 sm:w-32 pt-0.5">
                                        {{ toLocalTime($entry['at'])->format('M j '.timeFormat()) }}
                                    </time>
                                    <div class="flex-1 min-w-0 break-words">
                                        @if($entry['note'])
                                            <x-badge value="Note" class="badge-ghost badge-sm mr-1" />
                                        @endif
                                        {{ $entry['text'] }}
                                    </div>
                                    @if($entry['note'])
                                        <x-button
                                            icon="phosphor-trash"
                                            class="btn-ghost btn-sm btn-square text-error shrink-0"
                                            wire:click="deleteNote({{ $entry['note']->id }})"
                                            wire:confirm="Delete this note from the activity log?"
                                            wire:loading.attr="disabled"
                                            aria-label="Delete note"
                                            spinner="deleteNote({{ $entry['note']->id }})"
                                        />
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </x-card>

                <x-card title="Add a note" class="border border-base-300" shadow>
                    <form wire:submit="addNote" class="space-y-4">
                        <div class="grid grid-cols-1 sm:grid-cols-[14rem_1fr] gap-4">
                            <x-flatpickr label="Time" wire:model="noteTime" hint="Local time" />
                            <x-textarea label="Note" wire:model="noteText" rows="2" maxlength="500" placeholder="Example: K1ABC took over at Aid 7" />
                        </div>
                        <div class="flex justify-end">
                            <x-button type="submit" label="Save note" icon="phosphor-plus" class="btn-primary max-sm:w-full" spinner="addNote" />
                        </div>
                    </form>
                </x-card>
            @elseif($this->subjectOptions === [])
                <x-alert icon="phosphor-info" class="alert-info">
                    No people or stations are available for this event.
                </x-alert>
            @endif
        @endif
    </div>
</div>
