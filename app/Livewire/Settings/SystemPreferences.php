<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Settings;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\Setting;
use App\Services\CallsignLookupService;
use App\Services\UpdateCheckService;
use App\Support\VolunteerHours;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Component;

class SystemPreferences extends Component
{
    public string $timezone = 'America/New_York';

    public string $date_format = 'Y-m-d';

    public string $time_format = 'H:i:s';

    public ?string $contact_email = null;

    public ?string $api_key = null;

    public int $post_event_grace_period_days = 30;

    public bool $enable_ics213 = false;

    public bool $callsign_lookup = true;

    public bool $update_check = true;

    public string $volunteer_hours_mode = VolunteerHours::MODE_SUM;

    public string $organization_name = '';

    public ?string $organization_callsign = null;

    public ?string $organization_email = null;

    public ?string $organization_phone = null;

    /**
     * Runs on every request, so actions stay gated even though the settings
     * page also opens for users who can only manage roles.
     */
    public function boot(): void
    {
        Gate::authorize('manage-settings');
    }

    public function mount(): void
    {
        $this->timezone = Setting::get('timezone', 'America/New_York');
        $this->date_format = Setting::get('date_format', 'Y-m-d');
        $savedTimeFormat = Setting::get('time_format', 'H:i:s');
        $this->time_format = match ($savedTimeFormat) {
            'H:i' => 'H:i:s',
            'h:i A' => 'h:i:s A',
            default => $savedTimeFormat,
        };
        $this->contact_email = Setting::get('contact_email');
        $this->api_key = Setting::get('callsign_api_key');
        $this->post_event_grace_period_days = (int) Setting::get('post_event_grace_period_days', 30);
        $this->enable_ics213 = Setting::getBoolean('enable_ics213', false);
        $this->callsign_lookup = CallsignLookupService::isEnabled();
        $this->update_check = Setting::getBoolean(UpdateCheckService::SETTING_KEY, true);
        $this->volunteer_hours_mode = Setting::get('volunteer_hours_mode', VolunteerHours::MODE_SUM);

        $this->loadOrganization();
    }

    protected function loadOrganization(): void
    {
        $orgId = Setting::get('default_organization_id');
        $org = $orgId ? Organization::find($orgId) : Organization::active()->first();

        if ($org) {
            $this->organization_name = $org->name;
            $this->organization_callsign = $org->callsign;
            $this->organization_email = $org->email;
            $this->organization_phone = $org->phone;
        }
    }

    public function save(): void
    {
        $callsign = mb_strtoupper(trim((string) $this->organization_callsign));
        $this->organization_callsign = $callsign !== '' ? $callsign : null;

        $this->validate([
            'timezone' => ['required', 'string', 'timezone:all'],
            'date_format' => ['required', 'string', 'in:Y-m-d,m/d/Y,d/m/Y'],
            'time_format' => ['required', 'string', 'in:H:i:s,h:i:s A'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'api_key' => ['nullable', 'string', 'max:255'],
            'post_event_grace_period_days' => ['required', 'integer', 'min:0', 'max:365'],
            'organization_name' => ['required', 'string', 'max:255'],
            'organization_callsign' => ['nullable', 'string', 'max:20', 'regex:/^[A-Z0-9]{3,10}$/'],
            'organization_email' => ['nullable', 'email', 'max:255'],
            'organization_phone' => ['nullable', 'string', 'max:20'],
            'volunteer_hours_mode' => ['required', Rule::in([VolunteerHours::MODE_SUM, VolunteerHours::MODE_WALL_CLOCK])],
        ], [
            'organization_name.required' => 'An organization name is required.',
            'organization_callsign.regex' => 'Enter a callsign with 3–10 letters and numbers.',
        ]);

        $oldValues = [
            'timezone' => Setting::get('timezone'),
            'date_format' => Setting::get('date_format'),
            'time_format' => Setting::get('time_format'),
            'post_event_grace_period_days' => Setting::get('post_event_grace_period_days'),
            'volunteer_hours_mode' => Setting::get('volunteer_hours_mode'),
            'callsign_lookup' => CallsignLookupService::isEnabled(),
            'update_check' => Setting::getBoolean(UpdateCheckService::SETTING_KEY, true),
        ];

        Setting::set('timezone', $this->timezone);
        Setting::set('date_format', $this->date_format);
        Setting::set('time_format', $this->time_format);
        Setting::set('datetime_format', $this->date_format.' '.$this->time_format);

        Setting::set('contact_email', $this->contact_email ?: null);
        Setting::set('callsign_api_key', $this->api_key ?: null);

        Setting::set('post_event_grace_period_days', $this->post_event_grace_period_days);
        Setting::set('enable_ics213', $this->enable_ics213 ? '1' : '0');
        Setting::set(CallsignLookupService::SETTING_KEY, $this->callsign_lookup ? '1' : '0');
        if (UpdateCheckService::isAllowed()) {
            Setting::set(UpdateCheckService::SETTING_KEY, $this->update_check ? '1' : '0');
        }
        Setting::set('volunteer_hours_mode', $this->volunteer_hours_mode);

        $this->saveOrganization();

        AuditLog::log('settings.updated', oldValues: $oldValues, newValues: [
            'timezone' => $this->timezone,
            'date_format' => $this->date_format,
            'time_format' => $this->time_format,
            'post_event_grace_period_days' => $this->post_event_grace_period_days,
            'volunteer_hours_mode' => $this->volunteer_hours_mode,
            'callsign_lookup' => $this->callsign_lookup,
            'update_check' => $this->update_check,
        ]);

        $this->dispatch('notify', title: 'Success', description: 'System preferences saved.');
    }

    protected function saveOrganization(): void
    {
        $orgId = Setting::get('default_organization_id');
        $org = $orgId ? Organization::find($orgId) : Organization::active()->first();

        if (! $org) {
            $org = new Organization;
        }

        $oldOrgValues = [
            'name' => $org->name,
            'callsign' => $org->callsign,
            'email' => $org->email,
            'phone' => $org->phone,
        ];

        $org->fill([
            'name' => $this->organization_name,
            'callsign' => $this->organization_callsign,
            'email' => $this->organization_email,
            'phone' => $this->organization_phone,
        ]);
        $org->save();

        if (! $orgId) {
            Setting::set('default_organization_id', $org->id);
        }

        if ($oldOrgValues !== $org->only(['name', 'callsign', 'email', 'phone'])) {
            AuditLog::log('organization.updated', oldValues: $oldOrgValues, newValues: [
                'name' => $org->name,
                'callsign' => $org->callsign,
                'email' => $org->email,
                'phone' => $org->phone,
            ]);
        }
    }

    public function getDateFormatsProperty(): array
    {
        return [
            ['id' => 'Y-m-d', 'name' => 'YYYY-MM-DD (ISO 8601)'],
            ['id' => 'm/d/Y', 'name' => 'MM/DD/YYYY (US Format)'],
            ['id' => 'd/m/Y', 'name' => 'DD/MM/YYYY (EU Format)'],
        ];
    }

    public function getTimeFormatsProperty(): array
    {
        return [
            ['id' => 'H:i:s', 'name' => '24-hour (HH:MM:SS)'],
            ['id' => 'h:i:s A', 'name' => '12-hour (HH:MM:SS AM/PM)'],
        ];
    }

    public function getPreviewProperty(): string
    {
        try {
            return now()->timezone($this->timezone ?: 'UTC')->format($this->date_format.' '.$this->time_format);
        } catch (\Exception $e) {
            return 'Invalid format';
        }
    }

    public function render()
    {
        return view('livewire.settings.system-preferences');
    }

    /**
     * Get friendly field names for validation messages.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'post_event_grace_period_days' => 'post-event grace period',
            'api_key' => 'API key',
        ];
    }
}
