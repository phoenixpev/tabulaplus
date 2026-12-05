<?php

declare(strict_types=1);

namespace Tabula\Snapshots;

use Carbon\CarbonImmutable;

/**
 * Storage contract for short shareable query-state snapshots (?snapshot=<ulid>).
 */
interface ShareableSnapshotStore
{
    /**
     * @param  array<string, mixed>  $state
     */
    public function put(
        string $id,
        string $tableName,
        ?string $ownerType,
        ?string $ownerId,
        ?string $tenantScope,
        array $state,
        CarbonImmutable $expiresAt,
    ): void;

    /**
     * @return array{
     *     id: string,
     *     table_name: string,
     *     tenant_scope: string|null,
     *     state: array<string, mixed>,
     *     expires_at: string,
     * }|null
     */
    public function get(string $id, string $tableName): ?array;

    public function delete(string $id): void;

    public function pruneExpired(): int;
}
