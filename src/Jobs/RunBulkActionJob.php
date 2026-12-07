<?php

declare(strict_types=1);

namespace Tabula\Jobs;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionContext;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkEditAction;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Events\TableActionExecuted;
use Tabula\Filters\Filter;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableResponseCache;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableBuilder;
use Throwable;

/**
 * Queued bulk action processor chunking matched models via chunkById, executing afterPaginate per chunk, and updating batch status.
 */
final class RunBulkActionJob implements ShouldQueue
{
    private const string INDEX_KEY = 'tabula:bulk_batches:index';

    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     * @param  array<string, mixed>|null  $cohort
     * @param  array<string, mixed>  $validatedInput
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
    ) {}

    public function handle(
        TableQueryEngine $engine,
        RowKeyEncoderManager $rowKeyEncoders,
        ActionExecutor $executor,
    ): void {
        try {
            ['table' => $table, 'request' => $request, 'state' => $state, 'config' => $config] = $this->executionContext->rehydrate();

            if (! PolicyResolver::authorizeTable($table, $config, $request)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }

            $builder = TableBuilder::resolve($table, $config, $request);
            $action = $executor->findAction($table, $this->actionKey, 'bulk', $request);

            if (! $action instanceof Action) {
                throw new RuntimeException("Bulk action [{$this->actionKey}] could not be resolved.");
            }

            if (! PolicyResolver::authorizeAction($action, $table, $config, $request)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }

            $this->updateBatch([
                'status' => 'processing',
            ]);

            $visibleColumns = [];

            foreach ($builder->columns() as $col) {
                if ($col->isVisible($request)) {
                    $visibleColumns[] = $col;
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
            );

            $rowKey = $config->getRowKey();
            $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);
            $selectionConfig = $config->getSelectionConfig();
            $actionContext = new ActionContext($table, $config, $request, $rowKeyEncoders);

            $processed = 0;
            $affectedKeys = [];
            $lastResult = ActionResult::success();
            $connectionName = $this->resolveTransactionConnectionName($table);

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
                &$processed,
                &$affectedKeys,
                &$lastResult,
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
                );

                if ($eligible->isEmpty()) {
                    return;
                }

                $executeChunk = function () use ($action, $eligible, $request, $actionContext, &$lastResult): void {
                    $result = $action->execute($eligible, $this->validatedInput, $request, $actionContext);

                    if ($result instanceof ActionResult) {
                        $lastResult = $result;
                    }
                };

                if ($action->isTransactional()) {
                    ($connectionName !== null ? DB::connection($connectionName) : DB::connection())->transaction($executeChunk);
                } else {
                    $executeChunk();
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

            $container = Container::getInstance();

            if ($container->bound('events')) {
                $container->make('events')->dispatch(new TableActionExecuted(
                    tableClass: $table::class,
                    tableName: $table->name(),
                    actionKey: $action->getKey(),
                    scope: 'bulk',
                    affectedCount: $processed,
                    affectedKeys: $affectedKeys,
                    changedFields: $changedFields,
                    user: $request->user(),
                    ip: $request->ip(),
                ));
            }

            $finalResult = $lastResult
                ->clearSelection()
                ->refreshTable();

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
        $cache = self::resolveCacheRepository();
        $key = self::cacheKey($batchId);
        $ttlMinutes = self::batchTtlMinutes();

        $existing = $cache->get($key);
        $merged = is_array($existing) ? array_merge($existing, $attributes) : $attributes;
        $expiresAt = is_string($merged['expires_at'] ?? null)
            ? $merged['expires_at']
            : CarbonImmutable::now()->addMinutes($ttlMinutes)->toIso8601String();
        $merged['expires_at'] = $expiresAt;

        $cache->put($key, $merged, now()->addMinutes($ttlMinutes));

        $index = $cache->get(self::INDEX_KEY);
        $entries = is_array($index) ? $index : [];
        $entries[$batchId] = [
            'status' => (string) ($merged['status'] ?? 'pending'),
            'expires_at' => $expiresAt,
        ];
        $cache->forever(self::INDEX_KEY, $entries);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function readBatchState(string $batchId): ?array
    {
        $entry = self::resolveCacheRepository()->get(self::cacheKey($batchId));

        if (! is_array($entry)) {
            return null;
        }

        if (is_string($entry['expires_at'] ?? null) && CarbonImmutable::parse($entry['expires_at'])->isPast()) {
            return null;
        }

        return $entry;
    }

    public static function pruneBatches(bool $includeCompleted = true): int
    {
        $cache = self::resolveCacheRepository();
        $index = $cache->get(self::INDEX_KEY);

        if (! is_array($index) || $index === []) {
            return 0;
        }

        $now = CarbonImmutable::now();
        $pruned = 0;
        $remaining = [];

        foreach ($index as $batchId => $meta) {
            $idStr = (string) $batchId;
            $metaArr = is_array($meta) ? $meta : [];
            $record = $cache->get(self::cacheKey($idStr));
            $status = is_array($record)
                ? (string) ($record['status'] ?? ($metaArr['status'] ?? 'pending'))
                : (string) ($metaArr['status'] ?? 'pending');
            $expiresIso = is_array($record) && is_string($record['expires_at'] ?? null)
                ? $record['expires_at']
                : (is_string($metaArr['expires_at'] ?? null) ? $metaArr['expires_at'] : null);
            $expiresAt = $expiresIso !== null ? CarbonImmutable::parse($expiresIso) : null;

            $isExpired = $expiresAt === null || $expiresAt->lte($now);
            $isCompleted = $includeCompleted && $status === 'completed';

            if ($isExpired || $isCompleted) {
                $cache->forget(self::cacheKey($idStr));
                $pruned++;
            } else {
                $remaining[$idStr] = [
                    'status' => $status,
                    'expires_at' => $expiresIso,
                ];
            }
        }

        $cache->forever(self::INDEX_KEY, $remaining);

        return $pruned;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function updateBatch(array $attributes): void
    {
        self::writeBatchState($this->batchId, $attributes);
    }

    private static function cacheKey(string $batchId): string
    {
        return "tabula:bulk_batch:{$batchId}";
    }

    private static function resolveCacheRepository(): CacheRepository
    {
        $container = Container::getInstance();

        /** @var CacheFactory $factory */
        $factory = $container->make('cache');
        $storeName = null;

        if ($container->bound('config')) {
            /** @var ConfigRepository $config */
            $config = $container->make('config');
            $configured = $config->get('tabula.exports.queue.cache_store');

            if (is_string($configured) && $configured !== '') {
                $storeName = $configured;
            }
        }

        return $factory->store($storeName);
    }

    private static function batchTtlMinutes(): int
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return 60;
        }

        /** @var ConfigRepository $config */
        $config = $container->make('config');
        $ttl = $config->get('tabula.exports.queue.ttl_minutes', 60);

        return is_int($ttl) || is_numeric($ttl) ? max(1, (int) $ttl) : 60;
    }

    private function resolveTransactionConnectionName(AbstractTable $table): ?string
    {
        $dataSource = $table->dataSource();

        if ($dataSource !== null && ! $dataSource instanceof EloquentDataSource) {
            return null;
        }

        try {
            return $table->query()->getConnection()->getName();
        } catch (Throwable) {
            return null;
        }
    }
}
