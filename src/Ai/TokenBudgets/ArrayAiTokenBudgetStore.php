<?php

declare(strict_types=1);

namespace Tabula\Ai\TokenBudgets;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Contracts\AiTokenBudgetStore;

/**
 * Deterministic in-memory AiTokenBudgetStore for offline testing and Tabula::fakeAiTokenBudgetStore().
 */
final class ArrayAiTokenBudgetStore implements AiTokenBudgetStore
{
    /**
     * @var array<string, array{
     *     used: int,
     *     prompt: int,
     *     completion: int,
     *     total: int,
     *     thought: int,
     *     cached: int,
     *     requests: int,
     *     reservations: array<string, array{tokens: int, expires_at: int}>
     * }>
     */
    private array $windows = [];

    /** @var array<string, bool> */
    private array $notifiedThresholds = [];

    /** @var array<string, true> */
    private array $reconciledReservations = [];

    /** @var list<array{reservation_id: string, billable_tokens: int, usage: AiTokenUsage, context: array<string, mixed>, recorded_at: CarbonImmutable}> */
    private array $reconciliations = [];

    public function reserve(
        array $windows,
        int $estimatedTokens,
        int $reservationTtlSeconds,
        CarbonImmutable $now,
    ): AiTokenBudgetReservation {
        $reservationId = (string) Str::ulid();
        $ttl = max(15, $reservationTtlSeconds);
        $expiresAt = $now->addSeconds($ttl);
        $nowTs = $now->getTimestamp();
        $reserveTokens = max(0, $estimatedTokens);

        if ($windows === []) {
            return new AiTokenBudgetReservation(
                reservationId: $reservationId,
                admitted: true,
                reservedTokens: 0,
                windows: [],
                expiresAt: $expiresAt,
            );
        }

        foreach (AiTokenBudgetScope::sortWindowsByPriority($windows) as $window) {
            $key = $this->stateKey($window->scope, $window->subjectKey, $window->windowKey);
            $state = $this->pruneWindowReservations($this->windows[$key] ?? $this->emptyState(), $nowTs);
            $this->windows[$key] = $state;
            $activeReserved = $this->sumReservations($state['reservations']);

            if (AiTokenBudgetScope::isBreached($window->limit, $state['used'], $activeReserved, $reserveTokens)) {
                return new AiTokenBudgetReservation(
                    reservationId: $reservationId,
                    admitted: false,
                    reservedTokens: 0,
                    windows: $windows,
                    expiresAt: $expiresAt,
                    exceededScope: $window->scope,
                    exceededSnapshot: $this->toSnapshot($window, $state, $activeReserved),
                );
            }
        }

        if ($reserveTokens > 0) {
            foreach ($windows as $window) {
                $key = $this->stateKey($window->scope, $window->subjectKey, $window->windowKey);
                $state = $this->windows[$key] ?? $this->emptyState();
                $state['reservations'][$reservationId] = [
                    'tokens' => $reserveTokens,
                    'expires_at' => $expiresAt->getTimestamp(),
                ];
                $this->windows[$key] = $state;
            }
        }

        return new AiTokenBudgetReservation(
            reservationId: $reservationId,
            admitted: true,
            reservedTokens: $reserveTokens,
            windows: $windows,
            expiresAt: $expiresAt,
        );
    }

    public function reconcile(
        AiTokenBudgetReservation $reservation,
        AiTokenUsage $usage,
        int $billableTokens,
        CarbonImmutable $now,
        array $context = [],
    ): array {
        if (isset($this->reconciledReservations[$reservation->reservationId])) {
            $snapshots = [];

            foreach ($reservation->windows as $window) {
                $snapshots[] = $this->snapshot($window, $now);
            }

            return $snapshots;
        }

        $this->reconciledReservations[$reservation->reservationId] = true;
        $nowTs = $now->getTimestamp();
        $snapshots = [];

        foreach ($reservation->windows as $window) {
            $key = $this->stateKey($window->scope, $window->subjectKey, $window->windowKey);
            $state = $this->pruneWindowReservations($this->windows[$key] ?? $this->emptyState(), $nowTs);
            unset($state['reservations'][$reservation->reservationId]);

            $state['used'] += max(0, $billableTokens);
            $state['prompt'] += max(0, $usage->inputTokens);
            $state['completion'] += max(0, $usage->outputTokens);
            $state['total'] += max(0, $usage->totalTokens);
            $state['thought'] += max(0, $usage->thoughtTokens);
            $state['cached'] += max(0, $usage->cachedTokens);
            $state['requests'] += 1;

            $this->windows[$key] = $state;
            $snapshots[] = $this->toSnapshot($window, $state, $this->sumReservations($state['reservations']));
        }

        $this->reconciliations[] = [
            'reservation_id' => $reservation->reservationId,
            'billable_tokens' => max(0, $billableTokens),
            'usage' => $usage,
            'context' => $context,
            'recorded_at' => $now,
        ];

        return $snapshots;
    }

    public function release(AiTokenBudgetReservation $reservation, CarbonImmutable $now): void
    {
        $nowTs = $now->getTimestamp();

        foreach ($reservation->windows as $window) {
            $key = $this->stateKey($window->scope, $window->subjectKey, $window->windowKey);

            if (! isset($this->windows[$key])) {
                continue;
            }

            $state = $this->pruneWindowReservations($this->windows[$key], $nowTs);
            unset($state['reservations'][$reservation->reservationId]);
            $this->windows[$key] = $state;
        }
    }

    public function snapshot(AiTokenBudgetWindow $window, CarbonImmutable $now): AiTokenBudgetSnapshot
    {
        $key = $this->stateKey($window->scope, $window->subjectKey, $window->windowKey);
        $state = $this->pruneWindowReservations($this->windows[$key] ?? $this->emptyState(), $now->getTimestamp());

        if (isset($this->windows[$key])) {
            $this->windows[$key] = $state;
        }

        return $this->toSnapshot($window, $state, $this->sumReservations($state['reservations']));
    }

    public function markThresholdNotifiedIfUnset(
        AiTokenBudgetWindow $window,
        int $thresholdPercent,
        CarbonImmutable $now,
    ): bool {
        $key = $this->stateKey($window->scope, $window->subjectKey, $window->windowKey).'|'.$thresholdPercent;

        if (isset($this->notifiedThresholds[$key])) {
            return false;
        }

        $this->notifiedThresholds[$key] = true;

        return true;
    }

    public function pruneExpired(int $retentionDays, CarbonImmutable $now): int
    {
        return 0;
    }

    public function seedUsage(
        AiTokenBudgetScope $scope,
        string $subjectKey,
        string $windowKey,
        int $usedTokens,
        int $requestCount = 0,
    ): self {
        $key = $this->stateKey($scope, $subjectKey, $windowKey);
        $state = $this->windows[$key] ?? $this->emptyState();
        $state['used'] = max(0, $usedTokens);
        $state['total'] = max(0, $usedTokens);
        $state['requests'] = max(0, $requestCount);
        $this->windows[$key] = $state;

        return $this;
    }

    /**
     * @return list<array{reservation_id: string, billable_tokens: int, usage: AiTokenUsage, context: array<string, mixed>, recorded_at: CarbonImmutable}>
     */
    public function recordedReconciliations(): array
    {
        return $this->reconciliations;
    }

    public function activeReservationsCount(): int
    {
        $uniqueIds = [];
        $nowTs = CarbonImmutable::now('UTC')->getTimestamp();

        foreach ($this->windows as $state) {
            foreach ($state['reservations'] as $reservationId => $entry) {
                if (($entry['expires_at'] ?? 0) > $nowTs) {
                    $uniqueIds[$reservationId] = true;
                }
            }
        }

        return count($uniqueIds);
    }

    public function reset(): self
    {
        $this->windows = [];
        $this->notifiedThresholds = [];
        $this->reconciledReservations = [];
        $this->reconciliations = [];

        return $this;
    }

    private function stateKey(AiTokenBudgetScope $scope, string $subjectKey, string $windowKey): string
    {
        return $scope->value.'|'.$subjectKey.'|'.$windowKey;
    }

    /**
     * @return array{
     *     used: int,
     *     prompt: int,
     *     completion: int,
     *     total: int,
     *     thought: int,
     *     cached: int,
     *     requests: int,
     *     reservations: array<string, array{tokens: int, expires_at: int}>
     * }
     */
    private function emptyState(): array
    {
        return [
            'used' => 0,
            'prompt' => 0,
            'completion' => 0,
            'total' => 0,
            'thought' => 0,
            'cached' => 0,
            'requests' => 0,
            'reservations' => [],
        ];
    }

    /**
     * @param  array{
     *     used: int,
     *     prompt: int,
     *     completion: int,
     *     total: int,
     *     thought: int,
     *     cached: int,
     *     requests: int,
     *     reservations: array<string, array{tokens: int, expires_at: int}>
     * }  $state
     * @return array{
     *     used: int,
     *     prompt: int,
     *     completion: int,
     *     total: int,
     *     thought: int,
     *     cached: int,
     *     requests: int,
     *     reservations: array<string, array{tokens: int, expires_at: int}>
     * }
     */
    private function pruneWindowReservations(array $state, int $nowTs): array
    {
        foreach ($state['reservations'] as $id => $entry) {
            if (($entry['expires_at'] ?? 0) <= $nowTs) {
                unset($state['reservations'][$id]);
            }
        }

        return $state;
    }

    /**
     * @param  array<string, array{tokens: int, expires_at: int}>  $reservations
     */
    private function sumReservations(array $reservations): int
    {
        $total = 0;

        foreach ($reservations as $entry) {
            $total += max(0, (int) ($entry['tokens'] ?? 0));
        }

        return $total;
    }

    /**
     * @param  array{
     *     used: int,
     *     prompt: int,
     *     completion: int,
     *     total: int,
     *     thought: int,
     *     cached: int,
     *     requests: int,
     *     reservations: array<string, array{tokens: int, expires_at: int}>
     * }  $state
     */
    private function toSnapshot(AiTokenBudgetWindow $window, array $state, int $activeReserved): AiTokenBudgetSnapshot
    {
        return new AiTokenBudgetSnapshot(
            scope: $window->scope,
            windowKey: $window->windowKey,
            resetAt: $window->resetAt,
            usedTokens: $state['used'],
            reservedTokens: $activeReserved,
            limitTokens: $window->limit,
            promptTokens: $state['prompt'],
            completionTokens: $state['completion'],
            totalTokens: $state['total'],
            thoughtTokens: $state['thought'],
            cachedTokens: $state['cached'],
            requestCount: $state['requests'],
        );
    }
}
