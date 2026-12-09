<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Http\Request;
use Tabula\Automations\AlertDeliveryPayload;
use Tabula\Automations\RecipientPolicy;
use Tabula\Automations\ScheduledExportDeliveryPayload;

/**
 * Pluggable delivery channel driver for scheduled reports and threshold alerts (mail, notification, Slack, Teams).
 */
interface DeliveryChannelDriver
{
    public function key(): string;

    public function label(): string;

    public function supportsSchedules(): bool;

    public function supportsAlerts(): bool;

    /**
     * Schema describing what target input the UI should render:
     * 'self_only' | 'emails' | 'select_targets' | 'users_or_emails'
     *
     * @return array{mode: string, targets?: list<array{key: string, label: string}>, placeholder?: string}
     */
    public function targetSchema(Request $request): array;

    /**
     * Validate & normalize recipient/target identifiers. Throws ValidationException on invalid entry.
     *
     * @param  list<string>  $recipients
     * @return list<string>
     */
    public function validateRecipients(array $recipients, Request $request, RecipientPolicy $policy): array;

    public function deliverScheduledExport(ScheduledExportDeliveryPayload $payload): void;

    public function deliverAlert(AlertDeliveryPayload $payload): void;
}
