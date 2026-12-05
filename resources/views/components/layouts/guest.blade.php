{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <title>{{ isset($title) ? $title.' - '.config('app.name') : config('app.name') }}</title>
    <x-layouts.head />
</head>
<body class="min-h-dvh font-sans antialiased bg-base-200">
    <x-skip-link />
    <div class="flex min-h-dvh flex-col items-center justify-center px-4 py-12">
        {{-- Logo/Brand --}}
        @php
            // Priority 1: System settings (from Settings page)
            $siteName = \App\Models\Setting::get('site_name');
            $siteTagline = \App\Models\Setting::get('site_tagline');
            $siteLogoPath = \App\Models\Setting::get('site_logo_path');

            // Priority 2: Get active event configuration
            // Same event the rest of the app is showing, not whichever config row is first
            $activeEvent = app(\App\Services\EventContextService::class)->getContextEvent()?->eventConfiguration
                ?? \App\Models\EventConfiguration::where('is_active', true)->latest('id')->first();
            // The brand is the site's: a linked callsign shows the main event's callsign, logo and tagline.
            $activeEvent = $activeEvent?->event?->siteEvent()->eventConfiguration ?? $activeEvent;

            // Set branding data with priority hierarchy
            // Logo: System settings > Event config > Default
            if ($siteLogoPath && \Illuminate\Support\Facades\Storage::disk('public')->exists($siteLogoPath)) {
                $logoPath = \Illuminate\Support\Facades\Storage::url($siteLogoPath);
            } elseif ($activeEvent && $activeEvent->logo_path) {
                $logoPath = $activeEvent->logo_path;
            } else {
                $logoPath = config('branding.default_logo', '/images/logo.png');
            }

            // Site Name/Callsign: System settings > Event callsign > Default
            if ($siteName) {
                $callsign = $siteName;
            } elseif ($activeEvent) {
                $callsign = $activeEvent->callsign;
            } else {
                $callsign = config('branding.default_callsign', config('app.name'));
            }

            // Event Name: Active event > Site name > Default
            if ($activeEvent) {
                $eventName = $activeEvent->event?->siteDisplayName() ?? ($siteName ?: config('app.name'));
            } else {
                $eventName = $siteName ?: config('app.name');
            }

            // Tagline: System settings > Event tagline > Default
            if ($siteTagline) {
                $tagline = $siteTagline;
            } elseif ($activeEvent && $activeEvent->tagline) {
                $tagline = $activeEvent->tagline;
            } else {
                $tagline = config('branding.default_tagline');
            }
        @endphp
        <header class="mb-8">
            <a href="/" class="flex items-center gap-3">
                @if(file_exists(public_path($logoPath)))
                    <img src="{{ asset($logoPath) }}" alt="" class="w-16 h-16 object-contain">
                @else
                    <div class="w-16 h-16 rounded-lg bg-primary flex items-center justify-center">
                        <x-icon name="phosphor-cell-signal-high" class="w-10 h-10 text-primary-content" />
                    </div>
                @endif
                <div class="text-left">
                    <div class="font-bold text-2xl">{{ $callsign }}</div>
                    @if($eventName !== $callsign)
                        <div class="text-sm opacity-70">{{ $eventName }}</div>
                    @endif
                </div>
            </a>
        </header>

        {{-- Content Card --}}
        <main id="main-content" tabindex="-1" class="w-full max-w-4xl focus:outline-none">
            <div class="card bg-base-100 shadow-xl p-8">
                {{-- Pages with their own <h1> pass own-heading (or ownHeading as Livewire layout data) --}}
                @if(isset($title) && ! ($ownHeading ?? false) && ! $attributes->has('own-heading') && ! $attributes->has('ownHeading'))
                    <h1 class="text-2xl font-bold mb-6">{{ $title }}</h1>
                @endif
                {{ $slot }}
            </div>
        </main>

        {{-- Theme Toggle --}}
        <footer class="mt-6">
            <x-theme-switch compact />
        </footer>
    </div>

    <x-toast />
    <x-live-announcer />
    <x-form-error-summary />
    <x-confirm-dialog />
</body>
</html>
