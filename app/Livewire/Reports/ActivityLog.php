<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Reports;

use App\Models\ActivityLogNote;
use App\Models\AuditLog;
use App\Models\EventConfiguration;
use App\Models\OperationalPeriod;
use App\Models\Station;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Services\EventContextService;
use App\Services\IcsFormBuilder;
use App\Services\OperationalPeriodService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * ICS-214 Activity Log: pick a person or a station and an operational
 * period, read the log the app builds from what it already knows, add notes
 * by hand, and open FEMA's PDF.
 */
class ActivityLog extends Component
{
    private const DATETIME_LOCAL_FORMAT = 'Y-m-d H:i';

    /**
     * Whose log: "user:<id>" or "station:<id>".
     */
    #[Url(as: 'for')]
    public ?string $subject = null;

    /**
     * The operational period, or null for the whole event when it has none.
     */
    #[Url]
    public ?int $period = null;

    public string $noteTime = '';

    public string $noteText = '';

    public function mount(OperationalPeriodService $periods): void
    {
        Gate::authorize('view-reports');

        $config = $this->config;

        if ($config === null) {
            return;
        }

        if ($this->period === null || ! $this->periods->contains('id', $this->period)) {
            $this->period = $periods->current($config)->id;
        }

        $this->resetNoteForm();
    }

    #[Computed]
    public function config(): ?EventConfiguration
    {
        return app(EventContextService::class)->getEventConfiguration();
    }

    /**
     * The event's saved periods, for the period picker.
     *
     * @return Collection<int, array{id: int, name: string}>
     */
    #[Computed]
    public function periods(): Collection
    {
        if ($this->config === null) {
            return collect();
        }

        return app(OperationalPeriodService::class)->periods($this->config)
            ->map(fn (OperationalPeriod $period) => ['id' => $period->id, 'name' => "{$period->name} ({$period->timeRange()})"]);
    }

    /**
     * People and stations with a log, grouped for the picker.
     *
     * @return array<string, list<array{id: string, name: string}>>
     */
    #[Computed]
    public function subjectOptions(): array
    {
        if ($this->config === null) {
            return [];
        }

        $log = app(ActivityLogService::class);
        $builder = app(IcsFormBuilder::class);

        return array_filter([
            'People' => $log->people($this->config)
                ->map(fn (User $user) => ['id' => "user:{$user->id}", 'name' => $builder->personName($user)])
                ->values()
                ->all(),
            'Stations' => $log->stations($this->config)
                ->map(fn (Station $station) => ['id' => "station:{$station->id}", 'name' => $this->stationName($station)])
                ->values()
                ->all(),
        ]);
    }

    /**
     * The person or station picked, if it belongs to the event.
     */
    #[Computed]
    public function selected(): User|Station|null
    {
        if ($this->config === null || ! preg_match('/^(user|station):(\d+)$/', (string) $this->subject, $matches)) {
            return null;
        }

        if ($matches[1] === 'station') {
            return $this->config->stations()->find((int) $matches[2]);
        }

        return collect($this->subjectOptions['People'] ?? [])->contains('id', $this->subject)
            ? User::query()->find((int) $matches[2])
            : null;
    }

    #[Computed]
    public function operationalPeriod(): ?OperationalPeriod
    {
        return $this->config === null
            ? null
            : app(OperationalPeriodService::class)->resolve($this->config, $this->period);
    }

    /**
     * @return Collection<int, array{at: CarbonInterface, text: string, note: ?ActivityLogNote}>
     */
    #[Computed]
    public function entries(): Collection
    {
        if ($this->selected === null) {
            return collect();
        }

        return app(ActivityLogService::class)->entries($this->config, $this->selected, $this->operationalPeriod);
    }

    /**
     * Where the browser fetches the filled ICS-214's data.
     */
    #[Computed]
    public function pdfUrl(): ?string
    {
        if ($this->selected === null) {
            return null;
        }

        $query = [$this->selected instanceof Station ? 'station' : 'user' => $this->selected->id];

        if ($this->operationalPeriod?->exists) {
            $query['period'] = $this->operationalPeriod->id;
        }

        return route('reports.ics-214', $query);
    }

    public function updatedSubject(): void
    {
        $this->resetNoteForm();
    }

    public function addNote(): void
    {
        Gate::authorize('view-reports');

        $subject = $this->selected;

        if ($subject === null) {
            return;
        }

        $this->validate([
            'noteTime' => ['required', 'date'],
            'noteText' => ['required', 'string', 'max:500'],
        ], [], [
            'noteTime' => 'time',
            'noteText' => 'note',
        ]);

        $note = ActivityLogNote::create([
            'event_configuration_id' => $this->config->id,
            'user_id' => $subject instanceof User ? $subject->id : null,
            'station_id' => $subject instanceof Station ? $subject->id : null,
            'logged_at' => Carbon::parse($this->noteTime, localTimezone())->utc(),
            'note' => trim($this->noteText),
            'created_by_user_id' => auth()->id(),
        ]);

        AuditLog::log(action: 'activity_log_note.created', auditable: $note, newValues: $note->only(['user_id', 'station_id', 'logged_at', 'note']));

        $this->resetNoteForm();
        unset($this->entries);

        if (! $this->operationalPeriod->contains($note->logged_at) && $this->operationalPeriod->exists) {
            $this->dispatch('toast', title: 'Note added', description: 'The time you entered is outside the selected period.', icon: 'phosphor-info', css: 'alert-info');

            return;
        }

        $this->dispatch('toast', title: 'Note added', icon: 'phosphor-check-circle', css: 'alert-success');
    }

    public function deleteNote(int $noteId): void
    {
        Gate::authorize('view-reports');

        $note = ActivityLogNote::query()
            ->where('event_configuration_id', $this->config?->id)
            ->findOrFail($noteId);

        AuditLog::log(action: 'activity_log_note.deleted', auditable: $note, oldValues: $note->only(['user_id', 'station_id', 'logged_at', 'note']));

        $note->delete();
        unset($this->entries);

        $this->dispatch('toast', title: 'Note deleted', icon: 'phosphor-check-circle', css: 'alert-success');
    }

    public function stationName(Station $station): string
    {
        return collect([$station->name, $station->tactical_callsign])
            ->filter()
            ->unique(fn (string $part) => mb_strtolower($part))
            ->implode(' / ');
    }

    protected function resetNoteForm(): void
    {
        $this->noteTime = toLocalTime(appNow())->format(self::DATETIME_LOCAL_FORMAT);
        $this->noteText = '';
        $this->resetValidation();
    }

    public function render(): View
    {
        return view('livewire.reports.activity-log')
            ->layout('layouts.app')
            ->title('ICS-214 Activity Log');
    }
}
