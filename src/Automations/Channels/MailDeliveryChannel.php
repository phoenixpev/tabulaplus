<?php

declare(strict_types=1);

namespace Tabula\Automations\Channels;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tabula\Automations\AlertDeliveryPayload;
use Tabula\Automations\Mail\RowTriggerFiredMail;
use Tabula\Automations\Mail\ScheduledExportReadyMail;
use Tabula\Automations\Mail\TableAlertTriggeredMail;
use Tabula\Automations\RecipientPolicy;
use Tabula\Automations\RowTriggerDeliveryPayload;
use Tabula\Automations\ScheduledExportDeliveryPayload;
use Tabula\Contracts\DeliveryChannelDriver;
use Tabula\Contracts\PolicyAwareDeliveryChannel;
use Tabula\Contracts\RowTriggerDeliveryChannel;
use Tabula\Events\DeliveryChannelDispatched;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Built-in email delivery channel attaching exports under attach_under_bytes and falling back to signed links.
 */
final class MailDeliveryChannel implements DeliveryChannelDriver, PolicyAwareDeliveryChannel, RowTriggerDeliveryChannel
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

    public function supportsRowTriggers(): bool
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

    public function targetSchemaForPolicy(Request $request, RecipientPolicy $policy): array
    {
        if (! $policy->allowTeamRecipients) {
            return [
                'mode' => 'self_only',
            ];
        }

        return $this->targetSchema($request);
    }

    public function countResolvedTargets(array $recipients, Authenticatable $owner, Request $request, RecipientPolicy $policy): int
    {
        return count($policy->resolveDeliveryTargets($recipients, $owner, $request));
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
            $this->dispatchDeliveryEvent(
                count($emails),
                'schedule',
                $payload->table->name(),
                (string) Str::ulid(),
                $payload->tenantScope,
            );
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
            $this->dispatchDeliveryEvent(
                count($emails),
                'alert',
                $payload->table->name(),
                (string) Str::ulid(),
                $payload->tenantScope,
            );
        }
    }

    public function deliverRowTrigger(RowTriggerDeliveryPayload $payload): void
    {
        $emails = $this->resolveRowTriggerEmails($payload);

        if ($emails === []) {
            return;
        }

        $mailableClass = ContainerConfig::string('tabula.automations.channels.mail.row_trigger_mailable', RowTriggerFiredMail::class);

        $mailable = Container::getInstance()->make($mailableClass, [
            'payload' => $payload,
        ]);

        if ($mailable instanceof Mailable) {
            Mail::to($emails)->send($mailable);
            $this->dispatchDeliveryEvent(
                count($emails),
                'row_trigger',
                $payload->table->name(),
                $payload->deliveryId,
                $payload->tenantScope,
            );
        }
    }

    private function dispatchDeliveryEvent(
        int $targetCount,
        string $kind,
        string $tableName,
        string $deliveryId,
        ?string $tenantScope,
    ): void {
        if ($targetCount <= 0) {
            return;
        }

        $container = Container::getInstance();
        if (! $container->bound('events') || ! ContainerConfig::bool('tabula.observability.events', true)) {
            return;
        }

        DeliveryChannelDispatched::dispatch(
            $this->key(),
            $targetCount,
            $kind,
            $tableName,
            $deliveryId,
            $tenantScope,
        );
    }

    /**
     * @param  list<string>  $recipients
     * @return list<string>
     */
    private function resolveEmails(array $recipients, Authenticatable $owner, RecipientPolicy $policy, Request $request): array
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
     * @return list<string>
     */
    private function resolveRowTriggerEmails(RowTriggerDeliveryPayload $payload): array
    {
        if ($payload->actor !== null) {
            return $this->resolveEmails($payload->recipients, $payload->actor, $payload->policy, $payload->request);
        }

        if (! $payload->policy->allowTeamRecipients) {
            return [];
        }

        $emails = [];
        $candidates = array_slice(array_values(array_unique(array_filter(
            array_map(static fn (string $v): string => trim($v), $payload->recipients),
            static fn (string $v): bool => $v !== '',
        ))), 0, $payload->policy->maxRecipients);

        foreach ($candidates as $entry) {
            if ($entry === 'self') {
                continue;
            }

            if ($payload->policy->validateRecipient !== null && ! (bool) ($payload->policy->validateRecipient)($entry, $payload->request)) {
                continue;
            }

            if (str_starts_with($entry, 'user:')) {
                $userId = substr($entry, 5);
                $resolved = $userId !== ''
                    ? $payload->policy->resolveRecipientResolver()?->resolveUser($userId, $payload->tenantScope, $payload->request)
                    : null;

                if ($resolved instanceof Authenticatable) {
                    $email = RecipientPolicy::extractEmailFromOwner($resolved);
                    if ($email !== null) {
                        $emails[] = strtolower($email);
                    }
                } elseif (is_string($resolved) && filter_var($resolved, FILTER_VALIDATE_EMAIL) !== false) {
                    $emails[] = strtolower($resolved);
                }

                continue;
            }

            if (filter_var($entry, FILTER_VALIDATE_EMAIL) !== false && $payload->policy->isAllowedEmailDomain($entry)) {
                $emails[] = strtolower($entry);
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
