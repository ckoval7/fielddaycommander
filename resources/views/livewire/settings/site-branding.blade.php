{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<div class="space-y-6">
    <x-card>
        <x-slot:title>Site Identity</x-slot:title>

        <div class="space-y-4">
            <x-char-counter id="site-name" :max="100" :value="$site_name" hint="Your club or organization name">
                <x-input
                    label="Site Name"
                    wire:model="site_name"
                    autocapitalize="words"
                    required
                    icon="phosphor-buildings"
                    aria-describedby="site-name-hint site-name-count"
                />
            </x-char-counter>

            <x-char-counter id="site-tagline" :max="200" :value="$site_tagline" hint="Optional subtitle or motto">
                <x-input
                    label="Site Tagline"
                    wire:model="site_tagline"
                    autocapitalize="sentences"
                    icon="phosphor-chat-centered-dots"
                    aria-describedby="site-tagline-hint site-tagline-count"
                />
            </x-char-counter>
        </div>
    </x-card>

    <x-card>
        <x-slot:title>Logo</x-slot:title>

        <div class="space-y-4">
            @if($logo_path)
                <div>
                    <span class="block text-sm font-medium mb-2">Current Logo</span>
                    <div class="flex items-center gap-4">
                        <img src="{{ Storage::url($logo_path) }}" alt="Site logo" class="max-h-24 border rounded">
                        <x-button
                            wire:click="removeLogo"
                            class="btn-error btn-sm"
                            icon="phosphor-trash"
                            spinner="removeLogo"
                        >
                            <span wire:loading.remove wire:target="removeLogo">Remove Logo</span>
                            <span wire:loading wire:target="removeLogo">Removing...</span>
                        </x-button>
                    </div>
                </div>
            @endif

            <x-file
                label="Upload New Logo"
                wire:model="new_logo"
                accept="image/png,image/jpeg"
                hint="PNG or JPG, up to 2 MB."
            >
                <x-slot:append>
                    <div wire:loading wire:target="new_logo" class="text-sm text-primary">
                        Uploading...
                    </div>
                </x-slot:append>
            </x-file>

            @if($new_logo)
                <div>
                    <span class="block text-sm font-medium mb-2">Preview</span>
                    <img src="{{ $new_logo->temporaryUrl() }}" alt="Logo preview" class="max-h-24 border rounded">
                </div>
            @endif
        </div>
    </x-card>

    <x-card>
        <x-slot:title>GOTA Certificate</x-slot:title>

        <fieldset>
            <legend class="text-sm text-base-content/70 mb-3">Choose a design for your Field Day GOTA certificates. Each preview shows the logo the certificate will use.</legend>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                @foreach ($certificateDesigns as $design)
                    <label class="block cursor-pointer rounded-lg border-2 p-2 transition-colors has-[:checked]:border-primary has-[:checked]:bg-primary/5 border-base-300 active:bg-base-200">
                        @php($box = $design->logoBox())
                        <span class="relative block">
                            <img src="{{ $design->previewUrl() }}" alt="Sample {{ $design->label() }} certificate" class="w-full rounded border border-base-300" loading="lazy" width="960" height="742">
                            @if ($certificateLogoUrl)
                                <span class="absolute flex items-center justify-center" style="top: {{ $box['top'] }}%; left: {{ $box['left'] }}%; width: {{ $box['width'] }}%; height: {{ $box['height'] }}%;" data-certificate-logo>
                                    <img src="{{ $certificateLogoUrl }}" alt="" class="object-contain" style="max-width: {{ $box['image_width'] }}%; max-height: {{ $box['image_height'] }}%;">
                                </span>
                            @endif
                        </span>
                        <span class="mt-2 flex items-center gap-2 min-h-11">
                            <input type="radio" class="radio radio-primary" wire:model="certificate_design" value="{{ $design->value }}">
                            <span class="font-medium">{{ $design->label() }}</span>
                        </span>
                    </label>
                @endforeach
            </div>
        </fieldset>
    </x-card>

    <x-card>
        <x-slot:title>Footer</x-slot:title>

        <x-char-counter id="footer-text" :max="500" :value="$footer_text" hint="Copyright notice or club information">
            <x-textarea
                label="Footer Text"
                wire:model="footer_text"
                rows="3"
                aria-describedby="footer-text-hint footer-text-count"
            />
        </x-char-counter>
    </x-card>

    <x-card>
        <x-slot:title>Public Landing Page</x-slot:title>

        <div class="space-y-4">
            <x-char-counter id="welcome-message" :max="2000" :value="$welcome_message" hint="Shown on the public landing page. Describe your club or operation.">
                <x-textarea
                    label="Welcome Message"
                    wire:model="welcome_message"
                    rows="4"
                    aria-describedby="welcome-message-hint welcome-message-count"
                />
            </x-char-counter>

            <a href="{{ route('public.landing') }}" target="_blank" class="btn btn-sm btn-ghost gap-2">
                <x-icon name="phosphor-arrow-square-out" class="w-4 h-4" />
                View Public Landing Page
            </a>
        </div>
    </x-card>

    <div class="flex justify-end">
        <x-button
            wire:click="save"
            class="btn-primary"
            icon="phosphor-check"
            spinner="save"
        >
            <span wire:loading.remove wire:target="save">Save Branding</span>
            <span wire:loading wire:target="save">Saving...</span>
        </x-button>
    </div>
</div>
