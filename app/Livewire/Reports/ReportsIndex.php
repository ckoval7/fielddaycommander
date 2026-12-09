<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Reports;

use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\Section;
use App\Models\Setting;
use App\Models\ShiftAssignment;
use App\Services\EventContextService;
use App\Services\GotaCertificateService;
use App\Support\EventSections;
use App\Support\VolunteerHours;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;

class ReportsIndex extends Component
{
    public ?Event $event = null;

    public function mount(EventContextService $eventContext): void
    {
        $this->event = $eventContext->getContextEvent();
        $this->event?->load(['eventConfiguration.section', 'eventConfiguration.operatingClass']);
    }

    protected function config(): ?EventConfiguration
    {
        return $this->event?->eventConfiguration;
    }

    /**
     * Whether to offer the ARRL Field Day submission sheet for this event.
     *
     * Winter Field Day has no equivalent form, so the card is hidden rather
     * than producing a document WFDA does not accept.
     */
    #[Computed]
    public function showsArrlSubmissionSheet(): bool
    {
        return app(EventContextService::class)
            ->getEventConfiguration()?->usesArrlSubmissionSheet() ?? false;
    }

    /**
     * Whether to offer the Winter Field Day event summary PDF.
     *
     * It stands in for the ARRL submission sheet on rulebooks that do not use it.
     */
    #[Computed]
    public function showsWfdEventSummary(): bool
    {
        $config = app(EventContextService::class)->getEventConfiguration();

        return $config !== null && ! $config->usesArrlSubmissionSheet();
    }

    /**
     * Contacts that earn no points and are left out of the Cabrillo log until
     * someone fixes them (missing band or mode, or outside the event window).
     */
    #[Computed]
    public function contactsNeedingAttentionCount(): int
    {
        if (! $this->config()) {
            return 0;
        }

        return $this->config()->contacts()->needsAttention($this->config()->event)->count();
    }

    /**
     * @return array<int, array{hour: string, total: int, cw: int, phone: int, digital: int}>
     */
    #[Computed]
    public function qsoRateByHour(): array
    {
        if (! $this->config()) {
            return [];
        }

        $contacts = $this->config()->contacts()
            ->notDuplicate()
            ->with('mode')
            ->orderBy('qso_time')
            ->get();

        if ($contacts->isEmpty()) {
            return [];
        }

        $firstHour = $contacts->first()->qso_time->copy()->startOfHour();
        $lastHour = $contacts->last()->qso_time->copy()->startOfHour();

        $grouped = $contacts->groupBy(fn ($c) => $c->qso_time->format('Y-m-d H:00'));

        $rows = [];
        $cursor = $firstHour->copy();

        while ($cursor <= $lastHour) {
            $key = $cursor->format('Y-m-d H:00');
            $hour = $grouped->get($key, collect());

            $rows[] = [
                'hour' => $cursor->format('Y-m-d H:i').' UTC',
                'total' => $hour->count(),
                'cw' => $hour->filter(fn ($c) => $c->mode?->category === 'CW')->count(),
                'phone' => $hour->filter(fn ($c) => $c->mode?->category === 'Phone')->count(),
                'digital' => $hour->filter(fn ($c) => $c->mode?->category === 'Digital')->count(),
            ];

            $cursor->addHour();
        }

        return $rows;
    }

    /**
     * @return array<int, array{call_sign: string, name: string, total_logged: int, valid_qsos: int, duplicates: int}>
     */
    #[Computed]
    public function operatorSummary(): array
    {
        if (! $this->config()) {
            return [];
        }

        return Contact::where('event_configuration_id', $this->config()->id)
            ->whereNotNull('logger_user_id')
            ->whereHas('logger', fn ($q) => $q->excludeSystem())
            ->selectRaw('logger_user_id,
                count(*) as total_logged,
                sum(case when is_duplicate = 0 then 1 else 0 end) as valid_qsos,
                sum(case when is_duplicate = 1 then 1 else 0 end) as duplicates')
            ->groupBy('logger_user_id')
            ->with('logger')
            ->get()
            ->map(fn ($row) => [
                'call_sign' => $row->logger?->call_sign ?? '—',
                'name' => trim(($row->logger?->first_name ?? '').' '.($row->logger?->last_name ?? '')),
                'total_logged' => (int) $row->total_logged,
                'valid_qsos' => (int) $row->valid_qsos,
                'duplicates' => (int) $row->duplicates,
            ])
            ->sortByDesc('valid_qsos')
            ->values()
            ->all();
    }

    /**
     * People who operated the GOTA station, for printing their certificates.
     *
     * @return list<array{key: string, name: string, first_name: string, callsign: ?string, contact_count: int}>
     */
    #[Computed]
    public function gotaOperators(): array
    {
        if (! $this->config()) {
            return [];
        }

        return app(GotaCertificateService::class)->operators($this->config());
    }

    /**
     * What the share dialog needs for one GOTA operator's certificate, or
     * null when that operator has none.
     *
     * @return array{url: string, operator: string, filename: string, name: string, subject: string, body: string, can_email: bool}|null
     */
    public function gotaCertificateShare(string $operatorKey): ?array
    {
        Gate::authorize('view-reports');

        $operator = $this->gotaOperator($operatorKey);

        if ($operator === null) {
            return null;
        }

        return [
            ...app(GotaCertificateService::class)->share(
                $this->config(),
                route('reports.gota-certificates', ['operator' => $operator['key']]),
                $operator['name'],
                $operator['first_name'],
                $operator['contact_count'],
            ),
            // Tells the dialog to name the operator when it sends.
            'operator' => $operator['key'],
        ];
    }

    /**
     * Emails one GOTA operator's certificate, PDF attached, from the app's
     * mail server.
     *
     * @return array{ok: bool, message: string}
     */
    public function emailGotaCertificate(string $email, string $operatorKey): array
    {
        Gate::authorize('view-reports');

        $operator = $this->gotaOperator($operatorKey);

        if ($operator === null) {
            return ['ok' => false, 'message' => 'This operator doesn’t have any contacts on a certificate yet.'];
        }

        return app(GotaCertificateService::class)->email($this->config(), $operator['key'], $operator['first_name'], $email);
    }

    /**
     * @return array{key: string, name: string, first_name: string, callsign: ?string, contact_count: int}|null
     */
    private function gotaOperator(string $operatorKey): ?array
    {
        return collect($this->gotaOperators)->firstWhere('key', $operatorKey);
    }

    /**
     * @return array<int, array{code: string, name: string, count: int}>
     */
    #[Computed]
    public function sectionCounts(): array
    {
        if (! $this->config()) {
            return [];
        }

        $rows = Contact::where('event_configuration_id', $this->config()->id)
            ->notDuplicate()
            ->whereNotNull('section_id')
            ->selectRaw('section_id, count(*) as contact_count')
            ->groupBy('section_id')
            ->with('section')
            ->get();

        // Fold WFD-only codes into the section the event counts them as, so
        // this list agrees with the dashboard and the section map.
        $grouped = $rows->groupBy(fn ($row) => EventSections::countedCode($row->section?->code ?? '?', $this->event));
        $names = Section::whereIn('code', $grouped->keys())->pluck('name', 'code');

        return $grouped
            ->map(fn ($sectionRows, $code) => [
                'code' => $code,
                'name' => $names[$code] ?? $sectionRows->first()->section?->name ?? 'Unknown',
                'count' => (int) $sectionRows->sum('contact_count'),
            ])
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    #[Computed]
    public function volunteerHoursMode(): string
    {
        return Setting::get('volunteer_hours_mode', VolunteerHours::MODE_SUM);
    }

    /**
     * @return array{hours_worked: float, hours_signed_up: float, volunteer_count: int}
     */
    #[Computed]
    public function volunteerHoursTotals(): array
    {
        $rows = $this->volunteerHours;

        return [
            'hours_worked' => round(array_sum(array_column($rows, 'hours_worked')), 1),
            'hours_signed_up' => round(array_sum(array_column($rows, 'hours_signed_up')), 1),
            'volunteer_count' => count($rows),
        ];
    }

    /**
     * @return array<int, array{user_id: int, name: string, hours_worked: float, hours_signed_up: float}>
     */
    #[Computed]
    public function volunteerHours(): array
    {
        if (! $this->config()) {
            return [];
        }

        $mode = $this->volunteerHoursMode;

        $scheduleConfigId = $this->event->scheduleConfiguration()?->id ?? $this->config()->id;

        $assignments = ShiftAssignment::query()
            ->whereHas('shift', fn ($q) => $q->where('event_configuration_id', $scheduleConfigId))
            ->where('status', '!=', ShiftAssignment::STATUS_NO_SHOW)
            ->with(['shift', 'user'])
            ->get();

        return $assignments
            ->groupBy('user_id')
            ->map(function ($group) use ($mode) {
                $user = $group->first()->user;
                $name = trim(($user?->first_name ?? '').' '.($user?->last_name ?? ''));

                $worked = $mode === VolunteerHours::MODE_WALL_CLOCK
                    ? VolunteerHours::wallClockHoursWorked($group)
                    : VolunteerHours::sumHoursWorked($group);

                $scheduled = $mode === VolunteerHours::MODE_WALL_CLOCK
                    ? VolunteerHours::wallClockHoursScheduled($group)
                    : VolunteerHours::sumHoursScheduled($group);

                return [
                    'user_id' => $group->first()->user_id,
                    'name' => $name !== '' ? $name : ($user?->call_sign ?? '—'),
                    'hours_worked' => $worked,
                    'hours_signed_up' => $scheduled,
                ];
            })
            ->sortBy([
                ['hours_worked', 'desc'],
                ['name', 'asc'],
            ])
            ->values()
            ->all();
    }

    public function render(): View
    {
        return view('livewire.reports.index')->layout('layouts.app', ['title' => 'Reports']);
    }
}
