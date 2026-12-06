<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A site's location details kept for reuse across events. The event form
 * copies these values into the event's configuration, so editing a saved
 * location later never changes a past event.
 */
class SavedLocation extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * The location fields a saved location carries, all of which also exist
     * on event_configurations under the same names.
     *
     * @var list<string>
     */
    public const array LOCATION_FIELDS = [
        'grid_square',
        'latitude',
        'longitude',
        'city',
        'state',
        'section_id',
        'talk_in_frequency',
        'public_directions',
        'guestbook_detection_radius',
        'guestbook_local_subnets',
    ];

    protected $fillable = [
        'name',
        'grid_square',
        'latitude',
        'longitude',
        'city',
        'state',
        'section_id',
        'talk_in_frequency',
        'public_directions',
        'guestbook_detection_radius',
        'guestbook_local_subnets',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'guestbook_detection_radius' => 'integer',
            'guestbook_local_subnets' => 'array',
        ];
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function eventConfigurations(): HasMany
    {
        return $this->hasMany(EventConfiguration::class);
    }

    /**
     * A one-line summary of where this is, for lists and pickers.
     */
    public function summary(): string
    {
        $place = collect([$this->city, $this->state])->filter()->implode(', ');

        return collect([$place, $this->grid_square])->filter()->implode(' · ');
    }

    /**
     * Validation rules for the location fields, keyed by column name. They
     * match the event form's rules for the same fields.
     *
     * @return array<string, array<int, mixed>>
     */
    /**
     * A name with outer spaces trimmed and inner runs of spaces collapsed.
     */
    public static function tidyName(?string $name): ?string
    {
        $tidy = trim((string) preg_replace('/\s+/u', ' ', (string) $name));

        return $tidy === '' ? null : $tidy;
    }

    /**
     * Whether another saved location already uses this name, ignoring case.
     */
    public static function nameTaken(?string $name, ?int $ignoreId = null): bool
    {
        $tidy = self::tidyName($name);

        if ($tidy === null) {
            return false;
        }

        return self::query()
            ->whereRaw('lower(name) = ?', [mb_strtolower($tidy)])
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();
    }

    /**
     * Validation rule refusing a name another saved location already uses.
     */
    public static function uniqueNameRule(?int $ignoreId = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($ignoreId): void {
            if (self::nameTaken(is_string($value) ? $value : null, $ignoreId)) {
                $fail('A saved location already has that name. Pick another name.');
            }
        };
    }

    public static function fieldRules(): array
    {
        return [
            'grid_square' => ['nullable', 'string', 'max:6', 'regex:/^[A-R]{2}[0-9]{2}([A-X]{2})?$/i'],
            'latitude' => ['nullable', 'numeric', 'min:-90', 'max:90'],
            'longitude' => ['nullable', 'numeric', 'min:-180', 'max:180'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'size:2', 'alpha'],
            'section_id' => ['nullable', 'exists:sections,id'],
            'talk_in_frequency' => ['nullable', 'string', 'max:50'],
            'public_directions' => ['nullable', 'string', 'max:1000'],
            'guestbook_detection_radius' => ['nullable', 'integer', 'min:100', 'max:2000'],
            'guestbook_local_subnets' => [
                'nullable',
                'string',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $error = self::invalidSubnetMessage($value);

                    if ($error !== null) {
                        $fail($error);
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function fieldMessages(): array
    {
        return [
            'grid_square.regex' => 'Grid square must be a valid Maidenhead locator (e.g. DM79 or DM79ab).',
            'latitude.min' => 'Latitude must be between -90 and 90 degrees.',
            'latitude.max' => 'Latitude must be between -90 and 90 degrees.',
            'longitude.min' => 'Longitude must be between -180 and 180 degrees.',
            'longitude.max' => 'Longitude must be between -180 and 180 degrees.',
            'state.size' => 'State / Province must be a 2-letter abbreviation (e.g. MD, CA).',
            'state.alpha' => 'State / Province must be a 2-letter abbreviation (e.g. MD, CA).',
            'guestbook_detection_radius.min' => 'Detection radius must be at least 100 meters.',
            'guestbook_detection_radius.max' => 'Detection radius cannot exceed 2000 meters.',
        ];
    }

    /**
     * Split a textarea of subnets (one per line) into a list, or null when empty.
     *
     * @return list<string>|null
     */
    public static function subnetsFromText(?string $text): ?array
    {
        $lines = array_values(array_filter(
            array_map('trim', explode("\n", (string) $text)),
            fn (string $line): bool => $line !== '',
        ));

        return $lines === [] ? null : $lines;
    }

    /**
     * The first problem with a textarea of subnets, or null when every line is valid.
     */
    public static function invalidSubnetMessage(?string $text): ?string
    {
        foreach (self::subnetsFromText($text) ?? [] as $line) {
            if (! self::isValidSubnet($line)) {
                return "\"{$line}\" isn't a valid network. Use CIDR notation, such as 192.168.1.0/24 or fd00::/64.";
            }
        }

        return null;
    }

    /**
     * Whether a line is an IPv4 or IPv6 network in CIDR notation, or a single address.
     */
    public static function isValidSubnet(string $line): bool
    {
        [$address, $prefix] = array_pad(explode('/', trim($line), 2), 2, null);

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $maxPrefix = 32;
        } elseif (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $maxPrefix = 128;
        } else {
            return false;
        }

        return $prefix === null || (ctype_digit($prefix) && (int) $prefix <= $maxPrefix);
    }
}
