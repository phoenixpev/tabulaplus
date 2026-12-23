<?php

declare(strict_types=1);

namespace Tabula\Automations\Channels;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tabula\Automations\AlertDeliveryPayload;
use Tabula\Automations\Notifications\RowTriggerFiredNotification;
use Tabula\Automations\Notifications\ScheduledExportReadyNotification;
use Tabula\Automations\Notifications\TableAlertTriggeredNotification;
use Tabula\Automations\RecipientPolicy;
use Tabula\Automations\RowTriggerDeliveryPayload;
use Tabula\Automations\ScheduledExportDeliveryPayload;
use Tabula\Contracts\DeliveryChannelDriver;
use Tabula\Contracts\PolicyAwareDeliveryChannel;
use Tabula\Contracts\RowTriggerDeliveryChannel;
use Tabula\Events\DeliveryChannelDispatched;
use Tabula\Support\ContainerConfig;

/**
 * Built-in Laravel Notification delivery channel supporting Notifiable user models and on-demand mail routes.
 */
final class NotificationDeliveryChannel implements DeliveryChannelDriver, PolicyAwareDeliveryChannel, RowTriggerDeliveryChannel
{
    public function key(): string
    {
        return 'notification';
    }

    public function label(): string
    {
        return 'Notification';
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
            'mode' => 'users_or_emails',
            'placeholder' => 'user:123 or name@company.com',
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
        $notificationClass = ContainerConfig::string(
            'tabula.automations.channels.notification.notification',
            ScheduledExportReadyNotification::class,
        );

        $notification = Container::getInstance()->make($notificationClass, [
            'payload' => $payload,
        ]);

        $sent = $this->sendToResolvedTargets($payload->schedule->recipients, $payload->owner, $payload->policy, $payload->request, $notification);
        $this->dispatchDeliveryEvent(
            $sent,
            'schedule',
            $payload->table->name(),
            (string) Str::ulid(),
            $payload->tenantScope,
        );
    }

    public function deliverAlert(AlertDeliveryPayload $payload): void
    {
        $notificationClass = ContainerConfig::string(
            'tabula.automations.channels.notification.alert_notification',
            TableAlertTriggeredNotification::class,
        );

        $notification = Container::getInstance()->make($notificationClass, [
            'payload' => $payload,
        ]);

        $sent = $this->sendToResolvedTargets($payload->alert->recipients, $payload->owner, $payload->policy, $payload->request, $notification);
        $this->dispatchDeliveryEvent(
            $sent,
            'alert',
            $payload->table->name(),
            (string) Str::ulid(),
            $payload->tenantScope,
        );
    }

    public function deliverRowTrigger(RowTriggerDeliveryPayload $payload): void
    {
        $targets = $this->resolveRowTriggerTargets($payload);

        if ($targets === []) {
            return;
        }

        $notificationClass = ContainerConfig::string(
            'tabula.automations.channels.notification.row_trigger_notification',
            RowTriggerFiredNotification::class,
        );

        $notification = Container::getInstance()->make($notificationClass, [
            'payload' => $payload,
        ]);

        $sent = 0;

        foreach ($targets as $target) {
            $notifiable = $target['notifiable'];
            $email = $target['email'];

            if (is_object($notifiable) && method_exists($notifiable, 'notify')) {
                Notification::send($notifiable, $notification);
                $sent++;

                continue;
            }

            if (is_string($email) && $email !== '') {
                Notification::route('mail', $email)->notify($notification);
                $sent++;
            }
        }

        $this->dispatchDeliveryEvent(
            $sent,
            'row_trigger',
            $payload->table->name(),
            $payload->deliveryId,
            $payload->tenantScope,
        );
    }

    /**
     * @param  list<string>  $recipients
     */
    private function sendToResolvedTargets(
        array $recipients,
        Authenticatable $owner,
        RecipientPolicy $policy,
        Request $request,
        object $notification,
    ): int {
        $sent = 0;

        foreach ($policy->resolveDeliveryTargets($recipients, $owner, $request) as $target) {
            $notifiable = $target['notifiable'];
            $email = $target['email'];

            if (is_object($notifiable) && method_exists($notifiable, 'notify')) {
                Notification::send($notifiable, $notification);
                $sent++;

                continue;
            }

            if (is_string($email) && $email !== '') {
                Notification::route('mail', $email)->notify($notification);
                $sent++;
            }
        }

        return $sent;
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
     * @return list<array{email: ?string, notifiable: ?object}>
     */
    private function resolveRowTriggerTargets(RowTriggerDeliveryPayload $payload): array
    {
        if ($payload->actor !== null) {
            return $payload->policy->resolveDeliveryTargets($payload->recipients, $payload->actor, $payload->request);
        }

        if (! $payload->policy->allowTeamRecipients) {
            return [];
        }

        $targets = [];
        $seen = [];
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
                    $key = 'user:'.$userId;
                    if (! isset($seen[$key])) {
                        $seen[$key] = true;
                        $targets[] = [
                            'email' => RecipientPolicy::extractEmailFromOwner($resolved),
                            'notifiable' => $resolved,
                        ];
                    }
                } elseif (is_string($resolved) && filter_var($resolved, FILTER_VALIDATE_EMAIL) !== false) {
                    $lower = strtolower($resolved);
                    $key = 'email:'.$lower;
                    if (! isset($seen[$key])) {
                        $seen[$key] = true;
                        $targets[] = ['email' => $lower, 'notifiable' => null];
                    }
                }

                continue;
            }

            if (filter_var($entry, FILTER_VALIDATE_EMAIL) !== false && $payload->policy->isAllowedEmailDomain($entry)) {
                $lower = strtolower($entry);
                $key = 'email:'.$lower;
                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    $targets[] = ['email' => $lower, 'notifiable' => null];
                }
            }
        }

        return $targets;
    }
}
