<?php

declare(strict_types=1);

namespace Tabula\Jobs;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tabula\Actions\Action;
use Tabula\Actions\ActionContext;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkEditAction;
use Tabula\Ai\AiActionResolver;
use Tabula\Events\TableActionExecuted;
use Tabula\Filters\Filter;
use Tabula\History\ChangeHistoryContext;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableResponseCache;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ContainerConfig;
use Tabula\Support\IndexedCacheStore;
use Tabula\TableBuilder;
use Throwable;

/**
 * Queued bulk action processor chunking matched models via chunkById, executing afterPaginate per chunk, and updating batch status.
 */
final class RunBulkActionJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use InteractsWithTableRequests;
    use Queueable;

    /**
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     * @param  array<string, mixed>|null  $cohort
     * @param  array<string, mixed>  $validatedInput
     * @param  array<string, mixed>  $actionMeta
     */
    public function __construct(
        public readonly string $batchId,
        public readonly TableExecutionContext $executionContext,
        public readonly string $actionKey,
        public readonly bool $selectAllMatching,
        public readonly array $rawIds,
        public readonly array $excludedIds,
        public readonly ?array $cohort,
        public readonly array $validatedInput,
        public readonly int $totalRows,
        public readonly int $chunkSize = 200,
        public readonly array $actionMeta = [],
    ) {}

    public function handle(
        TableQueryEngine $engine,
        RowKeyEncoderManager $rowKeyEncoders,
        ActionExecutor $executor,
    ): void {
        try {
            ['table' => $table, 'request' => $request, 'state' => $state, 'config' => $config] = $this->executionContext->rehydrate();

            $hasPortalIndicator = str_starts_with($this->executionContext->actorId, 'portal:')
                || array_key_exists('portalToken', $this->executionContext->routeParams)
                || ($this->actionMeta['portal'] ?? false) === true
                || isset($this->actionMeta['portal_grant_id'])
                || PartnerPortalContext::isPortalRequest($request);

            if ($hasPortalIndicator) {
                throw UnauthorizedMessageResolver::exception($request, 'execute this action');
            }

            if (! PolicyResolver::authorizeTable($table, $config, $request)) {
                throw UnauthorizedMessageResolver::exception($request, 'view this table');
            }

            $builder = TableBuilder::resolve($table, $config, $request);
            $action = $executor->findAction($table, $this->actionKey, 'bulk', $request);

            if (! $action instanceof Action) {
                throw new RuntimeException("Bulk action [{$this->actionKey}] could not be resolved.");
            }

            if (! PolicyResolver::authorizeAction($action, $table, $config, $request)) {
                throw UnauthorizedMessageResolver::exception($request, 'execute this action');
            }

            $this->updateBatch([
                'status' => 'processing',
            ]);

            $visibleColumns = [];
            $hiddenColumnKeys = [];

            if (($this->actionMeta['source'] ?? null) === 'ai_confirmed') {
                $safeContext = AiActionResolver::resolveSafeSearchContext(
                    builder: $builder,
                    config: $config,
                    aiConfig: $config->getAiConfig(),
                    request: $request,
                    action: $action,
                );
                $visibleColumns = $safeContext['search_visible_columns'];
                $hiddenColumnKeys = $safeContext['hidden_search_keys'];
            } else {
                foreach ($builder->columns() as $col) {
                    if ($col->isVisible($request)) {
                        $visibleColumns[] = $col;
                    }
                }
            }

            $visibleFilters = array_values(array_filter(
                $builder->filters(),
                static fn (Filter $filter): bool => $filter->isVisible($request),
            ));

            $queryContext = new TableQueryContext(
                table: $table,
                config: $config,
                state: $state,
                request: $request,
                visibleColumns: $visibleColumns,
                visibleFilters: $visibleFilters,
                endpoint: 'action',
            );

            $request->attributes->set('tabula.table', $table);
            $request->attributes->set('tabula.config', $config);

            $query = $executor->buildBulkTargetQuery(
                table: $table,
                config: $config,
                queryContext: $queryContext,
                engine: $engine,
                action: $action,
                selectAllMatching: $this->selectAllMatching,
                rawIds: $this->rawIds,
                excludedIds: $this->excludedIds,
                cohort: $this->cohort,
                hiddenColumnKeys: $hiddenColumnKeys,
            );

            $rowKey = $config->getRowKey();
            $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);
            $selectionConfig = $config->getSelectionConfig();
            $actionContext = new ActionContext($table, $config, $request, $rowKeyEncoders);

            $processed = 0;
            $affectedKeys = [];
            $lastResult = ActionResult::success();
            $connectionName = $this->resolveTransactionConnectionName($table);
            $allowPartial = $action->allowsPartialFailures();
            $partialAggregate = [
                'succeeded' => 0,
                'failed' => 0,
                'total' => 0,
                'affected_keys' => [],
                'failures' => [],
                'truncated_failure_count' => 0,
            ];

            $query->chunkById(max(1, $this->chunkSize), function (EloquentCollection $chunk) use (
                $table,
                $config,
                $queryContext,
                $request,
                $selectionConfig,
                $action,
                $actionContext,
                $executor,
                $connectionName,
                $allowPartial,
                &$processed,
                &$affectedKeys,
                &$lastResult,
                &$partialAggregate,
            ): void {
                $chunkPageData = $table->afterPaginate($chunk, $queryContext);
                $table->authorizeMany($chunk, $request);

                $eligible = $executor->filterEligibleChunk(
                    chunk: $chunk,
                    request: $request,
                    selectionConfig: $selectionConfig,
                    action: $action,
                    targetCohort: $this->cohort,
                    table: $table,
                    config: $config,
                    skipActionEligibilityAndAuth: $allowPartial,
                );

                if ($eligible->isEmpty()) {
                    return;
                }

                if ($allowPartial) {
                    $chunkSummary = $executor->executeRowsWithPartialFailures(
                        table: $table,
                        config: $config,
                        action: $action,
                        models: $eligible,
                        validatedInput: $this->validatedInput,
                        request: $request,
                        context: $actionContext,
                        connectionName: $connectionName,
                        inlineFailureLimit: max(0, 100 - count($partialAggregate['failures'])),
                        batchId: $this->batchId,
                    );

                    $partialAggregate = $executor->mergePartialFailureSummaries($partialAggregate, $chunkSummary);
                    $processed += $chunkSummary['total'];
                    $affectedKeys = $partialAggregate['affected_keys'];

                    $this->updateBatch([
                        'status' => 'processing',
                        'processed_rows' => $processed,
                    ]);

                    return;
                }

                $historyPrep = $executor->prepareActionHistorySnapshots($table, $config, $eligible, $request);

                $executeChunk = function () use ($action, $eligible, $request, $actionContext, &$lastResult): void {
                    $result = $action->execute($eligible, $this->validatedInput, $request, $actionContext);

                    if ($result instanceof ActionResult) {
                        $lastResult = $result;
                    }
                };

                ChangeHistoryContext::suppressingObserver($request, static function () use ($action, $connectionName, $executeChunk): void {
                    if ($action->isTransactional()) {
                        ($connectionName !== null ? DB::connection($connectionName) : DB::connection())->transaction($executeChunk);
                    } else {
                        $executeChunk();
                    }
                });

                if ($historyPrep !== null) {
                    $executor->recordExecutedBatchHistory(
                        historyPrep: $historyPrep,
                        table: $table,
                        config: $config,
                        action: $action,
                        models: $eligible,
                        event: 'bulk_action',
                        validatedInput: $this->validatedInput,
                        request: $request,
                        batchId: $this->batchId,
                        meta: $this->actionMeta,
                        outcome: $lastResult,
                    );
                }

                foreach ($eligible as $model) {
                    $affectedKeys[] = $actionContext->encodeRowKey($model);
                }

                $processed += $eligible->count();

                $this->updateBatch([
                    'status' => 'processing',
                    'processed_rows' => $processed,
                ]);
            }, $qualifiedKey, $rowKey);

            $changedFields = $action instanceof BulkEditAction
                ? $action->extractChangedAttributes($this->validatedInput)
                : [];

            $affectedCount = $allowPartial ? $partialAggregate['succeeded'] : $processed;

            $this->dispatchEvent(new TableActionExecuted(
                tableClass: $table::class,
                tableName: $table->name(),
                actionKey: $action->getKey(),
                scope: 'bulk',
                affectedCount: $affectedCount,
                affectedKeys: $affectedKeys,
                changedFields: $changedFields,
                user: $request->user(),
                ip: $request->ip(),
                meta: $this->actionMeta,
            ));

            $finalResult = $allowPartial
                ? $executor->synthesizePartialFailureResult($partialAggregate)
                : $lastResult->clearSelection()->refreshTable();

            if ($config->usesResponseCache()) {
                TableResponseCache::flushIfConfigured($table, $config);
            }

            $this->updateBatch([
                'status' => 'completed',
                'processed_rows' => $processed,
                'message' => $finalResult->getMessage() ?? trans('tabula::tabula.actions.success'),
                'result' => $finalResult->toArray(),
            ]);
        } catch (Throwable $e) {
            $this->updateBatch([
                'status' => 'failed',
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function writeBatchState(string $batchId, array $attributes): void
    {
        $ttlMinutes = ContainerConfig::int('tabula.exports.queue.ttl_minutes', 60, min: 1);

        self::batchStore()->update(
            $batchId,
            static fn (?array $existing): array => $existing !== null
                ? array_merge($existing, $attributes)
                : $attributes,
            CarbonImmutable::now()->addMinutes($ttlMinutes),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function readBatchState(string $batchId): ?array
    {
        return self::batchStore()->get($batchId, evictExpired: false);
    }

    public static function pruneBatches(bool $includeCompleted = true): int
    {
        return self::batchStore()->pruneExpired(
            static function (string $batchId, array $meta, ?array $record, CarbonImmutable $now) use ($includeCompleted): bool {
                $status = is_array($record)
                    ? (string) ($record['status'] ?? ($meta['status'] ?? 'pending'))
                    : (string) ($meta['status'] ?? 'pending');
                $expiresIso = is_array($record) && is_string($record['expires_at'] ?? null)
                    ? $record['expires_at']
                    : (is_string($meta['expires_at'] ?? null) ? $meta['expires_at'] : null);
                $expiresAt = $expiresIso !== null ? CarbonImmutable::parse($expiresIso) : null;

                $isExpired = $expiresAt === null || $expiresAt->lte($now);
                $isCompleted = $includeCompleted && $status === 'completed';

                return $isExpired || $isCompleted;
            },
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function updateBatch(array $attributes): void
    {
        self::writeBatchState($this->batchId, $attributes);
    }

    private static function batchStore(): IndexedCacheStore
    {
        return new IndexedCacheStore(
            indexKey: 'tabula:bulk_batches:index',
            entryPrefix: 'tabula:bulk_batch:',
            cacheStore: ContainerConfig::nullableString('tabula.exports.queue.cache_store'),
            indexMetaResolver: static fn (array $record, CarbonImmutable $expiresAt): array => [
                'status' => (string) ($record['status'] ?? 'pending'),
                'expires_at' => $expiresAt->toIso8601String(),
            ],
        );
    }
}
