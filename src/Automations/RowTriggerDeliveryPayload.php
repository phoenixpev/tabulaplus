<?php

declare(strict_types=1);

namespace Tabula\Automations;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Tabula\AbstractTable;

/**
 * Immutable delivery payload passed to RowTriggerDeliveryChannel::deliverRowTrigger().
 *
 * Callers must ensure $rowSummary and $changedColumns contain only non-sensitive visible scalar
 * fields and never include MaskedTextCell plaintext values.
 */
final readonly class RowTriggerDeliveryPayload
{
    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, int|float|string|bool|null>  $rowSummary
     * @param  list<string>  $changedColumns
     * @param  list<string>  $recipients
     */
    public function __construct(
        public string $deliveryId,
        public string $triggerKey,
        public string $triggerLabel,
        public string $event,
        public AbstractTable $table,
        public string $rowKey,
        public array $rowSummary,
        public array $changedColumns,
        public array $recipients,
        public ?string $title,
        public ?string $message,
        public ?Authenticatable $actor,
        public Request $request,
        public RecipientPolicy $policy,
        public ?string $tenantScope,
        public CarbonImmutable $triggeredAt,
    ) {}
}
