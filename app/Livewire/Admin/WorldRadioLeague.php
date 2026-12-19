<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Admin;

use App\Jobs\UploadToWorldRadioLeague;
use App\Models\AuditLog;
use App\Models\EventConfiguration;
use App\Models\WorldRadioLeagueConnection;
use App\Models\WorldRadioLeagueContactSync;
use App\Models\WorldRadioLeagueUpload;
use App\Services\EventContextService;
use App\Services\WorldRadioLeague\LiveSync;
use App\Services\WorldRadioLeague\WorldRadioLeagueAccount;
use App\Services\WorldRadioLeague\WorldRadioLeagueException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Connects the current event entry to a World Radio League account, picks
 * the logbook, uploads the whole log, and turns live sync on or off.
 */
class WorldRadioLeague extends Component
{
    public string $apiKey = '';

    public string $logbookId = '';

    /** @var array<string, string> Logbook id => name, as WRL last listed them */
    #[Locked]
    public array $logbookOptions = [];

    #[Locked]
    public ?int $eventConfigId = null;

    public bool $changingKey = false;

    public function mount(EventContextService $events): void
    {
        $this->authorize('edit-events');

        $this->eventConfigId = $events->getEventConfiguration()?->id;
        $this->logbookId = (string) ($this->connection()?->logbook_id ?? '');
    }

    public function connect(WorldRadioLeagueAccount $account): void
    {
        $config = $this->config();
        $this->validate(['apiKey' => ['required', 'string', 'max:200']], [], ['apiKey' => 'API key']);

        try {
            $connection = $account->connect($config, $this->apiKey);
        } catch (WorldRadioLeagueException $e) {
            $this->addError('apiKey', WorldRadioLeagueException::describe($e->errorCode, $e->getMessage()));

            return;
        }

        AuditLog::log('world_radio_league.connected', auditable: $connection, newValues: [
            'environment' => data_get($connection->account, 'environment'),
        ]);

        $this->reset('apiKey', 'changingKey');
        $this->logbookId = (string) ($connection->logbook_id ?? '');
        $this->loadLogbooks($account);
    }

    public function loadLogbooks(WorldRadioLeagueAccount $account): void
    {
        $connection = $this->requireConnection();

        try {
            $this->logbookOptions = $account->logbooks($connection);
        } catch (WorldRadioLeagueException $e) {
            $this->addError('logbookId', WorldRadioLeagueException::describe($e->errorCode, $e->getMessage()));

            return;
        }

        if ($this->logbookId === '') {
            $default = data_get($connection->account, 'defaultLogbook.logbookId');
            $this->logbookId = is_string($default) && isset($this->logbookOptions[$default]) ? $default : '';
        }
    }

    public function chooseLogbook(WorldRadioLeagueAccount $account): void
    {
        $connection = $this->requireConnection();
        $this->validate(['logbookId' => ['required', 'string', 'in:'.implode(',', array_keys($this->logbookOptions))]], [
            'logbookId.required' => 'Choose a logbook.',
            'logbookId.in' => 'Choose a logbook from the list.',
        ]);

        $this->switchLogbook($connection, fn () => $account->useLogbook($connection, $this->logbookId, $this->logbookOptions[$this->logbookId]));
    }

    public function createLogbook(WorldRadioLeagueAccount $account): void
    {
        $connection = $this->requireConnection();

        $this->switchLogbook($connection, fn () => $account->createEventLogbook($connection));
    }

    public function uploadLog(): void
    {
        $connection = $this->requireConnection();

        if ($connection->logbook_id === null) {
            $this->addError('upload', 'Choose or create a logbook before you upload the log.');

            return;
        }

        if ($this->latestUpload()?->isFinished() === false) {
            return;
        }

        $upload = WorldRadioLeagueUpload::create([
            'event_configuration_id' => $connection->event_configuration_id,
            'user_id' => Auth::id(),
            'status' => WorldRadioLeagueUpload::STATUS_PREPARING,
        ]);

        AuditLog::log('world_radio_league.uploaded', auditable: $upload);

        UploadToWorldRadioLeague::dispatch($upload->id);
    }

    public function toggleLiveSync(): void
    {
        $connection = $this->requireConnection();

        if ($connection->logbook_id === null) {
            $this->addError('liveSync', 'Choose or create a logbook before you turn on live sync.');

            return;
        }

        $connection->update([
            'live_sync_enabled' => ! $connection->live_sync_enabled,
            'paused_until' => null,
        ]);

        AuditLog::log($connection->live_sync_enabled ? 'world_radio_league.live_sync_on' : 'world_radio_league.live_sync_off', auditable: $connection);
    }

    public function disconnect(): void
    {
        $connection = $this->requireConnection();

        AuditLog::log('world_radio_league.disconnected', auditable: $connection);

        $connection->delete();
        $this->reset('logbookId', 'logbookOptions', 'apiKey', 'changingKey');
    }

    /**
     * Polled while an upload runs or live sync is on.
     */
    public function refreshStatus(): void
    {
        // Re-renders with fresh status.
    }

    public function render(): View
    {
        $connection = $this->connection();
        $config = $this->eventConfigId !== null ? EventConfiguration::with('event')->find($this->eventConfigId) : null;

        return view('livewire.admin.world-radio-league', [
            'config' => $config,
            'connection' => $connection,
            'upload' => $this->latestUpload(),
            'counts' => $connection?->live_sync_enabled || $connection?->last_synced_at !== null ? $this->syncCounts($connection) : null,
            'suggestedLogbookName' => $config !== null ? app(WorldRadioLeagueAccount::class)->eventLogbookName($config) : null,
        ])->layout('components.layouts.app');
    }

    /**
     * @param  callable(): void  $change
     */
    private function switchLogbook(WorldRadioLeagueConnection $connection, callable $change): void
    {
        $previous = $connection->logbook_id;

        try {
            $change();
        } catch (WorldRadioLeagueException $e) {
            $this->addError('logbookId', WorldRadioLeagueException::describe($e->errorCode, $e->getMessage()));

            return;
        }

        $connection->refresh();

        // Contacts sent to the old logbook stay there; WRL can't move them.
        // Start over so live sync sends everything to the new one.
        if ($previous !== null && $previous !== $connection->logbook_id) {
            WorldRadioLeagueContactSync::where('event_configuration_id', $connection->event_configuration_id)->delete();
        }

        $this->logbookId = (string) $connection->logbook_id;
        $this->logbookOptions[$this->logbookId] = (string) $connection->logbook_name;

        AuditLog::log('world_radio_league.logbook_chosen', auditable: $connection, newValues: ['logbook_name' => $connection->logbook_name]);
    }

    /**
     * @return array{total: int, sent: int, waiting: int, skipped: int, refused: int}
     */
    private function syncCounts(WorldRadioLeagueConnection $connection): array
    {
        $configId = $connection->event_configuration_id;

        $settled = DB::table('world_radio_league_contact_syncs as wrl')
            ->join('contacts', 'contacts.id', '=', 'wrl.contact_id')
            ->where('wrl.event_configuration_id', $configId)
            ->whereNull('contacts.deleted_at')
            ->where('contacts.is_duplicate', false)
            ->whereColumn('contacts.updated_at', 'wrl.contact_updated_at')
            ->selectRaw('SUM(CASE WHEN wrl.wrl_contact_id IS NOT NULL THEN 1 ELSE 0 END) as sent')
            ->selectRaw('SUM(CASE WHEN wrl.skipped_reason = ? THEN 1 ELSE 0 END) as skipped', [WorldRadioLeagueContactSync::SKIPPED_BAND])
            ->selectRaw('SUM(CASE WHEN wrl.skipped_reason = ? THEN 1 ELSE 0 END) as refused', [WorldRadioLeagueContactSync::SKIPPED_REFUSED])
            ->first();

        return [
            'total' => $connection->eventConfiguration->contacts()->where('is_duplicate', false)->count(),
            'sent' => (int) ($settled->sent ?? 0),
            'waiting' => app(LiveSync::class)->pending($connection)->count(),
            'skipped' => (int) ($settled->skipped ?? 0),
            'refused' => (int) ($settled->refused ?? 0),
        ];
    }

    private function config(): EventConfiguration
    {
        $this->authorize('edit-events');

        abort_if($this->eventConfigId === null, 404);

        return EventConfiguration::findOrFail($this->eventConfigId);
    }

    private function connection(): ?WorldRadioLeagueConnection
    {
        return $this->eventConfigId !== null
            ? WorldRadioLeagueConnection::with('eventConfiguration')->where('event_configuration_id', $this->eventConfigId)->first()
            : null;
    }

    private function requireConnection(): WorldRadioLeagueConnection
    {
        $this->config();

        $connection = $this->connection();
        abort_if($connection === null, 404);

        return $connection;
    }

    private function latestUpload(): ?WorldRadioLeagueUpload
    {
        return $this->eventConfigId !== null
            ? WorldRadioLeagueUpload::where('event_configuration_id', $this->eventConfigId)->latest('id')->first()
            : null;
    }
}
