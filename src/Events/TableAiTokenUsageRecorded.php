<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Ai\TokenBudgets\AiTokenBudgetSnapshot;

/**
 * Server-side metering event dispatched on every non-cached reconciled AI capability invocation.
 */
final class TableAiTokenUsageRecorded
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  list<AiTokenBudgetSnapshot>  $snapshots
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $capability,
        public readonly string $driver,
        public readonly ?string $model,
        public readonly string $actorId,
        public readonly ?string $tenantId,
        public readonly int $promptTokens,
        public readonly int $completionTokens,
        public readonly int $totalTokens,
        public readonly int $thoughtTokens,
        public readonly int $cachedTokens,
        public readonly int $billableTokens,
        public readonly bool $estimated,
        public readonly ?float $estimatedCostUsd,
        public readonly array $snapshots,
        public readonly mixed $user = null,
    ) {}
}
