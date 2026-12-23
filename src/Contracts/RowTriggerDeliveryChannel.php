<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Automations\RowTriggerDeliveryPayload;

/**
 * Companion interface for delivery channels capable of dispatching row-trigger automation notifications.
 */
interface RowTriggerDeliveryChannel
{
    public function supportsRowTriggers(): bool;

    public function deliverRowTrigger(RowTriggerDeliveryPayload $payload): void;
}
