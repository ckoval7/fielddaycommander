{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
@php
    $uploading = $upload !== null && ! $upload->isFinished();
    $polling = $uploading || ($connection?->live_sync_enabled ?? false);
@endphp
<div class="space-y-6" @if ($polling) wire:poll.{{ $uploading ? '3s' : '15s' }}.visible="refreshStatus" @endif>
    <x-slot:title>World Radio League</x-slot:title>

    <x-header use-h1 title="World Radio League" subtitle="Upload this event's log to World Radio League or keep a logbook in sync as you operate." separator progress-indicator />

    @if ($config === null)
        <x-alert icon="phosphor-warning" class="alert-warning">
            Choose or create an event before you connect to World Radio League.
        </x-alert>
    @elseif ($connection === null || $changingKey)
        <x-card title="{{ $changingKey ? 'Change your API key' : 'Connect to World Radio League' }}">
            <ol class="list-decimal ps-5 space-y-1 text-base-content/80">
                <li>Sign in to the World Radio League account you want to use for this event, such as your club's account.</li>
                <li>Create a key under Integrations &gt; Developer API.</li>
                <li>Paste the key below. Field Day Commander checks it with World Radio League and stores it encrypted on this server. After that, only the last four characters appear here.</li>
            </ol>
            <form wire:submit="connect" class="mt-4 space-y-4">
                <x-input
                    label="API key"
                    type="password"
                    wire:model="apiKey"
                    placeholder="wrl_live_..."
                    autocomplete="off"
                    autocapitalize="off"
                    autocorrect="off"
                    spellcheck="false"
                    data-test="wrl-api-key"
                />
                <div class="flex flex-wrap gap-2">
                    <x-button type="submit" label="Connect" class="btn-primary max-sm:w-full" spinner="connect" icon="phosphor-plug" />
                    @if ($changingKey)
                        <x-button label="Cancel" class="max-sm:w-full" wire:click="$set('changingKey', false)" />
                    @endif
                </div>
            </form>
        </x-card>
    @else
        @if ($connection->last_error_code !== null)
            <x-alert icon="phosphor-warning" class="{{ $connection->last_error_code === \App\Services\WorldRadioLeague\WorldRadioLeagueException::NETWORK ? 'alert-info' : 'alert-warning' }}" data-test="wrl-last-error">
                {{ \App\Services\WorldRadioLeague\WorldRadioLeagueException::describe($connection->last_error_code, $connection->last_error_message) }}
            </x-alert>
        @endif

        <x-card title="World Radio League account">
            <dl class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <dt class="text-sm text-base-content/70">API key</dt>
                    <dd class="font-mono">…{{ $connection->keyHint() }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-base-content/70">Membership</dt>
                    <dd>
                        {{ ucfirst((string) data_get($connection->account, 'membershipTier', 'Unknown')) }}
                        @if (data_get($connection->account, 'environment') === 'test')
                            <span class="badge badge-warning ms-1">Test key</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-sm text-base-content/70">Bulk upload</dt>
                    <dd>{{ $connection->canBulkImport() ? 'Available' : 'Not included' }}</dd>
                </div>
            </dl>
            <x-slot:actions class="flex-wrap">
                <x-button label="Change key" class="max-sm:w-full" wire:click="$set('changingKey', true)" />
                <x-button
                    label="Disconnect"
                    icon="phosphor-plugs"
                    class="btn-ghost text-error max-sm:w-full"
                    wire:click="disconnect"
                    wire:confirm="Disconnect this event from World Radio League? This deletes the API key from this server. Contacts already in World Radio League stay there."
                />
            </x-slot:actions>
        </x-card>

        <x-card title="Logbook" subtitle="World Radio League can't move contacts between logbooks. If you switch, live sync sends the whole log to the new logbook. The old logbook stays as it is.">
            @if ($connection->logbook_id !== null)
                <p class="mb-4">
                    You selected <strong class="break-words" data-test="wrl-logbook-name">{{ $connection->logbook_name }}</strong>.
                </p>
            @endif

            @if ($logbookOptions === [])
                <x-button label="{{ $connection->logbook_id ? 'Change logbook' : 'Choose a logbook' }}" icon="phosphor-book-open" class="max-sm:w-full" wire:click="loadLogbooks" spinner="loadLogbooks" />
                @error('logbookId') <p class="mt-2 text-sm text-error">{{ $message }}</p> @enderror
            @else
                <form wire:submit="chooseLogbook" class="space-y-4">
                    <x-select
                        label="Existing logbook"
                        wire:model="logbookId"
                        :options="collect($logbookOptions)->map(fn ($name, $id) => ['id' => $id, 'name' => $name])->values()->all()"
                        placeholder="Choose a logbook"
                    />
                    <x-button type="submit" label="Use this logbook" class="max-sm:w-full" spinner="chooseLogbook" />
                </form>
            @endif

            @if ($suggestedLogbookName !== null)
                <div class="mt-6 border-t border-base-300 pt-4">
                    <p class="mb-2 text-base-content/80">You can also create <strong class="break-words">{{ $suggestedLogbookName }}</strong> with the event call sign as the default.</p>
                    <x-button label="Create logbook" icon="phosphor-plus" class="max-sm:w-full" wire:click="createLogbook" spinner="createLogbook" />
                </div>
            @endif
            <p class="mt-2 text-sm text-base-content/70">
                To check for duplicates only within this event's log, create a contest logbook in World Radio League first, then select it here with <strong>Change logbook</strong> or <strong>Choose a logbook</strong>.
                <strong>Create logbook</strong> can only make an ordinary logbook, so World Radio League checks all your other logbooks and may reject a station you worked earlier as a duplicate.
            </p>
        </x-card>

        @if ($connection->logbook_id !== null)
            <x-card title="Upload the whole log" subtitle="Send the log without dupes as an ADIF file. World Radio League skips contacts it already has, so you can upload again. Your membership must include bulk import.">
                @if ($upload !== null)
                    <div class="mb-4 space-y-1" data-test="wrl-upload-status">
                        @if ($uploading)
                            <p class="flex items-center gap-2"><span class="loading loading-spinner loading-sm shrink-0"></span> <span data-test="wrl-upload-stage">{{ $upload->stageDescription() }} ({{ number_format($upload->contact_count) }} {{ Str::plural('QSO', $upload->contact_count) }}). You can leave this page.</span></p>
                        @elseif ($upload->succeeded())
                            <p class="flex items-center gap-2 text-success"><x-icon name="phosphor-check-circle" class="w-5 h-5" /> Upload finished {{ $upload->finished_at?->diffForHumans() }}.</p>
                        @else
                            <p class="flex items-center gap-2 text-error"><x-icon name="phosphor-x-circle" class="w-5 h-5" /> Upload failed. {{ \App\Services\WorldRadioLeague\WorldRadioLeagueException::describe($upload->error_code, $upload->error_message) }}</p>
                        @endif

                        @if ($upload->counts && ! $uploading)
                            <p class="text-sm text-base-content/70">
                                {{ number_format((int) data_get($upload->counts, 'imported', 0)) }} added,
                                {{ number_format((int) data_get($upload->counts, 'duplicates', 0)) }} already there,
                                {{ number_format((int) data_get($upload->counts, 'failed', 0)) }} refused.
                            </p>
                        @endif
                        @if ($upload->skipped_count > 0)
                            <p class="text-sm text-base-content/70">Skipped {{ number_format($upload->skipped_count) }} {{ Str::plural('contact', $upload->skipped_count) }} with an unknown or unsupported band. World Radio League accepts bands from 2200m through 23cm.</p>
                        @endif
                    </div>
                @endif

                @error('upload') <p class="mb-2 text-sm text-error">{{ $message }}</p> @enderror
                <x-button
                    label="Upload log"
                    icon="phosphor-upload-simple"
                    class="btn-primary max-sm:w-full"
                    wire:click="uploadLog"
                    spinner="uploadLog"
                    :disabled="$uploading || ! $connection->canBulkImport()"
                />
            </x-card>

            <x-card title="Live sync" subtitle="About once a minute, Field Day Commander sends new contacts and edits. It also removes contacts you delete or that turn out to be dupes. If the internet goes down, keep logging. Changes go out when you're back online.">
                <x-toggle
                    label="Keep this logbook in sync"
                    :checked="$connection->live_sync_enabled"
                    wire:click="toggleLiveSync"
                    data-test="wrl-live-sync"
                />
                @error('liveSync') <p class="mt-2 text-sm text-error">{{ $message }}</p> @enderror

                @if ($counts !== null)
                    <dl class="mt-4 grid grid-cols-2 sm:grid-cols-4 gap-4" data-test="wrl-sync-counts">
                        <div>
                            <dt class="text-sm text-base-content/70">Sent</dt>
                            <dd class="text-xl font-semibold">{{ number_format($counts['sent']) }}</dd>
                        </div>
                        <div>
                            <dt class="text-sm text-base-content/70">Waiting</dt>
                            <dd class="text-xl font-semibold">{{ number_format($counts['waiting']) }}</dd>
                        </div>
                        <div>
                            <dt class="text-sm text-base-content/70">Band not in WRL</dt>
                            <dd class="text-xl font-semibold">{{ number_format($counts['skipped']) }}</dd>
                        </div>
                        <div>
                            <dt class="text-sm text-base-content/70">Refused</dt>
                            <dd class="text-xl font-semibold">{{ number_format($counts['refused']) }}</dd>
                        </div>
                    </dl>
                    @if ($connection->last_synced_at !== null)
                        <p class="mt-2 text-sm text-base-content/70">Last sync {{ $connection->last_synced_at->diffForHumans() }}.</p>
                    @endif
                @endif
            </x-card>
        @endif
    @endif
</div>
