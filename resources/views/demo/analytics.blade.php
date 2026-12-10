{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Demo Analytics</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3/dist/cdn.min.js"></script>
</head>
<body class="min-h-screen bg-base-200 p-6" x-data="{
    activeTab: 'dashboard',
    selectedSession: null,
    events: [],
    participants: [],
    loadingEvents: false,

    async loadEvents(url) {
        this.loadingEvents = true;
        try {
            const res = await fetch(url);
            const data = await res.json();
            this.selectedSession = data.session;
            this.participants = data.participants;
            this.events = data.events;
        } catch (e) {
            this.participants = [];
            this.events = [];
        }
        this.loadingEvents = false;
    },

    backToList() {
        this.selectedSession = null;
        this.participants = [];
        this.events = [];
    },

    formatTime(seconds) {
        const m = Math.floor(seconds / 60);
        const s = seconds % 60;
        return '+' + m + ':' + String(s).padStart(2, '0');
    },

    badgeClass(type) {
        if (type === 'page_view') return 'badge-primary';
        if (type === 'action') return 'badge-success';
        return 'badge-warning';
    },

    badgeLabel(type) {
        if (type === 'page_view') return 'page';
        if (type === 'action') return 'action';
        return 'time';
    }
}">

<div class="max-w-7xl mx-auto">
    {{-- Header --}}
    <div class="flex justify-between items-center mb-6">
        <h1 class="text-2xl font-bold">Demo Analytics</h1>
        <div class="flex items-center gap-2">
            @foreach($ranges as $key => $label)
                <a href="{{ $rangeLinks[$key] }}"
                   class="btn btn-sm {{ $range === $key ? 'btn-primary' : 'btn-ghost' }}">
                    {{ $label }}
                </a>
            @endforeach
        </div>
    </div>

    {{-- Tabs --}}
    <div class="tabs tabs-boxed mb-6 w-fit">
        <button class="tab" :class="activeTab === 'dashboard' && 'tab-active'" @click="activeTab = 'dashboard'">Dashboard</button>
        <button class="tab" :class="activeTab === 'timelines' && 'tab-active'" @click="activeTab = 'timelines'; backToList()">Session Timelines</button>
    </div>

    {{-- Dashboard Tab --}}
    <div x-show="activeTab === 'dashboard'" x-cloak>
        {{-- Overview Cards --}}
        <div class="grid grid-cols-2 md:grid-cols-5 gap-4 mb-8">
            <div class="stat bg-base-100 rounded-box shadow-sm p-4">
                <div class="stat-title text-xs">Total Sessions</div>
                <div class="stat-value text-2xl">{{ $overview['total_sessions'] }}</div>
            </div>
            <div class="stat bg-base-100 rounded-box shadow-sm p-4">
                <div class="stat-title text-xs">Unique Visitors</div>
                <div class="stat-value text-2xl">{{ $overview['unique_visitors'] }}</div>
            </div>
            <div class="stat bg-base-100 rounded-box shadow-sm p-4">
                <div class="stat-title text-xs">Repeat Rate</div>
                <div class="stat-value text-2xl">{{ $overview['repeat_visitor_rate'] }}%</div>
            </div>
            <div class="stat bg-base-100 rounded-box shadow-sm p-4">
                <div class="stat-title text-xs">Avg Duration</div>
                <div class="stat-value text-2xl">{{ $overview['avg_duration_minutes'] }}m</div>
            </div>
            <div class="stat bg-base-100 rounded-box shadow-sm p-4">
                <div class="stat-title text-xs">Bounce Rate</div>
                <div class="stat-value text-2xl">{{ $overview['bounce_rate'] }}%</div>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-8">
            {{-- Role Distribution Chart --}}
            <div class="bg-base-100 rounded-box shadow-sm p-6" x-data="{
                init() {
                    const data = @js($roleDistribution);
                    if (!data.labels.length) return;
                    new Chart(this.$refs.roleCanvas, {
                        type: 'doughnut',
                        data: {
                            labels: data.labels,
                            datasets: [{
                                data: data.data,
                                backgroundColor: ['#3b82f6', '#10b981', '#f59e0b', '#ef4444'],
                            }]
                        },
                        options: { responsive: true, plugins: { legend: { position: 'bottom' } } }
                    });
                }
            }">
                <h3 class="font-semibold mb-4">Role Distribution</h3>
                <canvas x-ref="roleCanvas" height="200"></canvas>
                @if(empty($roleDistribution['labels']))
                    <p class="text-base-content/70 text-center py-8">No data yet</p>
                @endif
            </div>

            {{-- Event Type Distribution Chart --}}
            <div class="bg-base-100 rounded-box shadow-sm p-6" x-data="{
                init() {
                    const data = @js($eventTypeDistribution);
                    if (!data.labels.length) return;
                    new Chart(this.$refs.eventTypeCanvas, {
                        type: 'doughnut',
                        data: {
                            labels: data.labels,
                            datasets: [{
                                data: data.data,
                                backgroundColor: ['#f59e0b', '#3b82f6', '#10b981', '#ef4444'],
                            }]
                        },
                        options: { responsive: true, plugins: { legend: { position: 'bottom' } } }
                    });
                }
            }">
                <h3 class="font-semibold mb-4">Event Type</h3>
                <canvas x-ref="eventTypeCanvas" height="200"></canvas>
                @if(empty($eventTypeDistribution['labels']))
                    <p class="text-base-content/70 text-center py-8">No data yet</p>
                @endif
            </div>

            {{-- Session Funnel --}}
            <div class="bg-base-100 rounded-box shadow-sm p-6">
                <h3 class="font-semibold mb-4">Session Funnel</h3>
                @forelse($sessionFunnel as $step)
                    <div class="mb-3">
                        <div class="flex justify-between text-sm mb-1">
                            <span>{{ $step['label'] }}</span>
                            <span class="text-base-content/60">{{ $step['count'] }} ({{ $step['pct'] }}%)</span>
                        </div>
                        <div class="w-full bg-base-200 rounded-full h-3">
                            <div class="bg-primary rounded-full h-3 transition-all duration-300"
                                 style="width: {{ $step['pct'] }}%"></div>
                        </div>
                    </div>
                @empty
                    <p class="text-base-content/70 text-center py-8">No data yet</p>
                @endforelse
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-8">
            {{-- Page Popularity --}}
            <div class="bg-base-100 rounded-box shadow-sm p-6">
                <h3 class="font-semibold mb-4">Page Popularity</h3>
                <div class="overflow-x-auto">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th scope="col">Page</th>
                                <th scope="col" class="text-right">Views</th>
                                <th scope="col" class="text-right">Sessions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($pagePopularity as $page)
                                <tr>
                                    <td class="text-sm">{{ $page->friendly_name }}</td>
                                    <td class="text-right">{{ $page->views }}</td>
                                    <td class="text-right">{{ $page->unique_sessions }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-center text-base-content/70">No data yet</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Feature Engagement --}}
            <div class="bg-base-100 rounded-box shadow-sm p-6">
                <h3 class="font-semibold mb-4">Feature Engagement</h3>
                <div class="overflow-x-auto">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th scope="col">Action</th>
                                <th scope="col" class="text-right">Count</th>
                                <th scope="col" class="text-right">Sessions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($featureEngagement as $feature)
                                <tr>
                                    <td class="font-mono text-xs">{{ $feature->name }}</td>
                                    <td class="text-right">{{ $feature->count }}</td>
                                    <td class="text-right">{{ $feature->unique_sessions }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-center text-base-content/70">No data yet</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-8">
            {{-- Time on Page --}}
            <div class="bg-base-100 rounded-box shadow-sm p-6">
                <h3 class="font-semibold mb-4">Time on Page (Top 10)</h3>
                <div class="overflow-x-auto">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th scope="col">Page</th>
                                <th scope="col" class="text-right">Avg Time</th>
                                <th scope="col" class="text-right">Views</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($timeOnPage as $page)
                                <tr>
                                    <td class="text-sm">{{ $page->friendly_name }}</td>
                                    <td class="text-right">{{ round($page->avg_seconds) }}s</td>
                                    <td class="text-right">{{ $page->views }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-center text-base-content/70">No data yet</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Repeat Visitors --}}
            <div class="bg-base-100 rounded-box shadow-sm p-6">
                <h3 class="font-semibold mb-4">Repeat Visitors</h3>
                <div class="overflow-x-auto">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th scope="col">Visitor</th>
                                <th scope="col">Sessions</th>
                                <th scope="col">Roles Tried</th>
                                <th scope="col">Events Tried</th>
                                <th scope="col">Device</th>
                                <th scope="col">First Visit</th>
                                <th scope="col">Last Visit</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($repeatVisitors as $visitor)
                                <tr>
                                    <td class="font-mono text-xs text-base-content/60">{{ $visitor['visitor_id'] }}</td>
                                    <td>{{ $visitor['sessions_count'] }}</td>
                                    <td class="text-xs">{{ implode(', ', $visitor['roles_tried']) }}</td>
                                    <td class="text-xs">{{ implode(', ', $visitor['event_types_tried']) }}</td>
                                    <td>{{ $visitor['device_type'] }}</td>
                                    <td class="text-xs">{{ \Carbon\Carbon::parse($visitor['first_visit'])->format('M j, g:ia') }}</td>
                                    <td class="text-xs">{{ \Carbon\Carbon::parse($visitor['last_visit'])->format('M j, g:ia') }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="text-center text-base-content/70">No repeat visitors yet</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        {{-- Recent Sessions --}}
        <div class="bg-base-100 rounded-box shadow-sm p-6">
            <h3 class="font-semibold mb-4">Recent Sessions</h3>
            <div class="overflow-x-auto">
                <table class="table table-sm">
                    <thead>
                        <tr>
                            <th scope="col">Role</th>
                            <th scope="col">Event</th>
                            <th scope="col">Visitor</th>
                            <th scope="col" class="text-right">Pages</th>
                            <th scope="col" class="text-right">Actions</th>
                            <th scope="col">Duration</th>
                            <th scope="col">Device</th>
                            <th scope="col">Referrer</th>
                            <th scope="col">Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($recentSessions as $session)
                            <tr>
                                <td>
                                    <span class="badge badge-sm badge-outline">
                                        {{ str_replace('_', ' ', $session->role) }}
                                    </span>
                                </td>
                                <td class="text-xs">{{ $session->event_type }}</td>
                                <td class="font-mono text-xs text-base-content/60">{{ substr($session->visitor_hash, 0, 8) }}</td>
                                <td class="text-right">{{ $session->pageViewCount() }}</td>
                                <td class="text-right">{{ $session->total_actions }}</td>
                                <td>{{ $session->lastActiveAt()->diffForHumans($session->provisioned_at, true) }}</td>
                                <td>{{ $session->device_type }}</td>
                                <td class="text-xs max-w-[150px] truncate">{{ $session->referrer ?? '—' }}</td>
                                <td class="text-xs">{{ $session->provisioned_at->format('M j, g:ia') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="9" class="text-center text-base-content/70">No sessions yet</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        {{-- Participants --}}
        <div class="bg-base-100 rounded-box shadow-sm p-6 mt-6">
            <h3 class="font-semibold mb-1">Participants ({{ $participants->count() }})</h3>
            <p class="text-xs text-base-content/60 mb-4">Names and call signs as visitors entered them. A dash means they left it blank.</p>
            <div class="overflow-x-auto max-h-[600px] overflow-y-auto">
                <table class="table table-sm">
                    <thead>
                        <tr>
                            <th scope="col">Name</th>
                            <th scope="col">Call sign</th>
                            <th scope="col">Role</th>
                            <th scope="col">Joined</th>
                            <th scope="col">Visitor</th>
                            <th scope="col">Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($participants as $participant)
                            <tr>
                                <td>{{ $participant->displayName() ?? '—' }}</td>
                                <td class="font-mono">{{ $participant->call_sign ?? '—' }}</td>
                                <td>
                                    <span class="badge badge-sm badge-outline">
                                        {{ str_replace('_', ' ', $participant->role) }}
                                    </span>
                                </td>
                                <td>{{ $participant->via_invite ? 'Invited' : 'Started sandbox' }}</td>
                                <td class="font-mono text-xs text-base-content/60">{{ $participant->demoSession->visitor_id }}</td>
                                <td class="text-xs">{{ $participant->created_at->format('M j, g:ia') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-base-content/70">No participants yet</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- Session Timelines Tab --}}
    <div x-show="activeTab === 'timelines'" x-cloak>
        {{-- Session List --}}
        <div x-show="!selectedSession">
            <div class="bg-base-100 rounded-box shadow-sm p-6">
                <h3 class="font-semibold mb-4">All Sessions ({{ $ranges[$range] }})</h3>
                <div class="overflow-x-auto max-h-[600px] overflow-y-auto">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th scope="col">Role</th>
                                <th scope="col">Event</th>
                                <th scope="col">Visitor</th>
                                <th scope="col" class="text-right">Pages</th>
                                <th scope="col" class="text-right">Actions</th>
                                <th scope="col">Duration</th>
                                <th scope="col">Device</th>
                                <th scope="col">Date</th>
                                <th scope="col"><span class="sr-only">Open</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($allSessions as $session)
                                <tr class="hover:bg-base-200 cursor-pointer" @click="loadEvents('{{ $session->events_url }}')">
                                    <td>
                                        <span class="badge badge-sm badge-outline">
                                            {{ str_replace('_', ' ', $session->role) }}
                                        </span>
                                    </td>
                                    <td class="text-xs">{{ $session->event_type }}</td>
                                    <td class="font-mono text-xs text-base-content/60">{{ substr($session->visitor_hash, 0, 8) }}</td>
                                    <td class="text-right">{{ $session->pageViewCount() }}</td>
                                    <td class="text-right">{{ $session->total_actions }}</td>
                                    <td>{{ $session->lastActiveAt()->diffForHumans($session->provisioned_at, true) }}</td>
                                    <td>{{ $session->device_type }}</td>
                                    <td class="text-xs">{{ $session->provisioned_at->format('M j, g:ia') }}</td>
                                    <td class="text-right text-xs text-primary">View &rarr;</td>
                                </tr>
                            @empty
                                <tr><td colspan="9" class="text-center text-base-content/70">No sessions yet</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        {{-- Event Timeline --}}
        <div x-show="selectedSession">
            <div class="mb-4">
                <button class="btn btn-sm btn-ghost" @click="backToList()">&larr; Back to sessions</button>
            </div>

            {{-- Session Header --}}
            <div class="bg-base-100 rounded-box shadow-sm p-4 mb-4">
                <div class="flex flex-wrap gap-4 text-sm">
                    <div><span class="text-base-content/60">Visitor:</span> <span class="font-mono text-xs" x-text="selectedSession.visitor_id"></span></div>
                    <div><span class="text-base-content/60">Role:</span> <span class="badge badge-sm badge-outline" x-text="selectedSession.role"></span></div>
                    <div><span class="text-base-content/60">Event:</span> <span x-text="selectedSession.event_type"></span></div>
                    <div><span class="text-base-content/60">Device:</span> <span x-text="selectedSession.device_type"></span></div>
                    <div><span class="text-base-content/60">Pages:</span> <span x-text="selectedSession.total_page_views"></span></div>
                    <div><span class="text-base-content/60">Actions:</span> <span x-text="selectedSession.total_actions"></span></div>
                </div>
                <div class="flex flex-wrap gap-2 mt-3 text-sm" x-show="participants.length">
                    <span class="text-base-content/60">Participants:</span>
                    <template x-for="(participant, index) in participants" :key="index">
                        <span class="badge badge-sm badge-ghost gap-1">
                            <span x-text="participant.name || 'Unnamed'"></span>
                            <span class="font-mono" x-show="participant.call_sign" x-text="participant.call_sign"></span>
                            <span class="text-base-content/70" x-text="participant.via_invite ? '(invited)' : '(started)'"></span>
                        </span>
                    </template>
                </div>
            </div>

            {{-- Loading --}}
            <div x-show="loadingEvents" class="text-center py-8">
                <span class="loading loading-spinner loading-md"></span>
            </div>

            {{-- Events List --}}
            <div x-show="!loadingEvents" class="bg-base-100 rounded-box shadow-sm p-6">
                <h3 class="font-semibold mb-4">Event Timeline</h3>
                <template x-if="events.length === 0 && !loadingEvents">
                    <p class="text-base-content/70 text-center py-8">No events recorded</p>
                </template>
                <div class="space-y-2">
                    <template x-for="(event, index) in events" :key="index">
                        <div class="flex items-start gap-3 py-2 border-b border-base-200 last:border-0">
                            <span class="font-mono text-xs text-base-content/70 w-14 shrink-0 pt-0.5" x-text="formatTime(event.seconds_from_start)"></span>
                            <span class="badge badge-xs shrink-0 mt-1" :class="badgeClass(event.type)" x-text="badgeLabel(event.type)"></span>
                            <div class="min-w-0">
                                <span class="text-sm" x-text="event.friendly_name || event.name"></span>
                                <template x-if="event.metadata">
                                    <div class="text-xs text-base-content/70 mt-0.5">
                                        <template x-for="(val, key) in event.metadata" :key="key">
                                            <span class="inline-block mr-3"><span class="text-base-content/70" x-text="key + ':'"></span> <span x-text="val"></span></span>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    </div>
</div>

</body>
</html>
