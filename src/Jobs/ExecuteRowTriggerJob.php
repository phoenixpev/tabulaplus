<?php

declare(strict_types=1);

namespace Tabula\Jobs;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Tabula\Automations\RowTriggers\RowTriggerEngine;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Enums\RowTriggerEvent;
use Tabula\Query\TableExecutionContext;

/**
 * Queued job executing a single row-trigger automation with recursion metadata and tenant rehydration.
 */
final class ExecuteRowTriggerJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    /**
     * @param  array<string, mixed>|null  $before
     * @param  list<string>  $changedColumns
     * @param  list<string>  $visitedChain
     */
    public function __construct(
        public readonly TableExecutionContext $executionContext,
        public readonly string $triggerKey,
        public readonly string $event,
        public readonly string $rowId,
        public readonly ?array $before = null,
        public readonly array $changedColumns = [],
        public readonly int $depth = 0,
        public readonly array $visitedChain = [],
        public readonly string $occurredAt = '',
        public readonly bool $fromImport = false,
        public readonly ?string $tenantScope = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'executionContext' => $this->executionContext,
            'triggerKey' => $this->triggerKey,
            'event' => $this->event,
            'rowId' => $this->rowId,
            'before' => $this->before !== null ? '[REDACTED]' : null,
            'changedColumns' => $this->changedColumns,
            'depth' => $this->depth,
            'visitedChain' => $this->visitedChain,
            'occurredAt' => $this->occurredAt,
            'fromImport' => $this->fromImport,
            'tenantScope' => $this->tenantScope,
            'tries' => $this->tries,
            'connection' => $this->connection,
            'queue' => $this->queue,
        ];
    }

    public function handle(?RowTriggerEngine $engine = null): void
    {
        $triggerEvent = RowTriggerEvent::tryFrom($this->event);

        if ($triggerEvent === null || $this->rowId === '') {
            return;
        }

        $context = $this->resolveExecutionContext();

        try {
            ['table' => $table, 'request' => $request, 'config' => $config] = $context->rehydrate();

            $resolvedTenant = $this->tenantScope ?? $context->tenantScope;

            if ($resolvedTenant !== null && $resolvedTenant !== '') {
                $request->attributes->set('tabula.tenant_scope', $resolvedTenant);
            }

            $triggerConfig = $table->rowTriggers();

            if ($triggerConfig === null) {
                return;
            }

            $trigger = $triggerConfig->findTrigger($this->triggerKey);

            if ($trigger === null || ! $trigger->isEnabled()) {
                return;
            }

            if ($this->fromImport && ! $trigger->shouldFireOnImport()) {
                return;
            }

            $dataSource = $table->dataSource();

            if ($dataSource !== null && ! $dataSource instanceof EloquentDataSource) {
                return;
            }

            $query = $table->query();
            $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());
            $row = $query->where($qualifiedKey, $this->rowId)->first();

            if (! $row instanceof Model) {
                return;
            }

            $occurredAt = $this->occurredAt !== ''
                ? CarbonImmutable::parse($this->occurredAt)->utc()
                : CarbonImmutable::now('UTC');

            ($engine ?? RowTriggerEngine::resolveInstance())->executeTrigger(
                table: $table,
                config: $config,
                trigger: $trigger,
                row: $row,
                event: $triggerEvent,
                request: $request,
                before: $this->before,
                changedColumns: $this->changedColumns,
                now: $occurredAt,
                incomingDepth: $this->depth,
                incomingChain: $this->visitedChain,
                tenantScope: $resolvedTenant,
            );
        } finally {
            $context->finalizeTenancy();
        }
    }

    private function resolveExecutionContext(): TableExecutionContext
    {
        if ($this->tenantScope === null || $this->tenantScope === $this->executionContext->tenantScope) {
            return $this->executionContext;
        }

        return new TableExecutionContext(
            tableClass: $this->executionContext->tableClass,
            userId: $this->executionContext->userId,
            userClass: $this->executionContext->userClass,
            guard: $this->executionContext->guard,
            routeParams: $this->executionContext->routeParams,
            parents: $this->executionContext->parents,
            locale: $this->executionContext->locale,
            timezone: $this->executionContext->timezone,
            queryState: $this->executionContext->queryState,
            urlParamPrefix: $this->executionContext->urlParamPrefix,
            routeNamePrefix: $this->executionContext->routeNamePrefix,
            scopeChain: $this->executionContext->scopeChain,
            actorId: $this->executionContext->actorId,
            ip: $this->executionContext->ip,
            scopeToken: $this->executionContext->scopeToken,
            rootTableClass: $this->executionContext->rootTableClass,
            rootRoutePrefix: $this->executionContext->rootRoutePrefix,
            tenantScope: $this->tenantScope,
        );
    }
}
