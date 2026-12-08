<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Aggregate;

use App\Actions\Fortify\PasswordValidationRules;
use App\Livewire\Aggregate\Concerns\EditsHomeEntry;
use App\Livewire\Concerns\PrefillsFromCallsign;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\User;
use App\Services\AggregateEntryService;
use App\Services\HomeEntryNotifier;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The one-screen join page for members operating away from the club site
 * (ARRL Field Day aggregate club scoring). Someone without an account makes
 * one here in the same step. The club event's own settings decide who may
 * join, not the server's registration mode, so a club can keep general
 * sign-ups closed and still take its home members.
 */
class JoinClub extends Component
{
    use EditsHomeEntry;
    use PasswordValidationRules;
    use PrefillsFromCallsign;

    /**
     * Join attempts per IP per hour from people who aren't signed in.
     */
    public const RATE_LIMIT = 10;

    #[Locked]
    public string $token = '';

    public string $firstName = '';

    public string $lastName = '';

    public string $email = '';

    public string $password = '';

    public string $password_confirmation = '';

    /**
     * Honeypot field for bot detection (must remain empty).
     */
    public string $honeypot = '';

    public function mount(string $token): void
    {
        $this->token = $token;
        $club = $this->club;
        $user = Auth::user();

        if ($club === null) {
            return;
        }

        $this->sectionId = $club->eventConfiguration?->section_id;

        if ($user === null) {
            return;
        }

        if (app(AggregateEntryService::class)->entryFor($club, $user) !== null) {
            $this->redirectRoute('home-entry.show', navigate: true);

            return;
        }

        $this->entryCallsign = $user->call_sign ?? '';
    }

    /**
     * The club event this link joins, while it is taking home entries.
     */
    #[Computed]
    public function club(): ?Event
    {
        return app(AggregateEntryService::class)->clubForToken($this->token);
    }

    protected function clubEvent(): ?Event
    {
        return $this->club;
    }

    protected function editingConfiguration(): ?EventConfiguration
    {
        return null;
    }

    /**
     * @return array<string, 'first_name'|'last_name'|'full_name'|'license_class'>
     */
    protected function callsignPrefillFields(): array
    {
        return ['firstName' => 'first_name', 'lastName' => 'last_name'];
    }

    protected function shouldLookUpCallsign(): bool
    {
        return ! Auth::check();
    }

    public function join(): void
    {
        $club = $this->club;

        if ($club === null) {
            $this->addError('form', 'This link isn\'t taking new members right now.');

            return;
        }

        if ($this->honeypot !== '') {
            return;
        }

        $guest = ! Auth::check();
        $rateLimitKey = 'home-entry-join:'.request()->ip();

        if ($guest && RateLimiter::tooManyAttempts($rateLimitKey, self::RATE_LIMIT)) {
            $minutes = (int) ceil(RateLimiter::availableIn($rateLimitKey) / 60);

            throw ValidationException::withMessages([
                'form' => "Too many join attempts from this network. Try again in {$minutes} ".str('minute')->plural($minutes).'.',
            ]);
        }

        $this->entryCallsign = mb_strtoupper(trim($this->entryCallsign));
        $this->email = trim($this->email);

        $this->withValidator(fn (Validator $validator) => $validator->after(function (Validator $validator) use ($guest): void {
            $this->validateEntryAgainstClub($validator);

            if ($guest) {
                $this->validateNewAccount($validator);
            }
        }))->validate([
            ...$this->entryRules(),
            ...($guest ? $this->accountRules() : []),
        ], $this->entryMessages());

        if ($guest) {
            RateLimiter::hit($rateLimitKey, 3600);
        }

        $service = app(AggregateEntryService::class);

        [$user, $entry] = DB::transaction(function () use ($guest, $club, $service): array {
            $user = $guest ? $this->createAccount() : Auth::user();

            // A second tap, or another tab, may have joined already.
            if ($service->entryFor($club, $user) !== null) {
                return [$user, null];
            }

            return [$user, $service->createEntry($club, $user, $this->entryValues())];
        });

        if ($guest) {
            Auth::login($user, remember: true);
            session()->regenerate();
        }

        if ($entry !== null) {
            app(HomeEntryNotifier::class)->joined($club, $entry);
        }

        $this->redirectRoute('home-entry.show', navigate: true);
    }

    /**
     * @return array<string, mixed>
     */
    protected function accountRules(): array
    {
        return [
            'firstName' => ['required', 'string', 'max:255'],
            'lastName' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => $this->passwordRules(),
        ];
    }

    /**
     * A new account takes over a placeholder account a logger made for the
     * same call sign, but never a real one: that person signs in first.
     */
    protected function validateNewAccount(Validator $validator): void
    {
        $existing = $this->accountForCallsign();

        if ($existing !== null && ! $existing->is_ghost) {
            $validator->errors()->add('entryCallsign', 'An account already uses this call sign. Sign in, then open this link again.');
        }

        $emailTaken = User::query()
            ->whereRaw('lower(email) = ?', [mb_strtolower($this->email)])
            ->when($existing?->is_ghost, fn ($query) => $query->whereKeyNot($existing->id))
            ->exists();

        if ($emailTaken) {
            $validator->errors()->add('email', 'An account already uses this email address. Sign in, then open this link again.');
        }
    }

    private function accountForCallsign(): ?User
    {
        return User::query()->where('call_sign', $this->entryCallsign)->first();
    }

    /**
     * Make the member's account, or take over the placeholder one. The email
     * counts as confirmed and the account starts unlocked: the club's own
     * approval setting is what decides whether the entry counts.
     */
    private function createAccount(): User
    {
        $values = [
            'first_name' => trim($this->firstName),
            'last_name' => trim($this->lastName),
            'email' => $this->email,
            'password' => Hash::make($this->password),
            'email_verified_at' => now(),
            'is_ghost' => false,
            'account_locked_at' => null,
            'approval_requested_at' => null,
        ];

        $ghost = $this->accountForCallsign();

        if ($ghost?->is_ghost) {
            $ghost->update($values);
            $user = $ghost;
            AuditLog::log('user.ghost_claimed', auditable: $user, newValues: ['call_sign' => $user->call_sign, 'via' => 'home_entry_join']);
        } else {
            $user = User::create(['call_sign' => $this->entryCallsign, ...$values]);
            AuditLog::log('user.registered', auditable: $user, newValues: ['call_sign' => $user->call_sign, 'via' => 'home_entry_join']);
        }

        if ($user->roles()->doesntExist()) {
            $user->assignRole('Operator');
        }

        return $user;
    }

    public function render(): View
    {
        return view('livewire.aggregate.join-club')->layout('layouts.app', ['title' => 'Operate from home']);
    }
}
