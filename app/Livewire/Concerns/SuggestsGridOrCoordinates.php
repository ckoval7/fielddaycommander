<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Concerns;

use App\Support\SectionGeography;
use Livewire\Attributes\Locked;

/**
 * Fills in the grid square from the latitude and longitude, or the latitude
 * and longitude from the grid square, as people type.
 *
 * Like the callsign lookup, a field is only filled while it is blank or still
 * holds the form's last suggestion, so anything typed or loaded is kept. The
 * component needs public $latitude and $longitude properties and names its
 * grid square property in gridSquareProperty().
 */
trait SuggestsGridOrCoordinates
{
    /**
     * Values the form filled in itself, keyed by property.
     *
     * @var array<string, string|float>
     */
    #[Locked]
    public array $locationSuggestions = [];

    /**
     * Name of the component property that holds the grid square.
     */
    abstract protected function gridSquareProperty(): string;

    /**
     * Livewire calls this after any property changes.
     */
    public function updatedSuggestsGridOrCoordinates(string $property): void
    {
        $gridProperty = $this->gridSquareProperty();
        $filled = [];

        if ($property === $gridProperty) {
            $point = SectionGeography::gridPoint($this->{$gridProperty});

            $filled += $this->suggestLocationValue('latitude', $point !== null ? round($point[0], 4) : null);
            $filled += $this->suggestLocationValue('longitude', $point !== null ? round($point[1], 4) : null);
        }

        if (in_array($property, ['latitude', 'longitude'], true)) {
            $filled += $this->suggestLocationValue($gridProperty, SectionGeography::gridFromPoint($this->latitude, $this->longitude));
        }

        // Livewire leaves the focused input alone, so the page fills that one
        // itself (see resources/js/components/location-suggestions.js).
        if ($filled !== []) {
            $this->dispatch('location-suggested', values: $filled);
        }
    }

    /**
     * Whether a location field still holds the value the form filled in.
     */
    public function isLocationSuggestion(string $field): bool
    {
        // Compared as text: a suggested -73.0 comes back from the browser as -73.
        return isset($this->locationSuggestions[$field])
            && (string) $this->{$field} === (string) $this->locationSuggestions[$field];
    }

    /**
     * Forget earlier suggestions, for when the fields are loaded from elsewhere.
     */
    protected function forgetLocationSuggestions(): void
    {
        $this->locationSuggestions = [];
    }

    /**
     * Put a suggestion in a field that is blank or still holds the previous
     * suggestion. A null suggestion takes back the previous one.
     *
     * @return array<string, string|float> the value put in, keyed by field
     */
    private function suggestLocationValue(string $field, string|float|null $value): array
    {
        if (blank($this->{$field}) ? $value === null : ! $this->isLocationSuggestion($field)) {
            return [];
        }

        $this->{$field} = $value;

        if ($value === null) {
            unset($this->locationSuggestions[$field]);

            return [];
        }

        $this->locationSuggestions[$field] = $value;

        return [$field => $value];
    }
}
