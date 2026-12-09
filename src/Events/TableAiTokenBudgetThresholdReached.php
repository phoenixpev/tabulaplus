<?php

declare(strict_types=1);

namespace Tabula\Events;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Ai\TokenBudgets\AiTokenBudgetScope;

/**
 * Server-side soft-warning alert event dispatched once per window when consumption crosses the configured threshold.
 */
final class TableAiTokenBudgetThresholdReached
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $capability,
        public readonly string $actorId,
        public readonly ?string $tenantId,
        public readonly AiTokenBudgetScope $scope,
        public readonly string $windowKey,
        public readonly CarbonImmutable $resetAt,
        public readonly int $thresholdPercent,
        public readonly float $percentUsed,
        public readonly int $usedTokens,
        public readonly int $limitTokens,
        public readonly mixed $user = null,
    ) {}
}
