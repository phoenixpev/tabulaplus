<?php

declare(strict_types=1);

namespace Tabula\Ai\TokenBudgets;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Contracts\AiTokenBudgetStore;
use Tabula\Support\ContainerConfig;
use WeakMap;

/**
 * Optional durable AiTokenBudgetStore backed by the tabula_ai_token_usage rollup table.
 */
final class DatabaseAiTokenBudgetStore implements AiTokenBudgetStore
{
    /** @var WeakMap<AiTokenBudgetReservation, bool> */
    private WeakMap $reconciledReservations;

    public function __construct(
        private readonly ?string $connection = null,
        private readonly ?string $table = null,
    ) {
        $this->reconciledReservations = new WeakMap;
    }

    public function reserve(
        array $windows,
        int $estimatedTokens,
        int $reservationTtlSeconds,
        CarbonImmutable $now,
    ): AiTokenBudgetReservation {
        $reservationId = (string) Str::ulid();
        $ttl = max(15, $reservationTtlSeconds);
        $expiresAt = $now->addSeconds($ttl);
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

        $table = $this->resolveTable();
        $sortedForLock = $this->sortWindowsForLocking($windows);
        $nowTs = $now->getTimestamp();
        $nowStr = $now->utc()->toDateTimeString();

        return $this->db()->transaction(function () use ($table, $windows, $sortedForLock, $reservationId, $reserveTokens, $expiresAt, $nowTs, $nowStr): AiTokenBudgetReservation {
            // Lock existing rows in deterministic order first so MySQL InnoDB never upgrades INSERT IGNORE S-locks to X-locks.
            $lockedRows = $this->lockWindowsInOrder($table, $sortedForLock);
            $parsedStates = $this->parseLockedRowStates($windows, $lockedRows, $nowTs);

            $denied = $this->findBreachedReservation($windows, $parsedStates, $reservationId, $reserveTokens, $expiresAt);

            if ($denied !== null) {
                return $denied;
            }

            if ($reserveTokens > 0) {
                $missingWindows = $this->collectMissingWindows($sortedForLock, $lockedRows);

                if ($missingWindows !== []) {
                    $this->ensureRowsExist($table, $missingWindows, $nowStr);

                    foreach ($missingWindows as $window) {
                        $tupleKey = $this->windowTupleKey($window);
                        $row = $this->lockWindowRow($table, $window);
                        $lockedRows[$tupleKey] = $row;
                        $parsedStates[$tupleKey] = $this->parseWindowState($row, $nowTs);
                    }

                    // Re-check after inserting & locking missing rows in case a concurrent transaction committed usage/reservations first.
                    $deniedAfterInsert = $this->findBreachedReservation($windows, $parsedStates, $reservationId, $reserveTokens, $expiresAt);

                    if ($deniedAfterInsert !== null) {
                        return $deniedAfterInsert;
                    }
                }

                foreach ($sortedForLock as $window) {
                    $tupleKey = $this->windowTupleKey($window);
                    $state = $parsedStates[$tupleKey];
                    $active = $state['active'];
                    $active[$reservationId] = [
                        'tokens' => $reserveTokens,
                        'expires_at' => $expiresAt->getTimestamp(),
                    ];
                    $newReserved = $this->sumReservations($active);

                    $this->updateWindowByRowOrTuple($table, $window, $state['row'], [
                        'reserved_tokens' => $newReserved,
                        'active_reservations' => $this->encodeReservations($active),
                        'updated_at' => $nowStr,
                    ]);
                }
            }

            return new AiTokenBudgetReservation(
                reservationId: $reservationId,
                admitted: true,
                reservedTokens: $reserveTokens,
                windows: $windows,
                expiresAt: $expiresAt,
            );
        }, 3);
    }

    public function reconcile(
        AiTokenBudgetReservation $reservation,
        AiTokenUsage $usage,
        int $billableTokens,
        CarbonImmutable $now,
        array $context = [],
    ): array {
        if ($reservation->windows === []) {
            return [];
        }

        if ($this->isAlreadyReconciled($reservation)) {
            return array_map(
                fn (AiTokenBudgetWindow $window): AiTokenBudgetSnapshot => $this->snapshot($window, $now),
                $reservation->windows,
            );
        }

        $table = $this->resolveTable();
        $sortedForLock = $this->sortWindowsForLocking($reservation->windows);
        $nowTs = $now->getTimestamp();
        $nowStr = $now->utc()->toDateTimeString();

        $snapshotsByTuple = $this->db()->transaction(function () use ($table, $sortedForLock, $reservation, $usage, $billableTokens, $nowTs, $nowStr): array {
            $lockedRows = $this->lockWindowsInOrder($table, $sortedForLock);
            $missingWindows = $this->collectMissingWindows($sortedForLock, $lockedRows);

            if ($missingWindows !== []) {
                $this->ensureRowsExist($table, $missingWindows, $nowStr);

                foreach ($missingWindows as $window) {
                    $lockedRows[$this->windowTupleKey($window)] = $this->lockWindowRow($table, $window);
                }
            }

            $results = [];

            foreach ($sortedForLock as $window) {
                $tupleKey = $this->windowTupleKey($window);
                $row = $lockedRows[$tupleKey] ?? null;
                $active = $this->pruneExpiredReservations(
                    $this->decodeReservations($row?->active_reservations ?? null),
                    $nowTs,
                );
                unset($active[$reservation->reservationId]);
                $newReserved = $this->sumReservations($active);

                $newBillable = (int) ($row?->billable_tokens ?? 0) + max(0, $billableTokens);
                $newPrompt = (int) ($row?->prompt_tokens ?? 0) + max(0, $usage->inputTokens);
                $newCompletion = (int) ($row?->completion_tokens ?? 0) + max(0, $usage->outputTokens);
                $newTotal = (int) ($row?->total_tokens ?? 0) + max(0, $usage->totalTokens);
                $newThought = (int) ($row?->thought_tokens ?? 0) + max(0, $usage->thoughtTokens);
                $newCached = (int) ($row?->cached_tokens ?? 0) + max(0, $usage->cachedTokens);
                $newRequests = (int) ($row?->request_count ?? 0) + 1;

                $this->updateWindowByRowOrTuple($table, $window, $row, [
                    'billable_tokens' => $newBillable,
                    'reserved_tokens' => $newReserved,
                    'prompt_tokens' => $newPrompt,
                    'completion_tokens' => $newCompletion,
                    'total_tokens' => $newTotal,
                    'thought_tokens' => $newThought,
                    'cached_tokens' => $newCached,
                    'request_count' => $newRequests,
                    'active_reservations' => $this->encodeReservations($active),
                    'updated_at' => $nowStr,
                ]);

                $results[$tupleKey] = new AiTokenBudgetSnapshot(
                    scope: $window->scope,
                    windowKey: $window->windowKey,
                    resetAt: $window->resetAt,
                    usedTokens: $newBillable,
                    reservedTokens: $newReserved,
                    limitTokens: $window->limit,
                    promptTokens: $newPrompt,
                    completionTokens: $newCompletion,
                    totalTokens: $newTotal,
                    thoughtTokens: $newThought,
                    cachedTokens: $newCached,
                    requestCount: $newRequests,
                );
            }

            return $results;
        }, 3);

        $this->markReconciled($reservation);

        $ordered = [];

        foreach ($reservation->windows as $window) {
            $ordered[] = $snapshotsByTuple[$this->windowTupleKey($window)];
        }

        return $ordered;
    }

    public function release(AiTokenBudgetReservation $reservation, CarbonImmutable $now): void
    {
        if ($reservation->windows === []) {
            return;
        }

        $table = $this->resolveTable();
        $sortedForLock = $this->sortWindowsForLocking($reservation->windows);
        $nowTs = $now->getTimestamp();
        $nowStr = $now->utc()->toDateTimeString();

        $this->db()->transaction(function () use ($table, $sortedForLock, $reservation, $nowTs, $nowStr): void {
            foreach ($sortedForLock as $window) {
                $row = $this->lockWindowRow($table, $window);

                if ($row === null) {
                    continue;
                }

                $rawActive = $this->decodeReservations($row->active_reservations ?? null);
                $hadTarget = isset($rawActive[$reservation->reservationId]);
                $pruned = $this->pruneExpiredReservations($rawActive, $nowTs);
                unset($pruned[$reservation->reservationId]);

                if ($hadTarget || count($pruned) !== count($rawActive)) {
                    $this->updateWindowByRowOrTuple($table, $window, $row, [
                        'reserved_tokens' => $this->sumReservations($pruned),
                        'active_reservations' => $this->encodeReservations($pruned),
                        'updated_at' => $nowStr,
                    ]);
                }
            }
        }, 3);
    }

    public function snapshot(AiTokenBudgetWindow $window, CarbonImmutable $now): AiTokenBudgetSnapshot
    {
        $row = $this->findWindowRow($this->resolveTable(), $window);

        if ($row === null) {
            return $this->rowToSnapshot($window, null, 0);
        }

        $active = $this->pruneExpiredReservations(
            $this->decodeReservations($row->active_reservations ?? null),
            $now->getTimestamp(),
        );

        return $this->rowToSnapshot($window, $row, $this->sumReservations($active));
    }

    public function markThresholdNotifiedIfUnset(
        AiTokenBudgetWindow $window,
        int $thresholdPercent,
        CarbonImmutable $now,
    ): bool {
        $table = $this->resolveTable();
        $nowStr = $now->utc()->toDateTimeString();

        if ($this->updateThresholdIfUnset($table, $window, $thresholdPercent, $nowStr) === 1) {
            return true;
        }

        if ($this->findWindowRow($table, $window) !== null) {
            return false;
        }

        $this->ensureRowsExist($table, [$window], $nowStr);

        return $this->updateThresholdIfUnset($table, $window, $thresholdPercent, $nowStr) === 1;
    }

    public function pruneExpired(int $retentionDays, CarbonImmutable $now): int
    {
        $table = $this->resolveTable();

        if (! Schema::connection($this->resolveConnection())->hasTable($table)) {
            return 0;
        }

        $cutoff = $now->utc()->subDays(max(0, $retentionDays))->toDateTimeString();

        return $this->db()->table($table)
            ->where('window_resets_at', '<', $cutoff)
            ->delete();
    }

    private function resolveConnection(): ?string
    {
        return $this->connection ?? ContainerConfig::nullableString('tabula.ai.token_budgets.stores.database.connection');
    }

    private function resolveTable(): string
    {
        return $this->table ?? ContainerConfig::string('tabula.ai.token_budgets.stores.database.table', 'tabula_ai_token_usage');
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->resolveConnection());
    }

    /**
     * @param  list<AiTokenBudgetWindow>  $windows
     * @return list<AiTokenBudgetWindow>
     */
    private function sortWindowsForLocking(array $windows): array
    {
        $unique = [];

        foreach ($windows as $window) {
            $unique[$this->windowTupleKey($window)] ??= $window;
        }

        $sorted = array_values($unique);

        usort($sorted, function (AiTokenBudgetWindow $a, AiTokenBudgetWindow $b): int {
            return [
                $a->scope->subjectType(),
                $this->boundedString($a->subjectKey, 191),
                $a->scope->windowType(),
                $this->boundedString($a->windowKey, 16),
            ] <=> [
                $b->scope->subjectType(),
                $this->boundedString($b->subjectKey, 191),
                $b->scope->windowType(),
                $this->boundedString($b->windowKey, 16),
            ];
        });

        return $sorted;
    }

    /**
     * Lock existing window rows in deterministic order before creating any missing rows.
     *
     * @param  list<AiTokenBudgetWindow>  $sortedWindows
     * @return array<string, ?object>
     */
    private function lockWindowsInOrder(string $table, array $sortedWindows): array
    {
        $lockedRows = [];

        foreach ($sortedWindows as $window) {
            $tupleKey = $this->windowTupleKey($window);

            if (array_key_exists($tupleKey, $lockedRows)) {
                continue;
            }

            $lockedRows[$tupleKey] = $this->lockWindowRow($table, $window);
        }

        return $lockedRows;
    }

    /**
     * Collect distinct windows whose rollup rows were not present during the initial lock pass.
     *
     * @param  list<AiTokenBudgetWindow>  $sortedWindows
     * @param  array<string, ?object>  $lockedRows
     * @return list<AiTokenBudgetWindow>
     */
    private function collectMissingWindows(array $sortedWindows, array $lockedRows): array
    {
        $missing = [];

        foreach ($sortedWindows as $window) {
            $tupleKey = $this->windowTupleKey($window);

            if (($lockedRows[$tupleKey] ?? null) === null && ! isset($missing[$tupleKey])) {
                $missing[$tupleKey] = $window;
            }
        }

        return array_values($missing);
    }

    /**
     * @param  list<AiTokenBudgetWindow>  $windows
     * @param  array<string, ?object>  $lockedRows
     * @return array<string, array{row: ?object, active: array<string, array{tokens: int, expires_at: int}>, reserved: int}>
     */
    private function parseLockedRowStates(array $windows, array $lockedRows, int $nowTs): array
    {
        $parsedStates = [];

        foreach ($windows as $window) {
            $tupleKey = $this->windowTupleKey($window);
            $parsedStates[$tupleKey] = $this->parseWindowState($lockedRows[$tupleKey] ?? null, $nowTs);
        }

        return $parsedStates;
    }

    /**
     * @return array{row: ?object, active: array<string, array{tokens: int, expires_at: int}>, reserved: int}
     */
    private function parseWindowState(?object $row, int $nowTs): array
    {
        $active = $this->pruneExpiredReservations(
            $this->decodeReservations($row?->active_reservations ?? null),
            $nowTs,
        );

        return [
            'row' => $row,
            'active' => $active,
            'reserved' => $this->sumReservations($active),
        ];
    }

    /**
     * @param  list<AiTokenBudgetWindow>  $windows
     * @param  array<string, array{row: ?object, active: array<string, array{tokens: int, expires_at: int}>, reserved: int}>  $parsedStates
     */
    private function findBreachedReservation(
        array $windows,
        array $parsedStates,
        string $reservationId,
        int $reserveTokens,
        CarbonImmutable $expiresAt,
    ): ?AiTokenBudgetReservation {
        foreach (AiTokenBudgetScope::sortWindowsByPriority($windows) as $window) {
            $tupleKey = $this->windowTupleKey($window);
            $state = $parsedStates[$tupleKey];
            $used = (int) ($state['row']?->billable_tokens ?? 0);

            if (AiTokenBudgetScope::isBreached($window->limit, $used, $state['reserved'], $reserveTokens)) {
                return new AiTokenBudgetReservation(
                    reservationId: $reservationId,
                    admitted: false,
                    reservedTokens: 0,
                    windows: $windows,
                    expiresAt: $expiresAt,
                    exceededScope: $window->scope,
                    exceededSnapshot: $this->rowToSnapshot($window, $state['row'], $state['reserved']),
                );
            }
        }

        return null;
    }

    private function updateThresholdIfUnset(string $table, AiTokenBudgetWindow $window, int $thresholdPercent, string $nowStr): int
    {
        return $this->db()->table($table)
            ->where('scope_type', $window->scope->subjectType())
            ->where('subject_key', $this->boundedString($window->subjectKey, 191))
            ->where('window_type', $window->scope->windowType())
            ->where('window_key', $this->boundedString($window->windowKey, 16))
            ->where(static function ($query) use ($thresholdPercent): void {
                $query->whereNull('threshold_notified_percent')
                    ->orWhere('threshold_notified_percent', '<', $thresholdPercent);
            })
            ->update([
                'threshold_notified_percent' => $thresholdPercent,
                'threshold_notified_at' => $nowStr,
                'updated_at' => $nowStr,
            ]);
    }

    /**
     * @param  list<AiTokenBudgetWindow>  $windows
     */
    private function ensureRowsExist(string $table, array $windows, string $timestamp): void
    {
        if ($windows === []) {
            return;
        }

        $rows = [];

        foreach ($windows as $window) {
            $rows[] = [
                'id' => (string) Str::ulid(),
                'scope_type' => $window->scope->subjectType(),
                'subject_key' => $this->boundedString($window->subjectKey, 191),
                'tenant_id' => $window->tenantId !== null ? $this->boundedString($window->tenantId, 128) : null,
                'actor_id' => $window->actorId !== null ? $this->boundedString($window->actorId, 128) : null,
                'window_type' => $window->scope->windowType(),
                'window_key' => $this->boundedString($window->windowKey, 16),
                'window_resets_at' => $window->resetAt->utc()->toDateTimeString(),
                'billable_tokens' => 0,
                'reserved_tokens' => 0,
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
                'thought_tokens' => 0,
                'cached_tokens' => 0,
                'request_count' => 0,
                'active_reservations' => null,
                'threshold_notified_percent' => null,
                'threshold_notified_at' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        $this->db()->table($table)->insertOrIgnore($rows);
    }

    private function lockWindowRow(string $table, AiTokenBudgetWindow $window): ?object
    {
        return $this->db()->table($table)
            ->where('scope_type', $window->scope->subjectType())
            ->where('subject_key', $this->boundedString($window->subjectKey, 191))
            ->where('window_type', $window->scope->windowType())
            ->where('window_key', $this->boundedString($window->windowKey, 16))
            ->lockForUpdate()
            ->first();
    }

    private function findWindowRow(string $table, AiTokenBudgetWindow $window): ?object
    {
        return $this->db()->table($table)
            ->where('scope_type', $window->scope->subjectType())
            ->where('subject_key', $this->boundedString($window->subjectKey, 191))
            ->where('window_type', $window->scope->windowType())
            ->where('window_key', $this->boundedString($window->windowKey, 16))
            ->first();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function updateWindowByRowOrTuple(string $table, AiTokenBudgetWindow $window, ?object $row, array $attributes): void
    {
        $query = $this->db()->table($table);

        if ($row !== null && isset($row->id)) {
            $query->where('id', $row->id);
        } else {
            $query->where('scope_type', $window->scope->subjectType())
                ->where('subject_key', $this->boundedString($window->subjectKey, 191))
                ->where('window_type', $window->scope->windowType())
                ->where('window_key', $this->boundedString($window->windowKey, 16));
        }

        $query->update($attributes);
    }

    private function windowTupleKey(AiTokenBudgetWindow $window): string
    {
        return $window->scope->subjectType().'|'.$this->boundedString($window->subjectKey, 191).'|'.$window->scope->windowType().'|'.$this->boundedString($window->windowKey, 16);
    }

    /**
     * @return array<string, array{tokens: int, expires_at: int}>
     */
    private function decodeReservations(mixed $raw): array
    {
        $decoded = is_array($raw)
            ? $raw
            : (is_string($raw) && $raw !== '' ? json_decode($raw, true) : []);

        if (! is_array($decoded)) {
            return [];
        }

        $normalized = [];

        foreach ($decoded as $id => $entry) {
            if (is_string($id) && is_array($entry)) {
                $normalized[$id] = [
                    'tokens' => max(0, (int) ($entry['tokens'] ?? 0)),
                    'expires_at' => (int) ($entry['expires_at'] ?? 0),
                ];
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, array{tokens: int, expires_at: int}>  $reservations
     * @return array<string, array{tokens: int, expires_at: int}>
     */
    private function pruneExpiredReservations(array $reservations, int $nowTs): array
    {
        foreach ($reservations as $id => $entry) {
            if ($entry['expires_at'] <= $nowTs) {
                unset($reservations[$id]);
            }
        }

        return $reservations;
    }

    /**
     * @param  array<string, array{tokens: int, expires_at: int}>  $reservations
     */
    private function sumReservations(array $reservations): int
    {
        $sum = 0;

        foreach ($reservations as $entry) {
            $sum += max(0, $entry['tokens']);
        }

        return $sum;
    }

    /**
     * @param  array<string, array{tokens: int, expires_at: int}>  $reservations
     */
    private function encodeReservations(array $reservations): ?string
    {
        if ($reservations === []) {
            return null;
        }

        return json_encode($reservations, JSON_THROW_ON_ERROR);
    }

    private function rowToSnapshot(AiTokenBudgetWindow $window, ?object $row, int $activeReserved): AiTokenBudgetSnapshot
    {
        return new AiTokenBudgetSnapshot(
            scope: $window->scope,
            windowKey: $window->windowKey,
            resetAt: $window->resetAt,
            usedTokens: (int) ($row?->billable_tokens ?? 0),
            reservedTokens: $activeReserved,
            limitTokens: $window->limit,
            promptTokens: (int) ($row?->prompt_tokens ?? 0),
            completionTokens: (int) ($row?->completion_tokens ?? 0),
            totalTokens: (int) ($row?->total_tokens ?? 0),
            thoughtTokens: (int) ($row?->thought_tokens ?? 0),
            cachedTokens: (int) ($row?->cached_tokens ?? 0),
            requestCount: (int) ($row?->request_count ?? 0),
        );
    }

    private function isAlreadyReconciled(AiTokenBudgetReservation $reservation): bool
    {
        if ($this->reconciledReservations->offsetExists($reservation)) {
            return true;
        }

        $cache = ContainerConfig::optionalCacheStore();

        return $cache !== null && $cache->has($this->reconciledCacheKey($reservation->reservationId));
    }

    private function markReconciled(AiTokenBudgetReservation $reservation): void
    {
        $this->reconciledReservations[$reservation] = true;

        $cache = ContainerConfig::optionalCacheStore();
        $cache?->put($this->reconciledCacheKey($reservation->reservationId), 1, 600);
    }

    private function reconciledCacheKey(string $reservationId): string
    {
        return "tabula:ai:budget:db_reconciled:{$reservationId}";
    }

    private function boundedString(string $value, int $maxLength): string
    {
        return mb_strlen($value) > $maxLength ? mb_substr($value, 0, $maxLength) : $value;
    }
}
