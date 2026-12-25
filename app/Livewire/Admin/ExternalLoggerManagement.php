<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Admin;

use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\ExternalLoggerSetting;
use App\Services\EventContextService;
use App\Services\ExternalLoggerManager;
use App\Support\BroadcastChannels;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Livewire\Component;

class ExternalLoggerManagement extends Component
{
    public bool $n1mmEnabled = false;

    public int $n1mmPort = 12060;

    public string $processStatus = 'stopped';

    public ?array $heartbeat = null;

    public bool $wsjtxEnabled = false;

    public int $wsjtxPort = 2237;

    public string $wsjtxProcessStatus = 'stopped';

    public ?array $wsjtxHeartbeat = null;

    public bool $udpAdifEnabled = false;

    public int $udpAdifPort = 2238;

    public string $udpAdifProcessStatus = 'stopped';

    public ?array $udpAdifHeartbeat = null;

    public bool $n3fjpEnabled = false;

    public int $n3fjpPort = 1000;

    public string $n3fjpProcessStatus = 'stopped';

    public ?array $n3fjpHeartbeat = null;

    public ?array $n3fjpLastLog = null;

    /** @var array{reason: string, attempts: int, failed_at: int}|null Why the N3FJP server last failed to start */
    public ?array $n3fjpStartupFailure = null;

    public bool $fdserverEnabled = false;

    public int $fdserverPort = 20001;

    public string $fdserverProcessStatus = 'stopped';

    public ?array $fdserverHeartbeat = null;

    public ?array $fdserverLastLog = null;

    /** @var array{reason: string, attempts: int, failed_at: int}|null Why the fldigi Field Day server last failed to start */
    public ?array $fdserverStartupFailure = null;

    public ?array $lastLog = null;

    public ?array $wsjtxLastLog = null;

    public ?array $udpAdifLastLog = null;

    public ?int $eventConfigId = null;

    private const NO_ACTIVE_EVENT_MESSAGE = 'No active event configuration.';

    /** @var array<string, string> Listener type => the prefix of its enabled and port properties */
    private const LISTENERS = [
        'n1mm' => 'n1mm',
        'wsjtx' => 'wsjtx',
        'udp-adif' => 'udpAdif',
        'n3fjp' => 'n3fjp',
        'fdserver' => 'fdserver',
    ];

    private const LISTENERS_OFF_MESSAGE = 'Listeners are off on this server. Connect your logging programs through Field Day Commander Relay.';

    public function mount(): void
    {
        $config = app(EventContextService::class)->getEventConfiguration();
        if ($config === null) {
            return;
        }

        $this->eventConfigId = $config->id;

        if ($this->listenersAllowed()) {
            $settings = ExternalLoggerSetting::where('event_configuration_id', $config->id)
                ->whereIn('listener_type', array_keys(self::LISTENERS))
                ->get();

            foreach ($settings as $setting) {
                $prefix = self::LISTENERS[$setting->listener_type];
                $this->{"{$prefix}Enabled"} = $setting->is_enabled;
                $this->{"{$prefix}Port"} = $setting->port;
            }
        }

        $this->refreshStatus();
    }

    /**
     * Turn a listener on or off for the current event.
     */
    public function toggleListener(string $type): void
    {
        $prefix = $this->listenerPrefix($type);

        if ($this->refuseWhenListenersOff()) {
            return;
        }

        $config = app(EventContextService::class)->getEventConfiguration();
        if ($config === null) {
            session()->flash('error', self::NO_ACTIVE_EVENT_MESSAGE);

            return;
        }

        $manager = app(ExternalLoggerManager::class);
        $enabledProperty = "{$prefix}Enabled";
        $port = "{$prefix}Port";

        if ($this->{$enabledProperty}) {
            $setting = $manager->getSetting($config->id, $type);
            $manager->disable($config->id, $type);
            $manager->stopProcess($config->id, $type);
            $this->{$enabledProperty} = false;

            AuditLog::log('external_logger.disabled', auditable: $setting, newValues: ['listener_type' => $type]);
        } else {
            if (in_array($type, ['n3fjp', 'fdserver'], true)) {
                $this->validatePort($type);
            }

            $setting = $manager->enable($config->id, $type, $this->{$port});
            $manager->startProcess($config->id, $type);
            $this->{$enabledProperty} = true;

            AuditLog::log('external_logger.enabled', auditable: $setting, newValues: [
                'listener_type' => $type,
                'port' => $this->{$port},
            ]);
        }

        $this->refreshStatus();
    }

    /**
     * Restart a listener's process by hand.
     */
    public function restartListener(string $type): void
    {
        $this->listenerPrefix($type);

        if ($this->refuseWhenListenersOff() || $this->eventConfigId === null) {
            return;
        }

        $manager = app(ExternalLoggerManager::class);

        // A manual restart skips the backoff after a failed start (such as a
        // port that needed a capability the host has since been given).
        $manager->clearStartupFailure($this->eventConfigId, $type);
        $restarted = $manager->attemptRestart($this->eventConfigId, $type);
        $this->refreshStatus();

        if ($restarted) {
            AuditLog::log('external_logger.restarted', auditable: $manager->getSetting($this->eventConfigId, $type), newValues: [
                'listener_type' => $type,
            ]);
        }
    }

    public function pollStatus(): void
    {
        $this->refreshStatus();

        if ($this->eventConfigId === null || ! $this->listenersAllowed()) {
            return;
        }

        $manager = app(ExternalLoggerManager::class);

        // Auto-restart on crash detection
        if ($this->processStatus === 'crashed') {
            $manager->attemptRestart($this->eventConfigId, 'n1mm');
            $this->refreshStatus();
        }

        if ($this->wsjtxProcessStatus === 'crashed') {
            $manager->attemptRestart($this->eventConfigId, 'wsjtx');
            $this->refreshStatus();
        }

        if ($this->udpAdifProcessStatus === 'crashed') {
            $manager->attemptRestart($this->eventConfigId, 'udp-adif');
            $this->refreshStatus();
        }

        if ($this->n3fjpProcessStatus === 'crashed') {
            $manager->attemptRestart($this->eventConfigId, 'n3fjp');
            $this->refreshStatus();
        }

        if ($this->fdserverProcessStatus === 'crashed') {
            $manager->attemptRestart($this->eventConfigId, 'fdserver');
            $this->refreshStatus();
        }
    }

    /** @return array<string, string> */
    protected function getListeners(): array
    {
        if ($this->eventConfigId === null) {
            return [];
        }

        return [
            BroadcastChannels::privateListener(BroadcastChannels::externalLogger($this->eventConfigId), 'ExternalLoggerStatusChanged') => 'handleStatusChanged',
        ];
    }

    public function handleStatusChanged(): void
    {
        $this->refreshStatus();
    }

    /**
     * Save a listener's port after the field changes.
     */
    public function updateListenerPort(string $type): void
    {
        $port = $this->listenerPrefix($type).'Port';

        if ($this->refuseWhenListenersOff()) {
            return;
        }

        $this->validatePort($type);

        $setting = $this->eventConfigId === null
            ? null
            : app(ExternalLoggerManager::class)->getSetting($this->eventConfigId, $type);

        if ($setting === null) {
            return;
        }

        $oldPort = $setting->port;
        $setting->update(['port' => $this->{$port}]);

        AuditLog::log('external_logger.port.updated', auditable: $setting, oldValues: ['port' => $oldPort], newValues: ['port' => $this->{$port}]);
    }

    /**
     * The property prefix for a listener type, refusing any other type since
     * the browser can call the actions with any argument.
     */
    private function listenerPrefix(string $type): string
    {
        abort_unless(array_key_exists($type, self::LISTENERS), 404);

        return self::LISTENERS[$type];
    }

    /**
     * N3FJP's default port is 1000, so unlike the UDP listeners the N3FJP
     * server accepts ports below 1024.
     */
    private function validatePort(string $type): void
    {
        $min = $type === 'n3fjp' ? 1 : 1024;
        $port = self::LISTENERS[$type].'Port';

        $this->validate([$port => "required|integer|min:{$min}|max:65535"]);
    }

    public function render(): View
    {
        $config = app(EventContextService::class)->getEventConfiguration();

        return view('livewire.admin.external-logger-management', [
            'hasActiveEvent' => $config !== null,
            'listenersOff' => ! $this->listenersAllowed(),
            // Why the rulebook gives WSJT-X contacts no credit, if it does. Asks about a
            // representative FT8 contact, so the notice follows whichever rulebook bans
            // WSJT modes (e.g. WFD 2027).
            'wsjtxNoCreditReason' => $config?->contactNoCreditReason(new Contact(['submode' => 'FT8', 'is_satellite' => false])),
        ])->layout('components.layouts.app', ['title' => 'External Loggers']);
    }

    private function listenersAllowed(): bool
    {
        return ExternalLoggerManager::listenersAllowed();
    }

    /**
     * Stop an action when this server doesn't run listeners. Checked on the
     * server because the grayed-out controls can still be called by hand.
     */
    private function refuseWhenListenersOff(): bool
    {
        if ($this->listenersAllowed()) {
            return false;
        }

        session()->flash('error', self::LISTENERS_OFF_MESSAGE);

        return true;
    }

    private function refreshStatus(): void
    {
        if ($this->eventConfigId === null || ! $this->listenersAllowed()) {
            $this->processStatus = 'stopped';
            $this->heartbeat = null;
            $this->wsjtxProcessStatus = 'stopped';
            $this->wsjtxHeartbeat = null;
            $this->udpAdifProcessStatus = 'stopped';
            $this->udpAdifHeartbeat = null;
            $this->lastLog = null;
            $this->wsjtxLastLog = null;
            $this->udpAdifLastLog = null;
            $this->n3fjpProcessStatus = 'stopped';
            $this->n3fjpHeartbeat = null;
            $this->n3fjpLastLog = null;
            $this->n3fjpStartupFailure = null;
            $this->fdserverProcessStatus = 'stopped';
            $this->fdserverHeartbeat = null;
            $this->fdserverLastLog = null;
            $this->fdserverStartupFailure = null;

            return;
        }

        $manager = app(ExternalLoggerManager::class);
        $this->processStatus = $manager->getProcessStatus($this->eventConfigId, 'n1mm');
        $this->heartbeat = $manager->getHeartbeat($this->eventConfigId, 'n1mm');
        $this->wsjtxProcessStatus = $manager->getProcessStatus($this->eventConfigId, 'wsjtx');
        $this->wsjtxHeartbeat = $manager->getHeartbeat($this->eventConfigId, 'wsjtx');
        $this->udpAdifProcessStatus = $manager->getProcessStatus($this->eventConfigId, 'udp-adif');
        $this->udpAdifHeartbeat = $manager->getHeartbeat($this->eventConfigId, 'udp-adif');
        $this->lastLog = Cache::get("external-logger:n1mm:{$this->eventConfigId}:last-log");
        $this->wsjtxLastLog = Cache::get("external-logger:wsjtx:{$this->eventConfigId}:last-log");
        $this->udpAdifLastLog = Cache::get("external-logger:udp-adif:{$this->eventConfigId}:last-log");
        $this->n3fjpProcessStatus = $manager->getProcessStatus($this->eventConfigId, 'n3fjp');
        $this->n3fjpHeartbeat = $manager->getHeartbeat($this->eventConfigId, 'n3fjp');
        $this->n3fjpLastLog = Cache::get("external-logger:n3fjp:{$this->eventConfigId}:last-log");
        $this->n3fjpStartupFailure = $this->n3fjpEnabled && $this->n3fjpProcessStatus !== 'running'
            ? $manager->getStartupFailure($this->eventConfigId, 'n3fjp')
            : null;
        $this->fdserverProcessStatus = $manager->getProcessStatus($this->eventConfigId, 'fdserver');
        $this->fdserverHeartbeat = $manager->getHeartbeat($this->eventConfigId, 'fdserver');
        $this->fdserverLastLog = Cache::get("external-logger:fdserver:{$this->eventConfigId}:last-log");
        $this->fdserverStartupFailure = $this->fdserverEnabled && $this->fdserverProcessStatus !== 'running'
            ? $manager->getStartupFailure($this->eventConfigId, 'fdserver')
            : null;
    }

    /**
     * Get friendly field names for validation messages.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'n1mmPort' => 'N1MM port',
            'wsjtxPort' => 'WSJT-X port',
            'udpAdifPort' => 'UDP ADIF port',
            'n3fjpPort' => 'N3FJP port',
            'fdserverPort' => 'fldigi Field Day server port',
        ];
    }
}
