<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Equipment\Concerns;

use App\Models\Equipment;
use App\Models\EquipmentEvent;
use App\Models\Event;
use App\Services\EquipmentCommitmentGuard;
use App\Services\EventContextService;
use Carbon\Carbon;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;

/**
 * Shared equipment commitment management for equipment list components.
 *
 * Provides commit-to-event, status changes, delivery notes, bulk commit,
 * and bulk selection. Each consuming component implements the abstract
 * methods to control authorization and ownership scoping.
 */
trait ManagesEquipmentCommitments
{
    // Commit modal
    public bool $showCommitModal = false;

    public ?int $commitEquipmentId = null;

    public ?int $commitEventId = null;

    public ?string $commitExpectedDeliveryAt = null;

    public ?string $commitDeliveryNotes = null;

    // Commitment details modal
    public bool $showDetailsModal = false;

    public ?EquipmentEvent $detailCommitment = null;

    // Notes modal
    public bool $showNotesModal = false;

    public ?int $updateNoteId = null;

    public ?string $tempNotes = null;

    /** @var array<int> */
    public array $selectedIds = [];

    // Bulk commit modal
    public bool $showBulkCommitModal = false;

    public ?int $bulkCommitEventId = null;

    public ?string $bulkCommitExpectedDeliveryAt = null;

    public ?string $bulkCommitDeliveryNotes = null;

    private const PERMISSION_ERROR = 'You do not have permission to modify this commitment.';

    /**
     * Authorize the current user for commit/status/notes actions.
     *
     * Throw an authorization exception if the user lacks permission.
     * For user-owned equipment this is a no-op (ownership is checked
     * via canManageCommitment instead). For club equipment this gates
     * on the edit-any-equipment permission.
     */
    abstract protected function authorizeCommitAction(): void;

    /**
     * Check whether the authenticated user can manage a specific commitment.
     *
     * For user-owned equipment: true when the equipment belongs to the user.
     * For club equipment: true when the equipment is org-owned and user
     * has the edit-any-equipment permission.
     */
    abstract protected function canManageCommitment(EquipmentEvent $commitment): bool;

    /**
     * Return a validation closure for the commitEquipmentId field.
     *
     * The closure receives ($attribute, $value, $fail) and should call
     * $fail() when the equipment does not belong to this list's scope.
     */
    abstract protected function commitEquipmentValidationRule(): Closure;

    /**
     * Scope a set of equipment IDs to those manageable in this context.
     *
     * For user equipment: filters to owner_user_id = auth()->id().
     * For club equipment: filters to owner_organization_id IS NOT NULL.
     */
    abstract protected function scopeSelectedEquipment(array $ids): EloquentCollection;

    /**
     * Get events that are in progress or still to come.
     */
    #[Computed]
    public function upcomingEvents(): Collection
    {
        return Event::query()
            ->with('eventConfiguration')
            ->notEnded()
            ->orderBy('start_time')
            ->get();
    }

    /**
     * Event options for the commit modals, labelled with the callsign so
     * events at the same site can be told apart.
     *
     * @return array<int, array{value: int, label: string}>
     */
    #[Computed]
    public function commitEventOptions(): array
    {
        $guard = app(EquipmentCommitmentGuard::class);

        return $this->upcomingEvents
            ->map(fn (Event $event) => ['value' => $event->id, 'label' => $guard->eventLabel($event)])
            ->values()
            ->all();
    }

    /**
     * Pick the default event for the commit modals.
     *
     * Prefers the event the user is working with when it can still be
     * committed to; otherwise a currently active event (now falls within
     * its start/end window), then the next upcoming event.
     */
    private function defaultCommitEventId(): ?int
    {
        $events = $this->upcomingEvents;

        $contextEventId = app(EventContextService::class)->getContextEvent()?->id;

        if ($contextEventId !== null && $events->contains('id', $contextEventId)) {
            return $contextEventId;
        }

        $active = $events->first(fn (Event $e) => $e->start_time <= appNow() && $e->end_time >= appNow());

        return $active?->id ?? $events->first()?->id;
    }

    /**
     * Open modal to commit a specific equipment item to an event.
     */
    public function openCommitModal(int $equipmentId): void
    {
        $this->authorizeCommitAction();

        $this->commitEquipmentId = $equipmentId;
        $this->commitEventId = $this->defaultCommitEventId();
        $this->commitExpectedDeliveryAt = null;
        $this->commitDeliveryNotes = null;
        $this->showCommitModal = true;
    }

    /**
     * Create a new EquipmentEvent commitment.
     */
    public function commitEquipment(): void
    {
        $this->authorizeCommitAction();

        $event = Event::find($this->commitEventId);

        $this->validate([
            'commitEquipmentId' => [
                'required',
                'exists:equipment,id',
                $this->commitEquipmentValidationRule(),
            ],
            'commitEventId' => [
                'required',
                'exists:events,id',
            ],
            'commitExpectedDeliveryAt' => array_filter([
                'nullable',
                'date',
                $event ? "before_or_equal:{$event->end_time}" : null,
            ]),
            'commitDeliveryNotes' => [
                'nullable',
                'string',
                'max:500',
            ],
        ]);

        if ($overlap = app(EquipmentCommitmentGuard::class)->overlapMessage($this->commitEquipmentId, $event)) {
            $this->addError('commitEquipmentId', $overlap);

            return;
        }

        EquipmentEvent::updateOrCreate(
            [
                'equipment_id' => $this->commitEquipmentId,
                'event_id' => $this->commitEventId,
            ],
            [
                'status' => 'committed',
                'committed_at' => now(),
                'expected_delivery_at' => $this->commitExpectedDeliveryAt ? Carbon::parse($this->commitExpectedDeliveryAt) : null,
                'delivery_notes' => $this->commitDeliveryNotes,
                'status_changed_at' => now(),
                'status_changed_by_user_id' => auth()->id(),
            ]
        );

        $this->dispatch('notify', title: 'Success', description: 'Equipment committed to event.', type: 'success');
        $this->warnAboutSiblingCommitments([$this->commitEquipmentId], $event);

        $this->showCommitModal = false;
        $this->commitEquipmentId = null;
        $this->commitEventId = null;
        $this->commitExpectedDeliveryAt = null;
        $this->commitDeliveryNotes = null;

        unset($this->equipment);
    }

    /**
     * Open modal to view full commitment details.
     */
    public function openDetailsModal(int $commitmentId): void
    {
        $commitment = EquipmentEvent::with([
            'equipment.bands',
            'equipment.owner',
            'event',
            'station',
            'assignedBy',
            'statusChangedBy',
        ])->findOrFail($commitmentId);

        if (! $this->canManageCommitment($commitment)) {
            $this->dispatch('notify', title: 'Error', description: self::PERMISSION_ERROR, type: 'error');

            return;
        }

        $this->detailCommitment = $commitment;
        $this->showDetailsModal = true;
    }

    /**
     * Change equipment commitment status.
     */
    public function changeStatus(int $commitmentId, string $newStatus): void
    {
        $this->authorizeCommitAction();

        $commitment = EquipmentEvent::with('equipment')->findOrFail($commitmentId);

        if (! $this->canManageCommitment($commitment)) {
            $this->dispatch('notify', title: 'Error', description: self::PERMISSION_ERROR, type: 'error');

            return;
        }

        if ($commitment->changeStatus($newStatus, auth()->user())) {
            $statusLabel = ucfirst(str_replace('_', ' ', $newStatus));
            $this->dispatch('notify', title: 'Success', description: "Status changed to {$statusLabel}.", type: 'success');
            $this->showDetailsModal = false;
            unset($this->equipment);
        } else {
            $this->dispatch('notify', title: 'Error', description: 'Select a valid status.', type: 'error');
        }
    }

    /**
     * Open modal to update delivery notes for a commitment.
     */
    public function openNotesModal(int $commitmentId): void
    {
        $this->authorizeCommitAction();

        $commitment = EquipmentEvent::with('equipment')->findOrFail($commitmentId);

        if (! $this->canManageCommitment($commitment)) {
            $this->dispatch('notify', title: 'Error', description: self::PERMISSION_ERROR, type: 'error');

            return;
        }

        $this->updateNoteId = $commitmentId;
        $this->tempNotes = $commitment->delivery_notes;
        $this->showNotesModal = true;
    }

    /**
     * Save the notes modal's delivery notes to the commitment it was opened for.
     */
    public function updateNotes(): void
    {
        $this->authorizeCommitAction();

        $this->validate([
            'updateNoteId' => ['required', 'integer'],
            'tempNotes' => ['nullable', 'string', 'max:500'],
        ]);

        $commitment = EquipmentEvent::with('equipment')->findOrFail($this->updateNoteId);

        if (! $this->canManageCommitment($commitment)) {
            $this->dispatch('notify', title: 'Error', description: self::PERMISSION_ERROR, type: 'error');

            return;
        }

        $commitment->update([
            'delivery_notes' => $this->tempNotes,
        ]);

        $this->dispatch('notify', title: 'Success', description: 'Delivery notes saved.', type: 'success');
        $this->showNotesModal = false;
        $this->updateNoteId = null;
        $this->tempNotes = null;
        unset($this->equipment);
    }

    /**
     * Select all equipment IDs on the current page.
     */
    public function selectAll(): void
    {
        $this->selectedIds = $this->equipment->pluck('id')->toArray();
    }

    /**
     * Clear the current selection.
     */
    public function deselectAll(): void
    {
        $this->selectedIds = [];
    }

    /**
     * Open the bulk commit modal and reset its fields.
     */
    public function openBulkCommitModal(): void
    {
        $this->authorizeCommitAction();

        $this->bulkCommitEventId = $this->defaultCommitEventId();
        $this->bulkCommitExpectedDeliveryAt = null;
        $this->bulkCommitDeliveryNotes = null;
        $this->showBulkCommitModal = true;
    }

    /**
     * Bulk commit selected equipment items to an event.
     *
     * Aborts entirely if any item has an overlapping commitment, naming the
     * refused items. Commitments to sibling events at the same site are
     * allowed and only produce a warning.
     */
    public function bulkCommitEquipment(): void
    {
        $this->authorizeCommitAction();

        $event = Event::find($this->bulkCommitEventId);

        $this->validate([
            'bulkCommitEventId' => ['required', 'exists:events,id'],
            'bulkCommitExpectedDeliveryAt' => array_filter([
                'nullable',
                'date',
                $event ? "before_or_equal:{$event->end_time}" : null,
            ]),
            'bulkCommitDeliveryNotes' => ['nullable', 'string', 'max:500'],
        ]);

        $equipmentItems = $this->scopeSelectedEquipment($this->selectedIds);

        $refusal = $this->bulkCommitRefusal($equipmentItems, $event);

        if ($refusal !== null) {
            $this->addError('bulkCommit', $refusal);

            return;
        }

        foreach ($equipmentItems as $equipment) {
            EquipmentEvent::updateOrCreate(
                [
                    'equipment_id' => $equipment->id,
                    'event_id' => $this->bulkCommitEventId,
                ],
                [
                    'status' => 'committed',
                    'committed_at' => now(),
                    'expected_delivery_at' => $this->bulkCommitExpectedDeliveryAt ? Carbon::parse($this->bulkCommitExpectedDeliveryAt) : null,
                    'delivery_notes' => $this->bulkCommitDeliveryNotes,
                    'status_changed_at' => now(),
                    'status_changed_by_user_id' => auth()->id(),
                ]
            );
        }

        $count = $equipmentItems->count();
        $this->dispatch('notify', title: 'Success', description: $count.' '.str('item')->plural($count).' committed to event.', type: 'success');
        $this->warnAboutSiblingCommitments($equipmentItems->pluck('id')->all(), $event);

        $this->showBulkCommitModal = false;
        $this->bulkCommitEventId = null;
        $this->bulkCommitExpectedDeliveryAt = null;
        $this->bulkCommitDeliveryNotes = null;
        $this->selectedIds = [];

        unset($this->equipment);
    }

    /**
     * Explain why a bulk commit is refused, or null when every item is free.
     *
     * Names the items already committed to this event and those committed to
     * another event at the same time.
     *
     * @param  iterable<int, Equipment>  $equipmentItems
     */
    private function bulkCommitRefusal(iterable $equipmentItems, Event $event): ?string
    {
        $guard = app(EquipmentCommitmentGuard::class);
        $alreadyHere = [];
        $conflicting = [];

        foreach ($equipmentItems as $equipment) {
            if (! $this->hasOverlappingCommitment($equipment->id, $event)) {
                continue;
            }

            $name = trim("{$equipment->make} {$equipment->model}");

            if ($guard->isCommittedTo($equipment->id, $event)) {
                $alreadyHere[] = $name;
            } else {
                $conflicting[] = $name;
            }
        }

        $reasons = array_filter([
            $alreadyHere !== [] ? 'already committed to this event: '.implode(', ', $alreadyHere) : null,
            $conflicting !== [] ? 'already committed to another event at the same time: '.implode(', ', $conflicting) : null,
        ]);

        if ($reasons === []) {
            return null;
        }

        return 'Nothing was committed. These items are '.implode('; and these are ', $reasons).'. Clear them from the selection and try again.';
    }

    /**
     * Check if equipment has an overlapping commitment for the given event.
     *
     * Commitments to events at the same site (linked events) don't count;
     * those only produce a warning.
     */
    private function hasOverlappingCommitment(int $equipmentId, Event $event): bool
    {
        return app(EquipmentCommitmentGuard::class)->hasOverlappingCommitment($equipmentId, $event);
    }

    /**
     * Warn when committed equipment is also committed to a sibling event.
     *
     * @param  array<int, int>  $equipmentIds
     */
    private function warnAboutSiblingCommitments(array $equipmentIds, ?Event $event): void
    {
        $message = $event ? app(EquipmentCommitmentGuard::class)->siblingCommitmentWarning($equipmentIds, $event) : null;

        if ($message !== null) {
            $this->dispatch('notify', title: 'Heads up', description: $message, type: 'warning');
        }
    }

    /**
     * Get friendly field names for validation messages.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'commitEquipmentId' => 'equipment',
            'commitEventId' => 'event',
            'commitExpectedDeliveryAt' => 'expected delivery date',
            'commitDeliveryNotes' => 'delivery notes',
            'bulkCommitEventId' => 'event',
            'bulkCommitExpectedDeliveryAt' => 'expected delivery date',
            'bulkCommitDeliveryNotes' => 'delivery notes',
        ];
    }
}
