<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots\Stores;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tabula\Contracts\FrozenSnapshotStore;
use Tabula\Exceptions\FrozenSnapshotConflictException;
use Tabula\Exceptions\FrozenSnapshotLockedException;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotListResult;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotSignOff;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotStatus;
use Tabula\FrozenSnapshots\FrozenSnapshotSigner;

/**
 * Transactional database store backed by tabula_frozen_snapshots with row-level locking and retention enforcement.
 */
final class DatabaseFrozenSnapshotStore implements FrozenSnapshotStore
{
    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_frozen_snapshots',
    ) {}

    public function isServerBacked(): bool
    {
        return true;
    }

    public function tableExists(): bool
    {
        return Schema::connection($this->connection)->hasTable($this->table);
    }

    public function create(FrozenSnapshotRecord $record): FrozenSnapshotRecord
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $created = $record->with([
            'createdAt' => $record->createdAt ?? $now,
            'updatedAt' => $record->updatedAt ?? $now,
        ]);

        $this->db()->table($this->table)->insert($this->serializeForRow($created));

        return $created;
    }

    public function find(string $id, string $tableName, ?string $tenantScope): ?FrozenSnapshotRecord
    {
        $row = $this->scopedQuery($tableName, $tenantScope)
            ->where('id', $id)
            ->first();

        return $row !== null ? $this->hydrate($row) : null;
    }

    public function list(
        string $tableName,
        ?string $tenantScope,
        array $filters = [],
        int $page = 1,
        int $perPage = 20,
    ): FrozenSnapshotListResult {
        $query = $this->scopedQuery($tableName, $tenantScope);

        if (array_key_exists('scope_fingerprint', $filters)) {
            $scopeFp = $filters['scope_fingerprint'];

            if ($scopeFp === null || $scopeFp === '') {
                $query->whereNull('scope_fingerprint');
            } else {
                $query->where('scope_fingerprint', $scopeFp);
            }
        }

        if (is_string($filters['status'] ?? null) && $filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }

        if (is_string($filters['search'] ?? null) && trim($filters['search']) !== '') {
            $needle = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($filters['search'])).'%';
            $query->where(static function (Builder $sub) use ($needle): void {
                $sub->where('period_label', 'like', $needle)
                    ->orWhere('description', 'like', $needle);
            });
        }

        $total = (int) (clone $query)->count();
        $normalizedPerPage = max(1, min(100, $perPage));
        $lastPage = max(1, (int) ceil($total / $normalizedPerPage));
        $normalizedPage = max(1, $page);

        $rows = $query
            ->orderByDesc('frozen_at')
            ->orderByDesc('id')
            ->forPage($normalizedPage, $normalizedPerPage)
            ->get();

        $items = [];

        foreach ($rows as $row) {
            $items[] = $this->hydrate($row);
        }

        return new FrozenSnapshotListResult(
            items: $items,
            total: $total,
            currentPage: $normalizedPage,
            perPage: $normalizedPerPage,
            lastPage: $lastPage,
        );
    }

    public function markCapturing(string $id, string $tableName, ?string $tenantScope): bool
    {
        $affected = $this->scopedQuery($tableName, $tenantScope)
            ->where('id', $id)
            ->where('status', FrozenSnapshotStatus::Pending->value)
            ->update([
                'status' => FrozenSnapshotStatus::Capturing->value,
                'updated_at' => CarbonImmutable::now('UTC')->startOfSecond()->toDateTimeString(),
            ]);

        return $affected === 1;
    }

    public function markReady(FrozenSnapshotRecord $sealedRecord): FrozenSnapshotRecord
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $updated = $sealedRecord->with([
            'status' => FrozenSnapshotStatus::Ready,
            'updatedAt' => $now,
        ]);

        $affected = $this->scopedQuery($updated->tableName, $updated->tenantScope)
            ->where('id', $updated->id)
            ->where('status', FrozenSnapshotStatus::Capturing->value)
            ->update($this->serializeForRow($updated, includePrimaryAndCreated: false));

        if ($affected !== 1) {
            throw FrozenSnapshotConflictException::notCapturing();
        }

        return $updated;
    }

    public function markFailed(
        string $id,
        string $tableName,
        ?string $tenantScope,
        string $errorMessage,
    ): bool {
        $affected = $this->scopedQuery($tableName, $tenantScope)
            ->where('id', $id)
            ->whereIn('status', [
                FrozenSnapshotStatus::Pending->value,
                FrozenSnapshotStatus::Capturing->value,
            ])
            ->update([
                'status' => FrozenSnapshotStatus::Failed->value,
                'error_message' => $errorMessage,
                'updated_at' => CarbonImmutable::now('UTC')->startOfSecond()->toDateTimeString(),
            ]);

        return $affected === 1;
    }

    public function appendSignOff(
        string $id,
        string $tableName,
        ?string $tenantScope,
        FrozenSnapshotSignOff $signOff,
        FrozenSnapshotStatus $nextStatus,
        bool $distinctRoles = false,
        bool $allowAdditionalSignOffs = true,
    ): FrozenSnapshotRecord {
        return $this->db()->transaction(function () use ($id, $tableName, $tenantScope, $signOff, $distinctRoles, $allowAdditionalSignOffs): FrozenSnapshotRecord {
            $row = $this->scopedQuery($tableName, $tenantScope)
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                throw new RuntimeException("Frozen snapshot [{$id}] not found for table [{$tableName}].");
            }

            return $this->validateAndPersistSignOff(
                $this->hydrate($row),
                $signOff,
                $distinctRoles,
                $allowAdditionalSignOffs,
            );
        });
    }

    /**
     * Atomically lock the snapshot row, run sign-off validation/signing against the locked record, and persist it.
     *
     * @param  Closure(FrozenSnapshotRecord): array{
     *     sign_off: FrozenSnapshotSignOff,
     *     distinct_roles?: bool,
     *     allow_additional_sign_offs?: bool,
     * }  $callback
     */
    public function recordSignOff(
        string $id,
        string $tableName,
        ?string $tenantScope,
        Closure $callback,
    ): ?FrozenSnapshotRecord {
        return $this->db()->transaction(function () use ($id, $tableName, $tenantScope, $callback): ?FrozenSnapshotRecord {
            $row = $this->scopedQuery($tableName, $tenantScope)
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return null;
            }

            $record = $this->hydrate($row);
            $payload = $callback($record);
            $signOff = $payload['sign_off'];
            $distinctRoles = (bool) ($payload['distinct_roles'] ?? false);
            $allowAdditionalSignOffs = (bool) ($payload['allow_additional_sign_offs'] ?? true);

            return $this->validateAndPersistSignOff($record, $signOff, $distinctRoles, $allowAdditionalSignOffs);
        });
    }

    public function delete(string $id, string $tableName, ?string $tenantScope): bool
    {
        return $this->db()->transaction(function () use ($id, $tableName, $tenantScope): bool {
            $row = $this->scopedQuery($tableName, $tenantScope)
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return false;
            }

            $record = $this->hydrate($row);

            if ($record->isLocked()) {
                throw new FrozenSnapshotLockedException(
                    lockedUntil: $record->lockedUntil,
                    isPermanentlyLocked: $record->isPermanentlyLocked,
                );
            }

            $deletedCount = $this->scopedQuery($tableName, $tenantScope)
                ->where('id', $id)
                ->delete();

            return $deletedCount > 0;
        });
    }

    public function pruneUnlocked(CarbonImmutable $now, CarbonImmutable $failedCutoff): array
    {
        if (! $this->tableExists()) {
            return [];
        }

        $nowStr = $now->utc()->toDateTimeString();
        $failedCutoffStr = $failedCutoff->utc()->toDateTimeString();
        $pruned = [];
        $lastId = null;

        do {
            $batchHasMore = false;

            $batchRecords = $this->db()->transaction(function () use ($nowStr, $failedCutoffStr, &$lastId, &$batchHasMore): array {
                $query = $this->db()->table($this->table)
                    ->where('is_permanently_locked', false)
                    ->where(static function (Builder $query) use ($nowStr): void {
                        $query->whereNull('locked_until')
                            ->orWhere('locked_until', '<=', $nowStr);
                    })
                    ->where(static function (Builder $query) use ($nowStr, $failedCutoffStr): void {
                        $query->where(static function (Builder $sub) use ($nowStr): void {
                            $sub->whereNotNull('expires_at')
                                ->where('expires_at', '<=', $nowStr);
                        })->orWhere(static function (Builder $sub) use ($failedCutoffStr): void {
                            $sub->where('status', FrozenSnapshotStatus::Failed->value)
                                ->where('created_at', '<=', $failedCutoffStr);
                        });
                    })
                    ->orderBy('id')
                    ->limit(500)
                    ->lockForUpdate();

                if ($lastId !== null) {
                    $query->where('id', '>', $lastId);
                }

                $rows = $query->get();

                if ($rows->isEmpty()) {
                    return [];
                }

                $batchHasMore = $rows->count() === 500;
                $candidates = [];
                $ids = [];

                foreach ($rows as $row) {
                    $hydrated = $this->hydrate($row);
                    $candidates[$hydrated->id] = $hydrated;
                    $ids[] = $hydrated->id;
                    $lastId = $hydrated->id;
                }

                $deletedCount = $this->db()->table($this->table)
                    ->whereIn('id', $ids)
                    ->where('is_permanently_locked', false)
                    ->where(static function (Builder $query) use ($nowStr): void {
                        $query->whereNull('locked_until')
                            ->orWhere('locked_until', '<=', $nowStr);
                    })
                    ->delete();

                if ($deletedCount === 0) {
                    return [];
                }

                if ($deletedCount === count($ids)) {
                    return array_values($candidates);
                }

                $surviving = array_flip(
                    $this->db()->table($this->table)
                        ->whereIn('id', $ids)
                        ->pluck('id')
                        ->map(static fn (mixed $v): string => (string) $v)
                        ->all(),
                );

                $actuallyDeleted = [];

                foreach ($candidates as $id => $record) {
                    if (! isset($surviving[$id])) {
                        $actuallyDeleted[] = $record;
                    }
                }

                return $actuallyDeleted;
            });

            foreach ($batchRecords as $deletedRecord) {
                $pruned[] = $deletedRecord;
            }
        } while ($batchHasMore);

        return $pruned;
    }

    private function validateAndPersistSignOff(
        FrozenSnapshotRecord $record,
        FrozenSnapshotSignOff $signOff,
        bool $distinctRoles,
        bool $allowAdditionalSignOffs,
    ): FrozenSnapshotRecord {
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $updated = $record->withAppendedSignOff(
            signOff: $signOff,
            distinctRoles: $distinctRoles,
            allowAdditionalSignOffs: $allowAdditionalSignOffs,
            now: $now,
        );

        $this->scopedQuery($record->tableName, $record->tenantScope)
            ->where('id', $record->id)
            ->update([
                'status' => $updated->status->value,
                'sign_offs' => self::encodeJsonPreserveFloats(array_map(
                    static fn (FrozenSnapshotSignOff $item): array => $item->toArray(),
                    $updated->signOffs,
                )),
                'signed_off_at' => $updated->signedOffAt?->utc()->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]);

        return $updated;
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    private function scopedQuery(string $tableName, ?string $tenantScope): Builder
    {
        $query = $this->db()->table($this->table)->where('table_name', $tableName);

        if ($tenantScope === null) {
            return $query->whereNull('tenant_scope');
        }

        return $query->where('tenant_scope', $tenantScope);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeForRow(FrozenSnapshotRecord $record, bool $includePrimaryAndCreated = true): array
    {
        $row = [
            'table_name' => $record->tableName,
            'tenant_scope' => $record->tenantScope,
            'scope_fingerprint' => $record->scopeFingerprint,
            'period_label' => $record->periodLabel,
            'description' => $record->description,
            'status' => $record->status->value,
            'frozen_at' => $record->frozenAt->utc()->toDateTimeString(),
            'query_state' => FrozenSnapshotSigner::canonicalJson($record->queryState),
            'schema_hash' => $record->schemaHash,
            'columns_fingerprint' => $record->columnsFingerprint,
            'columns_manifest' => FrozenSnapshotSigner::canonicalJson($record->columnsManifest),
            'summary_totals' => FrozenSnapshotSigner::canonicalJson($record->summaryTotals),
            'row_count' => $record->rowCount,
            'masked_mode' => $record->maskedMode,
            'storage_disk' => $record->storageDisk,
            'storage_path' => $record->storagePath,
            'compression' => $record->compression,
            'blob_size_bytes' => $record->blobSizeBytes,
            'blob_sha256' => $record->blobSha256,
            'format_version' => $record->formatVersion,
            'row_stream_hash' => $record->rowStreamHash,
            'content_hash' => $record->contentHash,
            'signing_key_id' => $record->signingKeyId,
            'signature' => $record->signature,
            'created_by_actor_id' => $record->createdByActorId,
            'created_by_type' => $record->createdByType,
            'created_by_id' => $record->createdById,
            'created_by_name' => $record->createdByName,
            'required_sign_offs' => $record->requiredSignOffs,
            'sign_offs' => self::encodeJsonPreserveFloats(array_map(
                static fn (FrozenSnapshotSignOff $item): array => $item->toArray(),
                $record->signOffs,
            )),
            'signed_off_at' => $record->signedOffAt?->utc()->toDateTimeString(),
            'is_permanently_locked' => $record->isPermanentlyLocked,
            'locked_until' => $record->lockedUntil?->utc()->toDateTimeString(),
            'expires_at' => $record->expiresAt?->utc()->toDateTimeString(),
            'error_message' => $record->errorMessage,
            'updated_at' => ($record->updatedAt ?? CarbonImmutable::now('UTC')->startOfSecond())->utc()->toDateTimeString(),
        ];

        if ($includePrimaryAndCreated) {
            $row['id'] = $record->id;
            $row['created_at'] = ($record->createdAt ?? CarbonImmutable::now('UTC')->startOfSecond())->utc()->toDateTimeString();
        }

        return $row;
    }

    private function hydrate(object $row): FrozenSnapshotRecord
    {
        $rawQueryState = $this->decodeJsonArray($row->query_state ?? null);
        /** @var list<array<string, mixed>> $manifest */
        $manifest = array_values(array_filter(
            $this->decodeJsonArray($row->columns_manifest ?? null),
            static fn (mixed $item): bool => is_array($item),
        ));
        $summaryTotals = $this->decodeJsonArray($row->summary_totals ?? null);
        $rawSignOffs = $this->decodeJsonArray($row->sign_offs ?? null);
        $signOffs = [];

        foreach ($rawSignOffs as $item) {
            if (is_array($item)) {
                $signOffs[] = FrozenSnapshotSignOff::fromArray($item);
            }
        }

        return new FrozenSnapshotRecord(
            id: (string) $row->id,
            tableName: (string) $row->table_name,
            tenantScope: is_string($row->tenant_scope ?? null) && $row->tenant_scope !== '' ? $row->tenant_scope : null,
            scopeFingerprint: is_string($row->scope_fingerprint ?? null) && $row->scope_fingerprint !== '' ? $row->scope_fingerprint : null,
            periodLabel: (string) $row->period_label,
            description: is_string($row->description ?? null) ? $row->description : null,
            status: FrozenSnapshotStatus::tryFrom((string) $row->status) ?? FrozenSnapshotStatus::Failed,
            frozenAt: CarbonImmutable::parse((string) $row->frozen_at, 'UTC')->utc()->startOfSecond(),
            queryState: $rawQueryState,
            schemaHash: (string) $row->schema_hash,
            columnsFingerprint: (string) $row->columns_fingerprint,
            columnsManifest: $manifest,
            summaryTotals: $summaryTotals,
            rowCount: (int) $row->row_count,
            maskedMode: (string) $row->masked_mode,
            storageDisk: (string) $row->storage_disk,
            storagePath: (string) $row->storage_path,
            compression: (string) $row->compression,
            blobSizeBytes: (int) $row->blob_size_bytes,
            blobSha256: is_string($row->blob_sha256 ?? null) && $row->blob_sha256 !== '' ? $row->blob_sha256 : null,
            formatVersion: (int) ($row->format_version ?? 1),
            rowStreamHash: is_string($row->row_stream_hash ?? null) && $row->row_stream_hash !== '' ? $row->row_stream_hash : null,
            contentHash: is_string($row->content_hash ?? null) && $row->content_hash !== '' ? $row->content_hash : null,
            signingKeyId: is_string($row->signing_key_id ?? null) && $row->signing_key_id !== '' ? $row->signing_key_id : null,
            signature: is_string($row->signature ?? null) && $row->signature !== '' ? $row->signature : null,
            createdByActorId: is_string($row->created_by_actor_id ?? null) && $row->created_by_actor_id !== '' ? $row->created_by_actor_id : null,
            createdByType: is_string($row->created_by_type ?? null) && $row->created_by_type !== '' ? $row->created_by_type : null,
            createdById: is_string($row->created_by_id ?? null) && $row->created_by_id !== '' ? $row->created_by_id : null,
            createdByName: is_string($row->created_by_name ?? null) && $row->created_by_name !== '' ? $row->created_by_name : null,
            requiredSignOffs: max(1, (int) ($row->required_sign_offs ?? 1)),
            signOffs: $signOffs,
            signedOffAt: is_string($row->signed_off_at ?? null) && $row->signed_off_at !== ''
                ? CarbonImmutable::parse($row->signed_off_at, 'UTC')->utc()->startOfSecond()
                : null,
            isPermanentlyLocked: (bool) $row->is_permanently_locked,
            lockedUntil: is_string($row->locked_until ?? null) && $row->locked_until !== ''
                ? CarbonImmutable::parse($row->locked_until, 'UTC')->utc()->startOfSecond()
                : null,
            expiresAt: is_string($row->expires_at ?? null) && $row->expires_at !== ''
                ? CarbonImmutable::parse($row->expires_at, 'UTC')->utc()->startOfSecond()
                : null,
            errorMessage: is_string($row->error_message ?? null) ? $row->error_message : null,
            createdAt: is_string($row->created_at ?? null) && $row->created_at !== ''
                ? CarbonImmutable::parse($row->created_at, 'UTC')->utc()->startOfSecond()
                : null,
            updatedAt: is_string($row->updated_at ?? null) && $row->updated_at !== ''
                ? CarbonImmutable::parse($row->updated_at, 'UTC')->utc()->startOfSecond()
                : null,
        );
    }

    /**
     * @return array<mixed>
     */
    private function decodeJsonArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private static function encodeJsonPreserveFloats(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        );
    }
}
