<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched after a delivery channel completes delivery to one or more authorized targets.
 */
final class DeliveryChannelDispatched
{
    use Dispatchable;

    public function __construct(
        public readonly string $channel,
        public readonly int $targetCount,
        public readonly string $kind,
        public readonly string $tableName,
        public readonly string $deliveryId,
        public readonly ?string $tenantScope,
    ) {}
}
