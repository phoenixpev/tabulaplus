<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Automations\ScheduleCadence;
use Tabula\Contracts\ScheduledExportStore;
use Tabula\Drivers\DatabaseScopedRecordStore;
use Tabula\Enums\AutomationStatus;

/**
 * Owner- and tenant-scoped database persistence driver for tabula_scheduled_exports.
 */
final class DatabaseScheduledExportStore implements ScheduledExportStore
{
    private readonly DatabaseScopedRecordStore $records;

    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_scheduled_exports',
        private readonly mixed $scopeResolver = null,
    ) {
        $this->records = new DatabaseScopedRecordStore($this->table, 'sched', $this->connection);
    }

    public function isServerBacked(): bool
    {
        return true;
    }

    public function resolveTenantScope(Request $request): ?string
    {
        return OwnerAuthorizationGuard::resolveTenantScope($request, $this->scopeResolver);
    }

    public function listForUser(Request $request, string $tableName): array
    {
        $owner = $this->records->resolveOwner($request);

        if ($owner === null) {
            return [];
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);

        $query = $this->records->db()->table($this->table)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->records->applyTenantScope($query, $tenantScope);

        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->get();
        $items = [];

        foreach ($rows as $row) {
            $items[] = $this->hydrate($row);
        }

        return $items;
    }

    public function findForUser(Request $request, string $tableName, string $id): ?ScheduledExportRecord
    {
        $owner = $this->records->resolveOwner($request);

        if ($owner === null) {
            return null;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);

        $query = $this->records->db()->table($this->table)
            ->where('id', $id)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->records->applyTenantScope($query, $tenantScope);

        $row = $query->first();

        return $row !== null ? $this->hydrate($row) : null;
    }

    public function findById(string $id): ?ScheduledExportRecord
    {
        $row = $this->records->db()->table($this->table)->where('id', $id)->first();

        return $row !== null ? $this->hydrate($row) : null;
    }

    public function countOwned(Request $request, string $tableName): int
    {
        $owner = $this->records->resolveOwner($request);

        if ($owner === null) {
            return 0;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);

        $query = $this->records->db()->table($this->table)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->records->applyTenantScope($query, $tenantScope);

        return $query->count();
    }

    public function countForTenant(?string $tenantScope): int
    {
        $query = $this->records->db()->table($this->table);
        $this->records->applyTenantScope($query, $tenantScope);

        return $query->count();
    }

    public function create(Request $request, ScheduledExportRecord $record): ScheduledExportRecord
    {
        $owner = $this->records->resolveOwner($request);

        if ($owner === null) {
            throw ValidationException::withMessages(['owner' => ['Authentication is required.']]);
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);
        $id = $record->id !== '' ? $record->id : (string) Str::ulid();
        $now = CarbonImmutable::now('UTC');
        $nowSql = $now->toDateTimeString();

        $this->records->db()->table($this->table)->insert([
            'id' => $id,
            'table_name' => $record->tableName,
            'table_class' => $record->tableClass,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'tenant_scope' => $tenantScope,
            'saved_view_id' => $record->savedViewId,
            'schema_version' => $record->schemaVersion,
            'name' => $record->name,
            'format' => $record->format,
            'columns' => json_encode($record->columns, JSON_THROW_ON_ERROR),
            'state' => json_encode($record->state, JSON_THROW_ON_ERROR),
            'execution_meta' => json_encode($record->executionMeta, JSON_THROW_ON_ERROR),
            'cadence_preset' => $record->cadence->preset->value,
            'cadence_config' => json_encode($record->cadence->toArray(), JSON_THROW_ON_ERROR),
            'cron_expression' => $record->cronExpression,
            'timezone' => $record->timezone,
            'channel' => $record->channel,
            'recipients' => json_encode($record->recipients, JSON_THROW_ON_ERROR),
            'is_enabled' => $record->isEnabled,
            'status' => $record->status->value,
            'paused_reason' => $record->pausedReason,
            'paused_at' => $record->pausedAt?->utc()->toDateTimeString(),
            'consecutive_failures' => $record->consecutiveFailures,
            'last_run_at' => $record->lastRunAt?->utc()->toDateTimeString(),
            'last_status' => $record->lastStatus,
            'last_error' => $record->lastError,
            'next_run_at' => $record->nextRunAt?->utc()->toDateTimeString(),
            'created_at' => $nowSql,
            'updated_at' => $nowSql,
        ]);

        return $this->findById($id) ?? $record;
    }

    /**
     * Atomically enforce per-user and per-tenant quotas inside a database transaction before inserting.
     */
    public function createWithQuotas(
        Request $request,
        ScheduledExportRecord $record,
        int $maxPerUser,
        ?int $maxPerTenant,
    ): ScheduledExportRecord {
        $owner = $this->records->resolveOwner($request);

        if ($owner === null) {
            throw ValidationException::withMessages(['owner' => ['Authentication is required.']]);
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);

        $persist = function () use ($request, $record, $ownerType, $ownerId, $tenantScope, $maxPerUser, $maxPerTenant): ScheduledExportRecord {
            return $this->records->db()->transaction(function () use ($request, $record, $ownerType, $ownerId, $tenantScope, $maxPerUser, $maxPerTenant): ScheduledExportRecord {
                $tenantCount = null;

                if ($maxPerTenant !== null) {
                    $tenantQuery = $this->records->db()->table($this->table);
                    $this->records->applyTenantScope($tenantQuery, $tenantScope);

                    $tenantCount = $maxPerTenant <= 0
                        ? 0
                        : $tenantQuery->select('id')->orderBy('id')->limit($maxPerTenant)->lockForUpdate()->get()->count();
                }

                $ownedQuery = $this->records->db()->table($this->table)
                    ->where('table_name', $record->tableName)
                    ->where('owner_type', $ownerType)
                    ->where('owner_id', $ownerId);
                $this->records->applyTenantScope($ownedQuery, $tenantScope);

                $ownedCount = $maxPerUser <= 0
                    ? 0
                    : $ownedQuery->select('id')->orderBy('id')->limit($maxPerUser)->lockForUpdate()->get()->count();

                if ($ownedCount >= $maxPerUser) {
                    throw ValidationException::withMessages([
                        'name' => ["Maximum scheduled exports limit ({$maxPerUser}) reached for this table."],
                    ]);
                }

                if ($maxPerTenant !== null && $tenantCount >= $maxPerTenant) {
                    throw ValidationException::withMessages([
                        'name' => ["Tenant scheduled exports quota ({$maxPerTenant}) reached."],
                    ]);
                }

                return $this->create($request, $record);
            });
        };

        if (Container::getInstance()->bound('cache')) {
            $scopeKey = $maxPerTenant !== null
                ? 'tenant:'.hash('sha256', (string) ($tenantScope ?? ''))
                : 'owner:'.hash('sha256', implode("\0", [$record->tableName, $ownerType, $ownerId, (string) ($tenantScope ?? '')]));

            /** @var ScheduledExportRecord */
            return Cache::lock("tabula:quota:sched:{$scopeKey}", 10)->block(5, $persist);
        }

        return $persist();
    }

    public function update(Request $request, string $tableName, string $id, ScheduledExportRecord $record): ScheduledExportRecord
    {
        $owner = $this->records->resolveOwner($request);

        if ($owner === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);
        $nowSql = CarbonImmutable::now('UTC')->toDateTimeString();

        $query = $this->records->db()->table($this->table)
            ->where('id', $id)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->records->applyTenantScope($query, $tenantScope);

        $updated = $query->update([
            'saved_view_id' => $record->savedViewId,
            'schema_version' => $record->schemaVersion,
            'name' => $record->name,
            'format' => $record->format,
            'columns' => json_encode($record->columns, JSON_THROW_ON_ERROR),
            'state' => json_encode($record->state, JSON_THROW_ON_ERROR),
            'execution_meta' => json_encode($record->executionMeta, JSON_THROW_ON_ERROR),
            'cadence_preset' => $record->cadence->preset->value,
            'cadence_config' => json_encode($record->cadence->toArray(), JSON_THROW_ON_ERROR),
            'cron_expression' => $record->cronExpression,
            'timezone' => $record->timezone,
            'channel' => $record->channel,
            'recipients' => json_encode($record->recipients, JSON_THROW_ON_ERROR),
            'is_enabled' => $record->isEnabled,
            'status' => $record->status->value,
            'paused_reason' => $record->pausedReason,
            'paused_at' => $record->pausedAt?->utc()->toDateTimeString(),
            'consecutive_failures' => $record->consecutiveFailures,
            'next_run_at' => $record->nextRunAt?->utc()->toDateTimeString(),
            'updated_at' => $nowSql,
        ]);

        if ($updated === 0) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        return $this->findById($id) ?? $record;
    }

    public function delete(Request $request, string $tableName, string $id): void
    {
        $owner = $this->records->resolveOwner($request);

        if ($owner === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);

        $query = $this->records->db()->table($this->table)
            ->where('id', $id)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->records->applyTenantScope($query, $tenantScope);

        if ($query->delete() === 0) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }
    }

    public function cursorDue(CarbonImmutable $now, ?string $tableName = null, ?string $tenantScope = null): iterable
    {
        $utcNow = $now->utc()->toDateTimeString();
        $lastId = null;

        do {
            $query = $this->records->db()->table($this->table)
                ->where('is_enabled', true)
                ->whereNotNull('next_run_at')
                ->where('next_run_at', '<=', $utcNow)
                ->orderBy('id');

            if ($tableName !== null && $tableName !== '') {
                $query->where('table_name', $tableName);
            }

            if ($tenantScope !== null && $tenantScope !== '') {
                $query->where('tenant_scope', $tenantScope);
            }

            if ($lastId !== null) {
                $query->where('id', '>', $lastId);
            }

            $rows = $query->limit(100)->get();

            foreach ($rows as $row) {
                $lastId = (string) $row->id;
                yield $this->hydrate($row);
            }
        } while ($rows->count() === 100);
    }

    /**
     * Stream all enabled schedules (used by --force runs) using keyset pagination on id.
     *
     * @return iterable<ScheduledExportRecord>
     */
    public function cursorEnabled(?string $tableName = null, ?string $tenantScope = null): iterable
    {
        $lastId = null;

        do {
            $query = $this->records->db()->table($this->table)
                ->where('is_enabled', true)
                ->orderBy('id');

            if ($tableName !== null && $tableName !== '') {
                $query->where('table_name', $tableName);
            }

            if ($tenantScope !== null && $tenantScope !== '') {
                $query->where('tenant_scope', $tenantScope);
            }

            if ($lastId !== null) {
                $query->where('id', '>', $lastId);
            }

            $rows = $query->limit(100)->get();

            foreach ($rows as $row) {
                $lastId = (string) $row->id;
                yield $this->hydrate($row);
            }
        } while ($rows->count() === 100);
    }

    public function recordRunResult(
        string $id,
        string $status,
        ?string $error,
        CarbonImmutable $ranAt,
        CarbonImmutable $nextRunAt,
        int $consecutiveFailures,
    ): void {
        $this->records->db()->table($this->table)
            ->where('id', $id)
            ->update([
                'last_run_at' => $ranAt->utc()->toDateTimeString(),
                'last_status' => $status,
                'last_error' => $error,
                'next_run_at' => $nextRunAt->utc()->toDateTimeString(),
                'consecutive_failures' => max(0, $consecutiveFailures),
                'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
            ]);
    }

    public function markPaused(string $id, string $status, string $reason, CarbonImmutable $pausedAt): void
    {
        $this->records->db()->table($this->table)
            ->where('id', $id)
            ->update([
                'is_enabled' => false,
                'status' => $status,
                'paused_reason' => $reason,
                'paused_at' => $pausedAt->utc()->toDateTimeString(),
                'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
            ]);
    }

    private function hydrate(object $row): ScheduledExportRecord
    {
        $cadenceRaw = $this->decodeJsonArray($row->cadence_config ?? null);
        $cadence = ScheduleCadence::fromArray($cadenceRaw);
        $columns = array_values(array_map('strval', $this->decodeJsonArray($row->columns ?? null)));
        $recipients = array_values(array_map('strval', $this->decodeJsonArray($row->recipients ?? null)));

        /** @var class-string<AbstractTable> $tableClass */
        $tableClass = (string) $row->table_class;

        return new ScheduledExportRecord(
            id: (string) $row->id,
            tableName: (string) $row->table_name,
            tableClass: $tableClass,
            ownerType: (string) $row->owner_type,
            ownerId: (string) $row->owner_id,
            tenantScope: is_string($row->tenant_scope ?? null) ? $row->tenant_scope : null,
            savedViewId: is_string($row->saved_view_id ?? null) ? $row->saved_view_id : null,
            schemaVersion: (int) ($row->schema_version ?? 1),
            name: (string) $row->name,
            format: (string) $row->format,
            columns: $columns,
            state: $this->decodeJsonArray($row->state ?? null),
            executionMeta: $this->decodeJsonArray($row->execution_meta ?? null),
            cadence: $cadence,
            cronExpression: (string) $row->cron_expression,
            timezone: (string) ($row->timezone ?? 'UTC'),
            channel: (string) ($row->channel ?? 'mail'),
            recipients: $recipients,
            isEnabled: (bool) ($row->is_enabled ?? false),
            status: AutomationStatus::tryFrom((string) ($row->status ?? 'active')) ?? AutomationStatus::Active,
            pausedReason: is_string($row->paused_reason ?? null) ? $row->paused_reason : null,
            pausedAt: $this->parseTimestamp($row->paused_at ?? null),
            consecutiveFailures: (int) ($row->consecutive_failures ?? 0),
            lastRunAt: $this->parseTimestamp($row->last_run_at ?? null),
            lastStatus: is_string($row->last_status ?? null) ? $row->last_status : null,
            lastError: is_string($row->last_error ?? null) ? $row->last_error : null,
            nextRunAt: $this->parseTimestamp($row->next_run_at ?? null),
            createdAt: $this->parseTimestamp($row->created_at ?? null),
            updatedAt: $this->parseTimestamp($row->updated_at ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function parseTimestamp(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC');
    }
}
