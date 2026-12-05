{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<x-modal wire:model="showSiteDeleteModal" title="Delete {{ $this->siteDeleteSummary['callsign'] ?? 'this event' }}?" box-class="max-h-[90dvh] overflow-y-auto overscroll-contain">
    @if($summary = $this->siteDeleteSummary)
        <div class="space-y-4" data-testid="site-delete-choices">
            <p>
                {{ implode(', ', $summary['others']) }} {{ count($summary['others']) === 1 ? 'runs' : 'run' }} at the same site as {{ $summary['callsign'] ?? $summary['name'] }}.
            </p>

            <div class="rounded-box border border-base-300 p-3 sm:p-4 space-y-2">
                <p class="font-semibold">Delete {{ $summary['callsign'] ?? $summary['name'] }} only</p>
                <p class="text-sm text-base-content/70">
                    {{ $summary['others'][0] }} takes over the site's volunteer schedule, guestbook, and bulletin schedule. {{ count($summary['others']) === 1 ? 'Its' : 'The other callsigns\'' }} logs stay intact. The main event is archived if it has contacts.
                </p>
                <x-button
                    label="Delete Main Event"
                    icon="phosphor-trash"
                    class="btn-outline btn-error"
                    wire:click="deleteMainEventOnly"
                    spinner="deleteMainEventOnly"
                />
            </div>

            <div class="rounded-box border border-error/40 p-3 sm:p-4 space-y-2">
                <p class="font-semibold">Delete every callsign at this site</p>
                <p class="text-sm text-base-content/70">
                    Removes {{ $summary['callsign'] ?? $summary['name'] }} and {{ implode(', ', $summary['others']) }}.
                    @if($summary['contacts'])
                        Callsigns with contacts go to the archive with their logs.
                    @endif
                </p>
                <x-checkbox
                    label="I confirm removal of every callsign at this site"
                    wire:model="acknowledgeSiteWipe"
                />
                <x-button
                    label="Delete All"
                    icon="phosphor-trash"
                    class="btn-error"
                    wire:click="deleteWholeSite"
                    spinner="deleteWholeSite"
                />
            </div>
        </div>
    @endif

    <x-slot:actions class="flex-wrap max-sm:w-full">
        <x-button label="Cancel" wire:click="closeSiteDeleteChoices" />
    </x-slot:actions>
</x-modal>
