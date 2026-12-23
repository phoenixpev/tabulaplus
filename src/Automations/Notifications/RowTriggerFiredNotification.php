<?php

declare(strict_types=1);

namespace Tabula\Automations\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Tabula\Automations\RowTriggerDeliveryPayload;

/**
 * Default Laravel Notification for row-trigger automation deliveries.
 */
class RowTriggerFiredNotification extends Notification
{
    public function __construct(
        public readonly RowTriggerDeliveryPayload $payload,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $title = $this->payload->title ?? $this->payload->triggerLabel;
        $tableName = $this->payload->table->name();

        $mail = (new MailMessage)
            ->subject($title)
            ->line("Row trigger \"{$this->payload->triggerLabel}\" fired on {$tableName} ({$this->payload->event}).");

        if ($this->payload->message !== null && $this->payload->message !== '') {
            $mail->line($this->payload->message);
        }

        return $mail;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'delivery_id' => $this->payload->deliveryId,
            'trigger_key' => $this->payload->triggerKey,
            'trigger_label' => $this->payload->triggerLabel,
            'event' => $this->payload->event,
            'table_name' => $this->payload->table->name(),
            'row_key' => $this->payload->rowKey,
            'changed_columns' => $this->payload->changedColumns,
            'row_summary' => $this->payload->rowSummary,
            'message' => $this->payload->message,
            'triggered_at' => $this->payload->triggeredAt->utc()->toIso8601String(),
        ];
    }
}
