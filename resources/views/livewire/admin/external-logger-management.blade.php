{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div>
    <h1 class="text-2xl font-bold mb-6">External Loggers</h1>

    <x-slot:title>External Loggers</x-slot:title>

    <div class="py-6" wire:poll.5s="pollStatus">
        <div class="max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="flex flex-wrap items-center justify-end gap-2">
                @can('edit-events')
                    <a href="{{ route('admin.world-radio-league') }}" class="inline-flex items-center gap-1.5 px-4 py-2 bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-600 text-gray-900 dark:text-gray-100 text-sm font-medium rounded-lg hover:bg-gray-50 dark:hover:bg-gray-700 transition-colors pointer-coarse:min-h-11">
                        <x-icon name="phosphor-globe-hemisphere-west" class="w-4 h-4" />
                        World Radio League
                    </a>
                @endcan
                <a href="{{ route('admin.import-adif') }}" class="inline-flex items-center gap-1.5 px-4 py-2 bg-blue-600 text-white text-sm font-medium rounded-lg hover:bg-blue-700 transition-colors pointer-coarse:min-h-11">
                    <x-icon name="phosphor-upload-simple" class="w-4 h-4" />
                    Import ADIF
                </a>
            </div>
            @if ($isDemoMode)
                <div class="bg-amber-50 dark:bg-amber-900/20 border border-amber-300 dark:border-amber-700 rounded-lg p-4">
                    <p class="text-amber-800 dark:text-amber-200"><strong>Demo Mode:</strong> UDP listeners and the N3FJP server are disabled in demo mode. Controls below are read-only.</p>
                </div>
            @endif
            <x-demo-relay-download link-relays />

            @if (! $hasActiveEvent)
                <div class="bg-yellow-50 dark:bg-yellow-900/20 border border-yellow-200 dark:border-yellow-700 rounded-lg p-4">
                    <p class="text-yellow-800 dark:text-yellow-200">No active event configuration. External loggers require an active event.</p>
                </div>
            @else
                @if ($listenersOff && ! $isDemoMode)
                    <div class="bg-amber-50 dark:bg-amber-900/20 border border-amber-300 dark:border-amber-700 rounded-lg p-4">
                        <p class="text-amber-800 dark:text-amber-200"><strong>Listeners are off on this server.</strong> Connect your logging programs through @can('enroll-relays')<a href="{{ route('relays.index') }}" class="underline font-medium">Field Day Commander Relay</a>.@else Field Day Commander Relay.@endcan You can still import ADIF files.</p>
                    </div>
                @elseif (! $listenersOff)
                    <div class="bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-700 rounded-lg p-4">
                        <p class="text-red-800 dark:text-red-200"><strong>Security Notice:</strong> Keep UDP logging and the N3FJP TCP server on your private, firewalled club LAN. UDP logging is unauthenticated. N3FJP doesn't have a password, so anyone who can reach its port can add, edit, and delete contacts. Never forward these ports from the internet.</p>
                    </div>
                @endif
                {{-- N1MM Logger+ Section --}}
                <div class="bg-white dark:bg-gray-800 shadow sm:rounded-lg p-3 sm:p-6">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">N1MM Logger+</h2>
                            <p class="text-sm text-gray-500 dark:text-gray-400">Receive contact and radio data as XML over UDP</p>
                        </div>
                        <button
                            role="switch" aria-checked="{{ $n1mmEnabled ? 'true' : 'false' }}"
                            wire:click="toggleListener('n1mm')"
                            @disabled($listenersOff)
                            class="relative inline-flex h-6 w-11 flex-shrink-0 rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 {{ $listenersOff ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer' }} {{ $n1mmEnabled ? 'bg-blue-600' : 'bg-gray-200 dark:bg-gray-600' }} pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                        >
                            <span class="sr-only">Toggle N1MM Logger+ listener</span>
                            <span class="pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out {{ $n1mmEnabled ? 'translate-x-5' : 'translate-x-0' }}"></span>
                        </button>
                    </div>

                    {{-- Process Status Indicator --}}
                    <div class="flex items-center gap-2 mb-4">
                        @if ($processStatus === 'running')
                            <span class="relative flex h-2.5 w-2.5">
                                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-green-400 opacity-75"></span>
                                <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-green-500"></span>
                            </span>
                            <span class="text-sm text-gray-700 dark:text-gray-300">
                                Listening on port {{ $heartbeat['port'] ?? $n1mmPort }}
                                &middot; {{ $heartbeat['packets_received'] ?? 0 }} {{ str('packet')->plural($heartbeat['packets_received'] ?? 0) }}
                                &middot; {{ $heartbeat['errors'] ?? 0 }} {{ str('error')->plural($heartbeat['errors'] ?? 0) }}
                                @if (! empty($heartbeat['last_packet_at']))
                                    &middot; last packet {{ \Carbon\Carbon::parse($heartbeat['last_packet_at'])->diffForHumans() }}
                                @endif
                            </span>
                        @elseif ($processStatus === 'starting')
                            <span class="relative flex h-2.5 w-2.5">
                                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-yellow-400 opacity-75"></span>
                                <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-yellow-500"></span>
                            </span>
                            <span class="text-sm text-yellow-600 dark:text-yellow-400">Starting listener...</span>
                        @elseif ($processStatus === 'crashed')
                            <span class="inline-flex rounded-full h-2.5 w-2.5 bg-red-500"></span>
                            <span class="text-sm text-red-600 dark:text-red-400">
                                Listener stopped unexpectedly &middot; Restart pending
                            </span>
                            <button
                                wire:click="restartListener('n1mm')"
                                class="ml-2 text-sm text-blue-600 dark:text-blue-400 hover:underline pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                            >
                                Restart Listener
                            </button>
                        @else
                            <span class="inline-flex rounded-full h-2.5 w-2.5 bg-gray-400"></span>
                            <span class="text-sm text-gray-500 dark:text-gray-400">Stopped</span>
                        @endif
                    </div>

                    {{-- Uptime --}}
                    @if ($processStatus === 'running' && ! empty($heartbeat['started_at']))
                        <div class="text-xs text-gray-400 dark:text-gray-500 mb-4">
                            Uptime: {{ \Carbon\Carbon::parse($heartbeat['started_at'])->diffForHumans(null, true) }}
                        </div>
                    @endif

                    {{-- Last Log Received --}}
                    @if ($processStatus === 'running' || $lastLog !== null)
                        <div x-data="{ open: false }" class="mb-4">
                            <button
                                type="button"
                                @click="open = !open"
                                class="flex items-center gap-1.5 text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 transition-colors pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                            >
                                <x-icon name="phosphor-caret-right" class="w-4 h-4 transition-transform duration-150" x-bind:class="open ? 'rotate-90' : ''" />
                                <span>Last Contact Received</span>
                                @if ($lastLog !== null)
                                    @if ($lastLog['accepted'])
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-300">Accepted</span>
                                    @else
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-yellow-100 text-yellow-800 dark:bg-yellow-900/30 dark:text-yellow-300">{{ $lastLog['rejection_reason'] }}</span>
                                    @endif
                                @endif
                            </button>
                            <div x-show="open" x-transition class="mt-2 ml-5 text-sm text-gray-600 dark:text-gray-400 space-y-1">
                                @if ($lastLog !== null)
                                    <div><span class="font-medium text-gray-700 dark:text-gray-300">Callsign:</span> {{ $lastLog['callsign'] }}</div>
                                    @if ($lastLog['band'])
                                        <div><span class="font-medium text-gray-700 dark:text-gray-300">Band:</span> {{ $lastLog['band'] }}</div>
                                    @endif
                                    @if ($lastLog['mode'])
                                        <div><span class="font-medium text-gray-700 dark:text-gray-300">Mode:</span> {{ $lastLog['mode'] }}</div>
                                    @endif
                                    @if ($lastLog['section'])
                                        <div><span class="font-medium text-gray-700 dark:text-gray-300">Section:</span> {{ $lastLog['section'] }}</div>
                                    @endif
                                    <div><span class="font-medium text-gray-700 dark:text-gray-300">QSO Time:</span> {{ \Carbon\Carbon::parse($lastLog['qso_time'])->format('Y-m-d H:i') }} UTC</div>
                                    <div><span class="font-medium text-gray-700 dark:text-gray-300">Received:</span> {{ \Carbon\Carbon::parse($lastLog['received_at'])->diffForHumans() }}</div>
                                @else
                                    <p class="text-gray-400 dark:text-gray-500">No contacts received yet.</p>
                                @endif
                            </div>
                        </div>
                    @endif

                    <div class="border-t border-gray-200 dark:border-gray-700 pt-4">
                        <label for="n1mmPort" class="block text-sm font-medium text-gray-700 dark:text-gray-300">UDP Port</label>
                        <div class="mt-1 flex items-center gap-2">
                            <input
                                type="number"
                                id="n1mmPort"
                                wire:model="n1mmPort"
                                wire:change="updateListenerPort('n1mm')"
                                min="1024"
                                max="65535"
                                inputmode="numeric"
                                class="input w-32"
                                {{ ($n1mmEnabled || $listenersOff) ? 'disabled' : '' }}
                            >
                            <span class="text-sm text-gray-500 dark:text-gray-400">Default: 12060</span>
                        </div>
                        @error('n1mmPort')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                        @if ($n1mmEnabled)
                            <p class="mt-1 text-sm text-yellow-600 dark:text-yellow-400">Disable the listener to change the port.</p>
                        @endif
                    </div>

                    <div class="border-t border-gray-200 dark:border-gray-700 pt-4 mt-4">
                        <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Setup Instructions</h3>
                        <ol class="text-sm text-gray-500 dark:text-gray-400 list-decimal list-inside space-y-1">
                            <li>In N1MM+, go to Config &gt; Configure Ports &gt; Broadcast Data</li>
                            <li>Check "Contacts" and "Radio" checkboxes</li>
                            <li>Ensure your firewall allows inbound UDP on port {{ $n1mmPort }} (e.g., <code class="text-xs text-gray-800 dark:text-gray-100 bg-gray-100 dark:bg-gray-700 px-1 py-0.5 rounded">sudo ufw allow {{ $n1mmPort }}/udp</code>)</li>
                            <li>Set the destination IP to this server's address with port {{ $n1mmPort }}</li>
                            <li>On Stations, set Hostname (NetBIOS Name) to the logging PC's computer name. N1MM Logger+ sends it as StationName. If no station name or hostname matches, a station is created</li>
                        </ol>
                    </div>
                </div>

                {{-- WSJTX / JTDX Section --}}
                <div class="bg-white dark:bg-gray-800 shadow sm:rounded-lg p-3 sm:p-6">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">WSJT-X / JTDX / JS8Call</h2>
                            <p class="text-sm text-gray-500 dark:text-gray-400">Receives Logged ADIF over UDP, including from Subspace Edition</p>
                        </div>
                        <button
                            role="switch" aria-checked="{{ $wsjtxEnabled ? 'true' : 'false' }}"
                            wire:click="toggleListener('wsjtx')"
                            @disabled($listenersOff)
                            class="relative inline-flex h-6 w-11 flex-shrink-0 rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 {{ $listenersOff ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer' }} {{ $wsjtxEnabled ? 'bg-blue-600' : 'bg-gray-200 dark:bg-gray-600' }} pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                        >
                            <span class="sr-only">Toggle the UDP listener for WSJT-X, JTDX, JS8Call, and Subspace Edition</span>
                            <span class="pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out {{ $wsjtxEnabled ? 'translate-x-5' : 'translate-x-0' }}"></span>
                        </button>
                    </div>

                    @if ($wsjtxNoCreditReason)
                        <div class="bg-yellow-50 dark:bg-yellow-900/20 border border-yellow-200 dark:border-yellow-700 rounded-lg p-3 mb-4">
                            <p class="text-sm text-yellow-800 dark:text-yellow-200"><strong>No credit:</strong> {{ $wsjtxNoCreditReason }}. Contacts in those modes (FT8, FT4, and related modes) are still logged, but they earn no QSO points and count toward no objective. Other WSJT-X modes, such as JTTY, score normally.</p>
                        </div>
                    @endif

                    {{-- Process Status Indicator --}}
                    <div class="flex items-center gap-2 mb-4">
                        @if ($wsjtxProcessStatus === 'running')
                            <span class="relative flex h-2.5 w-2.5">
                                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-green-400 opacity-75"></span>
                                <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-green-500"></span>
                            </span>
                            <span class="text-sm text-gray-700 dark:text-gray-300">
                                Listening on port {{ $wsjtxHeartbeat['port'] ?? $wsjtxPort }}
                                &middot; {{ $wsjtxHeartbeat['packets_received'] ?? 0 }} {{ str('packet')->plural($wsjtxHeartbeat['packets_received'] ?? 0) }}
                                &middot; {{ $wsjtxHeartbeat['errors'] ?? 0 }} {{ str('error')->plural($wsjtxHeartbeat['errors'] ?? 0) }}
                                @if (! empty($wsjtxHeartbeat['last_packet_at']))
                                    &middot; last packet {{ \Carbon\Carbon::parse($wsjtxHeartbeat['last_packet_at'])->diffForHumans() }}
                                @endif
                            </span>
                        @elseif ($wsjtxProcessStatus === 'starting')
                            <span class="relative flex h-2.5 w-2.5">
                                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-yellow-400 opacity-75"></span>
                                <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-yellow-500"></span>
                            </span>
                            <span class="text-sm text-yellow-600 dark:text-yellow-400">Starting listener...</span>
                        @elseif ($wsjtxProcessStatus === 'crashed')
                            <span class="inline-flex rounded-full h-2.5 w-2.5 bg-red-500"></span>
                            <span class="text-sm text-red-600 dark:text-red-400">
                                Listener stopped unexpectedly &middot; Restart pending
                            </span>
                            <button
                                wire:click="restartListener('wsjtx')"
                                class="ml-2 text-sm text-blue-600 dark:text-blue-400 hover:underline pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                            >
                                Restart Listener
                            </button>
                        @else
                            <span class="inline-flex rounded-full h-2.5 w-2.5 bg-gray-400"></span>
                            <span class="text-sm text-gray-500 dark:text-gray-400">Stopped</span>
                        @endif
                    </div>

                    {{-- Uptime --}}
                    @if ($wsjtxProcessStatus === 'running' && ! empty($wsjtxHeartbeat['started_at']))
                        <div class="text-xs text-gray-400 dark:text-gray-500 mb-4">
                            Uptime: {{ \Carbon\Carbon::parse($wsjtxHeartbeat['started_at'])->diffForHumans(null, true) }}
                        </div>
                    @endif

                    {{-- Last Log Received --}}
                    @if ($wsjtxProcessStatus === 'running' || $wsjtxLastLog !== null)
                        <div x-data="{ open: false }" class="mb-4">
                            <button
                                type="button"
                                @click="open = !open"
                                class="flex items-center gap-1.5 text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 transition-colors pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                            >
                                <x-icon name="phosphor-caret-right" class="w-4 h-4 transition-transform duration-150" x-bind:class="open ? 'rotate-90' : ''" />
                                <span>Last Contact Received</span>
                                @if ($wsjtxLastLog !== null)
                                    @if ($wsjtxLastLog['accepted'])
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-300">Accepted</span>
                                    @else
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-yellow-100 text-yellow-800 dark:bg-yellow-900/30 dark:text-yellow-300">{{ $wsjtxLastLog['rejection_reason'] }}</span>
                                    @endif
                                @endif
                            </button>
                            <div x-show="open" x-transition class="mt-2 ml-5 text-sm text-gray-600 dark:text-gray-400 space-y-1">
                                @if ($wsjtxLastLog !== null)
                                    <div><span class="font-medium text-gray-700 dark:text-gray-300">Callsign:</span> {{ $wsjtxLastLog['callsign'] }}</div>
                                    @if ($wsjtxLastLog['band'])
                                        <div><span class="font-medium text-gray-700 dark:text-gray-300">Band:</span> {{ $wsjtxLastLog['band'] }}</div>
                                    @endif
                                    @if ($wsjtxLastLog['mode'])
                                        <div><span class="font-medium text-gray-700 dark:text-gray-300">Mode:</span> {{ $wsjtxLastLog['mode'] }}</div>
                                    @endif
                                    @if ($wsjtxLastLog['section'])
                                        <div><span class="font-medium text-gray-700 dark:text-gray-300">Section:</span> {{ $wsjtxLastLog['section'] }}</div>
                                    @endif
                                    <div><span class="font-medium text-gray-700 dark:text-gray-300">QSO Time:</span> {{ \Carbon\Carbon::parse($wsjtxLastLog['qso_time'])->format('Y-m-d H:i') }} UTC</div>
                                    <div><span class="font-medium text-gray-700 dark:text-gray-300">Received:</span> {{ \Carbon\Carbon::parse($wsjtxLastLog['received_at'])->diffForHumans() }}</div>
                                @else
                                    <p class="text-gray-400 dark:text-gray-500">No contacts received yet.</p>
                                @endif
                            </div>
                        </div>
                    @endif

                    <div class="border-t border-gray-200 dark:border-gray-700 pt-4">
                        <label for="wsjtxPort" class="block text-sm font-medium text-gray-700 dark:text-gray-300">UDP Port</label>
                        <div class="mt-1 flex items-center gap-2">
                            <input
                                type="number"
                                id="wsjtxPort"
                                wire:model="wsjtxPort"
                                wire:change="updateListenerPort('wsjtx')"
                                min="1024"
                                max="65535"
                                inputmode="numeric"
                                class="input w-32"
                                {{ ($wsjtxEnabled || $listenersOff) ? 'disabled' : '' }}
                            >
                            <span class="text-sm text-gray-500 dark:text-gray-400">Default: 2237</span>
                        </div>
                        @error('wsjtxPort')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                        @if ($wsjtxEnabled)
                            <p class="mt-1 text-sm text-yellow-600 dark:text-yellow-400">Disable the listener to change the port.</p>
                        @endif
                    </div>

                    <div class="border-t border-gray-200 dark:border-gray-700 pt-4 mt-4">
                        <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Setup Instructions</h3>
                        <ol class="text-sm text-gray-500 dark:text-gray-400 list-decimal list-inside space-y-1">
                            <li>
                                Set the port to {{ $wsjtxPort }}. Use this server's regular IP address, not a multicast address.
                                <ul class="ml-4 mt-1 text-sm text-gray-500 dark:text-gray-400 list-disc list-inside space-y-1">
                                    <li>In WSJT-X or JTDX, go to <strong>File &gt; Settings &gt; Reporting &gt; UDP Server</strong>.</li>
                                    <li>In JS8Call or Subspace Edition, go to <strong>Settings &gt; Reporting &gt; API</strong>. Check <strong>Enable WSJT-X UDP Server API</strong> and set <strong>WSJT-X Server</strong> and <strong>WSJT-X Server Port</strong>. Field Day Commander doesn't use JS8Call's own TCP/UDP API.</li>
                                </ul>
                            </li>
                            <li>Ensure your firewall allows inbound UDP on port {{ $wsjtxPort }} (e.g., <code class="text-xs text-gray-800 dark:text-gray-100 bg-gray-100 dark:bg-gray-700 px-1 py-0.5 rounded">sudo ufw allow {{ $wsjtxPort }}/udp</code>).</li>
                            <li>Enter your operator callsign. In WSJT-X or JTDX, use <strong>Settings &gt; Reporting &gt; Op Call</strong>. In JS8Call or Subspace Edition, use <strong>Settings &gt; Reporting &gt; Logging &gt; Operator Callsign</strong>.</li>
                            <li>In WSJT-X or JTDX, turn on <strong>Settings &gt; Advanced &gt; Special operating activity &gt; ARRL Field Day</strong>. In JS8Call or Subspace Edition, open <strong>Log &gt; Add Log Entry</strong>. Click <strong>Add New Field</strong> and choose <strong>CLASS</strong> from the drop-down. Repeat for <strong>ARRL_SECT</strong>. If you can't see the button below <strong>Additional Fields</strong>, enlarge the window. You only add the fields once. Enter the other station's class and section for each contact.</li>
                            <li>Match the station name or hostname to the rig ID or the default program name and PC address, such as JS8Call @ 192.168.1.20. The listener uses the station callsign only if the ID is missing.</li>
                        </ol>
                    </div>
                </div>
                {{-- UDP ADIF (fldigi, etc.) Section --}}
                <div class="bg-white dark:bg-gray-800 shadow sm:rounded-lg p-3 sm:p-6">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">UDP ADIF (fldigi, etc.)</h2>
                            <p class="text-sm text-gray-500 dark:text-gray-400">Receive live QSO data via plain ADIF text over UDP</p>
                        </div>
                        <button
                            role="switch" aria-checked="{{ $udpAdifEnabled ? 'true' : 'false' }}"
                            wire:click="toggleListener('udp-adif')"
                            @disabled($listenersOff)
                            class="relative inline-flex h-6 w-11 flex-shrink-0 rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 {{ $listenersOff ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer' }} {{ $udpAdifEnabled ? 'bg-blue-600' : 'bg-gray-200 dark:bg-gray-600' }} pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                        >
                            <span class="sr-only">Toggle UDP ADIF listener</span>
                            <span class="pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out {{ $udpAdifEnabled ? 'translate-x-5' : 'translate-x-0' }}"></span>
                        </button>
                    </div>

                    {{-- Process Status Indicator --}}
                    <div class="flex items-center gap-2 mb-4">
                        @if ($udpAdifProcessStatus === 'running')
                            <span class="relative flex h-2.5 w-2.5">
                                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-green-400 opacity-75"></span>
                                <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-green-500"></span>
                            </span>
                            <span class="text-sm text-gray-700 dark:text-gray-300">
                                Listening on port {{ $udpAdifHeartbeat['port'] ?? $udpAdifPort }}
                                &middot; {{ $udpAdifHeartbeat['packets_received'] ?? 0 }} {{ str('packet')->plural($udpAdifHeartbeat['packets_received'] ?? 0) }}
                                &middot; {{ $udpAdifHeartbeat['errors'] ?? 0 }} {{ str('error')->plural($udpAdifHeartbeat['errors'] ?? 0) }}
                                @if (! empty($udpAdifHeartbeat['last_packet_at']))
                                    &middot; last packet {{ \Carbon\Carbon::parse($udpAdifHeartbeat['last_packet_at'])->diffForHumans() }}
                                @endif
                            </span>
                        @elseif ($udpAdifProcessStatus === 'starting')
                            <span class="relative flex h-2.5 w-2.5">
                                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-yellow-400 opacity-75"></span>
                                <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-yellow-500"></span>
                            </span>
                            <span class="text-sm text-yellow-600 dark:text-yellow-400">Starting listener...</span>
                        @elseif ($udpAdifProcessStatus === 'crashed')
                            <span class="inline-flex rounded-full h-2.5 w-2.5 bg-red-500"></span>
                            <span class="text-sm text-red-600 dark:text-red-400">
                                Listener stopped unexpectedly &middot; Restart pending
                            </span>
                            <button
                                wire:click="restartListener('udp-adif')"
                                class="ml-2 text-sm text-blue-600 dark:text-blue-400 hover:underline pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                            >
                                Restart Listener
                            </button>
                        @else
                            <span class="inline-flex rounded-full h-2.5 w-2.5 bg-gray-400"></span>
                            <span class="text-sm text-gray-500 dark:text-gray-400">Stopped</span>
                        @endif
                    </div>

                    {{-- Uptime --}}
                    @if ($udpAdifProcessStatus === 'running' && ! empty($udpAdifHeartbeat['started_at']))
                        <div class="text-xs text-gray-400 dark:text-gray-500 mb-4">
                            Uptime: {{ \Carbon\Carbon::parse($udpAdifHeartbeat['started_at'])->diffForHumans(null, true) }}
                        </div>
                    @endif

                    {{-- Last Log Received --}}
                    @if ($udpAdifProcessStatus === 'running' || $udpAdifLastLog !== null)
                        <div x-data="{ open: false }" class="mb-4">
                            <button
                                type="button"
                                @click="open = !open"
                                class="flex items-center gap-1.5 text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 transition-colors pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                            >
                                <x-icon name="phosphor-caret-right" class="w-4 h-4 transition-transform duration-150" x-bind:class="open ? 'rotate-90' : ''" />
                                <span>Last Contact Received</span>
                                @if ($udpAdifLastLog !== null)
                                    @if ($udpAdifLastLog['accepted'])
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-300">Accepted</span>
                                    @else
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-yellow-100 text-yellow-800 dark:bg-yellow-900/30 dark:text-yellow-300">{{ $udpAdifLastLog['rejection_reason'] }}</span>
                                    @endif
                                @endif
                            </button>
                            <div x-show="open" x-transition class="mt-2 ml-5 text-sm text-gray-600 dark:text-gray-400 space-y-1">
                                @if ($udpAdifLastLog !== null)
                                    <div><span class="font-medium text-gray-700 dark:text-gray-300">Callsign:</span> {{ $udpAdifLastLog['callsign'] }}</div>
                                    @if ($udpAdifLastLog['band'])
                                        <div><span class="font-medium text-gray-700 dark:text-gray-300">Band:</span> {{ $udpAdifLastLog['band'] }}</div>
                                    @endif
                                    @if ($udpAdifLastLog['mode'])
                                        <div><span class="font-medium text-gray-700 dark:text-gray-300">Mode:</span> {{ $udpAdifLastLog['mode'] }}</div>
                                    @endif
                                    @if ($udpAdifLastLog['section'])
                                        <div><span class="font-medium text-gray-700 dark:text-gray-300">Section:</span> {{ $udpAdifLastLog['section'] }}</div>
                                    @endif
                                    <div><span class="font-medium text-gray-700 dark:text-gray-300">QSO Time:</span> {{ \Carbon\Carbon::parse($udpAdifLastLog['qso_time'])->format('Y-m-d H:i') }} UTC</div>
                                    <div><span class="font-medium text-gray-700 dark:text-gray-300">Received:</span> {{ \Carbon\Carbon::parse($udpAdifLastLog['received_at'])->diffForHumans() }}</div>
                                @else
                                    <p class="text-gray-400 dark:text-gray-500">No contacts received yet.</p>
                                @endif
                            </div>
                        </div>
                    @endif

                    <div class="border-t border-gray-200 dark:border-gray-700 pt-4">
                        <label for="udpAdifPort" class="block text-sm font-medium text-gray-700 dark:text-gray-300">UDP Port</label>
                        <div class="mt-1 flex items-center gap-2">
                            <input
                                type="number"
                                id="udpAdifPort"
                                wire:model="udpAdifPort"
                                wire:change="updateListenerPort('udp-adif')"
                                min="1024"
                                max="65535"
                                inputmode="numeric"
                                class="input w-32"
                                {{ ($udpAdifEnabled || $listenersOff) ? 'disabled' : '' }}
                            >
                            <span class="text-sm text-gray-500 dark:text-gray-400">Default: 2238</span>
                        </div>
                        @error('udpAdifPort')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                        @if ($udpAdifEnabled)
                            <p class="mt-1 text-sm text-yellow-600 dark:text-yellow-400">Disable the listener to change the port.</p>
                        @endif
                    </div>

                    <div class="border-t border-gray-200 dark:border-gray-700 pt-4 mt-4">
                        <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Setup Instructions</h3>
                        <ol class="text-sm text-gray-500 dark:text-gray-400 list-decimal list-inside space-y-1">
                            <li>Configure your logging application to send ADIF records via UDP</li>
                            <li>Set the destination to this server's IP and port {{ $udpAdifPort }}</li>
                            <li>In fldigi: Configure &gt; Config Dialog &gt; Logging &gt; Cloud-UDP &gt; set UDP address and port and check enable</li>
                            <li>Contacts are matched to a station by the station callsign (fldigi's Station Callsign). Give the receiving station's name or hostname that callsign on the Stations page. If neither matches, a station is created</li>
                            <li>Ensure your firewall allows inbound UDP on port {{ $udpAdifPort }} (e.g., <code class="text-xs text-gray-800 dark:text-gray-100 bg-gray-100 dark:bg-gray-700 px-1 py-0.5 rounded">sudo ufw allow {{ $udpAdifPort }}/udp</code>)</li>
                        </ol>
                    </div>
                </div>
                {{-- N3FJP network server Section --}}
                <div class="bg-white dark:bg-gray-800 shadow sm:rounded-lg p-3 sm:p-6">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">N3FJP</h2>
                            <p class="text-sm text-gray-500 dark:text-gray-400">Share the event log with N3FJP network clients over TCP</p>
                        </div>
                        <button
                            role="switch" aria-checked="{{ $n3fjpEnabled ? 'true' : 'false' }}"
                            wire:click="toggleListener('n3fjp')"
                            wire:loading.attr="disabled"
                            @disabled($listenersOff)
                            class="relative inline-flex h-6 w-11 flex-shrink-0 rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 {{ $listenersOff ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer' }} {{ $n3fjpEnabled ? 'bg-blue-600' : 'bg-gray-200 dark:bg-gray-600' }} pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                        >
                            <span class="sr-only">Toggle N3FJP listener</span>
                            <span class="pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out {{ $n3fjpEnabled ? 'translate-x-5' : 'translate-x-0' }}"></span>
                        </button>
                    </div>

                    <div class="bg-yellow-50 dark:bg-yellow-900/20 border border-yellow-200 dark:border-yellow-700 rounded-lg p-3 mb-4">
                        <p class="text-sm text-yellow-800 dark:text-yellow-200">N3FJP networking doesn't have a password, so anyone who can reach the port can add, edit, and delete contacts. Keep the port on your club LAN and never forward it from the internet.</p>
                    </div>

                    {{-- Process Status Indicator --}}
                    <div class="flex flex-wrap items-center gap-2 mb-4">
                        @if ($n3fjpProcessStatus === 'running')
                            @php($n3fjpClients = $n3fjpHeartbeat['clients'] ?? 0)
                            <span class="relative flex h-2.5 w-2.5">
                                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-green-400 opacity-75"></span>
                                <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-green-500"></span>
                            </span>
                            <span class="text-sm text-gray-700 dark:text-gray-300">
                                Serving port {{ $n3fjpHeartbeat['port'] ?? $n3fjpPort }}
                                &middot; {{ $n3fjpClients }} {{ $n3fjpClients === 1 ? 'PC' : 'PCs' }} connected
                                &middot; {{ $n3fjpHeartbeat['packets_received'] ?? 0 }} {{ str('message')->plural($n3fjpHeartbeat['packets_received'] ?? 0) }}
                                &middot; {{ $n3fjpHeartbeat['errors'] ?? 0 }} {{ str('error')->plural($n3fjpHeartbeat['errors'] ?? 0) }}
                            </span>
                        @elseif ($n3fjpProcessStatus === 'starting')
                            <span class="relative flex h-2.5 w-2.5">
                                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-yellow-400 opacity-75"></span>
                                <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-yellow-500"></span>
                            </span>
                            <span class="text-sm text-yellow-600 dark:text-yellow-400">Starting listener...</span>
                        @elseif ($n3fjpProcessStatus === 'crashed')
                            <span class="inline-flex rounded-full h-2.5 w-2.5 bg-red-500"></span>
                            <span class="text-sm text-red-600 dark:text-red-400">
                                Listener stopped unexpectedly &middot; Restart pending
                            </span>
                            <button
                                wire:click="restartListener('n3fjp')"
                                wire:loading.attr="disabled"
                                class="ml-2 text-sm text-blue-600 dark:text-blue-400 hover:underline pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                            >
                                Restart Listener
                            </button>
                        @else
                            <span class="inline-flex rounded-full h-2.5 w-2.5 bg-gray-400"></span>
                            <span class="text-sm text-gray-500 dark:text-gray-400">Stopped</span>
                        @endif
                    </div>

                    @if ($n3fjpStartupFailure !== null)
                        <div class="bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-700 rounded-lg p-3 mb-4">
                            <p class="text-sm text-red-800 dark:text-red-200 break-words">{{ $n3fjpStartupFailure['reason'] }}</p>
                        </div>
                    @endif

                    {{-- Uptime --}}
                    @if ($n3fjpProcessStatus === 'running' && ! empty($n3fjpHeartbeat['started_at']))
                        <div class="text-xs text-gray-400 dark:text-gray-500 mb-4">
                            Uptime: {{ \Carbon\Carbon::parse($n3fjpHeartbeat['started_at'])->diffForHumans(null, true) }}
                        </div>
                    @endif

                    {{-- Last Log Received --}}
                    @if ($n3fjpProcessStatus === 'running' || $n3fjpLastLog !== null)
                        <div x-data="{ open: false }" class="mb-4">
                            <button
                                type="button"
                                @click="open = !open"
                                class="flex items-center gap-1.5 text-sm text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 transition-colors pointer-coarse:min-h-11 pointer-coarse:min-w-11"
                            >
                                <x-icon name="phosphor-caret-right" class="w-4 h-4 transition-transform duration-150" x-bind:class="open ? 'rotate-90' : ''" />
                                <span>Last Contact Received</span>
                                @if ($n3fjpLastLog !== null)
                                    @if ($n3fjpLastLog['accepted'])
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-300">Accepted</span>
                                    @else
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-yellow-100 text-yellow-800 dark:bg-yellow-900/30 dark:text-yellow-300">{{ $n3fjpLastLog['rejection_reason'] }}</span>
                                    @endif
                                @endif
                            </button>
                            <div x-show="open" x-transition class="mt-2 ml-5 text-sm text-gray-600 dark:text-gray-400 space-y-1">
                                @if ($n3fjpLastLog !== null)
                                    <div><span class="font-medium text-gray-700 dark:text-gray-300">Callsign:</span> {{ $n3fjpLastLog['callsign'] }}</div>
                                    @if ($n3fjpLastLog['band'])
                                        <div><span class="font-medium text-gray-700 dark:text-gray-300">Band:</span> {{ $n3fjpLastLog['band'] }}</div>
                                    @endif
                                    @if ($n3fjpLastLog['mode'])
                                        <div><span class="font-medium text-gray-700 dark:text-gray-300">Mode:</span> {{ $n3fjpLastLog['mode'] }}</div>
                                    @endif
                                    @if ($n3fjpLastLog['section'])
                                        <div><span class="font-medium text-gray-700 dark:text-gray-300">Section:</span> {{ $n3fjpLastLog['section'] }}</div>
                                    @endif
                                    <div><span class="font-medium text-gray-700 dark:text-gray-300">QSO Time:</span> {{ \Carbon\Carbon::parse($n3fjpLastLog['qso_time'])->format('Y-m-d H:i') }} UTC</div>
                                    <div><span class="font-medium text-gray-700 dark:text-gray-300">Received:</span> {{ \Carbon\Carbon::parse($n3fjpLastLog['received_at'])->diffForHumans() }}</div>
                                @else
                                    <p class="text-gray-400 dark:text-gray-500">No contacts received yet.</p>
                                @endif
                            </div>
                        </div>
                    @endif

                    <div class="border-t border-gray-200 dark:border-gray-700 pt-4">
                        <label for="n3fjpPort" class="block text-sm font-medium text-gray-700 dark:text-gray-300">TCP Port</label>
                        <div class="mt-1 flex flex-wrap items-center gap-2">
                            <input
                                type="number"
                                id="n3fjpPort"
                                wire:model="n3fjpPort"
                                wire:change="updateListenerPort('n3fjp')"
                                min="1"
                                max="65535"
                                inputmode="numeric"
                                class="input w-32"
                                {{ ($n3fjpEnabled || $listenersOff) ? 'disabled' : '' }}
                            >
                            <span class="text-sm text-gray-500 dark:text-gray-400">Default: 1000</span>
                        </div>
                        @error('n3fjpPort')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                        @if ($n3fjpEnabled)
                            <p class="mt-1 text-sm text-yellow-600 dark:text-yellow-400">Disable the listener to change the port.</p>
                        @endif
                    </div>

                    <div class="border-t border-gray-200 dark:border-gray-700 pt-4 mt-4">
                        <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Setup Instructions</h3>
                        <ol class="text-sm text-gray-500 dark:text-gray-400 list-decimal list-inside space-y-1">
                            <li>On every N3FJP PC, go to Settings &gt; Network. Some N3FJP programs have Network as a top-level menu</li>
                            <li>Choose TCP networking. Every N3FJP PC must connect as a client. Don't set any PC as an N3FJP server or use File Share</li>
                            <li>Check &quot;Enable Status / Chat Functions&quot;</li>
                            <li>Set &quot;Server Name or IP&quot; to this server's IP address</li>
                            <li>Set the port to match the TCP port above ({{ $n3fjpPort }}). N3FJP's default is 1000</li>
                            <li>Set &quot;This Station Name&quot; to a name different from the server name, such as the PC's computer name. Contacts are credited to the station with that name or hostname on the Stations page. If neither matches, a station is created</li>
                            <li>Ensure your firewall allows inbound TCP on port {{ $n3fjpPort }} (e.g., <code class="text-xs text-gray-800 dark:text-gray-100 bg-gray-100 dark:bg-gray-700 px-1 py-0.5 rounded">sudo ufw allow {{ $n3fjpPort }}/tcp</code>)</li>
                            <li>Wait for each PC to download the whole event log when it connects. Large logs can take a little while. Refused contacts return to the entry boxes with a chat message explaining why. Clock sync requests are ignored</li>
                        </ol>
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>
