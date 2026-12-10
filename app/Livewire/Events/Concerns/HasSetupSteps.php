<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Events\Concerns;

use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * Splits the event form into steps. Each step validates its own fields
 * before moving on, and a failed save jumps back to the first step with an
 * error. Editing an event opens every step so any one can be reached directly.
 */
trait HasSetupSteps
{
    /**
     * Step keys with their labels, in order.
     *
     * @var array<string, string>
     */
    private const SETUP_STEPS = [
        'event' => 'Event',
        'station' => 'Station',
        'power' => 'Power',
        'location' => 'Location',
        'visitors' => 'Visitors',
        'review' => 'Review',
    ];

    /**
     * Steps a callsign that shares another event's site skips: that event
     * owns the dates, location and visitor settings.
     *
     * @var list<string>
     */
    private const SITE_ENTRY_SKIPPED_STEPS = ['event', 'location', 'visitors'];

    /**
     * Fields each step owns. An entry ending in "_" matches every field with
     * that prefix; any other entry matches the field and its nested keys.
     *
     * @var array<string, list<string>>
     */
    private const STEP_FIELDS = [
        'event' => ['name', 'event_type_id', 'rules_version', 'year', 'start_time', 'end_time'],
        'station' => ['callsign', 'club_name', 'section_id', 'operating_class_id', 'transmitter_count', 'setup_started_early', 'siteCallsigns', 'aggregate_enabled', 'aggregate_requires_approval'],
        'power' => ['max_power_watts', 'uses_', 'has_gota_station', 'gota_callsign'],
        'location' => ['gridSquare', 'latitude', 'longitude', 'city', 'state', 'talk_in_frequency', 'saved_location_id', 'saveNewLocation', 'changedLocationChoice', 'newLocationName'],
        'visitors' => ['is_open_to_public', 'public_', 'guestbook_'],
        'review' => [],
    ];

    public string $step = 'event';

    /**
     * Position of the furthest step reached, which can be revisited from the
     * step list. Editing an event starts with every step reachable.
     */
    public int $furthestStep = 0;

    /**
     * Put the form on its first step. Called once the event has loaded, since
     * a site entry has fewer steps.
     */
    private function startSetupSteps(): void
    {
        $keys = array_keys($this->setupSteps);
        $this->step = $keys[0];
        $this->furthestStep = $this->mode === 'edit' ? count($keys) - 1 : 0;
    }

    /**
     * The steps this form shows, keyed by step with its label.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function setupSteps(): array
    {
        if (! $this->isSiteEntry) {
            return self::SETUP_STEPS;
        }

        return array_diff_key(self::SETUP_STEPS, array_flip(self::SITE_ENTRY_SKIPPED_STEPS));
    }

    /**
     * Position of the current step in the step list, from 0.
     */
    #[Computed]
    public function stepIndex(): int
    {
        $index = array_search($this->step, array_keys($this->setupSteps), true);

        return $index === false ? 0 : $index;
    }

    #[Computed]
    public function isLastStep(): bool
    {
        return $this->stepIndex === count($this->setupSteps) - 1;
    }

    /**
     * Validate the current step and move to the next one.
     */
    public function nextStep(): void
    {
        $this->normalizeFormInput();

        $rules = $this->rulesForStep($this->step);

        if ($rules !== []) {
            $this->validate($rules);
        }

        $this->showStep($this->stepIndex + 1);
    }

    /**
     * The form's submit action: save when editing or on the last step,
     * otherwise move to the next step, so Enter in a field never saves a
     * half-filled new event.
     */
    public function submitStep(): void
    {
        if ($this->mode === 'edit' || $this->isLastStep) {
            $this->save();

            return;
        }

        $this->nextStep();
    }

    public function previousStep(): void
    {
        $this->showStep($this->stepIndex - 1);
    }

    /**
     * Jump to a step already reached.
     */
    public function goToStep(string $step): void
    {
        $index = array_search($step, array_keys($this->setupSteps), true);

        if ($index === false || $index > $this->furthestStep) {
            return;
        }

        $this->showStep($index);
    }

    private function showStep(int $index): void
    {
        $keys = array_keys($this->setupSteps);
        $index = max(0, min($index, count($keys) - 1));

        $this->step = $keys[$index];
        $this->furthestStep = max($this->furthestStep, $index);
        unset($this->stepIndex, $this->isLastStep);

        $this->js("document.getElementById('setup-step-heading')?.focus({preventScroll: true}); window.scrollTo({top: 0, behavior: 'smooth'});");
    }

    /**
     * Save the event, and when that fails, show the first step with an error.
     */
    /**
     * Validates and saves the whole form; false when it was refused.
     */
    abstract protected function persist(): bool;

    private function persistFromAnyStep(): bool
    {
        try {
            $saved = $this->persist();
        } catch (ValidationException $exception) {
            $this->showFirstStepWithError(array_keys($exception->errors()));

            throw $exception;
        }

        if (! $saved) {
            $this->showFirstStepWithError($this->getErrorBag()->keys());
        }

        return $saved;
    }

    /**
     * @param  list<string>  $errorKeys
     */
    private function showFirstStepWithError(array $errorKeys): void
    {
        foreach (array_keys($this->setupSteps) as $index => $step) {
            foreach ($errorKeys as $key) {
                if ($this->stepOwnsField($step, $key)) {
                    $this->showStep($index);

                    return;
                }
            }
        }
    }

    /**
     * The validation rules for the fields on one step.
     *
     * @return array<string, mixed>
     */
    private function rulesForStep(string $step): array
    {
        return array_filter(
            $this->rules(),
            fn (string $field): bool => $this->stepOwnsField($step, $field),
            ARRAY_FILTER_USE_KEY,
        );
    }

    private function stepOwnsField(string $step, string $field): bool
    {
        foreach (self::STEP_FIELDS[$step] ?? [] as $owned) {
            $matches = str_ends_with($owned, '_')
                ? str_starts_with($field, $owned)
                : $field === $owned || str_starts_with($field, $owned.'.');

            if ($matches) {
                return true;
            }
        }

        return false;
    }
}
