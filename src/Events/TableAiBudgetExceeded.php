<?php

declare(strict_types=1);

namespace Tabula\Events;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Ai\TokenBudgets\AiTokenBudgetScope;

/**
 * Server-side audit and billing event dispatched when a pre-flight AI token budget cap blocks a request.
 */
final class TableAiBudgetExceeded
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $capability,
        public readonly string $driver,
        public readonly ?string $model,
        public readonly string $actorId,
        public readonly ?string $tenantId,
        public readonly AiTokenBudgetScope $scope,
        public readonly string $windowKey,
        public readonly CarbonImmutable $resetAt,
        public readonly int $retryAfter,
        public readonly int $usedTokens,
        public readonly int $reservedTokens,
        public readonly int $limitTokens,
        public readonly int $estimatedRequestTokens,
        public readonly mixed $user = null,
    ) {}
}
