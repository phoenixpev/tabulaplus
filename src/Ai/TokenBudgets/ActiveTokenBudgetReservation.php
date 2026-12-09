<?php

declare(strict_types=1);

namespace Tabula\Ai\TokenBudgets;

use Tabula\Ai\AiTokenBudgetConfig;
use Tabula\Contracts\AiTokenBudgetStore;

/**
 * Per-call handle uniting an active reservation with the resolved store, config, and request metadata.
 *
 * @internal
 */
final readonly class ActiveTokenBudgetReservation
{
    public function __construct(
        public AiTokenBudgetStore $store,
        public AiTokenBudgetConfig $config,
        public AiTokenBudgetReservation $reservation,
        public string $actorId,
        public ?string $tenantId,
        public string $tableClass,
        public string $tableName,
        public string $capability,
        public string $driverName,
        public ?string $model,
        public mixed $user = null,
    ) {}
}
