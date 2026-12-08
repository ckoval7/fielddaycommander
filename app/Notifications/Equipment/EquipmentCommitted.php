<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Notifications\Equipment;

use App\Models\EquipmentEvent;
use App\Notifications\Digest\DigestEntry;
use App\Notifications\Digest\DigestGroup;
use App\Notifications\Digest\Digestible;
use App\Notifications\Digest\SendsThroughDigest;
use App\Notifications\Equipment\Concerns\DescribesEquipment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Equipment Committed notification.
 *
 * Sent when an operator commits equipment to an event.
 * Two variants: toOperator (confirmation) and toManager (alert).
 */
class EquipmentCommitted extends Notification implements Digestible, ShouldQueue
{
    use DescribesEquipment;
    use Queueable;
    use SendsThroughDigest;

    private const DATE_FORMAT = 'M j, Y g:i A';

    /**
     * Create a new notification instance.
     *
     * @param  EquipmentEvent  $equipmentEvent  The equipment commitment
     * @param  string  $recipient  The recipient type: 'operator' or 'manager'
     */
    public function __construct(
        public EquipmentEvent $equipmentEvent,
        public string $recipient = 'operator',
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->deliveryChannels($notifiable);
    }

    public function digestGroup(): DigestGroup
    {
        return DigestGroup::Equipment;
    }

    public function digestEntry(object $notifiable): DigestEntry
    {
        $equipmentEvent = $this->equipmentEvent;
        $equipment = $equipmentEvent->equipment;
        $event = $equipmentEvent->event;

        return new DigestEntry(
            section: "Committed to {$event->name}",
            line: $this->recipient === 'operator' ? $this->equipmentLabel($equipment) : $this->equipmentWithOwner($equipment),
            url: $this->recipient === 'operator' ? route('equipment.index') : route('events.equipment.dashboard', ['event' => $event->id]),
        );
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $equipment = $this->equipmentEvent->equipment;
        $event = $this->equipmentEvent->event;
        $operator = $equipment->owner;

        if ($this->recipient === 'operator') {
            return $this->toOperatorMail($notifiable, $equipment, $event);
        }

        return $this->toManagerMail($notifiable, $equipment, $event, $operator);
    }

    /**
     * Build the mail message for the operator (confirmation).
     */
    protected function toOperatorMail(object $notifiable, $equipment, $event): MailMessage
    {
        $equipmentName = trim("{$equipment->make} {$equipment->model}");
        if (! $equipmentName) {
            $equipmentName = ucfirst(str_replace('_', ' ', $equipment->type));
        }

        $url = route('equipment.index');

        return (new MailMessage)
            ->subject("Equipment Committed: {$equipmentName} to {$event->name}")
            ->greeting("Hello {$notifiable->first_name},")
            ->line("Your equipment is committed to {$event->name}.")
            ->line('')
            ->line('**Equipment Details:**')
            ->line("Make/Model: {$equipmentName}")
            ->line('Type: '.ucfirst(str_replace('_', ' ', $equipment->type)))
            ->line('')
            ->line('**Event Details:**')
            ->line("Event: {$event->name}")
            ->line('Dates: '.($event->start_time?->format(self::DATE_FORMAT) ?? 'TBD').' - '.($event->end_time?->format(self::DATE_FORMAT) ?? 'TBD'))
            ->lineIf($this->equipmentEvent->expected_delivery_at, "Expected Delivery: {$this->equipmentEvent->expected_delivery_at?->format(self::DATE_FORMAT)}")
            ->lineIf($this->equipmentEvent->delivery_notes, "Delivery Notes: {$this->equipmentEvent->delivery_notes}")
            ->line('')
            ->action('View My Equipment', $url)
            ->line('Thank you for contributing to our Field Day event!');
    }

    /**
     * Build the mail message for the manager (alert).
     */
    protected function toManagerMail(object $notifiable, $equipment, $event, $operator): MailMessage
    {
        $equipmentName = trim("{$equipment->make} {$equipment->model}");
        if (! $equipmentName) {
            $equipmentName = ucfirst(str_replace('_', ' ', $equipment->type));
        }

        $operatorName = $operator ? trim("{$operator->first_name} {$operator->last_name}") : 'Unknown';
        $operatorCallsign = $operator?->call_sign ?? 'N/A';

        $url = route('events.equipment.dashboard', ['event' => $event->id]);

        return (new MailMessage)
            ->subject("Equipment Committed: {$equipmentName} to {$event->name}")
            ->greeting("Hello {$notifiable->first_name},")
            ->line("Equipment has been committed to {$event->name}.")
            ->line('')
            ->line('**Equipment Details:**')
            ->line("Make/Model: {$equipmentName}")
            ->line('Type: '.ucfirst(str_replace('_', ' ', $equipment->type)))
            ->line("Owner: {$operatorName} ({$operatorCallsign})")
            ->line('')
            ->line('**Event Details:**')
            ->line("Event: {$event->name}")
            ->lineIf($this->equipmentEvent->expected_delivery_at, "Expected Delivery: {$this->equipmentEvent->expected_delivery_at?->format(self::DATE_FORMAT)}")
            ->lineIf($this->equipmentEvent->delivery_notes, "Delivery Notes: {$this->equipmentEvent->delivery_notes}")
            ->line('')
            ->action('View Equipment Dashboard', $url)
            ->line('Please coordinate with the equipment owner for delivery and setup.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'equipment_event_id' => $this->equipmentEvent->id,
            'equipment_id' => $this->equipmentEvent->equipment_id,
            'event_id' => $this->equipmentEvent->event_id,
            'recipient' => $this->recipient,
        ];
    }
}
