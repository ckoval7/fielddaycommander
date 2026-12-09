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

    public ?array $lastLog = null;

    public ?array $wsjtxLastLog = null;

    public ?array $udpAdifLastLog = null;

    public ?int $eventConfigId = null;

    public bool $isDemoMode = false;

    private const NO_ACTIVE_EVENT_MESSAGE = 'No active event configuration.';

    private const LISTENERS_OFF_MESSAGE = 'Listeners are off on this server. Connect your logging programs through Field Day Commander Relay.';

    public function mount(): void
    {
        $this->isDemoMode = (bool) config('demo.enabled');

        $config = app(EventContextService::class)->getEventConfiguration();
        if ($config === null) {
            return;
        }

        $this->eventConfigId = $config->id;

        if (! $this->listenersAllowed()) {
            $this->refreshStatus();

            return;
        }

        $setting = ExternalLoggerSetting::where('event_configuration_id', $config->id)
            ->where('listener_type', 'n1mm')
            ->first();

        if ($setting) {
            $this->n1mmEnabled = $setting->is_enabled;
            $this->n1mmPort = $setting->port;
        }

        $wsjtxSetting = ExternalLoggerSetting::where('event_configuration_id', $config->id)
            ->where('listener_type', 'wsjtx')
            ->first();

        if ($wsjtxSetting) {
            $this->wsjtxEnabled = $wsjtxSetting->is_enabled;
            $this->wsjtxPort = $wsjtxSetting->port;
        }

        $udpAdifSetting = ExternalLoggerSetting::where('event_configuration_id', $config->id)
            ->where('listener_type', 'udp-adif')
            ->first();

        if ($udpAdifSetting) {
            $this->udpAdifEnabled = $udpAdifSetting->is_enabled;
            $this->udpAdifPort = $udpAdifSetting->port;
        }

        $n3fjpSetting = ExternalLoggerSetting::where('event_configuration_id', $config->id)
            ->where('listener_type', 'n3fjp')
            ->first();

        if ($n3fjpSetting) {
            $this->n3fjpEnabled = $n3fjpSetting->is_enabled;
            $this->n3fjpPort = $n3fjpSetting->port;
        }

        $this->refreshStatus();
    }

    public function toggleN1mm(): void
    {
        if ($this->refuseWhenListenersOff()) {
            return;
        }

        $config = app(EventContextService::class)->getEventConfiguration();
        if ($config === null) {
            session()->flash('error', self::NO_ACTIVE_EVENT_MESSAGE);

            return;
        }

        $manager = app(ExternalLoggerManager::class);

        $setting = $manager->getSetting($config->id, 'n1mm');

        if ($this->n1mmEnabled) {
            $manager->disable($config->id, 'n1mm');
            $manager->stopProcess($config->id, 'n1mm');
            $this->n1mmEnabled = false;

            AuditLog::log('external_logger.disabled', auditable: $setting, newValues: [
                'listener_type' => 'n1mm',
            ]);
        } else {
            $setting = $manager->enable($config->id, 'n1mm', $this->n1mmPort);
            $manager->startProcess($config->id, 'n1mm');
            $this->n1mmEnabled = true;

            AuditLog::log('external_logger.enabled', auditable: $setting, newValues: [
                'listener_type' => 'n1mm',
                'port' => $this->n1mmPort,
            ]);
        }

        $this->refreshStatus();
    }

    public function restartProcess(): void
    {
        if ($this->refuseWhenListenersOff()) {
            return;
        }

        if ($this->eventConfigId === null) {
            return;
        }

        $manager = app(ExternalLoggerManager::class);
        $restarted = $manager->attemptRestart($this->eventConfigId, 'n1mm');
        $this->refreshStatus();

        if ($restarted) {
            $setting = $manager->getSetting($this->eventConfigId, 'n1mm');
            AuditLog::log('external_logger.restarted', auditable: $setting, newValues: [
                'listener_type' => 'n1mm',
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

    public function updatePort(): void
    {
        if ($this->refuseWhenListenersOff()) {
            return;
        }

        $this->validate([
            'n1mmPort' => 'required|integer|min:1024|max:65535',
        ]);

        $config = app(EventContextService::class)->getEventConfiguration();
        if ($config === null) {
            return;
        }

        $setting = ExternalLoggerSetting::where('event_configuration_id', $config->id)
            ->where('listener_type', 'n1mm')
            ->first();

        if ($setting === null) {
            return;
        }

        $oldPort = $setting->port;
        $setting->update(['port' => $this->n1mmPort]);

        AuditLog::log('external_logger.port.updated', auditable: $setting, oldValues: [
            'port' => $oldPort,
        ], newValues: [
            'port' => $this->n1mmPort,
        ]);
    }

    public function toggleWsjtx(): void
    {
        if ($this->refuseWhenListenersOff()) {
            return;
        }

        $config = app(EventContextService::class)->getEventConfiguration();
        if ($config === null) {
            session()->flash('error', self::NO_ACTIVE_EVENT_MESSAGE);

            return;
        }

        $manager = app(ExternalLoggerManager::class);

        $setting = $manager->getSetting($config->id, 'wsjtx');

        if ($this->wsjtxEnabled) {
            $manager->disable($config->id, 'wsjtx');
            $manager->stopProcess($config->id, 'wsjtx');
            $this->wsjtxEnabled = false;

            AuditLog::log('external_logger.disabled', auditable: $setting, newValues: [
                'listener_type' => 'wsjtx',
            ]);
        } else {
            $setting = $manager->enable($config->id, 'wsjtx', $this->wsjtxPort);
            $manager->startProcess($config->id, 'wsjtx');
            $this->wsjtxEnabled = true;

            AuditLog::log('external_logger.enabled', auditable: $setting, newValues: [
                'listener_type' => 'wsjtx',
                'port' => $this->wsjtxPort,
            ]);
        }

        $this->refreshStatus();
    }

    public function restartWsjtxProcess(): void
    {
        if ($this->refuseWhenListenersOff()) {
            return;
        }

        if ($this->eventConfigId === null) {
            return;
        }

        $manager = app(ExternalLoggerManager::class);
        $restarted = $manager->attemptRestart($this->eventConfigId, 'wsjtx');
        $this->refreshStatus();

        if ($restarted) {
            $setting = $manager->getSetting($this->eventConfigId, 'wsjtx');
            AuditLog::log('external_logger.restarted', auditable: $setting, newValues: [
                'listener_type' => 'wsjtx',
            ]);
        }
    }

    public function updateWsjtxPort(): void
    {
        if ($this->refuseWhenListenersOff()) {
            return;
        }

        $this->validate([
            'wsjtxPort' => 'required|integer|min:1024|max:65535',
        ]);

        $config = app(EventContextService::class)->getEventConfiguration();
        if ($config === null) {
            return;
        }

        $setting = ExternalLoggerSetting::where('event_configuration_id', $config->id)
            ->where('listener_type', 'wsjtx')
            ->first();

        if ($setting === null) {
            return;
        }

        $oldPort = $setting->port;
        $setting->update(['port' => $this->wsjtxPort]);

        AuditLog::log('external_logger.port.updated', auditable: $setting, oldValues: [
            'port' => $oldPort,
        ], newValues: [
            'port' => $this->wsjtxPort,
        ]);
    }

    public function toggleUdpAdif(): void
    {
        if ($this->refuseWhenListenersOff()) {
            return;
        }

        $config = app(EventContextService::class)->getEventConfiguration();
        if ($config === null) {
            session()->flash('error', self::NO_ACTIVE_EVENT_MESSAGE);

            return;
        }

        $manager = app(ExternalLoggerManager::class);

        $setting = $manager->getSetting($config->id, 'udp-adif');

        if ($this->udpAdifEnabled) {
            $manager->disable($config->id, 'udp-adif');
            $manager->stopProcess($config->id, 'udp-adif');
            $this->udpAdifEnabled = false;

            AuditLog::log('external_logger.disabled', auditable: $setting, newValues: [
                'listener_type' => 'udp-adif',
            ]);
        } else {
            $setting = $manager->enable($config->id, 'udp-adif', $this->udpAdifPort);
            $manager->startProcess($config->id, 'udp-adif');
            $this->udpAdifEnabled = true;

            AuditLog::log('external_logger.enabled', auditable: $setting, newValues: [
                'listener_type' => 'udp-adif',
                'port' => $this->udpAdifPort,
            ]);
        }

        $this->refreshStatus();
    }

    public function restartUdpAdifProcess(): void
    {
        if ($this->refuseWhenListenersOff()) {
            return;
        }

        if ($this->eventConfigId === null) {
            return;
        }

        $manager = app(ExternalLoggerManager::class);
        $restarted = $manager->attemptRestart($this->eventConfigId, 'udp-adif');
        $this->refreshStatus();

        if ($restarted) {
            $setting = $manager->getSetting($this->eventConfigId, 'udp-adif');
            AuditLog::log('external_logger.restarted', auditable: $setting, newValues: [
                'listener_type' => 'udp-adif',
            ]);
        }
    }

    public function updateUdpAdifPort(): void
    {
        if ($this->refuseWhenListenersOff()) {
            return;
        }

        $this->validate([
            'udpAdifPort' => 'required|integer|min:1024|max:65535',
        ]);

        $config = app(EventContextService::class)->getEventConfiguration();
        if ($config === null) {
            return;
        }

        $setting = ExternalLoggerSetting::where('event_configuration_id', $config->id)
            ->where('listener_type', 'udp-adif')
            ->first();

        if ($setting === null) {
            return;
        }

        $oldPort = $setting->port;
        $setting->update(['port' => $this->udpAdifPort]);

        AuditLog::log('external_logger.port.updated', auditable: $setting, oldValues: [
            'port' => $oldPort,
        ], newValues: [
            'port' => $this->udpAdifPort,
        ]);
    }

    public function toggleN3fjp(): void
    {
        if ($this->refuseWhenListenersOff()) {
            return;
        }

        $config = app(EventContextService::class)->getEventConfiguration();
        if ($config === null) {
            session()->flash('error', self::NO_ACTIVE_EVENT_MESSAGE);

            return;
        }

        $manager = app(ExternalLoggerManager::class);

        if ($this->n3fjpEnabled) {
            $setting = $manager->getSetting($config->id, 'n3fjp');
            $manager->disable($config->id, 'n3fjp');
            $manager->stopProcess($config->id, 'n3fjp');
            $this->n3fjpEnabled = false;

            AuditLog::log('external_logger.disabled', auditable: $setting, newValues: ['listener_type' => 'n3fjp']);
        } else {
            $this->validateN3fjpPort();
            $setting = $manager->enable($config->id, 'n3fjp', $this->n3fjpPort);
            $manager->startProcess($config->id, 'n3fjp');
            $this->n3fjpEnabled = true;

            AuditLog::log('external_logger.enabled', auditable: $setting, newValues: [
                'listener_type' => 'n3fjp',
                'port' => $this->n3fjpPort,
            ]);
        }

        $this->refreshStatus();
    }

    public function restartN3fjpProcess(): void
    {
        if ($this->refuseWhenListenersOff()) {
            return;
        }

        if ($this->eventConfigId === null) {
            return;
        }

        $manager = app(ExternalLoggerManager::class);

        // A manual restart skips the backoff after a failed start (such as a
        // port that needed a capability the host has since been given).
        $manager->clearStartupFailure($this->eventConfigId, 'n3fjp');
        $restarted = $manager->attemptRestart($this->eventConfigId, 'n3fjp');
        $this->refreshStatus();

        if ($restarted) {
            AuditLog::log('external_logger.restarted', auditable: $manager->getSetting($this->eventConfigId, 'n3fjp'), newValues: [
                'listener_type' => 'n3fjp',
            ]);
        }
    }

    public function updateN3fjpPort(): void
    {
        if ($this->refuseWhenListenersOff()) {
            return;
        }

        $this->validateN3fjpPort();

        if ($this->eventConfigId === null) {
            return;
        }

        $setting = app(ExternalLoggerManager::class)->getSetting($this->eventConfigId, 'n3fjp');

        if ($setting === null) {
            return;
        }

        $oldPort = $setting->port;
        $setting->update(['port' => $this->n3fjpPort]);

        AuditLog::log('external_logger.port.updated', auditable: $setting, oldValues: ['port' => $oldPort], newValues: ['port' => $this->n3fjpPort]);
    }

    /**
     * N3FJP's default port is 1000, so unlike the UDP listeners the N3FJP
     * server accepts ports below 1024.
     */
    private function validateN3fjpPort(): void
    {
        $this->validate(['n3fjpPort' => 'required|integer|min:1|max:65535']);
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
        ];
    }
}
