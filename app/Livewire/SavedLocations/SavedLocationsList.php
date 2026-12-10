<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\SavedLocations;

use App\Livewire\Concerns\SuggestsGridOrCoordinates;
use App\Models\SavedLocation;
use App\Models\Section;
use App\Support\AdvancedContactFields;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Lists the saved locations the event form offers, and lets event managers
 * edit or delete them. Editing one never changes an event that already used
 * it, because the event form copies the values.
 */
class SavedLocationsList extends Component
{
    use AuthorizesRequests;
    use SuggestsGridOrCoordinates;

    public bool $showEditModal = false;

    #[Locked]
    public ?int $editingId = null;

    public ?string $name = null;

    public ?string $grid_square = null;

    public ?float $latitude = null;

    public ?float $longitude = null;

    public ?string $city = null;

    public ?string $state = null;

    public ?int $section_id = null;

    public ?string $talk_in_frequency = null;

    public ?string $public_directions = null;

    public ?int $guestbook_detection_radius = 500;

    public ?string $guestbook_local_subnets = null;

    protected function gridSquareProperty(): string
    {
        return 'grid_square';
    }

    /**
     * Shows a typed grid the usual way, such as "FN31pr".
     */
    public function updatedGridSquare(): void
    {
        if (filled($this->grid_square)) {
            $this->grid_square = AdvancedContactFields::formatGrid(trim($this->grid_square));
        }
    }

    public function mount(): void
    {
        $this->authorize('viewAny', SavedLocation::class);
    }

    /**
     * @return Collection<int, SavedLocation>
     */
    #[Computed]
    public function locations(): Collection
    {
        return SavedLocation::query()
            ->with('section')
            ->withCount('eventConfigurations')
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function sections(): Collection
    {
        return Section::where('is_active', true)->orderBy('code')->get();
    }

    public function create(): void
    {
        $this->authorize('create', SavedLocation::class);

        $this->resetForm();
        $this->showEditModal = true;
    }

    public function edit(int $id): void
    {
        $location = SavedLocation::findOrFail($id);
        $this->authorize('update', $location);

        $this->resetValidation();
        $this->editingId = $location->id;
        $this->name = $location->name;
        $this->grid_square = $location->grid_square;
        $this->latitude = $location->latitude !== null ? (float) $location->latitude : null;
        $this->longitude = $location->longitude !== null ? (float) $location->longitude : null;
        $this->city = $location->city;
        $this->state = $location->state;
        $this->section_id = $location->section_id;
        $this->talk_in_frequency = $location->talk_in_frequency;
        $this->public_directions = $location->public_directions;
        $this->guestbook_detection_radius = $location->guestbook_detection_radius;
        $this->guestbook_local_subnets = $location->guestbook_local_subnets
            ? implode("\n", $location->guestbook_local_subnets)
            : null;
        $this->forgetLocationSuggestions();
        $this->showEditModal = true;
    }

    public function save(): void
    {
        $location = $this->editingId ? SavedLocation::findOrFail($this->editingId) : null;
        $location
            ? $this->authorize('update', $location)
            : $this->authorize('create', SavedLocation::class);

        $this->name = SavedLocation::tidyName($this->name);

        $validated = $this->validate();
        $validated['grid_square'] = filled($validated['grid_square'] ?? null) ? AdvancedContactFields::formatGrid(trim($validated['grid_square'])) : null;
        $validated['guestbook_local_subnets'] = SavedLocation::subnetsFromText($validated['guestbook_local_subnets'] ?? null);
        $validated['guestbook_detection_radius'] ??= 500;

        if ($location) {
            $location->update($validated);
        } else {
            SavedLocation::create($validated);
        }

        $this->showEditModal = false;
        $this->resetForm();
        unset($this->locations);

        $this->dispatch('toast', title: 'Saved', description: 'Location saved.', icon: 'phosphor-check-circle', css: 'alert-success');
    }

    public function delete(int $id): void
    {
        $location = SavedLocation::findOrFail($id);
        $this->authorize('delete', $location);

        $location->delete();
        unset($this->locations);

        $this->dispatch('toast', title: 'Deleted', description: "{$location->name} was deleted. Events that used it keep their location.", icon: 'phosphor-check-circle', css: 'alert-success');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', SavedLocation::uniqueNameRule($this->editingId)],
            ...SavedLocation::fieldRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            ...SavedLocation::fieldMessages(),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'grid_square' => 'grid square',
            'section_id' => 'section',
            'talk_in_frequency' => 'talk-in frequency',
            'public_directions' => 'directions',
            'guestbook_detection_radius' => 'detection radius',
            'guestbook_local_subnets' => 'local subnets',
        ];
    }

    private function resetForm(): void
    {
        $this->resetValidation();
        $this->reset([
            'editingId', 'name', 'grid_square', 'latitude', 'longitude', 'city', 'state',
            'section_id', 'talk_in_frequency', 'public_directions', 'guestbook_local_subnets',
        ]);
        $this->guestbook_detection_radius = 500;
        $this->forgetLocationSuggestions();
    }

    public function render(): View
    {
        return view('livewire.saved-locations.saved-locations-list')
            ->layout('layouts.app', ['title' => 'Saved Locations']);
    }
}
