<?php

declare(strict_types=1);

namespace Tabula\Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Automations\ScheduleCadence;
use Tabula\Contracts\AlertStore;
use Tabula\Drivers\DatabaseScopedRecordStore;
use Tabula\Enums\AlertOperator;
use Tabula\Enums\AutomationStatus;

/**
 * Owner- and tenant-scoped database persistence driver for tabula_table_alerts and tabula_alert_runs.
 */
final class DatabaseAlertStore implements AlertStore
{
    private readonly DatabaseScopedRecordStore $records;

    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $alertsTable = 'tabula_table_alerts',
        private readonly string $runsTable = 'tabula_alert_runs',
        private readonly mixed $scopeResolver = null,
    ) {
        $this->records = new DatabaseScopedRecordStore($this->alertsTable, 'alerts', $this->connection);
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

        $query = $this->records->db()->table($this->alertsTable)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->records->applyTenantScope($query, $tenantScope);

        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->get();
        $items = [];

        foreach ($rows as $row) {
            $items[] = $this->hydrateAlert($row);
        }

        return $items;
    }

    public function findForUser(Request $request, string $tableName, string $id): ?TableAlertRecord
    {
        $owner = $this->records->resolveOwner($request);

        if ($owner === null) {
            return null;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);

        $query = $this->records->db()->table($this->alertsTable)
            ->where('id', $id)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->records->applyTenantScope($query, $tenantScope);

        $row = $query->first();

        return $row !== null ? $this->hydrateAlert($row) : null;
    }

    public function findById(string $id): ?TableAlertRecord
    {
        $row = $this->records->db()->table($this->alertsTable)->where('id', $id)->first();

        return $row !== null ? $this->hydrateAlert($row) : null;
    }

    public function countOwned(Request $request, string $tableName): int
    {
        $owner = $this->records->resolveOwner($request);

        if ($owner === null) {
            return 0;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);

        $query = $this->records->db()->table($this->alertsTable)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->records->applyTenantScope($query, $tenantScope);

        return $query->count();
    }

    public function countForTenant(?string $tenantScope): int
    {
        $query = $this->records->db()->table($this->alertsTable);
        $this->records->applyTenantScope($query, $tenantScope);

        return $query->count();
    }

    public function create(Request $request, TableAlertRecord $record): TableAlertRecord
    {
        $owner = $this->records->resolveOwner($request);

        if ($owner === null) {
            throw ValidationException::withMessages(['owner' => ['Authentication is required.']]);
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);
        $id = $record->id !== '' ? $record->id : (string) Str::ulid();
        $nowSql = CarbonImmutable::now('UTC')->toDateTimeString();

        $this->records->db()->table($this->alertsTable)->insert([
            'id' => $id,
            'table_name' => $record->tableName,
            'table_class' => $record->tableClass,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'tenant_scope' => $tenantScope,
            'saved_view_id' => $record->savedViewId,
            'schema_version' => $record->schemaVersion,
            'name' => $record->name,
            'state' => json_encode($record->state, JSON_THROW_ON_ERROR),
            'execution_meta' => json_encode($record->executionMeta, JSON_THROW_ON_ERROR),
            'metric_key' => $record->condition->metric,
            'operator' => $record->condition->operator->value,
            'threshold' => $record->condition->threshold,
            'only_on_state_change' => $record->condition->onlyOnStateChange,
            'notify_on_recovery' => $record->condition->notifyOnRecovery,
            'cooldown_minutes' => $record->condition->cooldownMinutes,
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
            'is_in_alert_state' => $record->isInAlertState,
            'last_value' => $record->lastValue,
            'consecutive_failures' => $record->consecutiveFailures,
            'last_evaluated_at' => $record->lastEvaluatedAt?->utc()->toDateTimeString(),
            'last_triggered_at' => $record->lastTriggeredAt?->utc()->toDateTimeString(),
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
        TableAlertRecord $record,
        int $maxPerUser,
        ?int $maxPerTenant,
    ): TableAlertRecord {
        $owner = $this->records->resolveOwner($request);

        if ($owner === null) {
            throw ValidationException::withMessages(['owner' => ['Authentication is required.']]);
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);

        $persist = function () use ($request, $record, $ownerType, $ownerId, $tenantScope, $maxPerUser, $maxPerTenant): TableAlertRecord {
            return $this->records->db()->transaction(function () use ($request, $record, $ownerType, $ownerId, $tenantScope, $maxPerUser, $maxPerTenant): TableAlertRecord {
                $tenantCount = null;

                if ($maxPerTenant !== null) {
                    $tenantQuery = $this->records->db()->table($this->alertsTable);
                    $this->records->applyTenantScope($tenantQuery, $tenantScope);

                    $tenantCount = $maxPerTenant <= 0
                        ? 0
                        : $tenantQuery->select('id')->orderBy('id')->limit($maxPerTenant)->lockForUpdate()->get()->count();
                }

                $ownedQuery = $this->records->db()->table($this->alertsTable)
                    ->where('table_name', $record->tableName)
                    ->where('owner_type', $ownerType)
                    ->where('owner_id', $ownerId);
                $this->records->applyTenantScope($ownedQuery, $tenantScope);

                $ownedCount = $maxPerUser <= 0
                    ? 0
                    : $ownedQuery->select('id')->orderBy('id')->limit($maxPerUser)->lockForUpdate()->get()->count();

                if ($ownedCount >= $maxPerUser) {
                    throw ValidationException::withMessages([
                        'name' => ["Maximum alerts limit ({$maxPerUser}) reached for this table."],
                    ]);
                }

                if ($maxPerTenant !== null && $tenantCount >= $maxPerTenant) {
                    throw ValidationException::withMessages([
                        'name' => ["Tenant alerts quota ({$maxPerTenant}) reached."],
                    ]);
                }

                return $this->create($request, $record);
            });
        };

        if (Container::getInstance()->bound('cache')) {
            $scopeKey = $maxPerTenant !== null
                ? 'tenant:'.hash('sha256', (string) ($tenantScope ?? ''))
                : 'owner:'.hash('sha256', implode("\0", [$record->tableName, $ownerType, $ownerId, (string) ($tenantScope ?? '')]));

            /** @var TableAlertRecord */
            return Cache::lock("tabula:quota:alerts:{$scopeKey}", 10)->block(5, $persist);
        }

        return $persist();
    }

    public function update(Request $request, string $tableName, string $id, TableAlertRecord $record): TableAlertRecord
    {
        $owner = $this->records->resolveOwner($request);

        if ($owner === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);
        $nowSql = CarbonImmutable::now('UTC')->toDateTimeString();

        $query = $this->records->db()->table($this->alertsTable)
            ->where('id', $id)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->records->applyTenantScope($query, $tenantScope);

        $updated = $query->update([
            'saved_view_id' => $record->savedViewId,
            'schema_version' => $record->schemaVersion,
            'name' => $record->name,
            'state' => json_encode($record->state, JSON_THROW_ON_ERROR),
            'execution_meta' => json_encode($record->executionMeta, JSON_THROW_ON_ERROR),
            'metric_key' => $record->condition->metric,
            'operator' => $record->condition->operator->value,
            'threshold' => $record->condition->threshold,
            'only_on_state_change' => $record->condition->onlyOnStateChange,
            'notify_on_recovery' => $record->condition->notifyOnRecovery,
            'cooldown_minutes' => $record->condition->cooldownMinutes,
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
            'is_in_alert_state' => $record->isInAlertState,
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

        $this->records->db()->transaction(function () use ($id, $tableName, $ownerType, $ownerId, $tenantScope): void {
            $query = $this->records->db()->table($this->alertsTable)
                ->where('id', $id)
                ->where('table_name', $tableName)
                ->where('owner_type', $ownerType)
                ->where('owner_id', $ownerId);
            $this->records->applyTenantScope($query, $tenantScope);

            if ($query->delete() === 0) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            $this->records->db()->table($this->runsTable)->where('alert_id', $id)->delete();
        });
    }

    public function cursorDue(CarbonImmutable $now, ?string $tableName = null, ?string $tenantScope = null): iterable
    {
        $utcNow = $now->utc()->toDateTimeString();
        $lastId = null;

        do {
            $query = $this->records->db()->table($this->alertsTable)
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
                yield $this->hydrateAlert($row);
            }
        } while ($rows->count() === 100);
    }

    /**
     * Stream all enabled alerts (used by --force runs) using keyset pagination on id.
     *
     * @return iterable<TableAlertRecord>
     */
    public function cursorEnabled(?string $tableName = null, ?string $tenantScope = null): iterable
    {
        $lastId = null;

        do {
            $query = $this->records->db()->table($this->alertsTable)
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
                yield $this->hydrateAlert($row);
            }
        } while ($rows->count() === 100);
    }

    public function recordEvaluation(TableAlertRecord $alert, AlertRunRecord $run, CarbonImmutable $nextRunAt): void
    {
        $this->records->db()->transaction(function () use ($alert, $run, $nextRunAt): void {
            $nowSql = CarbonImmutable::now('UTC')->toDateTimeString();

            $this->records->db()->table($this->alertsTable)
                ->where('id', $alert->id)
                ->update([
                    'is_in_alert_state' => $alert->isInAlertState,
                    'last_value' => $alert->lastValue,
                    'consecutive_failures' => max(0, $alert->consecutiveFailures),
                    'last_evaluated_at' => $run->evaluatedAt->utc()->toDateTimeString(),
                    'last_triggered_at' => $alert->lastTriggeredAt?->utc()->toDateTimeString(),
                    'next_run_at' => $nextRunAt->utc()->toDateTimeString(),
                    'updated_at' => $nowSql,
                ]);

            $this->records->db()->table($this->runsTable)->insert([
                'id' => $run->id !== '' ? $run->id : (string) Str::ulid(),
                'alert_id' => $run->alertId,
                'table_name' => $run->tableName,
                'tenant_scope' => $run->tenantScope,
                'outcome' => $run->outcome,
                'value' => $run->value,
                'previous_value' => $run->previousValue,
                'error' => $run->error,
                'evaluated_at' => $run->evaluatedAt->utc()->toDateTimeString(),
            ]);
        });
    }

    public function recentRuns(string $alertId, int $limit = 10): array
    {
        $rows = $this->records->db()->table($this->runsTable)
            ->where('alert_id', $alertId)
            ->orderByDesc('evaluated_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();

        $runs = [];

        foreach ($rows as $row) {
            $runs[] = $this->hydrateRun($row);
        }

        return $runs;
    }

    public function markPaused(string $id, string $status, string $reason, CarbonImmutable $pausedAt): void
    {
        $this->records->db()->table($this->alertsTable)
            ->where('id', $id)
            ->update([
                'is_enabled' => false,
                'status' => $status,
                'paused_reason' => $reason,
                'paused_at' => $pausedAt->utc()->toDateTimeString(),
                'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
            ]);
    }

    public function pruneRuns(CarbonImmutable $olderThan): int
    {
        if (! Schema::connection($this->connection)->hasTable($this->runsTable)) {
            return 0;
        }

        return $this->records->db()->table($this->runsTable)
            ->where('evaluated_at', '<', $olderThan->utc()->toDateTimeString())
            ->delete();
    }

    private function hydrateAlert(object $row): TableAlertRecord
    {
        $cadence = ScheduleCadence::fromArray($this->decodeJsonArray($row->cadence_config ?? null));
        $recipients = array_values(array_map('strval', $this->decodeJsonArray($row->recipients ?? null)));
        $operator = AlertOperator::tryFrom((string) ($row->operator ?? 'gt')) ?? AlertOperator::Gt;

        $condition = new AlertCondition(
            metric: (string) $row->metric_key,
            operator: $operator,
            threshold: (float) $row->threshold,
            onlyOnStateChange: (bool) ($row->only_on_state_change ?? true),
            notifyOnRecovery: (bool) ($row->notify_on_recovery ?? false),
            cooldownMinutes: (int) ($row->cooldown_minutes ?? 60),
        );

        /** @var class-string<AbstractTable> $tableClass */
        $tableClass = (string) $row->table_class;

        return new TableAlertRecord(
            id: (string) $row->id,
            tableName: (string) $row->table_name,
            tableClass: $tableClass,
            ownerType: (string) $row->owner_type,
            ownerId: (string) $row->owner_id,
            tenantScope: is_string($row->tenant_scope ?? null) ? $row->tenant_scope : null,
            savedViewId: is_string($row->saved_view_id ?? null) ? $row->saved_view_id : null,
            schemaVersion: (int) ($row->schema_version ?? 1),
            name: (string) $row->name,
            state: $this->decodeJsonArray($row->state ?? null),
            executionMeta: $this->decodeJsonArray($row->execution_meta ?? null),
            condition: $condition,
            cadence: $cadence,
            cronExpression: (string) $row->cron_expression,
            timezone: (string) ($row->timezone ?? 'UTC'),
            channel: (string) ($row->channel ?? 'mail'),
            recipients: $recipients,
            isEnabled: (bool) ($row->is_enabled ?? false),
            status: AutomationStatus::tryFrom((string) ($row->status ?? 'active')) ?? AutomationStatus::Active,
            pausedReason: is_string($row->paused_reason ?? null) ? $row->paused_reason : null,
            pausedAt: $this->parseTimestamp($row->paused_at ?? null),
            isInAlertState: (bool) ($row->is_in_alert_state ?? false),
            lastValue: $this->parseNumeric($row->last_value ?? null),
            consecutiveFailures: (int) ($row->consecutive_failures ?? 0),
            lastEvaluatedAt: $this->parseTimestamp($row->last_evaluated_at ?? null),
            lastTriggeredAt: $this->parseTimestamp($row->last_triggered_at ?? null),
            nextRunAt: $this->parseTimestamp($row->next_run_at ?? null),
            createdAt: $this->parseTimestamp($row->created_at ?? null),
            updatedAt: $this->parseTimestamp($row->updated_at ?? null),
        );
    }

    private function hydrateRun(object $row): AlertRunRecord
    {
        return new AlertRunRecord(
            id: (string) $row->id,
            alertId: (string) $row->alert_id,
            tableName: (string) $row->table_name,
            tenantScope: is_string($row->tenant_scope ?? null) ? $row->tenant_scope : null,
            outcome: (string) $row->outcome,
            value: $this->parseNumeric($row->value ?? null),
            previousValue: $this->parseNumeric($row->previous_value ?? null),
            error: is_string($row->error ?? null) ? $row->error : null,
            evaluatedAt: $this->parseTimestamp($row->evaluated_at ?? null) ?? CarbonImmutable::now('UTC'),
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

    private function parseNumeric(mixed $value): int|float|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        $float = (float) $value;

        if (fmod($float, 1.0) === 0.0) {
            return (int) $float;
        }

        return $float;
    }
}
