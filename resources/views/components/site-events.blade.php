{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{--
Subtitle for a page every event at a site shares (the shift schedule, the
bulletin schedule, weather). Linked events list each callsign and event name,
primary first, so it is clear the page covers all of them. An unlinked event
shows its name, or nothing with linked-only.
--}}
@props(['event' => null, 'linkedOnly' => false])

@if($event)
    @php $siteEvents = $event->siblingEvents(); @endphp

    @if($siteEvents->count() > 1)
        <ul {{ $attributes->class('flex flex-wrap gap-x-4 gap-y-1 text-base-content/60') }} aria-label="Events at this site" data-site-events>
            @foreach($siteEvents as $siteEvent)
                <li class="break-words">
                    @if($siteEvent->eventConfiguration?->callsign)
                        <span class="font-medium">{{ $siteEvent->eventConfiguration->callsign }}</span> ·
                    @endif
                    {{ $siteEvent->name }}
                </li>
            @endforeach
        </ul>
    @elseif(! $linkedOnly)
        <p {{ $attributes->class('text-base-content/60') }}>{{ $event->name }}</p>
    @endif
@endif
