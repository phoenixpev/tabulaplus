<?php

declare(strict_types=1);

namespace Tabula\Automations\Channels;

use Illuminate\Container\Container;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tabula\Automations\AlertDeliveryPayload;
use Tabula\Automations\Mail\ScheduledExportReadyMail;
use Tabula\Automations\Mail\TableAlertTriggeredMail;
use Tabula\Automations\RecipientPolicy;
use Tabula\Automations\ScheduledExportDeliveryPayload;
use Tabula\Contracts\DeliveryChannelDriver;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Built-in email delivery channel attaching exports under attach_under_bytes and falling back to signed links.
 */
final class MailDeliveryChannel implements DeliveryChannelDriver
{
    public function key(): string
    {
        return 'mail';
    }

    public function label(): string
    {
        return 'Email';
    }

    public function supportsSchedules(): bool
    {
        return true;
    }

    public function supportsAlerts(): bool
    {
        return true;
    }

    public function targetSchema(Request $request): array
    {
        return [
            'mode' => 'emails',
            'placeholder' => 'name@company.com',
        ];
    }

    public function validateRecipients(array $recipients, Request $request, RecipientPolicy $policy): array
    {
        return $policy->validateStandardRecipients($recipients, $request);
    }

    public function deliverScheduledExport(ScheduledExportDeliveryPayload $payload): void
    {
        $emails = $this->resolveEmails($payload->schedule->recipients, $payload->owner, $payload->policy, $payload->request);

        if ($emails === []) {
            return;
        }

        $attachFile = $this->shouldAttachFile($payload->exportRecord);
        $mailableClass = ContainerConfig::string('tabula.automations.channels.mail.mailable', ScheduledExportReadyMail::class);

        $mailable = Container::getInstance()->make($mailableClass, [
            'payload' => $payload,
            'attachFile' => $attachFile,
        ]);

        if ($mailable instanceof Mailable) {
            Mail::to($emails)->send($mailable);
        }
    }

    public function deliverAlert(AlertDeliveryPayload $payload): void
    {
        $emails = $this->resolveEmails($payload->alert->recipients, $payload->owner, $payload->policy, $payload->request);

        if ($emails === []) {
            return;
        }

        $mailableClass = ContainerConfig::string('tabula.automations.channels.mail.alert_mailable', TableAlertTriggeredMail::class);

        $mailable = Container::getInstance()->make($mailableClass, [
            'payload' => $payload,
        ]);

        if ($mailable instanceof Mailable) {
            Mail::to($emails)->send($mailable);
        }
    }

    /**
     * @param  list<string>  $recipients
     * @return list<string>
     */
    private function resolveEmails(array $recipients, mixed $owner, RecipientPolicy $policy, Request $request): array
    {
        $targets = $policy->resolveDeliveryTargets($recipients, $owner, $request);
        $emails = [];

        foreach ($targets as $target) {
            if (is_string($target['email']) && $target['email'] !== '') {
                $emails[] = $target['email'];
            }
        }

        return array_values(array_unique($emails));
    }

    /**
     * @param  array<string, mixed>  $exportRecord
     */
    private function shouldAttachFile(array $exportRecord): bool
    {
        $limit = ContainerConfig::int('tabula.automations.channels.mail.attach_under_bytes', 5 * 1024 * 1024, 0);

        if ($limit <= 0) {
            return false;
        }

        $disk = $exportRecord['disk'] ?? null;
        $path = $exportRecord['path'] ?? null;

        if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '') {
            return false;
        }

        try {
            $storage = Storage::disk($disk);

            if (! $storage->exists($path)) {
                return false;
            }

            return $storage->size($path) <= $limit;
        } catch (Throwable) {
            return false;
        }
    }
}
