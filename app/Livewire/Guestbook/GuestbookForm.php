<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Guestbook;

use App\Enums\PresenceType;
use App\Enums\VisitorCategory;
use App\Livewire\Concerns\PrefillsFromCallsign;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\GuestbookEntry;
use App\Services\EventContextService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class GuestbookForm extends Component
{
    use PrefillsFromCallsign;

    /**
     * Entries per IP per hour on a personal device.
     */
    public const RATE_LIMIT = 5;

    /**
     * Entries per IP per hour on a kiosk, where every visitor shares one browser.
     */
    public const KIOSK_RATE_LIMIT = 60;

    /**
     * Seconds the kiosk shows its thank-you screen before clearing for the next visitor.
     */
    public const KIOSK_THANK_YOU_SECONDS = 8;

    /**
     * Whether the form runs on a shared kiosk at the event site. A kiosk never
     * pre-fills or keeps a signed-in user's details, assumes visitors are there
     * in person, and returns to a blank form after each entry.
     */
    #[Locked]
    public bool $kiosk = false;

    /**
     * Visitor's name (first and last combined for simplicity).
     */
    public string $name = '';

    /**
     * Visitor's amateur radio callsign (optional).
     */
    public string $callsign = '';

    /**
     * Visitor's email address (optional).
     */
    public string $email = '';

    /**
     * Visitor's comments (optional).
     */
    public string $comments = '';

    /**
     * Presence type: 'in_person' or 'online'.
     */
    public string $presence_type = PresenceType::Online->value;

    /**
     * Visitor category for classification.
     */
    public string $visitor_category = VisitorCategory::GeneralPublic->value;

    /**
     * Honeypot field for bot detection (must remain empty).
     */
    public string $honeypot = '';

    /**
     * Whether to show the success message.
     */
    public bool $showSuccess = false;

    /**
     * The active event configuration.
     */
    public ?EventConfiguration $eventConfig = null;

    /**
     * Whether the visitor's browser reported a position within the detection
     * radius. Only reportPosition() sets it, from coordinates the server
     * measures itself; the browser can't set it directly.
     */
    #[Locked]
    public bool $nearEvent = false;

    /**
     * Mount the component and initialize form data.
     */
    public function mount(): void
    {
        // Only a running event, or one in its setup window, takes entries
        $this->eventConfig = app(EventContextService::class)->getOpenGuestbookEvent()?->eventConfiguration;

        if ($this->kiosk) {
            $this->presence_type = PresenceType::InPerson->value;

            return;
        }

        if ($this->onEventNetwork) {
            $this->presence_type = PresenceType::InPerson->value;
        }

        // Pre-fill form if user is authenticated
        if (auth()->check()) {
            $user = auth()->user();
            $this->name = trim(($user->first_name ?? '').' '.($user->last_name ?? ''));
            $this->callsign = $user->call_sign ?? '';
            $this->email = $user->email ?? '';
        }
    }

    /**
     * @return array<string, 'full_name'>
     */
    protected function callsignPrefillFields(): array
    {
        return ['name' => 'full_name'];
    }

    /**
     * Get the event location data for geolocation detection.
     *
     * @return array{latitude: float|null, longitude: float|null, radius: int}
     */
    #[Computed]
    public function eventLocation(): array
    {
        return [
            'latitude' => $this->eventConfig?->latitude,
            'longitude' => $this->eventConfig?->longitude,
            'radius' => $this->eventConfig?->guestbook_detection_radius ?? 500,
        ];
    }

    /**
     * Check if event has location configured for geolocation detection.
     */
    #[Computed]
    public function hasEventLocation(): bool
    {
        return $this->eventConfig?->latitude !== null
            && $this->eventConfig?->longitude !== null;
    }

    /**
     * Whether the guestbook lists local subnets that put a visitor at the event.
     */
    #[Computed]
    public function hasLocalSubnets(): bool
    {
        return ($this->eventConfig?->guestbookSubnets() ?? []) !== [];
    }

    /**
     * Whether this request comes from one of the guestbook's local subnets.
     * Uses the client address as Laravel resolves it, which trusts forwarded
     * headers only from the configured trusted proxies.
     */
    #[Computed]
    public function onEventNetwork(): bool
    {
        return $this->eventConfig?->guestbookSubnetsInclude(request()->ip()) ?? false;
    }

    /**
     * How a visitor who isn't confirmed at the event can still sign in person.
     */
    #[Computed]
    public function inPersonHint(): string
    {
        return $this->hasLocalSubnets
            ? 'To sign in person, connect to the event network or allow location access and tap Check location again.'
            : 'To sign in person, allow location access and tap Check location again.';
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    #[Computed]
    public function visitorCategories(): array
    {
        return VisitorCategory::options();
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    #[Computed]
    public function presenceTypes(): array
    {
        return PresenceType::options();
    }

    /**
     * Update presence type from Alpine.js geolocation detection.
     */
    public function setPresenceType(string $type): void
    {
        if (PresenceType::tryFrom($type)) {
            $this->presence_type = $type;
        }
    }

    /**
     * Clear the default presence so the visitor must choose one when the
     * browser can't detect location (e.g. the site is served over plain HTTP).
     */
    public function clearPresenceType(): void
    {
        $this->presence_type = '';
    }

    /**
     * Measure the position the visitor's browser reported against the event
     * location and pick In Person or Online from it.
     *
     * @return array{distance: int, near: bool}|null Null when there is nothing to measure against
     */
    public function reportPosition(float $latitude, float $longitude): ?array
    {
        if ($this->kiosk || abs($latitude) > 90 || abs($longitude) > 180) {
            return null;
        }

        $distance = $this->eventConfig?->distanceToEventInMeters($latitude, $longitude);

        if ($distance === null) {
            return null;
        }

        $this->nearEvent = $distance <= ($this->eventConfig->guestbook_detection_radius ?? 500);
        $this->presence_type = $this->nearEvent ? PresenceType::InPerson->value : PresenceType::Online->value;

        return ['distance' => (int) round($distance), 'near' => $this->nearEvent];
    }

    /**
     * The browser couldn't report a position (blocked, unavailable or timed out).
     */
    public function locationUnavailable(): void
    {
        $this->nearEvent = false;
        $this->presence_type = PresenceType::Online->value;
    }

    /**
     * Save the guestbook entry.
     */
    public function save(): void
    {
        // Check honeypot - reject if filled (likely a bot)
        if (! empty($this->honeypot)) {
            // Silently fail for bots - don't give them feedback
            $this->showSuccess = true;

            return;
        }

        // Check if guestbook is enabled
        if (! $this->eventConfig || ! $this->eventConfig->guestbook_enabled) {
            $this->addError('form', 'The guestbook is not accepting entries. Check back later.');

            return;
        }

        // Check rate limit (per IP per hour)
        [$rateLimitKey, $maxEntries] = $this->kiosk
            ? ['guestbook-kiosk-entry:'.request()->ip(), self::KIOSK_RATE_LIMIT]
            : ['guestbook-entry:'.request()->ip(), self::RATE_LIMIT];

        if (RateLimiter::tooManyAttempts($rateLimitKey, $maxEntries)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);
            $minutes = ceil($seconds / 60);

            throw ValidationException::withMessages([
                'form' => "Too many entries. Please try again in {$minutes} ".str('minute')->plural($minutes).'.',
            ]);
        }

        // Validate the form
        $validated = $this->validate();

        if ($validated['presence_type'] === PresenceType::InPerson->value && ! $this->canSignInPerson()) {
            $this->addError('presence_type', $this->inPersonRefusal());

            return;
        }

        // Parse the name into first and last
        $nameParts = $this->parseFullName($validated['name']);

        // Create the guestbook entry
        $entry = GuestbookEntry::create([
            'event_configuration_id' => $this->eventConfig->id,
            'user_id' => $this->kiosk ? null : auth()->id(),
            'first_name' => $nameParts['first_name'],
            'last_name' => $nameParts['last_name'],
            'callsign' => ! empty($validated['callsign']) ? strtoupper($validated['callsign']) : null,
            'email' => $validated['email'] ?: null,
            'comments' => $validated['comments'] ?: null,
            'presence_type' => $validated['presence_type'],
            'visitor_category' => $validated['visitor_category'],
            'ip_address' => request()->ip(),
            'is_verified' => false,
        ]);

        AuditLog::log(
            action: 'guestbook.entry.signed',
            auditable: $entry,
            newValues: [
                'name' => trim("{$entry->first_name} {$entry->last_name}"),
                'callsign' => $entry->callsign,
                'presence_type' => $entry->presence_type,
                'visitor_category' => $entry->visitor_category,
            ],
        );

        // Hit the rate limiter
        RateLimiter::hit($rateLimitKey, 3600); // 1 hour decay

        // Show success message
        $this->showSuccess = true;

        // Reset the form for another entry
        $this->resetFormFields();

        // Emit event for GuestbookList to refresh
        $this->dispatch('guestbook-entry-created');
    }

    /**
     * Whether this visitor may sign as In Person.
     *
     * With no coordinates and no local subnets there is nothing to check, so
     * the visitor's choice stands. Otherwise a visitor on a listed subnet
     * always may, and so may one whose browser placed them within the
     * detection radius. A kiosk never asks for location, so it must be on a
     * listed subnet when the event lists any. Browsers only share location
     * over HTTPS, so on a plain-HTTP site with coordinates but no subnets
     * there is no way to check, and the visitor's choice stands.
     */
    protected function canSignInPerson(): bool
    {
        if (! $this->hasEventLocation && ! $this->hasLocalSubnets) {
            return true;
        }

        if ($this->onEventNetwork) {
            return true;
        }

        if ($this->kiosk) {
            return ! $this->hasLocalSubnets;
        }

        if ($this->nearEvent) {
            return true;
        }

        return ! $this->hasLocalSubnets && ! request()->isSecure();
    }

    /**
     * Why an In Person entry was refused, and what to do about it.
     */
    protected function inPersonRefusal(): string
    {
        if ($this->kiosk) {
            return 'This kiosk is off the event network and can\'t take In Person entries. Ask an organizer to add its network under Local Subnets in Guestbook Settings.';
        }

        if (! $this->hasEventLocation) {
            return 'Your visit couldn\'t be confirmed. Connect to the event network to sign in person, or choose Online.';
        }

        return 'Your visit couldn\'t be confirmed. '.$this->inPersonHint.' You can also choose Online.';
    }

    /**
     * Reset the form to allow another entry.
     */
    public function resetFormFields(): void
    {
        // Keep name/callsign/email if logged in user, otherwise reset
        if ($this->kiosk || ! auth()->check()) {
            $this->name = '';
            $this->callsign = '';
            $this->email = '';
        }

        $this->comments = '';
        $this->visitor_category = VisitorCategory::GeneralPublic->value;
        $this->honeypot = '';

        if ($this->kiosk || $this->onEventNetwork) {
            $this->presence_type = PresenceType::InPerson->value;
        }
    }

    /**
     * Hide the success message and allow another submission.
     */
    public function hideSuccess(): void
    {
        $this->showSuccess = false;
    }

    /**
     * Parse a full name into first and last name parts.
     *
     * @return array{first_name: string, last_name: string}
     */
    protected function parseFullName(string $fullName): array
    {
        $parts = preg_split('/\s+/', trim($fullName), 2);

        return [
            'first_name' => $parts[0] ?? '',
            'last_name' => $parts[1] ?? '',
        ];
    }

    /**
     * Get the validation rules.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'callsign' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'comments' => ['nullable', 'string', 'max:500'],
            'presence_type' => ['required', Rule::enum(PresenceType::class)],
            'visitor_category' => ['required', Rule::enum(VisitorCategory::class)],
            'honeypot' => ['max:0'],
        ];
    }

    /**
     * Get custom validation messages.
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'name.required' => 'Please enter your name.',
            'presence_type.required' => 'Please choose In Person or Online.',
            'visitor_category.required' => 'Please choose an option under “I am visiting as”.',
            'honeypot.max' => 'Form submission failed.',
        ];
    }

    /**
     * Render the component.
     */
    public function render(): View
    {
        return view('livewire.guestbook.guestbook-form');
    }
}
