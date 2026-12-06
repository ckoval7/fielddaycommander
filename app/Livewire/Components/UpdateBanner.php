<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Components;

use App\Services\UpdateCheckService;
use App\Support\StationMode;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Tells admins (manage-settings) that a newer release is out, from the
 * daily update check. Each admin can dismiss it for that release.
 */
class UpdateBanner extends Component
{
    /** @var array{version: string, notes_url: string, security: bool}|null */
    public ?array $available = null;

    public function mount(): void
    {
        $user = auth()->user();

        if ($user === null || StationMode::isActive() || ! $user->can('manage-settings')) {
            return;
        }

        $available = UpdateCheckService::available();

        $this->available = $available !== null && UpdateCheckService::shouldShow($user, $available) ? $available : null;
    }

    public function dismiss(): void
    {
        $user = auth()->user();

        if ($user !== null && $this->available !== null) {
            UpdateCheckService::dismiss($user, $this->available['version']);
        }

        $this->available = null;
    }

    public function render(): View
    {
        return view('livewire.components.update-banner', [
            'installed' => (string) config('app.version'),
        ]);
    }
}
