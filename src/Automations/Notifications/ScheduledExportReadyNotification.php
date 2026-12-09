<?php

declare(strict_types=1);

namespace Tabula\Automations\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Tabula\Automations\ScheduledExportDeliveryPayload;

/**
 * Default Laravel Notification for self-service scheduled report deliveries.
 */
class ScheduledExportReadyNotification extends Notification
{
    public function __construct(
        public readonly ScheduledExportDeliveryPayload $payload,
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
        $name = $this->payload->schedule->name;
        $tableName = $this->payload->table->name();
        $rowCount = $this->payload->rowCount;
        $format = strtoupper($this->payload->format);
        $downloadUrl = $this->payload->exportRecord['download_url'] ?? null;

        $message = (new MailMessage)
            ->subject(trans('tabula::tabula.scheduled_reports.mail.subject', ['name' => $name]))
            ->line("Your scheduled report \"{$name}\" for {$tableName} is ready.")
            ->line("Rows exported: {$rowCount} ({$format}).");

        if (is_string($downloadUrl) && $downloadUrl !== '') {
            $message->action('Download report', $downloadUrl);
        }

        return $message;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'schedule_id' => $this->payload->schedule->id,
            'schedule_name' => $this->payload->schedule->name,
            'table_name' => $this->payload->table->name(),
            'format' => $this->payload->format,
            'row_count' => $this->payload->rowCount,
            'download_url' => $this->payload->exportRecord['download_url'] ?? null,
        ];
    }
}
