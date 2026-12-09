<?php

declare(strict_types=1);

namespace Tabula\Ai\TokenBudgets;

use Carbon\CarbonImmutable;

/**
 * Immutable pre-flight admission result and reservation handle returned by AiTokenBudgetStore::reserve().
 */
final readonly class AiTokenBudgetReservation
{
    /**
     * @param  list<AiTokenBudgetWindow>  $windows
     */
    public function __construct(
        public string $reservationId,
        public bool $admitted,
        public int $reservedTokens,
        public array $windows,
        public CarbonImmutable $expiresAt,
        public ?AiTokenBudgetScope $exceededScope = null,
        public ?AiTokenBudgetSnapshot $exceededSnapshot = null,
    ) {}
}
