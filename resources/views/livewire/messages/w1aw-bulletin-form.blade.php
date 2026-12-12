{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div class="space-y-6">
    <x-slot:title>W1AW Bulletin</x-slot:title>
    {{-- Header --}}
    <x-header use-h1
        separator
        progress-indicator
    >
        <x-slot:title>{{ spoken($this->nomenclature->bulletinName, spokenAbbreviations($this->nomenclature->bulletinName)) }}@if($event->headerCallsign()) · {{ $event->headerCallsign() }}@endif</x-slot:title>
        <x-slot:subtitle>{{ spoken($subtitle = 'Record the '.$this->nomenclature->bulletinName.' as copied over the air', spokenAbbreviations($subtitle)) }}</x-slot:subtitle>
        <x-slot:actions class="flex-wrap max-sm:w-full">
            <x-button
                label="Back to Dashboard"
                icon="phosphor-arrow-left"
                class="btn-ghost"
                link="/"
                wire:navigate
            />
        </x-slot:actions>
    </x-header>

    {{-- Status Badge --}}
    <div>
        @if($bulletinId)
            <x-badge :value="$this->nomenclature->bulletinCapturedLabel" class="badge-success" icon="phosphor-check-circle" />
        @else
            <x-badge value="Not Yet Saved" class="badge-warning" icon="phosphor-clock" />
        @endif
    </div>

    {{-- Transmission Schedule --}}
    <x-card>
                    <x-slot:title>
            <div class="flex items-center gap-2">
                <x-icon name="phosphor-radio" class="w-5 h-5" />
                Transmission Schedule
            </div>
            <x-site-events :event="$event" linked-only class="mt-1 text-sm font-normal" />
        </x-slot:title>
        @can('manage-bulletins')
            <x-slot:menu class="shrink-0 gap-1">
                <x-button
                    wire:click="openScheduleUpload"
                    aria-label="Upload schedule"
                    class="btn-ghost btn-sm"
                    icon="phosphor-upload-simple"
                    spinner="openScheduleUpload"
                >
                    <span class="sm:hidden">Upload</span>
                    <span class="max-sm:hidden">Upload Schedule</span>
                </x-button>
                <x-button
                    icon="phosphor-download-simple"
                    wire:click="exportScheduleCsv"
                    class="btn-ghost btn-sm btn-square"
                    spinner="exportScheduleCsv"
                    title="Download schedule as CSV" aria-label="Download schedule as CSV"
                />
            </x-slot:menu>
        @endcan

        @if($this->scheduleEntries->isNotEmpty())
            {{-- Next transmission countdown --}}
            @if($this->nextScheduleEntry)
                <div
                    class="mb-4 p-3 bg-info/10 border border-info/20 rounded-lg"
                    x-data="bulletinCountdown('{{ $this->nextScheduleEntry->scheduled_at->toIso8601String() }}')"
                >
                    <div class="flex items-center gap-2 text-info">
                        <x-icon name="phosphor-clock" class="w-4 h-4" />
                        <span class="text-sm font-medium">
                            Next: {{ $this->nextScheduleEntry->mode_label }} on {{ $this->nextScheduleEntry->frequencies }} MHz
                            (<span x-text="countdown">Loading...</span>)
                        </span>
                    </div>
                </div>
            @endif

            {{-- Schedule table --}}
            <div class="overflow-x-auto">
                <table class="table table-sm">
                    <thead>
                        <tr>
                            <th scope="col">Time (UTC)</th>
                            <th scope="col">Mode</th>
                            <th scope="col">Frequencies (MHz)</th>
                            <th scope="col">Source</th>
                            @can('manage-bulletins')
                                <th scope="col" class="text-right">Actions</th>
                            @endcan
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($this->scheduleEntries as $entry)
                            <tr class="{{ $entry->scheduled_at->isPast() ? 'text-base-content/70' : '' }} {{ $this->nextScheduleEntry && $entry->id === $this->nextScheduleEntry->id ? 'bg-info/5 font-medium' : '' }}">
                                <td>
                                    {{ $entry->scheduled_at->format('D M j, H:i') }}
                                    @if($entry->notes)
                                        <div class="text-xs text-base-content/70 mt-0.5">{{ $entry->notes }}</div>
                                    @endif
                                </td>
                                <td>{{ $entry->mode_label }}</td>
                                <td class="font-mono text-sm">{{ $entry->frequencies }}</td>
                                <td>{{ spoken($entry->source, spokenAbbreviations($entry->source)) }}</td>
                                @can('manage-bulletins')
                                    <td class="text-right">
                                        <div class="flex gap-1 justify-end">
                                            <x-button
                                                icon="phosphor-pencil-simple"
                                                class="btn-ghost btn-xs"
                                                wire:click="editScheduleEntry({{ $entry->id }})"
                                                spinner="editScheduleEntry({{ $entry->id }})"
                                                title="Edit transmission" aria-label="Edit transmission"
                                            />
                                            <x-button
                                                icon="phosphor-trash"
                                                class="btn-ghost btn-xs text-error"
                                                wire:click="deleteScheduleEntry({{ $entry->id }})"
                                                wire:confirm="Delete this scheduled transmission?"
                                                spinner="deleteScheduleEntry({{ $entry->id }})"
                                                title="Delete transmission" aria-label="Delete transmission"
                                            />
                                        </div>
                                    </td>
                                @endcan
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="text-sm text-base-content/70">No transmissions scheduled yet.</p>
        @endif

        {{-- Add/Edit form (managers only) --}}
        @can('manage-bulletins')
            <div class="mt-4 pt-4 border-t border-base-300">
                <h2 class="text-sm font-semibold mb-3">
                    {{ $editingEntryId ? 'Edit Transmission' : 'Add Transmission' }}
                </h2>
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-3">
                    <x-flatpickr
                        label="Time (UTC)"
                        wire:model="scheduleScheduledAt"
                        icon="phosphor-clock"
                        now-button
                    />
                    <x-select
                        label="Mode"
                        wire:model="scheduleMode"
                        :options="[
                            ['id' => 'cw', 'name' => 'CW'],
                            ['id' => 'digital', 'name' => 'Digital'],
                            ['id' => 'phone', 'name' => 'Phone'],
                        ]"
                        option-value="id"
                        option-label="name"
                        placeholder="Select mode"
                    />
                    <x-input
                        label="Frequencies (MHz)"
                        wire:model="scheduleFrequencies"
                        placeholder="e.g., 7.0475, 14.0475"
                    />
                    @if($this->nomenclature->bulletinSources)
                        <x-select
                            label="Source"
                            wire:model="scheduleSource"
                            :options="collect($this->nomenclature->bulletinSources)->map(fn ($source) => ['id' => $source, 'name' => $source, 'aria-label' => spokenAbbreviations($source)])->all()"
                            option-value="id"
                            option-label="name"
                        />
                    @else
                        <x-input
                            label="Source"
                            wire:model="scheduleSource"
                            placeholder="Sending callsign"
                            autocomplete="off"
                            autocapitalize="characters"
                            autocorrect="off"
                            spellcheck="false"
                            maxlength="10"
                        />
                    @endif
                </div>
                <x-input
                    label="Notes (optional)"
                    wire:model="scheduleNotes"
                    autocapitalize="sentences"
                    placeholder="e.g., Listen on USB, signal may be weak"
                    maxlength="500"
                    class="mt-3"
                />
                <div class="flex gap-2 mt-3">
                    @if($editingEntryId)
                        <x-button
                            label="Update Transmission"
                            wire:click="saveScheduleEntry"
                            class="btn-primary btn-sm"
                            icon="phosphor-check"
                            spinner="saveScheduleEntry"
                        />
                        <x-button
                            label="Cancel"
                            wire:click="cancelEditScheduleEntry"
                            class="btn-ghost btn-sm"
                            spinner="cancelEditScheduleEntry"
                        />
                    @else
                        <x-button
                            label="Add Transmission"
                            wire:click="saveScheduleEntry"
                            class="btn-primary btn-sm"
                            icon="phosphor-plus"
                            spinner="saveScheduleEntry"
                        />
                    @endif
                </div>
            </div>

        @endcan
    </x-card>

    @can('log-contacts')
        <form wire:submit="save" class="space-y-6">

            <x-card>
                <x-slot:title>Bulletin Details</x-slot:title>

                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    {{-- Frequency --}}
                    <x-input
                        label="Frequency (MHz)"
                        wire:model="frequency"
                        inputmode="decimal"
                        icon="phosphor-cell-signal-high"
                        placeholder="e.g., 14.0475"
                        maxlength="20"
                        required
                    />

                    {{-- Mode --}}
                    <x-select
                        label="Mode"
                        wire:model="mode"
                        :options="[
                            ['id' => 'cw', 'name' => 'CW'],
                            ['id' => 'digital', 'name' => 'Digital'],
                            ['id' => 'phone', 'name' => 'Phone'],
                        ]"
                        option-value="id"
                        option-label="name"
                        icon="phosphor-radio"
                        placeholder="Select mode"
                        required
                    />

                    {{-- Received At --}}
                    <x-flatpickr
                        label="Received At (UTC)"
                        wire:model="receivedAt"
                        icon="phosphor-clock"
                        required
                        now-button
                    />
                </div>
            </x-card>

            {{-- Bulletin Text --}}
            <x-card>
                <x-slot:title>Bulletin Text</x-slot:title>

                <x-textarea
                    label="Bulletin Text"
                    wire:model="bulletinText"
                    :placeholder="'Enter the ' . $this->nomenclature->bulletinName . ' text as received'"
                    rows="10"
                    required
                    class="font-mono"
                />
            </x-card>

            {{-- Actions --}}
            <div class="flex gap-3">
                <x-button
                    label="{{ $bulletinId ? 'Update Bulletin' : 'Save Bulletin' }}"
                    type="submit"
                    class="btn-primary"
                    icon="phosphor-check"
                    spinner="save"
                />

                @if($bulletinId)
                    <x-button
                        label="Delete Bulletin"
                        wire:click="deleteBulletin"
                        wire:confirm="Delete this bulletin? This cannot be undone."
                        class="btn-error"
                        icon="phosphor-trash"
                        spinner="deleteBulletin"
                    />
                @endif
            </div>

            {{-- Edit History --}}
            @if($this->editHistory->isNotEmpty())
                <x-card>
                    <x-slot:title>
                        <div class="flex items-center gap-2">
                            <x-icon name="phosphor-clock" class="w-5 h-5" />
                            Edit History
                        </div>
                    </x-slot:title>

                    <div class="space-y-4">
                        @foreach($this->editHistory as $entry)
                            <div class="border border-base-300 rounded-lg p-3">
                                <div class="flex items-center gap-2 text-sm text-base-content/70 mb-2">
                                    <span class="font-medium">{{ $entry->user?->call_sign ?? $entry->user?->first_name ?? 'System' }}</span>
                                    <span>&middot;</span>
                                    <span>{{ $entry->created_at->diffForHumans() }}</span>
                                    <span class="text-xs text-base-content/70">({{ $entry->created_at->format('M j, Y H:i') }} UTC)</span>
                                </div>

                                @if($entry->action === 'bulletin.created')
                                    <div class="text-sm text-success">Created bulletin</div>
                                @else
                                    {{-- Metadata changes --}}
                                    @foreach(['frequency', 'mode', 'received_at'] as $field)
                                        @if(isset($entry->old_values[$field]) && isset($entry->new_values[$field]) && $entry->old_values[$field] !== $entry->new_values[$field])
                                            <div class="text-sm mb-1">
                                                Changed <span class="font-medium">{{ $field }}</span>
                                                from <code class="text-error">{{ $entry->old_values[$field] }}</code>
                                                to <code class="text-success">{{ $entry->new_values[$field] }}</code>
                                            </div>
                                        @endif
                                    @endforeach

                                    {{-- Bulletin text diff --}}
                                    @if(isset($entry->old_values['bulletin_text']) && isset($entry->new_values['bulletin_text']))
                                        <details class="mt-2">
                                            <summary class="cursor-pointer text-sm font-medium text-base-content/70 hover:text-base-content">
                                                Bulletin text changed
                                            </summary>
                                            <div class="mt-2 font-mono text-xs leading-relaxed overflow-x-auto">
                                                @foreach(\App\Support\LineDiff::between($entry->old_values['bulletin_text'], $entry->new_values['bulletin_text']) as $line)
                                                    <div class="{{ match($line['type']) {
                                                        'added' => 'bg-success/10 text-success border-l-2 border-success pl-2',
                                                        'removed' => 'bg-error/10 text-error border-l-2 border-error pl-2',
                                                        default => 'pl-2 text-base-content/60',
                                                    } }}">{{ $line['type'] === 'added' ? '+ ' : ($line['type'] === 'removed' ? '- ' : '  ') }}{{ $line['text'] }}</div>
                                                @endforeach
                                            </div>
                                        </details>
                                    @endif
                                @endif
                            </div>
                        @endforeach
                    </div>
                </x-card>
            @endif

        </form>
    @endcan
    @can('manage-bulletins')
        <x-modal wire:model="showScheduleUpload" title="Upload Schedule" class="backdrop-blur" box-class="max-h-[90dvh] overflow-y-auto overscroll-contain" separator>
            <div class="space-y-3">
                <p class="text-sm text-base-content/70">
                    Import a published CSV schedule. Required headers: time_utc, mode, frequencies. Optional: source, notes. Use UTC times (YYYY-MM-DD HH:MM) and comma-separated frequencies in MHz.
                </p>
                <x-file
                    label="Schedule CSV"
                    wire:model="scheduleCsv"
                    accept=".csv,text/csv"
                    hint="CSV, up to 256 KB and 500 transmissions."
                >
                    <x-slot:append>
                        <div wire:loading wire:target="scheduleCsv" class="text-sm text-primary">
                            Uploading...
                        </div>
                    </x-slot:append>
                </x-file>
                <x-checkbox
                    label="Replace the current schedule"
                    hint="Deletes existing transmissions if the file is valid. Leave unchecked to keep them and skip matches."
                    wire:model="replaceSchedule"
                />

                @if($scheduleImportErrors)
                    <x-alert
                        class="alert-error"
                        icon="phosphor-warning-circle"
                        data-testid="schedule-import-errors"
                    >
                        <div>
                            <p class="font-medium">Nothing was imported. Fix these errors and try again:</p>
                            <ul class="list-disc ml-5 mt-1 text-sm break-words">
                                @foreach(array_slice($scheduleImportErrors, 0, 20) as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                            @if(count($scheduleImportErrors) > 20)
                                <p class="text-sm mt-1">And {{ count($scheduleImportErrors) - 20 }} more.</p>
                            @endif
                        </div>
                    </x-alert>
                @endif
            </div>

            <x-slot:actions class="flex-wrap max-sm:w-full">
                <x-button
                    label="Cancel"
                    wire:click="$set('showScheduleUpload', false)"
                />
                <x-button
                    label="Import CSV"
                    wire:click="importScheduleCsv"
                    wire:loading.attr="disabled"
                    wire:target="importScheduleCsv,scheduleCsv"
                    class="btn-primary"
                    icon="phosphor-upload-simple"
                    spinner="importScheduleCsv"
                />
            </x-slot:actions>
        </x-modal>
    @endcan
</div>

@script
<script>
    Alpine.data('bulletinCountdown', (isoTime) => ({
        countdown: 'Loading...',
        interval: null,
        init() {
            this.tick();
            this.interval = setInterval(() => this.tick(), 1000);
        },
        tick() {
            const target = new Date(isoTime);
            const now = new Date();
            const diff = target - now;

            if (diff <= 0) {
                this.countdown = 'Now';
                clearInterval(this.interval);
                return;
            }

            const days = Math.floor(diff / 86400000);
            const hours = Math.floor((diff % 86400000) / 3600000);
            const minutes = Math.floor((diff % 3600000) / 60000);
            const seconds = Math.floor((diff % 60000) / 1000);

            if (days > 0) {
                this.countdown = `${days}d ${hours}h ${minutes}m`;
            } else if (hours > 0) {
                this.countdown = `${hours}h ${minutes}m ${seconds}s`;
            } else if (minutes > 0) {
                this.countdown = `${minutes}m ${seconds}s`;
            } else {
                this.countdown = `${seconds}s`;
            }
        },
        destroy() {
            clearInterval(this.interval);
        }
    }));
</script>
@endscript
