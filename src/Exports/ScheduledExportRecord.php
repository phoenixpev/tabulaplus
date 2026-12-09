<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Carbon\CarbonImmutable;
use Tabula\AbstractTable;
use Tabula\Automations\ScheduleCadence;
use Tabula\Enums\AutomationStatus;
use Tabula\Query\TableExecutionContext;

/**
 * Immutable persisted self-service scheduled export DTO with wire and execution-context conversion helpers.
 */
final readonly class ScheduledExportRecord
{
    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $executionMeta
     * @param  list<string>  $recipients
     */
    public function __construct(
        public string $id,
        public string $tableName,
        public string $tableClass,
        public string $ownerType,
        public string $ownerId,
        public ?string $tenantScope,
        public ?string $savedViewId,
        public int $schemaVersion,
        public string $name,
        public string $format,
        public array $columns,
        public array $state,
        public array $executionMeta,
        public ScheduleCadence $cadence,
        public string $cronExpression,
        public string $timezone,
        public string $channel,
        public array $recipients,
        public bool $isEnabled,
        public AutomationStatus $status,
        public ?string $pausedReason = null,
        public ?CarbonImmutable $pausedAt = null,
        public int $consecutiveFailures = 0,
        public ?CarbonImmutable $lastRunAt = null,
        public ?string $lastStatus = null,
        public ?string $lastError = null,
        public ?CarbonImmutable $nextRunAt = null,
        public ?CarbonImmutable $createdAt = null,
        public ?CarbonImmutable $updatedAt = null,
        public ?string $savedViewName = null,
    ) {}

    public function toExecutionContext(?CarbonImmutable $now = null): TableExecutionContext
    {
        $meta = $this->executionMeta;
        $state = $this->state;

        if ($now !== null && (! isset($state['now']) || ! is_string($state['now']) || $state['now'] === '')) {
            $state['now'] = $now->utc()->toIso8601ZuluString();
        }

        if (! isset($state['timezone']) || ! is_string($state['timezone']) || $state['timezone'] === '') {
            $state['timezone'] = $this->timezone;
        }

        /** @var array<string, mixed> $routeParams */
        $routeParams = is_array($meta['route_params'] ?? null) ? $meta['route_params'] : [];
        /** @var array<string, mixed> $parents */
        $parents = is_array($meta['parents'] ?? null) ? $meta['parents'] : [];
        /** @var list<array<string, mixed>> $scopeChain */
        $scopeChain = is_array($meta['scope_chain'] ?? null) ? $meta['scope_chain'] : [];

        return new TableExecutionContext(
            tableClass: $this->tableClass,
            userId: $this->ownerId,
            userClass: $this->ownerType,
            guard: null,
            routeParams: $routeParams,
            parents: $parents,
            locale: is_string($meta['locale'] ?? null) ? $meta['locale'] : 'en',
            timezone: $this->timezone,
            queryState: $state,
            urlParamPrefix: is_string($meta['url_param_prefix'] ?? null) ? $meta['url_param_prefix'] : null,
            routeNamePrefix: is_string($meta['route_name_prefix'] ?? null) ? $meta['route_name_prefix'] : null,
            scopeChain: $scopeChain,
            actorId: is_string($meta['actor_id'] ?? null) ? $meta['actor_id'] : "schedule:{$this->id}",
            ip: is_string($meta['ip'] ?? null) ? $meta['ip'] : null,
            scopeToken: is_string($meta['scope_token'] ?? null) ? $meta['scope_token'] : null,
            rootTableClass: is_string($meta['root_table_class'] ?? null) ? $meta['root_table_class'] : null,
            rootRoutePrefix: is_string($meta['root_route_prefix'] ?? null) ? $meta['root_route_prefix'] : null,
            tenantScope: $this->tenantScope,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toWireArray(?string $savedViewName = null): array
    {
        $nowIso = CarbonImmutable::now('UTC')->toIso8601String();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'saved_view_id' => $this->savedViewId,
            'saved_view_name' => $savedViewName ?? $this->savedViewName,
            'state' => $this->state,
            'format' => $this->format,
            'columns' => $this->columns,
            'cadence' => $this->cadence->toArray(),
            'timezone' => $this->timezone,
            'channel' => $this->channel,
            'recipients' => $this->recipients,
            'is_enabled' => $this->isEnabled,
            'status' => $this->status->value,
            'paused_reason' => $this->pausedReason,
            'last_run_at' => $this->lastRunAt?->utc()->toIso8601String(),
            'last_status' => $this->lastStatus,
            'last_error' => $this->lastError,
            'next_run_at' => $this->nextRunAt?->utc()->toIso8601String(),
            'created_at' => $this->createdAt?->utc()->toIso8601String() ?? $nowIso,
            'updated_at' => $this->updatedAt?->utc()->toIso8601String() ?? $nowIso,
        ];
    }
}
