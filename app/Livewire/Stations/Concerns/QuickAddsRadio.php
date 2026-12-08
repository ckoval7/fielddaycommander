<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Stations\Concerns;

use App\Models\AuditLog;
use App\Models\Band;
use App\Models\Equipment;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * A short "add a radio" form in a modal on the station form, so a station
 * can get a primary radio that isn't in the equipment list yet without
 * leaving the page.
 */
trait QuickAddsRadio
{
    private const QUICK_RADIO_CLUB_OWNER = 'club';

    public bool $showQuickRadioModal = false;

    /** A user ID, or "club" for club equipment. */
    public ?string $quickRadioOwner = null;

    public string $quickRadioMake = '';

    public string $quickRadioModel = '';

    public ?int $quickRadioPowerWatts = null;

    public ?string $quickRadioSerialNumber = null;

    /** @var list<int|string> */
    public array $quickRadioBands = [];

    /** The radio last added here, so the form can nudge the user to finish its record. */
    #[Locked]
    public ?int $quickAddedRadioId = null;

    /**
     * Whether the user may add a radio from here.
     */
    #[Computed]
    public function canQuickAddRadio(): bool
    {
        return auth()->user()?->can('create', Equipment::class) ?? false;
    }

    /**
     * Whether the user may pick who owns the new radio, rather than it
     * always being their own.
     */
    #[Computed]
    public function canChooseQuickRadioOwner(): bool
    {
        return auth()->user()?->can('edit-any-equipment') ?? false;
    }

    /**
     * Owner choices for the new radio: the club, when one is set up, then
     * every user by callsign.
     *
     * @return Collection<int, array{id: string, name: string}>
     */
    #[Computed]
    public function quickRadioOwners(): Collection
    {
        if (! $this->canChooseQuickRadioOwner) {
            return collect();
        }

        $users = User::query()
            ->excludeSystem()
            ->orderBy('call_sign')
            ->get()
            ->map(fn (User $user): array => [
                'id' => (string) $user->id,
                'name' => $user->full_name === $user->call_sign
                    ? $user->call_sign
                    : $user->call_sign.', '.$user->full_name,
            ]);

        if (! Setting::get('default_organization_id')) {
            return $users;
        }

        return $users->prepend(['id' => self::QUICK_RADIO_CLUB_OWNER, 'name' => 'Club equipment']);
    }

    /**
     * @return EloquentCollection<int, Band>
     */
    #[Computed]
    public function quickRadioBandOptions(): EloquentCollection
    {
        return Band::orderBy('sort_order')->get();
    }

    public function openQuickRadioModal(): void
    {
        $this->authorize('create', Equipment::class);

        $this->resetQuickRadioForm();
        $this->showQuickRadioModal = true;
    }

    public function closeQuickRadioModal(): void
    {
        $this->showQuickRadioModal = false;
        $this->resetQuickRadioForm();
    }

    /**
     * Save the new radio, make it this station's primary radio, and point
     * the user at its equipment record to fill in the rest.
     */
    public function saveQuickRadio(): void
    {
        $this->authorize('create', Equipment::class);

        $validated = $this->validate($this->quickRadioRules(), $this->quickRadioMessages(), $this->quickRadioAttributes());

        $equipment = Equipment::create([
            'make' => $validated['quickRadioMake'],
            'model' => $validated['quickRadioModel'],
            'type' => 'radio',
            'power_output_watts' => $validated['quickRadioPowerWatts'],
            'serial_number' => $validated['quickRadioSerialNumber'],
            ...$this->quickRadioOwnership(),
        ]);

        $equipment->bands()->sync($validated['quickRadioBands'] ?? []);

        AuditLog::log(
            action: 'equipment.created',
            auditable: $equipment,
            newValues: [
                'make' => $equipment->make,
                'model' => $equipment->model,
                'type' => $equipment->type,
            ],
        );

        $this->quickAddedRadioId = $equipment->id;
        $this->radio_equipment_id = $equipment->id;
        $this->updated('radio_equipment_id');
        $this->searchRadios();
        unset($this->hasAnyRadio, $this->hasUnassignedRadio, $this->radioSiblingWarning);
        $this->resetValidation('radio_equipment_id');

        $this->showQuickRadioModal = false;
        $this->resetQuickRadioForm();

        $this->dispatch('toast', [
            'title' => 'Radio added to equipment',
            'description' => "{$equipment->make} {$equipment->model} is selected as the primary radio. Save the station to keep this selection.",
            'icon' => 'phosphor-check-circle',
            'css' => 'alert-success',
        ]);
    }

    /**
     * Owner columns for the new radio. Users who can't manage everyone's
     * equipment always own what they add.
     *
     * @return array{owner_user_id: ?int, owner_organization_id: ?int}
     */
    private function quickRadioOwnership(): array
    {
        if (! $this->canChooseQuickRadioOwner) {
            return ['owner_user_id' => auth()->id(), 'owner_organization_id' => null];
        }

        if ($this->quickRadioOwner === self::QUICK_RADIO_CLUB_OWNER) {
            return ['owner_user_id' => null, 'owner_organization_id' => (int) Setting::get('default_organization_id')];
        }

        return ['owner_user_id' => (int) $this->quickRadioOwner, 'owner_organization_id' => null];
    }

    private function resetQuickRadioForm(): void
    {
        $this->reset([
            'quickRadioMake',
            'quickRadioModel',
            'quickRadioPowerWatts',
            'quickRadioSerialNumber',
            'quickRadioBands',
        ]);
        $this->quickRadioOwner = (string) auth()->id();
        $this->resetValidation([
            'quickRadioOwner',
            'quickRadioMake',
            'quickRadioModel',
            'quickRadioPowerWatts',
            'quickRadioSerialNumber',
            'quickRadioBands',
            'quickRadioBands.*',
        ]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function quickRadioRules(): array
    {
        $ownerRules = ['nullable'];

        if ($this->canChooseQuickRadioOwner) {
            $ownerIds = $this->quickRadioOwners->pluck('id')->all();
            $ownerRules = ['required', 'in:'.implode(',', $ownerIds)];
        }

        return [
            'quickRadioOwner' => $ownerRules,
            'quickRadioMake' => ['required', 'string', 'max:255'],
            'quickRadioModel' => ['required', 'string', 'max:255'],
            'quickRadioPowerWatts' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'quickRadioSerialNumber' => ['nullable', 'string', 'max:100'],
            'quickRadioBands' => ['nullable', 'array'],
            'quickRadioBands.*' => ['exists:bands,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function quickRadioMessages(): array
    {
        return [
            'quickRadioOwner.required' => 'Choose an owner.',
            'quickRadioOwner.in' => 'Choose an owner from the list.',
            'quickRadioMake.required' => 'Enter the radio make.',
            'quickRadioModel.required' => 'Enter the model.',
            'quickRadioPowerWatts.min' => 'Power output must be at least 1 watt.',
            'quickRadioPowerWatts.max' => 'Power output must be 10,000 watts or less.',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function quickRadioAttributes(): array
    {
        return [
            'quickRadioOwner' => 'owner',
            'quickRadioMake' => 'make',
            'quickRadioModel' => 'model',
            'quickRadioPowerWatts' => 'power output',
            'quickRadioSerialNumber' => 'serial number',
            'quickRadioBands.*' => 'band',
        ];
    }
}
