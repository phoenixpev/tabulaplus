<?php

declare(strict_types=1);

namespace Tabula\Ai\TokenBudgets;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Contracts\AiTokenBudgetStore;

/**
 * Zero-I/O no-op AiTokenBudgetStore used when token budgets are disabled or the 'null' store is configured.
 */
final class NullAiTokenBudgetStore implements AiTokenBudgetStore
{
    public function reserve(
        array $windows,
        int $estimatedTokens,
        int $reservationTtlSeconds,
        CarbonImmutable $now,
    ): AiTokenBudgetReservation {
        return new AiTokenBudgetReservation(
            reservationId: (string) Str::ulid(),
            admitted: true,
            reservedTokens: 0,
            windows: $windows,
            expiresAt: $now->addSeconds(max(15, $reservationTtlSeconds)),
        );
    }

    public function reconcile(
        AiTokenBudgetReservation $reservation,
        AiTokenUsage $usage,
        int $billableTokens,
        CarbonImmutable $now,
        array $context = [],
    ): array {
        $snapshots = [];

        foreach ($reservation->windows as $window) {
            $snapshots[] = $this->snapshot($window, $now);
        }

        return $snapshots;
    }

    public function release(AiTokenBudgetReservation $reservation, CarbonImmutable $now): void {}

    public function snapshot(AiTokenBudgetWindow $window, CarbonImmutable $now): AiTokenBudgetSnapshot
    {
        return new AiTokenBudgetSnapshot(
            scope: $window->scope,
            windowKey: $window->windowKey,
            resetAt: $window->resetAt,
            usedTokens: 0,
            reservedTokens: 0,
            limitTokens: $window->limit,
        );
    }

    public function markThresholdNotifiedIfUnset(
        AiTokenBudgetWindow $window,
        int $thresholdPercent,
        CarbonImmutable $now,
    ): bool {
        return false;
    }

    public function pruneExpired(int $retentionDays, CarbonImmutable $now): int
    {
        return 0;
    }
}
