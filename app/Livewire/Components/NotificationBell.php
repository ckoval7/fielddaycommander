<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Components;

use App\Models\Event;
use App\Services\EventContextService;
use App\Support\BroadcastChannels;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Component;

class NotificationBell extends Component
{
    public int $unreadCount = 0;

    public Collection $notifications;

    public function mount(): void
    {
        $this->notifications = collect();
        $this->loadNotifications();
    }

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        $userId = auth()->id();

        return $userId ? [
            BroadcastChannels::privateListener(BroadcastChannels::user($userId), 'NewNotification') => 'loadNotifications',
        ] : [];
    }

    public function loadNotifications(): void
    {
        $user = auth()->user();

        if (! $user) {
            return;
        }

        $this->notifications = $user->notifications()->latest()->limit(20)->get();
        $this->unreadCount = $user->unreadNotifications()->count();
    }

    public function markAsRead(string $id): void
    {
        $user = auth()->user();

        if (! $user) {
            return;
        }

        $notification = $user->notifications()->where('id', $id)->first();

        if ($notification) {
            $notification->markAsRead();
            $this->loadNotifications();
        }
    }

    public function markAllAsRead(): void
    {
        $user = auth()->user();

        if (! $user) {
            return;
        }

        $user->unreadNotifications->markAsRead();
        $this->loadNotifications();
    }

    public function openNotification(string $id): void
    {
        $user = auth()->user();

        if (! $user) {
            return;
        }

        $notification = $user->notifications()->where('id', $id)->first();

        if ($notification) {
            $notification->markAsRead();
            $this->loadNotifications();

            $url = $notification->data['url'] ?? null;
            if ($url) {
                $this->followNotificationEvent($notification->data['event_id'] ?? null);
                $this->redirect($url);
            }
        }
    }

    /**
     * Open the notification's event when it runs alongside the current one
     * at the same site, so the link shows that callsign's log, guestbook or
     * gallery.
     */
    private function followNotificationEvent(mixed $eventId): void
    {
        if (! is_int($eventId)) {
            return;
        }

        app(EventContextService::class)->followEvent(Event::find($eventId));
    }

    public function render(): View
    {
        return view('livewire.components.notification-bell');
    }
}
