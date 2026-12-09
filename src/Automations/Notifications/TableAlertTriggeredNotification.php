<?php

declare(strict_types=1);

namespace Tabula\Automations\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Tabula\Automations\AlertDeliveryPayload;

/**
 * Default Laravel Notification for threshold and delta table alerts.
 */
class TableAlertTriggeredNotification extends Notification
{
    public function __construct(
        public readonly AlertDeliveryPayload $payload,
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
        $name = $this->payload->alert->name;
        $tableName = $this->payload->table->name();
        $metricLabel = $this->payload->metric->label;
        $valueStr = $this->payload->formattedValue ?? ($this->payload->currentValue !== null ? (string) $this->payload->currentValue : 'N/A');
        $statusText = $this->payload->isRecovery ? 'recovered' : 'triggered';

        $subjectKey = $this->payload->isRecovery
            ? 'tabula::tabula.alerts.mail.resolved_subject'
            : 'tabula::tabula.alerts.mail.triggered_subject';

        return (new MailMessage)
            ->subject(trans($subjectKey, ['name' => $name]))
            ->line("Threshold alert \"{$name}\" on {$tableName} {$statusText}.")
            ->line("{$metricLabel}: {$valueStr}");
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'alert_id' => $this->payload->alert->id,
            'alert_name' => $this->payload->alert->name,
            'table_name' => $this->payload->table->name(),
            'metric' => $this->payload->metric->key,
            'current_value' => $this->payload->currentValue,
            'previous_value' => $this->payload->previousValue,
            'is_recovery' => $this->payload->isRecovery,
        ];
    }
}
