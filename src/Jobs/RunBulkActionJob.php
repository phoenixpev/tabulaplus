<?php

declare(strict_types=1);

namespace Tabula\Jobs;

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
use Tabula\Actions\Action;
use Tabula\Actions\ActionContext;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkEditAction;
use Tabula\Events\TableActionExecuted;
use Tabula\Filters\Filter;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Security\RowKeyEncoderManager;
use Throwable;

/**
 * Queued bulk action processor chunking matched models via chunkById, executing afterPaginate per chunk, and updating batch status.
 */
final class RunBulkActionJob implements ShouldQueue
{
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

            if (! $table->authorize($request)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }

            $action = null;

            foreach (ActionGroup::flatten($table->bulkActions()) as $candidate) {
                if ($candidate->getKey() === $this->actionKey) {
                    $action = $candidate;

                    break;
                }
            }

            if (! $action instanceof Action) {
                throw new RuntimeException("Bulk action [{$this->actionKey}] could not be resolved.");
            }

            if (! $action->isAuthorized($request)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }

            $this->updateBatch([
                'status' => 'processing',
            ]);

            $visibleColumns = [];

            foreach ($table->columns() as $col) {
                if ($col->isVisible($request)) {
                    $visibleColumns[] = $col;
                }
            }

            $visibleFilters = array_values(array_filter(
                $table->filters(),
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

            $query->chunkById(max(1, $this->chunkSize), function (EloquentCollection $chunk) use (
                $table,
                $queryContext,
                $request,
                $selectionConfig,
                $action,
                $actionContext,
                $executor,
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
                    DB::transaction($executeChunk);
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

        $cache->put($key, $merged, now()->addMinutes($ttlMinutes));
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function readBatchState(string $batchId): ?array
    {
        $entry = self::resolveCacheRepository()->get(self::cacheKey($batchId));

        return is_array($entry) ? $entry : null;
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
}
