<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Messages;

use App\Models\Event;
use App\Models\EventBonus;
use App\Models\EventConfiguration;
use App\Models\Message;
use App\Models\OperatingSession;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;

class MessageTrafficIndex extends Component
{
    use AuthorizesRequests;

    public Event $event;

    public ?string $roleFilter = null;

    public bool $showSentByModal = false;

    public ?int $editingSentMessageId = null;

    public ?int $selectedSentByUserId = null;

    public bool $isDeliveryModal = false;

    public ?string $sentFrequency = null;

    public ?string $sentModeCategory = null;

    public function mount(Event $event): void
    {
        $this->authorize('use-event', $event);
        $this->event = $event;
    }

    #[Computed]
    public function messages(): Collection
    {
        $query = Message::where('event_configuration_id', $this->event->eventConfiguration->id)
            ->with(['user', 'sentByUser'])
            ->orderBy('message_number');

        if ($this->roleFilter) {
            $query->where('role', $this->roleFilter);
        }

        return $query->get();
    }

    #[Computed]
    public function bonusSummary(): array
    {
        $config = $this->event->eventConfiguration;

        if (! $config) {
            return ['sm_message' => false, 'sm_points' => 0, 'traffic_count' => 0, 'traffic_points' => 0, 'w1aw_bulletin' => false, 'w1aw_points' => 0, 'total' => 0];
        }

        return $this->buildBonusSummary($config);
    }

    /**
     * @return array{sm_message: bool, sm_points: int, traffic_count: int, traffic_points: int, w1aw_bulletin: bool, w1aw_points: int, total: int}
     */
    private function buildBonusSummary(EventConfiguration $config): array
    {
        $rows = EventBonus::where('event_configuration_id', $config->id)
            ->with('bonusType')
            ->get();

        $smPoints = (int) ($rows->firstWhere('bonusType.code', 'sm_sec_message')?->calculated_points ?? 0);
        $trafficCount = (int) ($rows->firstWhere('bonusType.code', 'nts_message')?->quantity ?? 0);
        $trafficPoints = (int) ($rows->firstWhere('bonusType.code', 'nts_message')?->calculated_points ?? 0);
        $w1awPoints = (int) ($rows->firstWhere('bonusType.code', 'w1aw_bulletin')?->calculated_points ?? 0);

        return [
            'sm_message' => $smPoints > 0,
            'sm_points' => $smPoints,
            'traffic_count' => $trafficCount,
            'traffic_points' => $trafficPoints,
            'w1aw_bulletin' => $w1awPoints > 0,
            'w1aw_points' => $w1awPoints,
            'total' => $smPoints + $trafficPoints + $w1awPoints,
        ];
    }

    /**
     * Who can be credited with sending or delivering a message. At the club
     * site that's anyone who logs contacts; at a member's home entry it's the
     * member and whoever has operated there, not the whole club roster.
     */
    #[Computed]
    public function operators(): \Illuminate\Support\Collection
    {
        $config = $this->event->eventConfiguration;
        $query = $config?->isHomeEntry()
            ? User::whereIn('id', $this->homeEntryOperatorIds($config))
            : User::permission('log-contacts');

        return $query
            ->orderBy('call_sign')
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => collect([$user->call_sign, trim("{$user->first_name} {$user->last_name}")])->filter()->implode(', '),
            ]);
    }

    /**
     * The member who owns a home entry, everyone who has operated in it, and
     * whoever is already credited on one of its messages.
     *
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function homeEntryOperatorIds(EventConfiguration $config): \Illuminate\Support\Collection
    {
        return OperatingSession::query()
            ->whereHas('station', fn ($query) => $query->where('event_configuration_id', $config->id))
            ->whereNotNull('operator_user_id')
            ->distinct()
            ->pluck('operator_user_id')
            ->merge(Message::where('event_configuration_id', $config->id)->whereNotNull('sent_by_user_id')->distinct()->pluck('sent_by_user_id'))
            ->push($config->owner_user_id)
            ->filter()
            ->unique()
            ->values();
    }

    public function openSentByModal(int $messageId): void
    {
        $message = $this->findEventMessage($messageId);
        $this->authorize('log-contacts');
        $this->editingSentMessageId = $messageId;
        $this->selectedSentByUserId = auth()->id();
        $this->isDeliveryModal = $message->role->value === 'received_delivered';
        $this->sentFrequency = $message->frequency;
        $this->sentModeCategory = $message->mode_category;
        $this->showSentByModal = true;
    }

    public function editSentBy(int $messageId): void
    {
        $message = $this->findEventMessage($messageId);
        $this->authorize('log-contacts');
        $this->editingSentMessageId = $messageId;
        $this->selectedSentByUserId = $message->sent_by_user_id;
        $this->isDeliveryModal = $message->role->value === 'received_delivered';
        $this->sentFrequency = $message->frequency;
        $this->sentModeCategory = $message->mode_category;
        $this->showSentByModal = true;
    }

    public function saveSentBy(): void
    {
        $message = $this->findEventMessage((int) $this->editingSentMessageId);
        $this->authorize('log-contacts');

        $this->validate([
            'selectedSentByUserId' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id'),
                ...($this->event->isHomeEntry() ? [Rule::in($this->operators->pluck('id')->all())] : []),
            ],
        ]);

        $message->update([
            'sent_at' => $message->sent_at ?? now(),
            'sent_by_user_id' => $this->selectedSentByUserId,
            'frequency' => $this->sentFrequency ?: null,
            'mode_category' => $this->sentModeCategory ?: null,
        ]);

        $label = $this->isDeliveryModal ? 'delivered' : 'sent';

        $this->showSentByModal = false;
        $this->editingSentMessageId = null;
        $this->selectedSentByUserId = null;
        $this->sentFrequency = null;
        $this->sentModeCategory = null;
        $this->isDeliveryModal = false;

        unset($this->messages);

        $this->dispatch('toast', title: "Message marked as {$label}", type: 'success');
    }

    public function markAsSent(int $messageId): void
    {
        $message = $this->findEventMessage($messageId);
        $this->authorize('log-contacts');
        $label = $message->role->value === 'received_delivered' ? 'delivered' : 'sent';

        $message->update([
            'sent_at' => now(),
            'sent_by_user_id' => auth()->id(),
        ]);

        unset($this->messages);

        $this->dispatch('toast', title: "Message marked as {$label}", type: 'success');
    }

    public function unmarkAsSent(int $messageId): void
    {
        $message = $this->findEventMessage($messageId);
        $this->authorize('log-contacts');
        $label = $message->role->value === 'received_delivered' ? 'Delivered' : 'Sent';

        $message->update([
            'sent_at' => null,
            'sent_by_user_id' => null,
            'frequency' => null,
            'mode_category' => null,
        ]);

        unset($this->messages);

        $this->dispatch('toast', title: "{$label} status cleared", type: 'success');
    }

    public function deleteMessage(int $messageId): void
    {
        $message = $this->findEventMessage($messageId);
        $this->authorize('delete', $message);
        $message->delete();

        unset($this->messages);
        unset($this->bonusSummary);

        $this->dispatch('toast', title: 'Message deleted', type: 'success');
    }

    /**
     * Find a message that belongs to this component's event, or 404.
     */
    protected function findEventMessage(int $messageId): Message
    {
        return Message::where('event_configuration_id', $this->event->eventConfiguration?->id)
            ->findOrFail($messageId);
    }

    public function render(): View
    {
        return view('livewire.messages.message-traffic-index', [
            'ics213Enabled' => Setting::getBoolean('enable_ics213', false),
            'scoresMessageBonuses' => $this->event->scoresMessageBonuses(),
        ])->layout('components.layouts.app', ['title' => 'Messages']);
    }
}
