{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div
    x-data="{
        hasLocation: @js($this->hasEventLocation),
        hasSubnets: @js($this->hasLocalSubnets),
        onEventNetwork: @js($this->onEventNetwork),
        inPersonHint: @js($kiosk ? '' : $this->inPersonHint),
        kiosk: @js($kiosk),
        locationStatus: 'idle',
        locationMessage: '',
        userDistance: null,

        init() {
            {{-- A kiosk sits at the event, so its visitors are always in person --}}
            if (this.kiosk) {
                return;
            }

            {{-- The server already matched this device to the event network: no need to ask for location --}}
            if (this.onEventNetwork) {
                this.locationStatus = 'in_person';
                this.locationMessage = 'You\'re on the event network. In Person is selected.';
                return;
            }

            if (this.hasLocation) {
                this.detectLocation();
            } else if (this.hasSubnets) {
                this.locationStatus = 'online';
                this.locationMessage = 'To sign in person, connect to the event network.';
            }
        },

        detectLocation() {
            {{-- Browsers only allow location on HTTPS, and field sites often serve plain HTTP.
                 With local subnets listed, the event network is the only way to sign in person;
                 otherwise leave the choice to the visitor rather than guessing they're remote. --}}
            if (!window.isSecureContext) {
                this.locationStatus = 'unsupported';
                if (this.hasSubnets) {
                    this.locationMessage = 'This page can\'t check your location. Online is selected. To sign in person, connect to the event network.';
                    $wire.locationUnavailable();
                } else {
                    this.locationMessage = 'Choose In Person or Online below.';
                    $wire.clearPresenceType();
                }
                return;
            }

            if (!navigator.geolocation) {
                this.locationStatus = 'unsupported';
                this.locationMessage = 'Your browser can\'t check your location. Online is selected.'
                    + (this.hasSubnets ? ' To sign in person, connect to the event network.' : '');
                $wire.locationUnavailable();
                return;
            }

            this.locationStatus = 'detecting';
            this.locationMessage = 'Checking your location...';

            navigator.geolocation.getCurrentPosition(
                async (position) => {
                    {{-- The server measures the distance and decides; the browser only reports where it is --}}
                    const result = await $wire.reportPosition(position.coords.latitude, position.coords.longitude);

                    if (!result) {
                        this.locationStatus = 'idle';
                        this.locationMessage = '';
                        return;
                    }

                    this.userDistance = result.distance;

                    if (result.near) {
                        this.locationStatus = 'in_person';
                        this.locationMessage = `You're within the event's check-in radius (${this.formatDistance(result.distance)} away). In Person is selected.`;
                    } else {
                        this.locationStatus = 'online';
                        this.locationMessage = `You're outside the event's check-in radius (${this.formatDistance(result.distance)} away). Online is selected.`
                            + (this.hasSubnets ? ' To sign in person, connect to the event network.' : '');
                    }
                },
                (error) => {
                    this.locationStatus = 'error';
                    $wire.locationUnavailable();

                    switch(error.code) {
                        case error.PERMISSION_DENIED:
                            this.locationMessage = `Location access is blocked. Online is selected. ${this.inPersonHint}`;
                            break;
                        case error.POSITION_UNAVAILABLE:
                            this.locationMessage = `Your location is unavailable. Online is selected. ${this.inPersonHint}`;
                            break;
                        case error.TIMEOUT:
                            this.locationMessage = `The location check timed out. Online is selected. ${this.inPersonHint}`;
                            break;
                        default:
                            this.locationMessage = `Your location couldn't be checked. Online is selected. ${this.inPersonHint}`;
                    }
                },
                {
                    enableHighAccuracy: true,
                    timeout: 10000,
                    maximumAge: 300000
                }
            );
        },

        formatDistance(meters) {
            if (meters < 1000) {
                return `${Math.round(meters)} m`;
            }
            return `${(meters / 1000).toFixed(1)} km`;
        }
    }"
    class="space-y-6"
>
    {{-- Success Message --}}
    @if($showSuccess)
        <x-alert
            title="Thank you for signing our guestbook!"
            description="Your entry has been saved. We appreciate your visit!"
            icon="phosphor-check-circle"
            class="alert-success"
            dismissible
            wire:click="hideSuccess"
        />
    @endif

    {{-- Form Card --}}
    @if(!$showSuccess)
        @if($eventConfig)
            <x-card title="Sign the Guestbook" subtitle="Welcome! Please sign our event guestbook. Your name and comments will appear in the visitor list.">
                <form wire:submit="save" class="space-y-4">
                    {{-- Honeypot field - hidden from real users, bots will fill it --}}
                    <div class="hidden" aria-hidden="true">
                        <label for="website">Website</label>
                        <input
                            type="text"
                            name="website"
                            id="website"
                            wire:model="honeypot"
                            tabindex="-1"
                            autocomplete="off"
                        />
                    </div>

                    {{-- Form error display --}}
                    @error('form')
                        <x-alert
                            title="Error"
                            :description="$message"
                            icon="phosphor-warning"
                            class="alert-error"
                            dismissible
                        />
                    @enderror

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4" x-data="callsignPrefill({ enabled: @js(\App\Services\CallsignLookupService::isEnabled()) })">
                        {{-- Callsign first, so a lookup can fill in the name --}}
                        <x-input
                            label="Radio call sign (optional)"
                            wire:model="callsign"
                            class="callsign-caps"
                            x-on:blur="lookup($event.target.value)"
                            autocomplete="off"
                            autocapitalize="characters"
                            autocorrect="off"
                            spellcheck="false"
                            icon="phosphor-cell-signal-high"
                            placeholder="For example, W1AW"
                            hint="Leave blank if you do not have a radio call sign."
                        />

                        {{-- Name --}}
                        <div>
                        <x-input
                            label="Name"
                            wire:model="name"
                            autocapitalize="words"
                            autocomplete="name"
                            icon="phosphor-user"
                            placeholder="Your full name"
                            required
                        />
                        <x-callsign-prefill-hint field="name">From your license. Use the name you go by.</x-callsign-prefill-hint>
                        </div>
                    </div>

                    {{-- Email --}}
                    <x-input
                        label="Email (optional)"
                        wire:model="email"
                        autocomplete="email"
                        type="email"
                        icon="phosphor-envelope"
                        placeholder="you@example.com"
                        hint="Your email is not shown in the visitor list."
                    />

                    {{-- Visitor Category --}}
                    <x-select
                        label="I am visiting as"
                        wire:model="visitor_category"
                        :options="$this->visitorCategories"
                        option-value="value"
                        option-label="label"
                        icon="phosphor-users-three"
                        required
                    />

                    {{-- Presence Type --}}
                    <div class="space-y-2">
                        <x-radio
                            label="How are you visiting?"
                            wire:model="presence_type"
                            :options="$this->presenceTypes"
                            option-value="value"
                            option-label="label"
                        />

                        {{-- Location detection hint --}}
                        @if(($this->hasEventLocation || $this->hasLocalSubnets) && ! $kiosk)
                            <div
                                x-show="locationMessage"
                                x-transition
                                class="flex items-center gap-2 text-sm"
                                :class="{
                                    'text-info': locationStatus === 'detecting',
                                    'text-success': locationStatus === 'in_person',
                                    'text-warning': locationStatus === 'online' || locationStatus === 'error',
                                    'text-base-content/70': locationStatus === 'unsupported'
                                }"
                            >
                                <template x-if="locationStatus === 'detecting'">
                                    <span class="loading loading-spinner loading-xs"></span>
                                </template>
                                <template x-if="locationStatus === 'in_person'">
                                    <x-icon name="phosphor-map-pin" class="w-4 h-4" />
                                </template>
                                <template x-if="locationStatus === 'online'">
                                    <x-icon name="phosphor-globe" class="w-4 h-4" />
                                </template>
                                <template x-if="locationStatus === 'error' || locationStatus === 'unsupported'">
                                    <x-icon name="phosphor-warning-circle" class="w-4 h-4" />
                                </template>
                                <span x-text="locationMessage"></span>
                            </div>

                            @if($this->hasEventLocation && ! $this->onEventNetwork)
                            <button
                                type="button"
                                x-show="locationStatus !== 'detecting'"
                                @click="detectLocation()"
                                class="btn btn-xs btn-ghost"
                            >
                                <x-icon name="phosphor-arrow-clockwise" class="w-3 h-3" />
                                Check location again
                            </button>
                            @endif
                        @endif
                    </div>

                    {{-- Comments --}}
                    <x-textarea
                        label="Comments (optional)"
                        wire:model="comments"
                        placeholder="Share your thoughts about the event!"
                        hint="Maximum 500 characters"
                        rows="3"
                    />

                    {{-- Character counter for comments --}}
                    <div class="text-right text-xs text-base-content/60">
                        <span>{{ strlen($comments) }}</span> / 500 characters
                    </div>

                    {{-- Submit Button --}}
                    <div class="flex justify-end pt-4">
                        <x-button
                            label="Sign Guestbook"
                            type="submit"
                            class="btn-primary"
                            icon="phosphor-note-pencil"
                            spinner="save"
                        />
                    </div>
                </form>
            </x-card>
        @else
            {{-- No active event with guestbook enabled --}}
            <x-alert
                title="Guestbook Closed"
                description="The guestbook is not accepting entries. Check back later."
                icon="phosphor-info"
                class="alert-info"
            />
        @endif
    @else
        {{-- After success, show option to add another entry --}}
        <x-card class="text-center">
            <div class="py-8 space-y-4">
                <x-icon name="phosphor-check-circle" class="w-16 h-16 mx-auto text-success" />
                <h2 class="text-xl font-semibold">Thank You!</h2>
                <p class="text-base-content/70">Your guestbook entry has been recorded.</p>
                {{-- On a kiosk, a ring beside the button counts down and clears the thank-you screen for the next visitor --}}
                <div
                    @if($kiosk)
                        x-data="{
                            total: {{ $this::KIOSK_THANK_YOU_SECONDS * 1000 }},
                            left: {{ $this::KIOSK_THANK_YOU_SECONDS * 1000 }},
                            timer: null,
                            init() {
                                const endsAt = Date.now() + this.total;
                                this.timer = setInterval(() => {
                                    this.left = Math.max(0, endsAt - Date.now());
                                    if (this.left === 0) {
                                        clearInterval(this.timer);
                                        $wire.hideSuccess();
                                    }
                                }, 100);
                            },
                            destroy() {
                                clearInterval(this.timer);
                            },
                        }"
                        data-kiosk-countdown
                    @endif
                    class="flex items-center justify-center gap-3"
                >
                    <x-button
                        label="Add Another Entry"
                        wire:click="hideSuccess"
                        class="btn-primary"
                        icon="phosphor-plus"
                    />

                    @if($kiosk)
                        {{-- Same height as the button beside it: 2.5rem, or 2.75rem on touchscreens (see app.css) --}}
                        <div
                            class="radial-progress text-primary [--size:2.5rem] pointer-coarse:[--size:2.75rem] [--thickness:4px]"
                            style="--value: 100"
                            :style="`--value: ${left / total * 100}`"
                            aria-hidden="true"
                        ></div>
                        <span class="sr-only">This screen clears for the next visitor in {{ $this::KIOSK_THANK_YOU_SECONDS }} seconds.</span>
                    @endif
                </div>
            </div>
        </x-card>
    @endif
</div>
