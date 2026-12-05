<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Equipment;

use App\Models\AuditLog;
use App\Models\Band;
use App\Models\Equipment;
use App\Models\Organization;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

class EquipmentForm extends Component
{
    use AuthorizesRequests, WithFileUploads;

    // Modal state
    public bool $showModal = false;

    // Equipment being edited (null for create mode)
    #[Locked]
    public ?int $equipmentId = null;

    // Is this club equipment?
    #[Locked]
    public bool $isClubEquipment = false;

    /**
     * A page on this site to go back to after saving, such as the station
     * form that sent the user here to add a radio.
     */
    #[Locked]
    public ?string $returnTo = null;

    // Manager for club equipment
    public ?int $managed_by_user_id = null;

    // Owner for "on behalf of" creation
    public ?int $owner_user_id = null;

    // Form fields
    public string $make = '';

    public string $model = '';

    public string $type = 'radio';

    public ?string $description = null;

    public ?string $serial_number = null;

    public ?float $value_usd = null;

    public ?string $emergency_contact_phone = null;

    public ?int $power_output_watts = null;

    public ?string $notes = null;

    public array $tags = [];

    public string $tagsInput = '';

    public array $selectedBands = [];

    // Photo handling
    public ?TemporaryUploadedFile $photo = null;

    #[Locked]
    public ?string $existingPhotoPath = null;

    public function mount(?Equipment $equipment = null): void
    {
        $this->returnTo = self::safeReturnPath(request()->query('return'));

        if ($equipment) {
            $this->equipmentId = $equipment->id;
            $this->isClubEquipment = (bool) $equipment->owner_organization_id;
            $this->loadEquipment();
            $this->authorize('update', $equipment);
        } else {
            // Read club parameter from query string
            $this->isClubEquipment = (bool) request()->query('club', false);
            if ($this->isClubEquipment) {
                // Verify user has permission to create club equipment
                $this->authorize('edit-any-equipment');
            } else {
                $this->authorize('create', Equipment::class);

                // Allow managers to create equipment on behalf of another user
                if (auth()->user()->can('edit-any-equipment')) {
                    $forUser = request()->query('for_user');
                    $this->owner_user_id = ($forUser && User::where('id', (int) $forUser)->exists())
                        ? (int) $forUser
                        : auth()->id();
                } else {
                    $this->owner_user_id = auth()->id();
                }
            }
        }
    }

    private function loadEquipment(): void
    {
        $equipment = Equipment::with('bands')->findOrFail($this->equipmentId);

        $this->make = $equipment->make ?? '';
        $this->model = $equipment->model ?? '';
        $this->type = $equipment->type;
        $this->description = $equipment->description;
        $this->serial_number = $equipment->serial_number;
        $this->value_usd = $equipment->value_usd ? (float) $equipment->value_usd : null;
        $this->emergency_contact_phone = $equipment->emergency_contact_phone;
        $this->power_output_watts = $equipment->power_output_watts;
        $this->notes = $equipment->notes;
        $this->tags = $equipment->tags ?? [];
        $this->tagsInput = implode(',', $equipment->tags ?? []);
        $this->selectedBands = $equipment->bands->pluck('id')->toArray();
        $this->existingPhotoPath = $equipment->photo_path;
        $this->managed_by_user_id = $equipment->managed_by_user_id;
    }

    public function updatedPhoto(): void
    {
        $this->validateOnly('photo');
    }

    #[Computed]
    public function bands()
    {
        return Band::orderBy('sort_order')->get();
    }

    #[Computed]
    public function equipmentTypes(): array
    {
        return Equipment::typeOptions();
    }

    #[Computed]
    public function availableManagers()
    {
        // Get users with manage-event-equipment permission (Event Managers)
        return User::permission('manage-event-equipment')
            ->excludeSystem()
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->map(fn ($user) => [
                'id' => $user->id,
                'name' => $user->full_name === $user->call_sign
                    ? $user->call_sign
                    : $user->full_name.' ('.$user->call_sign.')',
            ]);
    }

    #[Computed]
    public function availableOwners()
    {
        if (! auth()->user()->can('edit-any-equipment')) {
            return collect();
        }

        return User::query()
            ->where(fn ($query) => $query->excludeSystem()->orWhereKey($this->owner_user_id))
            ->orderBy('call_sign')
            ->get()
            ->map(fn ($user) => [
                'id' => $user->id,
                'name' => $user->full_name === $user->call_sign
                    ? $user->call_sign
                    : $user->call_sign.', '.$user->full_name,
            ]);
    }

    public function save()
    {
        $existingEquipment = $this->authorizeSave();

        $validated = $this->validate();

        $tags = $this->parseTags();
        $photoPath = $this->resolvePhotoPath($existingEquipment);

        // Prepare equipment data
        $equipmentData = [
            'make' => $validated['make'],
            'model' => $validated['model'],
            'type' => $validated['type'],
            'description' => $validated['description'],
            'serial_number' => $validated['serial_number'],
            'value_usd' => $validated['value_usd'],
            'emergency_contact_phone' => $validated['emergency_contact_phone'],
            'power_output_watts' => $validated['power_output_watts'],
            'notes' => $validated['notes'],
            'tags' => $tags,
            'photo_path' => $photoPath,
        ];

        // Set ownership based on type (club vs personal)
        if ($this->isClubEquipment) {
            // Get default organization from settings
            $organizationId = Setting::get('default_organization_id');
            $equipmentData['owner_organization_id'] = $organizationId;
            $equipmentData['owner_user_id'] = null;
            $equipmentData['managed_by_user_id'] = $this->managed_by_user_id;
        } else {
            $equipmentData['owner_user_id'] = auth()->user()->can('edit-any-equipment')
                ? $this->owner_user_id
                : auth()->id();
            $equipmentData['owner_organization_id'] = null;
            $equipmentData['managed_by_user_id'] = null;
        }

        if ($existingEquipment) {
            // Update existing equipment
            $equipment = $existingEquipment;

            $oldEquipValues = [
                'make' => $equipment->make,
                'model' => $equipment->model,
                'type' => $equipment->type,
                'description' => $equipment->description,
                'serial_number' => $equipment->serial_number,
                'power_output_watts' => $equipment->power_output_watts,
            ];

            // Don't override owner for existing equipment
            unset($equipmentData['owner_user_id']);
            unset($equipmentData['owner_organization_id']);

            $equipment->update($equipmentData);

            $newEquipValues = array_filter([
                'make' => $equipment->make,
                'model' => $equipment->model,
                'type' => $equipment->type,
                'description' => $equipment->description,
                'serial_number' => $equipment->serial_number,
                'power_output_watts' => $equipment->power_output_watts,
            ], fn ($value, $key) => $value !== $oldEquipValues[$key], ARRAY_FILTER_USE_BOTH);

            $oldEquipValues = array_intersect_key($oldEquipValues, $newEquipValues);

            if (! empty($newEquipValues)) {
                AuditLog::log(
                    action: 'equipment.updated',
                    auditable: $equipment,
                    oldValues: $oldEquipValues,
                    newValues: $newEquipValues,
                );
            }
        } else {
            // Create new equipment
            $equipment = Equipment::create($equipmentData);

            AuditLog::log(
                action: 'equipment.created',
                auditable: $equipment,
                newValues: [
                    'make' => $equipment->make,
                    'model' => $equipment->model,
                    'type' => $equipment->type,
                ]
            );
        }

        // Sync bands
        $equipment->bands()->sync($validated['selectedBands'] ?? []);

        // Success notification
        $this->dispatch('toast', [
            'title' => 'Success',
            'description' => $this->equipmentId ? 'Equipment updated.' : 'Equipment added.',
            'icon' => 'phosphor-check-circle',
            'css' => 'alert-success',
        ]);

        return $this->redirect($this->redirectRouteAfterSave(), navigate: true);
    }

    /**
     * Re-check the permissions mount() enforced, since every Livewire request
     * is a fresh entry point. Returns the equipment being edited, if any.
     */
    private function authorizeSave(): ?Equipment
    {
        if ($this->equipmentId) {
            $equipment = Equipment::findOrFail($this->equipmentId);
            $this->authorize('update', $equipment);

            return $equipment;
        }

        if ($this->isClubEquipment) {
            $this->authorize('edit-any-equipment');
        } else {
            $this->authorize('create', Equipment::class);
        }

        return null;
    }

    /**
     * Split the comma-separated tags input into a trimmed, non-empty list.
     *
     * @return list<string>
     */
    private function parseTags(): array
    {
        if (empty($this->tagsInput)) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $this->tagsInput))
        ));
    }

    /**
     * Store a newly uploaded photo, replacing any previous one, and return the
     * path to persist. Falls back to the existing path when no upload occurred.
     * The previous path always comes from the database record, never the client.
     */
    private function resolvePhotoPath(?Equipment $existingEquipment): ?string
    {
        $currentPhotoPath = $existingEquipment?->photo_path;

        if (! $this->photo) {
            return $currentPhotoPath;
        }

        if ($currentPhotoPath && Storage::disk('public')->exists($currentPhotoPath)) {
            Storage::disk('public')->delete($currentPhotoPath);
        }

        return $this->photo->store('equipment-photos', 'public');
    }

    /**
     * Pick the list the user should land on after saving.
     */
    private function redirectRouteAfterSave(): string
    {
        if ($this->returnTo !== null) {
            return url($this->returnTo);
        }

        if ($this->isClubEquipment) {
            return route('equipment.club');
        }

        if (! $this->equipmentId && auth()->user()->can('edit-any-equipment') && $this->owner_user_id !== auth()->id()) {
            return route('equipment.all');
        }

        return route('equipment.index');
    }

    /**
     * A path on this site, or null for anything that could leave it
     * ("//host", "/\\host", full URLs).
     */
    private static function safeReturnPath(mixed $path): ?string
    {
        if (! is_string($path) || preg_match('#^/(?![/\\\\])[\\w\\-./]*$#', $path) !== 1) {
            return null;
        }

        return $path;
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->resetForm();
    }

    public function resetForm(): void
    {
        $this->reset([
            'equipmentId',
            'make',
            'model',
            'type',
            'description',
            'serial_number',
            'value_usd',
            'emergency_contact_phone',
            'power_output_watts',
            'notes',
            'tags',
            'tagsInput',
            'selectedBands',
            'photo',
            'existingPhotoPath',
            'owner_user_id',
        ]);

        $this->type = 'radio'; // Reset to default
    }

    protected function rules(): array
    {
        return [
            'make' => ['required', 'string', 'max:255'],
            'model' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:'.implode(',', Equipment::typeKeys())],
            'description' => ['nullable', 'string', 'max:5000'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'value_usd' => ['nullable', 'numeric', 'min:0'],
            'emergency_contact_phone' => ['nullable', 'string'],
            'power_output_watts' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'tagsInput' => ['nullable', 'string'],
            'selectedBands' => ['nullable', 'array'],
            'selectedBands.*' => ['exists:bands,id'],
            'photo' => ['nullable', 'image', 'max:5120'], // 5MB max
            'managed_by_user_id' => ['nullable', 'exists:users,id'],
            'owner_user_id' => [! $this->isClubEquipment && ! $this->equipmentId ? 'required' : 'nullable', 'exists:users,id'],
        ];
    }

    protected function messages(): array
    {
        return [
            'make.required' => 'Please enter the equipment make.',
            'model.required' => 'Please enter the equipment model.',
            'type.required' => 'Please select an equipment type.',
            'type.in' => 'Select a valid equipment type.',
            'value_usd.min' => 'The value must be at least $0.',
            'power_output_watts.min' => 'Power output must be at least 1 watt.',
            'power_output_watts.max' => 'Power output cannot exceed 10,000 watts.',
            'photo.image' => 'The file must be an image.',
            'photo.max' => 'The photo must be 5 MB or smaller.',
        ];
    }

    public function render(): View
    {
        return view('livewire.equipment.equipment-form')->layout('layouts.app', ['title' => 'Equipment']);
    }

    /**
     * Get friendly field names for validation messages.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'value_usd' => 'value (USD)',
            'power_output_watts' => 'power output',
            'owner_user_id' => 'owner',
            'managed_by_user_id' => 'manager',
            'selectedBands.*' => 'band',
        ];
    }
}
