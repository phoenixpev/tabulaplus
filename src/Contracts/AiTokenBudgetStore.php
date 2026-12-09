<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Carbon\CarbonImmutable;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\TokenBudgets\AiTokenBudgetReservation;
use Tabula\Ai\TokenBudgets\AiTokenBudgetSnapshot;
use Tabula\Ai\TokenBudgets\AiTokenBudgetWindow;

/**
 * Pluggable persistence contract for atomic pre-flight AI token budget reservation and post-call usage reconciliation.
 */
interface AiTokenBudgetStore
{
    /**
     * Atomically check all windows and reserve estimated tokens across every window (all-or-nothing).
     *
     * @param  list<AiTokenBudgetWindow>  $windows
     */
    public function reserve(
        array $windows,
        int $estimatedTokens,
        int $reservationTtlSeconds,
        CarbonImmutable $now,
    ): AiTokenBudgetReservation;

    /**
     * Atomically release the reservation and record actual raw + billable token usage across all windows.
     *
     * @param  array{table_name?: string, capability?: string, driver?: string, model?: ?string, actor_id?: string, tenant_id?: ?string}  $context
     * @return list<AiTokenBudgetSnapshot>
     */
    public function reconcile(
        AiTokenBudgetReservation $reservation,
        AiTokenUsage $usage,
        int $billableTokens,
        CarbonImmutable $now,
        array $context = [],
    ): array;

    /**
     * Atomically release an active reservation without billing tokens (e.g., upstream transport/5xx failure).
     */
    public function release(AiTokenBudgetReservation $reservation, CarbonImmutable $now): void;

    /**
     * Read current usage snapshot for a specific window (useful for billing inspection & tests).
     */
    public function snapshot(AiTokenBudgetWindow $window, CarbonImmutable $now): AiTokenBudgetSnapshot;

    /**
     * Atomically mark the soft-warning threshold as notified for this window.
     * Returns true ONLY on the first call for this (scope, subjectKey, windowKey, thresholdPercent); false thereafter.
     */
    public function markThresholdNotifiedIfUnset(
        AiTokenBudgetWindow $window,
        int $thresholdPercent,
        CarbonImmutable $now,
    ): bool;

    /**
     * Prune expired rollup rows older than retention days (no-op for TTL-backed cache stores).
     */
    public function pruneExpired(int $retentionDays, CarbonImmutable $now): int;
}
