<?php

declare(strict_types=1);

namespace Tabula\Automations\Channels;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Tabula\Automations\AlertDeliveryPayload;
use Tabula\Automations\Notifications\ScheduledExportReadyNotification;
use Tabula\Automations\Notifications\TableAlertTriggeredNotification;
use Tabula\Automations\RecipientPolicy;
use Tabula\Automations\ScheduledExportDeliveryPayload;
use Tabula\Contracts\DeliveryChannelDriver;
use Tabula\Support\ContainerConfig;

/**
 * Built-in Laravel Notification delivery channel supporting Notifiable user models and on-demand mail routes.
 */
final class NotificationDeliveryChannel implements DeliveryChannelDriver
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

    public function targetSchema(Request $request): array
    {
        return [
            'mode' => 'users_or_emails',
            'placeholder' => 'user:123 or name@company.com',
        ];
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

        $this->sendToResolvedTargets($payload->schedule->recipients, $payload->owner, $payload->policy, $payload->request, $notification);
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

        $this->sendToResolvedTargets($payload->alert->recipients, $payload->owner, $payload->policy, $payload->request, $notification);
    }

    /**
     * @param  list<string>  $recipients
     */
    private function sendToResolvedTargets(
        array $recipients,
        mixed $owner,
        RecipientPolicy $policy,
        Request $request,
        object $notification,
    ): void {
        foreach ($policy->resolveDeliveryTargets($recipients, $owner, $request) as $target) {
            $notifiable = $target['notifiable'];
            $email = $target['email'];

            if (is_object($notifiable) && method_exists($notifiable, 'notify')) {
                Notification::send($notifiable, $notification);

                continue;
            }

            if (is_string($email) && $email !== '') {
                Notification::route('mail', $email)->notify($notification);
            }
        }
    }
}
