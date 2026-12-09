<?php

declare(strict_types=1);

namespace Tabula\Automations\Mail;

use Illuminate\Mail\Mailable;
use Tabula\Automations\ScheduledExportDeliveryPayload;

/**
 * Default inline HTML Mailable for self-service scheduled report deliveries.
 */
class ScheduledExportReadyMail extends Mailable
{
    public function __construct(
        public readonly ScheduledExportDeliveryPayload $payload,
        public readonly bool $attachFile = false,
    ) {}

    public function build(): self
    {
        $name = $this->payload->schedule->name;
        $tableName = $this->payload->table->name();
        $rowCount = $this->payload->rowCount;
        $format = strtoupper($this->payload->format);
        $downloadUrl = $this->payload->exportRecord['download_url'] ?? null;

        $subject = trans('tabula::tabula.scheduled_reports.mail.subject', ['name' => $name]);

        $escapedName = e($name);
        $escapedTable = e($tableName);
        $escapedFormat = e($format);

        $html = "<p>Your scheduled report <strong>{$escapedName}</strong> for <code>{$escapedTable}</code> is ready.</p>"
            ."<p>Rows exported: {$rowCount} ({$escapedFormat}).</p>";

        if (is_string($downloadUrl) && $downloadUrl !== '') {
            $escapedUrl = e($downloadUrl);
            $html .= "<p><a href=\"{$escapedUrl}\">Download report</a></p>";
        }

        $mail = $this->subject($subject)->html($html);

        if ($this->attachFile) {
            $disk = $this->payload->exportRecord['disk'] ?? null;
            $path = $this->payload->exportRecord['path'] ?? null;
            $filename = $this->payload->exportRecord['filename'] ?? null;

            if (is_string($disk) && $disk !== '' && is_string($path) && $path !== '') {
                $mail->attachFromStorageDisk(
                    $disk,
                    $path,
                    is_string($filename) && $filename !== '' ? $filename : null,
                );
            }
        }

        return $mail;
    }
}
