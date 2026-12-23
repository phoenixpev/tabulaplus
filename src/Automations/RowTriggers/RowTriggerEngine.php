<?php

declare(strict_types=1);

namespace Tabula\Automations\RowTriggers;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionContext;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\ApprovalAction;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalSubmissionContext;
use Tabula\Automations\DeliveryChannelManager;
use Tabula\Automations\RowTriggerDeliveryPayload;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\RowTriggerDeliveryChannel;
use Tabula\Contracts\RowTriggerStore;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\RowTriggerActionType;
use Tabula\Enums\RowTriggerEvent;
use Tabula\Events\ApprovalStageOverdue;
use Tabula\Events\RowTriggerAutoPaused;
use Tabula\Events\RowTriggerExecuted;
use Tabula\Events\RowTriggerFailed;
use Tabula\Formatting\ConditionalFormattingEvaluator;
use Tabula\Formatting\ConditionalFormattingFieldResolver;
use Tabula\History\ChangeHistoryContext;
use Tabula\History\ChangeHistoryRecorder;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Security\ActorResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Stateless, Octane-safe orchestrator for post-commit row-trigger automations, SLA sweeps,
 * recursion/cycle protection, cooldown deduplication, circuit-breaker auto-pause, and dry-run testing.
 */
final class RowTriggerEngine
{
    private const string JOB_CLASS = 'Tabula\\Jobs\\ExecuteRowTriggerJob';

    private const int MAX_ROW_SUMMARY_FIELDS = 12;

    public function __construct(
        private readonly ?RowTriggerManager $triggerManager = null,
        private readonly ?DeliveryChannelManager $channelManager = null,
        private readonly ?RowKeyEncoderManager $rowKeyEncoders = null,
        private readonly ?ApprovalEngine $approvalEngine = null,
    ) {}

    public static function resolveInstance(): self
    {
        $container = Container::getInstance();

        return $container->bound(self::class)
            ? $container->make(self::class)
            : new self;
    }

    /**
     * Schedule matching row triggers for a committed row mutation, deferred via DB::afterCommit().
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>|null  $before
     * @param  list<string>  $changedColumns
     * @param  list<string>  $incomingChain
     */
    public function dispatchMutation(
        AbstractTable $table,
        TableConfig $config,
        Model $row,
        RowTriggerEvent $event,
        ?Request $request = null,
        ?array $before = null,
        array $changedColumns = [],
        bool $fromImport = false,
        ?CarbonImmutable $now = null,
        int $incomingDepth = 0,
        array $incomingChain = [],
    ): int {
        if (! ContainerConfig::bool('tabula.row_triggers.enabled', true)) {
            return 0;
        }

        $triggerConfig = $table->rowTriggers();

        if ($triggerConfig === null) {
            return 0;
        }

        $rowId = $this->extractRowId($row, $config);

        if ($rowId === null) {
            return 0;
        }

        $effectiveChangedColumns = $this->resolveChangedColumns($before, $row, $changedColumns);
        $matchedTriggers = $this->matchMutationTriggers($triggerConfig, $event, $effectiveChangedColumns, $fromImport);

        if ($matchedTriggers === []) {
            return 0;
        }

        $effectiveNow = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $capturedDepth = max(RowTriggerRecursionGuard::currentDepth($request), max(0, $incomingDepth));
        $capturedChain = array_values(array_unique(array_merge(
            RowTriggerRecursionGuard::visitedChain($request),
            $incomingChain,
        )));
        $effectiveRequest = $request ?? $this->makeSyntheticRequest($table, $config, null);
        $tenantScope = $this->resolveTriggerManager()->resolveTenantScope($effectiveRequest);
        $builder = $before !== null ? TableBuilder::resolve($table, $config, $effectiveRequest) : null;
        $sanitizedBefore = $this->sanitizeBeforeArray($before, $row, $builder);
        $executionContext = $this->captureExecutionContext($table, $config, $effectiveRequest, $effectiveNow);
        $connectionName = $row->getConnectionName();

        DB::connection($connectionName)->afterCommit(function () use (
            $table,
            $config,
            $triggerConfig,
            $matchedTriggers,
            $row,
            $rowId,
            $effectiveRequest,
            $sanitizedBefore,
            $effectiveChangedColumns,
            $fromImport,
            $effectiveNow,
            $capturedDepth,
            $capturedChain,
            $tenantScope,
            $executionContext,
        ): void {
            $store = $this->resolveTriggerManager()->store();
            $tableName = $table->name();
            $tableClass = $table::class;
            $maxDepth = $triggerConfig->getMaxDepth();
            $mode = $triggerConfig->getExecutionMode();
            $useQueue = $mode !== ExecutionMode::Sync && class_exists(self::JOB_CLASS);

            foreach ($matchedTriggers as [$trigger, $matchedEvent]) {
                $triggerKey = $trigger->getKey();

                if ($store->isPaused($tableName, $triggerKey, $tenantScope)) {
                    $this->recordOutcome(
                        $store,
                        $tableName,
                        $tableClass,
                        $triggerKey,
                        $tenantScope,
                        $rowId,
                        $matchedEvent,
                        null,
                        'skipped_paused',
                        $capturedDepth,
                        [],
                        $store->pausedReason($tableName, $triggerKey, $tenantScope),
                        $effectiveNow,
                    );

                    continue;
                }

                if (! RowTriggerRecursionGuard::canEnter(
                    $effectiveRequest,
                    $tableClass,
                    $rowId,
                    $triggerKey,
                    $maxDepth,
                    $capturedDepth,
                    $capturedChain,
                )) {
                    $this->recordOutcome(
                        $store,
                        $tableName,
                        $tableClass,
                        $triggerKey,
                        $tenantScope,
                        $rowId,
                        $matchedEvent,
                        null,
                        'skipped_recursion',
                        $capturedDepth,
                        [],
                        'Trigger recursion depth or cycle limit reached.',
                        $effectiveNow,
                    );

                    continue;
                }

                if (! $useQueue) {
                    $this->executeTrigger(
                        table: $table,
                        config: $config,
                        trigger: $trigger,
                        row: $row,
                        event: $matchedEvent,
                        request: $effectiveRequest,
                        before: $sanitizedBefore,
                        changedColumns: $effectiveChangedColumns,
                        now: $effectiveNow,
                        incomingDepth: $capturedDepth,
                        incomingChain: $capturedChain,
                        tenantScope: $tenantScope,
                    );

                    continue;
                }

                $context = new RowTriggerContext(
                    tableName: $tableName,
                    tableClass: $tableClass,
                    event: $matchedEvent,
                    rowId: $rowId,
                    rowKey: $this->encodeRowKey($table, $config, $rowId, $effectiveRequest),
                    before: $sanitizedBefore,
                    changedColumns: $effectiveChangedColumns,
                    actor: $effectiveRequest->user(),
                    request: $effectiveRequest,
                    tenantScope: $tenantScope,
                    now: $effectiveNow,
                    depth: $capturedDepth,
                    visitedChain: $capturedChain,
                    isDryRun: false,
                );

                if (! $this->matchesCondition($table, $config, $trigger, $row, $context)) {
                    continue;
                }

                $this->dispatchJob(
                    $store,
                    $tableClass,
                    $tableName,
                    $triggerConfig,
                    $trigger,
                    $matchedEvent,
                    $executionContext,
                    $rowId,
                    $sanitizedBefore,
                    $effectiveChangedColumns,
                    $capturedDepth,
                    $capturedChain,
                    $effectiveNow,
                    $fromImport,
                    $tenantScope,
                );
            }
        });

        return count($matchedTriggers);
    }

    /**
     * Execute a single row trigger against a specific row with pause, recursion, cooldown,
     * circuit-breaker, and ChangeHistoryContext attribution enforcement.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>|null  $before
     * @param  list<string>  $changedColumns
     * @param  list<string>  $incomingChain
     */
    public function executeTrigger(
        AbstractTable $table,
        TableConfig $config,
        RowTrigger $trigger,
        Model $row,
        RowTriggerEvent $event,
        ?Request $request = null,
        ?array $before = null,
        array $changedColumns = [],
        ?CarbonImmutable $now = null,
        int $incomingDepth = 0,
        array $incomingChain = [],
        ?string $tenantScope = null,
    ): RowTriggerRunRecord {
        $effectiveNow = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $triggerConfig = $table->rowTriggers();
        $tableName = $table->name();
        $tableClass = $table::class;
        $triggerKey = $trigger->getKey();
        $effectiveRequest = $request ?? $this->makeSyntheticRequest($table, $config, $tenantScope);
        $resolvedTenant = $tenantScope ?? $this->resolveTriggerManager()->resolveTenantScope($effectiveRequest);
        $rowId = $this->extractRowId($row, $config) ?? '';
        $effectiveDepth = max(RowTriggerRecursionGuard::currentDepth($effectiveRequest), max(0, $incomingDepth));
        $store = $this->resolveTriggerManager()->store();

        if (! ContainerConfig::bool('tabula.row_triggers.enabled', true) || $triggerConfig === null || ! $trigger->isEnabled()) {
            return $this->makeRunRecord(
                $tableName,
                $tableClass,
                $triggerKey,
                $resolvedTenant,
                $rowId,
                $event,
                null,
                'skipped_paused',
                $effectiveDepth,
                [],
                'Trigger is disabled.',
                $effectiveNow,
            );
        }

        if ($rowId === '') {
            return $this->makeRunRecord(
                $tableName,
                $tableClass,
                $triggerKey,
                $resolvedTenant,
                '',
                $event,
                null,
                'skipped_condition',
                $effectiveDepth,
                [],
                'Row identifier is missing.',
                $effectiveNow,
            );
        }

        if ($store->isPaused($tableName, $triggerKey, $resolvedTenant)) {
            return $this->recordOutcome(
                $store,
                $tableName,
                $tableClass,
                $triggerKey,
                $resolvedTenant,
                $rowId,
                $event,
                null,
                'skipped_paused',
                $effectiveDepth,
                [],
                $store->pausedReason($tableName, $triggerKey, $resolvedTenant),
                $effectiveNow,
            );
        }

        $maxDepth = $triggerConfig->getMaxDepth();

        if (! RowTriggerRecursionGuard::canEnter(
            $effectiveRequest,
            $tableClass,
            $rowId,
            $triggerKey,
            $maxDepth,
            $incomingDepth,
            $incomingChain,
        )) {
            return $this->recordOutcome(
                $store,
                $tableName,
                $tableClass,
                $triggerKey,
                $resolvedTenant,
                $rowId,
                $event,
                null,
                'skipped_recursion',
                $effectiveDepth,
                [],
                'Trigger recursion depth or cycle limit reached.',
                $effectiveNow,
            );
        }

        $effectiveChangedColumns = $this->resolveChangedColumns($before, $row, $changedColumns);

        if ($event === RowTriggerEvent::FieldChanged && ! $this->matchesWatchedColumns($trigger, $effectiveChangedColumns)) {
            return $this->makeRunRecord(
                $tableName,
                $tableClass,
                $triggerKey,
                $resolvedTenant,
                $rowId,
                $event,
                null,
                'skipped_condition',
                $effectiveDepth,
                [],
                null,
                $effectiveNow,
            );
        }

        $rowKey = $this->encodeRowKey($table, $config, $rowId, $effectiveRequest);
        $builder = $before !== null ? TableBuilder::resolve($table, $config, $effectiveRequest) : null;
        $sanitizedBefore = $this->sanitizeBeforeArray($before, $row, $builder);
        $context = new RowTriggerContext(
            tableName: $tableName,
            tableClass: $tableClass,
            event: $event,
            rowId: $rowId,
            rowKey: $rowKey,
            before: $sanitizedBefore,
            changedColumns: $effectiveChangedColumns,
            actor: $effectiveRequest->user(),
            request: $effectiveRequest,
            tenantScope: $resolvedTenant,
            now: $effectiveNow,
            depth: $effectiveDepth,
            visitedChain: array_values(array_unique(array_merge(
                RowTriggerRecursionGuard::visitedChain($effectiveRequest),
                $incomingChain,
            ))),
            isDryRun: false,
        );

        if (! $this->matchesCondition($table, $config, $trigger, $row, $context)) {
            return $this->makeRunRecord(
                $tableName,
                $tableClass,
                $triggerKey,
                $resolvedTenant,
                $rowId,
                $event,
                null,
                'skipped_condition',
                $effectiveDepth,
                [],
                null,
                $effectiveNow,
            );
        }

        $cooldownMinutes = $trigger->getCooldownMinutes() ?? $triggerConfig->getDefaultCooldownMinutes();
        $dedupOnce = $trigger->shouldDeduplicateOncePerTransition();
        $dedupHash = $this->computeDedupHash(
            $tableName,
            $triggerKey,
            $resolvedTenant,
            $rowId,
            $event,
            $trigger,
            $row,
            $effectiveChangedColumns,
            $cooldownMinutes,
            $dedupOnce,
        );

        $dedupLock = null;
        $actionsExecuted = [];
        $recordedDepth = $effectiveDepth + 1;

        try {
            if ($dedupHash !== null) {
                $since = $cooldownMinutes > 0
                    ? $effectiveNow->subMinutes($cooldownMinutes)
                    : CarbonImmutable::createFromTimestampUTC(0);

                $cache = ContainerConfig::optionalCacheStore(null, 'tabula.row_triggers.cache_store');
                $cacheStoreImpl = $cache?->getStore();

                if ($cacheStoreImpl instanceof LockProvider) {
                    $lockTtl = max(30, min(300, $cooldownMinutes > 0 ? $cooldownMinutes * 60 : 60));
                    $dedupLock = $cacheStoreImpl->lock(
                        'tabula:row_triggers:dedup_lock:'.hash('sha256', $dedupHash),
                        $lockTtl,
                    );

                    if (! $dedupLock->get()) {
                        $dedupLock = null;

                        return $this->recordOutcome(
                            $store,
                            $tableName,
                            $tableClass,
                            $triggerKey,
                            $resolvedTenant,
                            $rowId,
                            $event,
                            $dedupHash,
                            'skipped_cooldown',
                            $effectiveDepth,
                            [],
                            null,
                            $effectiveNow,
                        );
                    }
                }

                if ($store->wasDedupedSince($dedupHash, $since)) {
                    return $this->recordOutcome(
                        $store,
                        $tableName,
                        $tableClass,
                        $triggerKey,
                        $resolvedTenant,
                        $rowId,
                        $event,
                        $dedupHash,
                        'skipped_cooldown',
                        $effectiveDepth,
                        [],
                        null,
                        $effectiveNow,
                    );
                }
            }

            try {
                RowTriggerRecursionGuard::run(
                    $effectiveRequest,
                    $tableClass,
                    $rowId,
                    $triggerKey,
                    function () use (
                        $table,
                        $config,
                        $triggerConfig,
                        $trigger,
                        $row,
                        $rowKey,
                        $event,
                        $effectiveRequest,
                        $effectiveChangedColumns,
                        $resolvedTenant,
                        $effectiveNow,
                        &$actionsExecuted,
                        &$recordedDepth,
                    ): void {
                        $recordedDepth = RowTriggerRecursionGuard::currentDepth($effectiveRequest);
                        $reason = sprintf('Row trigger [%s]', $trigger->getKey());

                        ChangeHistoryContext::withMeta(
                            $effectiveRequest,
                            function () use (
                                $table,
                                $config,
                                $triggerConfig,
                                $trigger,
                                $row,
                                $rowKey,
                                $event,
                                $effectiveRequest,
                                $effectiveChangedColumns,
                                $resolvedTenant,
                                $effectiveNow,
                                &$actionsExecuted,
                            ): void {
                                foreach ($trigger->getActions() as $action) {
                                    $actionsExecuted[] = $this->executeAction(
                                        $table,
                                        $config,
                                        $triggerConfig,
                                        $trigger,
                                        $action,
                                        $row,
                                        $rowKey,
                                        $event,
                                        $effectiveRequest,
                                        $effectiveChangedColumns,
                                        $resolvedTenant,
                                        $effectiveNow,
                                    );
                                }
                            },
                            reason: $reason,
                        );
                    },
                    incomingDepth: $incomingDepth,
                    incomingChain: $incomingChain,
                );
            } catch (Throwable $e) {
                return $this->handleFailure(
                    $store,
                    $tableClass,
                    $tableName,
                    $triggerKey,
                    $resolvedTenant,
                    $rowId,
                    $event,
                    $recordedDepth,
                    $actionsExecuted,
                    $e,
                    $effectiveNow,
                );
            }

            $store->resetConsecutiveFailures($tableName, $triggerKey, $resolvedTenant);

            $record = $this->recordOutcome(
                $store,
                $tableName,
                $tableClass,
                $triggerKey,
                $resolvedTenant,
                $rowId,
                $event,
                $dedupHash,
                'executed',
                $recordedDepth,
                $actionsExecuted,
                null,
                $effectiveNow,
            );
        } finally {
            $dedupLock?->release();
        }

        $this->dispatchEvent(new RowTriggerExecuted(
            $tableClass,
            $tableName,
            $triggerKey,
            $event->value,
            $rowId,
            $resolvedTenant,
            count($actionsExecuted),
            $recordedDepth,
        ));

        return $record;
    }

    /**
     * Evaluate all enabled SlaElapsed triggers on a table using bounded query scans.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     evaluated: int,
     *     matched: int,
     *     executed: int,
     *     skipped: int,
     *     failed: int,
     *     records: list<RowTriggerRunRecord>,
     * }
     */
    public function evaluateSlaTriggers(
        AbstractTable $table,
        TableConfig $config,
        ?Request $request = null,
        ?string $onlyTriggerKey = null,
        ?string $tenantScope = null,
        bool $dryRun = false,
        bool $sync = false,
        ?CarbonImmutable $now = null,
    ): array {
        $stats = [
            'evaluated' => 0,
            'matched' => 0,
            'executed' => 0,
            'skipped' => 0,
            'failed' => 0,
            'records' => [],
        ];

        if (! ContainerConfig::bool('tabula.row_triggers.enabled', true)) {
            return $stats;
        }

        $triggerConfig = $table->rowTriggers();

        if ($triggerConfig === null) {
            return $stats;
        }

        $dataSource = $table->dataSource();

        if ($dataSource !== null && ! $dataSource instanceof EloquentDataSource) {
            return $stats;
        }

        $effectiveNow = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $effectiveRequest = $request ?? $this->makeSyntheticRequest($table, $config, $tenantScope);
        $resolvedTenant = $tenantScope ?? $this->resolveTriggerManager()->resolveTenantScope($effectiveRequest);
        $store = $this->resolveTriggerManager()->store();
        $tableName = $table->name();
        $tableClass = $table::class;
        $executionContext = $this->captureExecutionContext($table, $config, $effectiveRequest, $effectiveNow);
        $useQueue = ! $sync && $triggerConfig->getExecutionMode() !== ExecutionMode::Sync && class_exists(self::JOB_CLASS);
        $appTimezone = ContainerConfig::string('app.timezone', 'UTC');

        foreach ($triggerConfig->getTriggers() as $trigger) {
            if (! $trigger->isEnabled() || ! $trigger->listensTo(RowTriggerEvent::SlaElapsed)) {
                continue;
            }

            if ($onlyTriggerKey !== null && $onlyTriggerKey !== '' && $trigger->getKey() !== $onlyTriggerKey) {
                continue;
            }

            $slaMinutes = $trigger->getSlaMinutes();

            if ($slaMinutes === null) {
                continue;
            }

            if ($store->isPaused($tableName, $trigger->getKey(), $resolvedTenant)) {
                if (! $dryRun) {
                    $record = $this->recordOutcome(
                        $store,
                        $tableName,
                        $tableClass,
                        $trigger->getKey(),
                        $resolvedTenant,
                        '',
                        RowTriggerEvent::SlaElapsed,
                        null,
                        'skipped_paused',
                        0,
                        [],
                        $store->pausedReason($tableName, $trigger->getKey(), $resolvedTenant),
                        $effectiveNow,
                    );
                    $stats['records'][] = $record;
                }

                $stats['skipped']++;

                continue;
            }

            $tsColumn = $this->validateSqlIdentifier($trigger->getSlaTimestampColumn());
            $query = $table->query();
            $scope = $trigger->getQueryScope();

            if ($scope instanceof Closure) {
                $scope($query, $effectiveNow);
            }

            $qualifiedTsColumn = str_contains($tsColumn, '.')
                ? $tsColumn
                : $query->getModel()->qualifyColumn($tsColumn);
            $qualifiedKeyColumn = $query->getModel()->qualifyColumn($config->getRowKey());

            try {
                $cutoffSql = $effectiveNow->subMinutes($slaMinutes)->setTimezone($appTimezone)->toDateTimeString();
            } catch (Throwable) {
                $cutoffSql = $effectiveNow->subMinutes($slaMinutes)->utc()->toDateTimeString();
            }

            $candidates = $query
                ->where($qualifiedTsColumn, '<=', $cutoffSql)
                ->orderBy($qualifiedTsColumn, 'asc')
                ->orderBy($qualifiedKeyColumn, 'asc')
                ->limit($trigger->getMaxScanRows())
                ->get();

            foreach ($candidates as $row) {
                if (! $row instanceof Model) {
                    continue;
                }

                $stats['evaluated']++;
                $rowId = $this->extractRowId($row, $config);

                if ($rowId === null) {
                    $stats['skipped']++;

                    continue;
                }

                $context = new RowTriggerContext(
                    tableName: $tableName,
                    tableClass: $tableClass,
                    event: RowTriggerEvent::SlaElapsed,
                    rowId: $rowId,
                    rowKey: $this->encodeRowKey($table, $config, $rowId, $effectiveRequest),
                    before: null,
                    changedColumns: [],
                    actor: $effectiveRequest->user(),
                    request: $effectiveRequest,
                    tenantScope: $resolvedTenant,
                    now: $effectiveNow,
                    depth: 0,
                    visitedChain: [],
                    isDryRun: $dryRun,
                );

                if (! $this->matchesCondition($table, $config, $trigger, $row, $context)) {
                    continue;
                }

                $stats['matched']++;

                if ($dryRun) {
                    continue;
                }

                if ($useQueue) {
                    $cooldownMinutes = $trigger->getCooldownMinutes() ?? $triggerConfig->getDefaultCooldownMinutes();
                    $dedupOnce = $trigger->shouldDeduplicateOncePerTransition();
                    $dedupHash = $this->computeDedupHash(
                        $tableName,
                        $trigger->getKey(),
                        $resolvedTenant,
                        $rowId,
                        RowTriggerEvent::SlaElapsed,
                        $trigger,
                        $row,
                        [],
                        $cooldownMinutes,
                        $dedupOnce,
                    );

                    if ($dedupHash !== null) {
                        $since = $cooldownMinutes > 0
                            ? $effectiveNow->subMinutes($cooldownMinutes)
                            : CarbonImmutable::createFromTimestampUTC(0);

                        if ($store->wasDedupedSince($dedupHash, $since)) {
                            $record = $this->recordOutcome(
                                $store,
                                $tableName,
                                $tableClass,
                                $trigger->getKey(),
                                $resolvedTenant,
                                $rowId,
                                RowTriggerEvent::SlaElapsed,
                                $dedupHash,
                                'skipped_cooldown',
                                0,
                                [],
                                null,
                                $effectiveNow,
                            );
                            $stats['skipped']++;
                            $stats['records'][] = $record;

                            continue;
                        }
                    }

                    $dispatched = $this->dispatchJob(
                        $store,
                        $tableClass,
                        $tableName,
                        $triggerConfig,
                        $trigger,
                        RowTriggerEvent::SlaElapsed,
                        $executionContext,
                        $rowId,
                        null,
                        [],
                        0,
                        [],
                        $effectiveNow,
                        false,
                        $resolvedTenant,
                    );

                    if ($dispatched) {
                        $stats['executed']++;
                    } else {
                        $stats['failed']++;
                    }

                    continue;
                }

                $record = $this->executeTrigger(
                    table: $table,
                    config: $config,
                    trigger: $trigger,
                    row: $row,
                    event: RowTriggerEvent::SlaElapsed,
                    request: $effectiveRequest,
                    now: $effectiveNow,
                    tenantScope: $resolvedTenant,
                );

                $stats['records'][] = $record;

                if ($record->outcome === 'executed') {
                    $stats['executed']++;
                } elseif ($record->outcome === 'failed') {
                    $stats['failed']++;
                } else {
                    $stats['skipped']++;
                }
            }
        }

        return $stats;
    }

    /**
     * Execute a zero-side-effect dry-run evaluation of a single row trigger against a target row.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     ok: true,
     *     trigger_key: string,
     *     row_key: string,
     *     matched: bool,
     *     blocked_reason: ?string,
     *     would_execute: list<array{type: string, summary: string}>,
     * }
     */
    public function testTrigger(
        AbstractTable $table,
        TableConfig $config,
        RowTrigger $trigger,
        Model $row,
        string $rowKey,
        Request $request,
        ?CarbonImmutable $now = null,
        ?string $tenantScope = null,
    ): array {
        $effectiveNow = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $triggerConfig = $table->rowTriggers();
        $tableName = $table->name();
        $tableClass = $table::class;
        $triggerKey = $trigger->getKey();
        $resolvedTenant = $tenantScope ?? $this->resolveTriggerManager()->resolveTenantScope($request);
        $store = $this->resolveTriggerManager()->store();

        $blockedReason = null;

        if (! ContainerConfig::bool('tabula.row_triggers.enabled', true)) {
            $blockedReason = 'triggers_disabled';
        } elseif (! $trigger->isEnabled()) {
            $blockedReason = 'trigger_disabled';
        } elseif ($store->isPaused($tableName, $triggerKey, $resolvedTenant)) {
            $blockedReason = 'paused';
        }

        $events = $trigger->getEvents();
        $event = $events[0] ?? RowTriggerEvent::Updated;
        $rowId = $this->extractRowId($row, $config) ?? '';
        $isPureSla = $trigger->listensTo(RowTriggerEvent::SlaElapsed)
            && ! $trigger->listensTo(RowTriggerEvent::Created)
            && ! $trigger->listensTo(RowTriggerEvent::Updated)
            && ! $trigger->listensTo(RowTriggerEvent::FieldChanged);

        if ($isPureSla && $trigger->getSlaMinutes() !== null) {
            $tsValue = $this->parseTimestamp($this->readTimestampAttribute($row, $trigger->getSlaTimestampColumn()));
            $cutoff = $effectiveNow->subMinutes($trigger->getSlaMinutes());

            if ($tsValue === null || $tsValue->gt($cutoff)) {
                return [
                    'ok' => true,
                    'trigger_key' => $triggerKey,
                    'row_key' => $rowKey,
                    'matched' => false,
                    'blocked_reason' => $blockedReason ?? 'sla_not_elapsed',
                    'would_execute' => [],
                ];
            }
        }

        $context = new RowTriggerContext(
            tableName: $tableName,
            tableClass: $tableClass,
            event: $event,
            rowId: $rowId,
            rowKey: $rowKey,
            before: null,
            changedColumns: $trigger->getWatchedColumns(),
            actor: $request->user(),
            request: $request,
            tenantScope: $resolvedTenant,
            now: $effectiveNow,
            depth: RowTriggerRecursionGuard::currentDepth($request),
            visitedChain: RowTriggerRecursionGuard::visitedChain($request),
            isDryRun: true,
        );

        $matched = $this->matchesCondition($table, $config, $trigger, $row, $context);

        if ($matched && $blockedReason === null && $triggerConfig !== null) {
            $cooldownMinutes = $trigger->getCooldownMinutes() ?? $triggerConfig->getDefaultCooldownMinutes();
            $dedupOnce = $trigger->shouldDeduplicateOncePerTransition();
            $dedupHash = $this->computeDedupHash(
                $tableName,
                $triggerKey,
                $resolvedTenant,
                $rowId,
                $event,
                $trigger,
                $row,
                $trigger->getWatchedColumns(),
                $cooldownMinutes,
                $dedupOnce,
            );

            if ($dedupHash !== null) {
                $since = $cooldownMinutes > 0
                    ? $effectiveNow->subMinutes($cooldownMinutes)
                    : CarbonImmutable::createFromTimestampUTC(0);

                if ($store->wasDedupedSince($dedupHash, $since)) {
                    $blockedReason = 'cooldown';
                }
            }

            if ($blockedReason === null && ! RowTriggerRecursionGuard::canEnter(
                $request,
                $tableClass,
                $rowId,
                $triggerKey,
                $triggerConfig->getMaxDepth(),
            )) {
                $blockedReason = 'recursion_limit';
            }
        }

        return [
            'ok' => true,
            'trigger_key' => $triggerKey,
            'row_key' => $rowKey,
            'matched' => $matched,
            'blocked_reason' => $blockedReason,
            'would_execute' => $matched
                ? array_map(static fn (RowTriggerAction $action): array => $action->toDryRunArray(), $trigger->getActions())
                : [],
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $changedColumns
     * @return array<string, mixed>
     */
    private function executeAction(
        AbstractTable $table,
        TableConfig $config,
        RowTriggerConfig $triggerConfig,
        RowTrigger $trigger,
        RowTriggerAction $action,
        Model $row,
        string $rowKey,
        RowTriggerEvent $event,
        Request $request,
        array $changedColumns,
        ?string $tenantScope,
        CarbonImmutable $now,
    ): array {
        return match ($action->type) {
            RowTriggerActionType::AssignColumn => $this->executeAssignColumn(
                $table,
                $config,
                $trigger,
                $action,
                $row,
                $event,
                $request,
                $now,
            ),
            RowTriggerActionType::RunAction => $this->executeRunAction(
                $table,
                $config,
                $action,
                $row,
                $request,
            ),
            RowTriggerActionType::EscalateApproval => $this->executeEscalateApproval(
                $table,
                $config,
                $trigger,
                $action,
                $row,
                $request,
                $now,
            ),
            RowTriggerActionType::Deliver => $this->executeDeliver(
                $table,
                $config,
                $triggerConfig,
                $trigger,
                $action,
                $row,
                $rowKey,
                $event,
                $request,
                $changedColumns,
                $tenantScope,
                $now,
            ),
        };
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>
     */
    private function executeAssignColumn(
        AbstractTable $table,
        TableConfig $config,
        RowTrigger $trigger,
        RowTriggerAction $action,
        Model $row,
        RowTriggerEvent $event,
        Request $request,
        CarbonImmutable $now,
    ): array {
        $columnKey = (string) $action->column;

        if ($columnKey === '' || str_contains($columnKey, '.')) {
            throw new InvalidArgumentException("RowTriggerAction::assignColumn target [{$columnKey}] is invalid.");
        }

        $rowKeyName = $config->getRowKey();
        $primaryKeyName = $row->getKeyName();

        if ($columnKey === $rowKeyName || $columnKey === $primaryKeyName) {
            throw new InvalidArgumentException("RowTriggerAction::assignColumn cannot overwrite primary key [{$columnKey}].");
        }

        $attribute = $columnKey;
        $builder = TableBuilder::resolve($table, $config, $request);

        foreach ($builder->columns() as $col) {
            if ($col->getKey() === $columnKey && ! $col->usesDotRelation() && ! $col->isRelationAggregate()) {
                $resolvedAttr = $col->getAttribute();
                if ($resolvedAttr !== '' && ! str_contains($resolvedAttr, '.')) {
                    $attribute = $resolvedAttr;
                }

                break;
            }
        }

        if ($attribute === $rowKeyName || $attribute === $primaryKeyName) {
            throw new InvalidArgumentException("RowTriggerAction::assignColumn cannot overwrite primary key [{$attribute}].");
        }

        $currentValue = $row->getAttribute($attribute);

        if ($this->valuesEqual($currentValue, $action->value)) {
            return [
                'type' => RowTriggerActionType::AssignColumn->value,
                'column' => $columnKey,
                'changed' => false,
                'summary' => $action->describe(),
            ];
        }

        $beforeAttrs = $row->getAttributes();
        $historyConfig = $config->getChangeHistoryConfig();
        $historyRecorder = ChangeHistoryRecorder::resolveInstance();
        $shouldRecordHistory = $historyConfig !== null
            && $historyConfig->isEnabled()
            && $historyRecorder->shouldRecord($table, $config);
        $beforeSnapshot = ($shouldRecordHistory && $historyConfig !== null)
            ? $historyRecorder->snapshotModel($table, $config, $historyConfig, $row, $request, $builder)
            : [];

        $row->setAttribute($attribute, $action->value);

        if ($shouldRecordHistory) {
            ChangeHistoryContext::suppressingObserver($request, static fn (): bool => $row->save());
            $historyRecorder->recordDiff(
                table: $table,
                config: $config,
                event: 'updated',
                beforeSnapshot: $beforeSnapshot,
                afterModel: $row,
                request: $request,
                meta: [
                    'trigger_key' => $trigger->getKey(),
                    'trigger_event' => $event->value,
                ],
                reason: sprintf('Row trigger [%s]', $trigger->getKey()),
                builder: $builder,
            );
        } else {
            $row->save();
        }

        $changedColumns = array_values(array_unique([$columnKey, $attribute]));
        $this->dispatchMutation(
            table: $table,
            config: $config,
            row: $row,
            event: RowTriggerEvent::Updated,
            request: $request,
            before: $beforeAttrs,
            changedColumns: $changedColumns,
            now: $now,
        );

        return [
            'type' => RowTriggerActionType::AssignColumn->value,
            'column' => $columnKey,
            'changed' => true,
            'summary' => $action->describe(),
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>
     */
    private function executeRunAction(
        AbstractTable $table,
        TableConfig $config,
        RowTriggerAction $action,
        Model $row,
        Request $request,
    ): array {
        $actionKey = (string) $action->actionKey;
        $resolvedAction = ActionExecutor::resolveAction($table, $actionKey, 'row', $request);

        if ($resolvedAction === null) {
            throw new InvalidArgumentException("Row trigger action [{$actionKey}] not found on table [{$table->name()}].");
        }

        $validatedInput = $resolvedAction->validateInputForRow($action->input, $request, $row);
        $request->attributes->set('tabula.table', $table);
        $request->attributes->set('tabula.config', $config);
        $actionContext = new ActionContext($table, $config, $request, $this->resolveRowKeyEncoders());

        if ($resolvedAction->isTransactional()) {
            DB::connection($row->getConnectionName())->transaction(
                static fn (): mixed => $resolvedAction->execute($row, $validatedInput, $request, $actionContext),
            );
        } else {
            $resolvedAction->execute($row, $validatedInput, $request, $actionContext);
        }

        return [
            'type' => RowTriggerActionType::RunAction->value,
            'action' => $actionKey,
            'summary' => $action->describe(),
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>
     */
    private function executeEscalateApproval(
        AbstractTable $table,
        TableConfig $config,
        RowTrigger $trigger,
        RowTriggerAction $action,
        Model $row,
        Request $request,
        CarbonImmutable $now,
    ): array {
        $chainKey = (string) $action->chainKey;
        $approvalEngine = $this->resolveApprovalEngine();
        $chain = $this->resolveApprovalChain($approvalEngine, $table, $config, $request, $chainKey);

        if ($chain === null) {
            throw new InvalidArgumentException("Approval chain [{$chainKey}] not found on table [{$table->name()}].");
        }

        $existing = $approvalEngine->findRequest($chain, $row, $request);

        if ($existing !== null && $existing->isPending()) {
            $overdueSeconds = $existing->stageDueAt !== null && $now->gt($existing->stageDueAt)
                ? (int) $existing->stageDueAt->diffInSeconds($now)
                : 0;
            ApprovalStageOverdue::dispatch($existing, $row, $overdueSeconds);

            return [
                'type' => RowTriggerActionType::EscalateApproval->value,
                'chain' => $chainKey,
                'mode' => 'overdue_notified',
                'request_id' => $existing->id,
                'summary' => $action->describe(),
            ];
        }

        $rowId = $this->extractRowId($row, $config) ?? '';
        $submissionContext = new ApprovalSubmissionContext(
            model: $row,
            request: $request,
            actor: $request->user(),
            input: $action->note !== null ? ['note' => $action->note] : [],
            chain: $chain,
            tenantScope: $approvalEngine->resolveTenantScope($request, $chain),
            idempotencyKey: sprintf('row_trigger:%s:%s:%s:%s', $table->name(), $trigger->getKey(), $rowId, (string) Str::ulid()),
            config: ['skip_from_state_check' => true],
        );

        $result = $approvalEngine->submit($submissionContext);

        return [
            'type' => RowTriggerActionType::EscalateApproval->value,
            'chain' => $chainKey,
            'mode' => $result->status,
            'request_id' => $result->approvalRequest?->id,
            'summary' => $action->describe(),
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $changedColumns
     * @return array<string, mixed>
     */
    private function executeDeliver(
        AbstractTable $table,
        TableConfig $config,
        RowTriggerConfig $triggerConfig,
        RowTrigger $trigger,
        RowTriggerAction $action,
        Model $row,
        string $rowKey,
        RowTriggerEvent $event,
        Request $request,
        array $changedColumns,
        ?string $tenantScope,
        CarbonImmutable $now,
    ): array {
        $channelKey = (string) $action->channel;
        $channelManager = $this->resolveChannelManager();

        if (! $channelManager->has($channelKey)) {
            throw new InvalidArgumentException("Delivery channel [{$channelKey}] is disabled or unsupported.");
        }

        $driver = $channelManager->driver($channelKey);

        if (! $driver instanceof RowTriggerDeliveryChannel || ! $driver->supportsRowTriggers()) {
            throw new InvalidArgumentException("Delivery channel [{$channelKey}] does not support row triggers.");
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $columns = $builder->columns();
        $maskedTargets = $this->collectMaskedTargets($columns);
        $rowSummary = $this->extractSafeRowSummary($columns, $row, $request, $maskedTargets);
        $safeChangedColumns = array_values(array_filter(
            $changedColumns,
            static fn (string $col): bool => ! isset($maskedTargets['keys'][$col]) && ! isset($maskedTargets['attributes'][$col]),
        ));

        $deliveryId = (string) Str::ulid();
        $payload = new RowTriggerDeliveryPayload(
            deliveryId: $deliveryId,
            triggerKey: $trigger->getKey(),
            triggerLabel: $trigger->getLabel(),
            event: $event->value,
            table: $table,
            rowKey: $rowKey,
            rowSummary: $rowSummary,
            changedColumns: $safeChangedColumns,
            recipients: $action->recipients,
            title: $action->title,
            message: $action->message,
            actor: $request->user(),
            request: $request,
            policy: $triggerConfig->toRecipientPolicy($tenantScope),
            tenantScope: $tenantScope,
            triggeredAt: $now,
        );

        $driver->deliverRowTrigger($payload);

        return [
            'type' => RowTriggerActionType::Deliver->value,
            'channel' => $channelKey,
            'delivery_id' => $deliveryId,
            'recipients_count' => count($action->recipients),
            'summary' => $action->describe(),
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function matchesCondition(
        AbstractTable $table,
        TableConfig $config,
        RowTrigger $trigger,
        Model $row,
        RowTriggerContext $context,
    ): bool {
        $condition = $trigger->getCondition();

        if ($condition === null) {
            return true;
        }

        if ($condition instanceof Closure) {
            return (bool) $condition($row, $context->before, $context);
        }

        if ($condition === []) {
            return true;
        }

        $effectiveRequest = $context->request ?? $this->makeSyntheticRequest($table, $config, $context->tenantScope);
        $builder = TableBuilder::resolve($table, $config, $effectiveRequest);
        $columns = $builder->columns();
        $maskedTargets = $this->collectMaskedTargets($columns);
        $fields = ConditionalFormattingFieldResolver::resolve($columns, $builder, $effectiveRequest);
        $fieldsByKey = [];
        $cells = [];

        $columnsByKey = [];
        foreach ($columns as $column) {
            $columnsByKey[$column->getKey()] = $column;
        }

        foreach ($fields as $field) {
            $key = (string) $field['key'];
            $fieldsByKey[$key] = $field;

            if (isset($columnsByKey[$key])) {
                $cells[$key] = $this->normalizeConditionValue($columnsByKey[$key]->extractValue($row));
            }
        }

        foreach ($this->extractConditionFieldKeys($condition) as $leafField) {
            if (isset($fieldsByKey[$leafField])) {
                continue;
            }

            // Fail closed on MaskedTextCell and sensitive columns to prevent extraction oracles.
            if (isset($maskedTargets['keys'][$leafField]) || isset($maskedTargets['attributes'][$leafField])) {
                continue;
            }

            $rawValue = $this->normalizeConditionValue($row->getAttribute($leafField));
            $fieldsByKey[$leafField] = [
                'key' => $leafField,
                'label' => $leafField,
                'type' => $this->inferConditionFieldType($rawValue),
            ];
            $cells[$leafField] = $rawValue;
        }

        return ConditionalFormattingEvaluator::matchesCondition(
            $condition,
            $cells,
            $fieldsByKey,
            $context->now,
            $config->resolveTimezone($effectiveRequest),
        );
    }

    /**
     * @param  array<string, mixed>  $condition
     * @return list<string>
     */
    private function extractConditionFieldKeys(array $condition): array
    {
        $keys = [];
        $rules = $condition['rules'] ?? null;

        if (! is_array($rules)) {
            return [];
        }

        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            if (array_key_exists('rules', $rule) || array_key_exists('combinator', $rule)) {
                foreach ($this->extractConditionFieldKeys($rule) as $nestedKey) {
                    $keys[] = $nestedKey;
                }

                continue;
            }

            if (is_string($rule['field'] ?? null) && $rule['field'] !== '') {
                $keys[] = $rule['field'];
            }

            if (($rule['value_type'] ?? null) === 'column' && is_string($rule['compare_column'] ?? null) && $rule['compare_column'] !== '') {
                $keys[] = $rule['compare_column'];
            }
        }

        return array_values(array_unique($keys));
    }

    private function inferConditionFieldType(mixed $value): string
    {
        if (is_bool($value)) {
            return 'boolean';
        }

        if (is_int($value) || is_float($value)) {
            return 'number';
        }

        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}|$)/', $value) === 1) {
            return 'date';
        }

        return 'text';
    }

    private function normalizeConditionValue(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->toIso8601ZuluString();
        }

        return ScalarNormalizer::enumValue($value);
    }

    /**
     * @param  list<string>  $changedColumns
     * @return list<array{0: RowTrigger, 1: RowTriggerEvent}>
     */
    private function matchMutationTriggers(
        RowTriggerConfig $triggerConfig,
        RowTriggerEvent $event,
        array $changedColumns,
        bool $fromImport,
    ): array {
        $matched = [];

        foreach ($triggerConfig->getTriggers() as $trigger) {
            if (! $trigger->isEnabled()) {
                continue;
            }

            if ($fromImport && ! $trigger->shouldFireOnImport()) {
                continue;
            }

            if ($trigger->listensTo($event)) {
                if ($event === RowTriggerEvent::FieldChanged && ! $this->matchesWatchedColumns($trigger, $changedColumns)) {
                    continue;
                }

                $matched[] = [$trigger, $event];

                continue;
            }

            if ($event === RowTriggerEvent::Updated
                && $trigger->listensTo(RowTriggerEvent::FieldChanged)
                && $this->matchesWatchedColumns($trigger, $changedColumns)
            ) {
                $matched[] = [$trigger, RowTriggerEvent::FieldChanged];
            }
        }

        return $matched;
    }

    /**
     * @param  list<string>  $changedColumns
     */
    private function matchesWatchedColumns(RowTrigger $trigger, array $changedColumns): bool
    {
        if ($changedColumns === []) {
            return false;
        }

        $watched = $trigger->getWatchedColumns();

        if ($watched === []) {
            return true;
        }

        return array_intersect($watched, $changedColumns) !== [];
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  list<string>  $changedColumns
     * @return list<string>
     */
    private function resolveChangedColumns(?array $before, Model $row, array $changedColumns): array
    {
        $clean = [];

        foreach ($changedColumns as $column) {
            $trimmed = trim((string) $column);
            if ($trimmed !== '' && ! in_array($trimmed, $clean, true)) {
                $clean[] = $trimmed;
            }
        }

        if ($clean !== [] || $before === null) {
            return $clean;
        }

        foreach ($before as $key => $oldValue) {
            if (! $this->valuesEqual($oldValue, $row->getAttribute((string) $key))) {
                $clean[] = (string) $key;
            }
        }

        foreach ($row->getAttributes() as $key => $newValue) {
            $strKey = (string) $key;
            if (! array_key_exists($strKey, $before) && ! in_array($strKey, $clean, true)) {
                $clean[] = $strKey;
            }
        }

        return $clean;
    }

    /**
     * @param  list<string>  $changedColumns
     */
    private function computeDedupHash(
        string $tableName,
        string $triggerKey,
        ?string $tenantScope,
        string $rowId,
        RowTriggerEvent $event,
        RowTrigger $trigger,
        Model $row,
        array $changedColumns,
        int $cooldownMinutes,
        bool $dedupOnce,
    ): ?string {
        if (! $dedupOnce && $cooldownMinutes <= 0) {
            return null;
        }

        $parts = [
            $tableName,
            $triggerKey,
            $tenantScope ?? '',
            $rowId,
            $event->value,
        ];

        if ($dedupOnce) {
            if ($event === RowTriggerEvent::SlaElapsed) {
                $tsVal = $this->readTimestampAttribute($row, $trigger->getSlaTimestampColumn());
                $parts[] = 'sla:'.($this->parseTimestamp($tsVal)?->toIso8601ZuluString() ?? '');
            } else {
                $signatureCols = $trigger->getWatchedColumns() !== [] ? $trigger->getWatchedColumns() : $changedColumns;
                sort($signatureCols);
                $values = [];
                foreach ($signatureCols as $col) {
                    $values[$col] = $this->sanitizeScalar($row->getAttribute($col));
                }
                $parts[] = 'tx:'.json_encode($values, JSON_THROW_ON_ERROR);
            }
        }

        return hash('sha256', implode("\0", $parts));
    }

    /**
     * @param  list<Column<mixed>>  $columns
     * @return array{keys: array<string, true>, attributes: array<string, true>}
     */
    private function collectMaskedTargets(array $columns): array
    {
        $keys = [];
        $attributes = [];

        foreach ($columns as $column) {
            if (! ($column->getComponent() instanceof MaskedTextCell) && ! $column->isSensitive()) {
                continue;
            }

            $keys[$column->getKey()] = true;
            $attr = $column->getAttribute();
            if ($attr !== '') {
                $attributes[$attr] = true;
            }
        }

        return [
            'keys' => $keys,
            'attributes' => $attributes,
        ];
    }

    /**
     * Extract non-sensitive, visible scalar fields only — strictly excluding MaskedTextCell values.
     *
     * @param  list<Column<mixed>>  $columns
     * @param  array{keys: array<string, true>, attributes: array<string, true>}  $maskedTargets
     * @return array<string, int|float|string|bool|null>
     */
    private function extractSafeRowSummary(
        array $columns,
        Model $row,
        Request $request,
        array $maskedTargets,
    ): array {
        $summary = [];

        foreach ($columns as $column) {
            if (count($summary) >= self::MAX_ROW_SUMMARY_FIELDS) {
                break;
            }

            $key = $column->getKey();
            $attr = $column->getAttribute();

            // Zero-leak invariant: never include MaskedTextCell, sensitive columns, or aliases of them.
            if ($column->getComponent() instanceof MaskedTextCell
                || $column->isSensitive()
                || isset($maskedTargets['keys'][$key])
                || ($attr !== '' && isset($maskedTargets['attributes'][$attr]))
            ) {
                continue;
            }

            if (! $column->isVisible($request)) {
                continue;
            }

            $value = $column->extractValue($row);
            $scalar = $this->sanitizeScalar($value);

            if ($scalar === null && $value !== null) {
                continue;
            }

            $summary[$key] = $scalar;
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @return array<string, mixed>|null
     */
    private function sanitizeBeforeArray(?array $before, ?Model $row = null, ?TableBuilder $builder = null): ?array
    {
        if ($before === null) {
            return null;
        }

        $excludedKeys = [];

        foreach (ChangeHistoryRecorder::defaultExcludedAttributes() as $attr) {
            $excludedKeys[$attr] = true;
            $excludedKeys[strtolower($attr)] = true;
        }

        if ($row !== null) {
            foreach ($row->getHidden() as $hiddenAttr) {
                $strHidden = (string) $hiddenAttr;
                $excludedKeys[$strHidden] = true;
                $excludedKeys[strtolower($strHidden)] = true;
            }
        }

        $sensitiveTargets = $builder !== null
            ? TableQueryEngine::resolveSensitiveColumnTargets($builder, true)
            : ['keys' => [], 'attributes' => []];

        if ($builder !== null) {
            foreach ($builder->columns() as $col) {
                if ($col->isSensitive() || $col->getComponent() instanceof MaskedTextCell) {
                    $sensitiveTargets['keys'][$col->getKey()] = true;
                    $sensitiveTargets['attributes'][$col->getKey()] = true;
                    $attr = $col->getAttribute();
                    if ($attr !== '') {
                        $sensitiveTargets['attributes'][$attr] = true;
                    }
                    if ($col->getJsonPath() !== null) {
                        $sensitiveTargets['attributes'][(string) $col->getJsonPath()] = true;
                    }
                }
            }
        }

        $sanitized = [];

        foreach ($before as $key => $value) {
            $strKey = (string) $key;

            if (isset($excludedKeys[$strKey]) || isset($excludedKeys[strtolower($strKey)])) {
                continue;
            }

            if (isset($sensitiveTargets['keys'][$strKey])
                || TableQueryEngine::matchesSensitiveTarget($strKey, $sensitiveTargets['attributes'])
            ) {
                continue;
            }

            if ($sensitiveTargets['attributes'] !== [] && $this->hasSensitiveNestedTarget($strKey, $sensitiveTargets['attributes'])) {
                if (! is_array($value)) {
                    continue;
                }

                $value = $this->stripSensitiveNestedArray($value, $strKey, $sensitiveTargets['attributes']);
            }

            $sanitized[$strKey] = $this->sanitizeForJson($value);
        }

        return $sanitized;
    }

    /**
     * @param  array<string, true>  $sensitiveAttributes
     */
    private function hasSensitiveNestedTarget(string $prefix, array $sensitiveAttributes): bool
    {
        $normalizedPrefix = str_replace('->', '.', $prefix).'.';

        foreach ($sensitiveAttributes as $target => $_) {
            if (str_starts_with(str_replace('->', '.', $target), $normalizedPrefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<string, true>  $sensitiveAttributes
     * @return array<mixed>
     */
    private function stripSensitiveNestedArray(array $data, string $prefix, array $sensitiveAttributes): array
    {
        $cleaned = [];

        foreach ($data as $k => $v) {
            $dotPath = $prefix.'.'.(string) $k;
            $arrowPath = $prefix.'->'.(string) $k;

            if (TableQueryEngine::matchesSensitiveTarget($dotPath, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($arrowPath, $sensitiveAttributes)
            ) {
                continue;
            }

            if ($this->hasSensitiveNestedTarget($dotPath, $sensitiveAttributes)) {
                if (! is_array($v)) {
                    continue;
                }

                $cleaned[$k] = $this->stripSensitiveNestedArray($v, $dotPath, $sensitiveAttributes);
            } else {
                $cleaned[$k] = $v;
            }
        }

        return $cleaned;
    }

    private function sanitizeForJson(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->toIso8601ZuluString();
        }

        $normalized = ScalarNormalizer::enumValue($value);

        if ($normalized === null || is_scalar($normalized)) {
            return $normalized;
        }

        if (is_array($normalized)) {
            $out = [];
            foreach ($normalized as $k => $v) {
                $out[$k] = $this->sanitizeForJson($v);
            }

            return $out;
        }

        return null;
    }

    private function sanitizeScalar(mixed $value): int|float|string|bool|null
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->toIso8601ZuluString();
        }

        $normalized = ScalarNormalizer::enumValue($value);

        if ($normalized === null || is_bool($normalized) || is_int($normalized) || is_float($normalized) || is_string($normalized)) {
            return $normalized;
        }

        return null;
    }

    private function valuesEqual(mixed $left, mixed $right): bool
    {
        $a = $this->normalizeConditionValue($left);
        $b = $this->normalizeConditionValue($right);

        if ($a === $b) {
            return true;
        }

        if (is_int($a) && is_float($b) || is_float($a) && is_int($b)) {
            return (float) $a === (float) $b;
        }

        return false;
    }

    /**
     * Dispatch ExecuteRowTriggerJob using the canonical named constructor contract:
     * (TableExecutionContext $executionContext, string $triggerKey, string $event, string $rowId,
     *  ?array $before, array $changedColumns, int $depth, array $visitedChain, string $occurredAt,
     *  bool $fromImport, ?string $tenantScope).
     *
     * @param  class-string<AbstractTable>  $tableClass
     * @param  array<string, mixed>|null  $before
     * @param  list<string>  $changedColumns
     * @param  list<string>  $visitedChain
     */
    private function dispatchJob(
        RowTriggerStore $store,
        string $tableClass,
        string $tableName,
        RowTriggerConfig $triggerConfig,
        RowTrigger $trigger,
        RowTriggerEvent $event,
        TableExecutionContext $executionContext,
        string $rowId,
        ?array $before,
        array $changedColumns,
        int $depth,
        array $visitedChain,
        CarbonImmutable $occurredAt,
        bool $fromImport,
        ?string $tenantScope,
    ): bool {
        $jobClass = self::JOB_CLASS;

        try {
            $job = new $jobClass(
                executionContext: $executionContext,
                triggerKey: $trigger->getKey(),
                event: $event->value,
                rowId: $rowId,
                before: $before,
                changedColumns: $changedColumns,
                depth: $depth,
                visitedChain: $visitedChain,
                occurredAt: $occurredAt->toIso8601ZuluString(),
                fromImport: $fromImport,
                tenantScope: $tenantScope,
            );

            $connection = $triggerConfig->getQueueConnection();
            if ($connection !== null && is_object($job) && method_exists($job, 'onConnection')) {
                $job->onConnection($connection);
            }

            $queue = $triggerConfig->getQueue();
            if ($queue !== null && is_object($job) && method_exists($job, 'onQueue')) {
                $job->onQueue($queue);
            }

            /** @var BusDispatcher $dispatcher */
            $dispatcher = Container::getInstance()->make(BusDispatcher::class);
            $dispatcher->dispatch($job);

            return true;
        } catch (Throwable $e) {
            $this->handleFailure(
                $store,
                $tableClass,
                $tableName,
                $trigger->getKey(),
                $tenantScope,
                $rowId,
                $event,
                $depth,
                [],
                $e,
                $occurredAt,
            );

            return false;
        }
    }

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  list<array<string, mixed>>  $actionsExecuted
     */
    private function handleFailure(
        RowTriggerStore $store,
        string $tableClass,
        string $tableName,
        string $triggerKey,
        ?string $tenantScope,
        string $rowId,
        RowTriggerEvent $event,
        int $depth,
        array $actionsExecuted,
        Throwable $exception,
        CarbonImmutable $now,
    ): RowTriggerRunRecord {
        $errorMessage = mb_substr($exception->getMessage() !== '' ? $exception->getMessage() : $exception::class, 0, 500);
        $this->logTriggerFailure($tableName, $triggerKey, $tenantScope, $rowId, $event, $exception, $errorMessage);
        $failures = $store->incrementConsecutiveFailures($tableName, $triggerKey, $tenantScope);

        $record = $this->recordOutcome(
            $store,
            $tableName,
            $tableClass,
            $triggerKey,
            $tenantScope,
            $rowId,
            $event,
            null,
            'failed',
            $depth,
            $actionsExecuted,
            $errorMessage,
            $now,
        );

        $this->dispatchEvent(new RowTriggerFailed(
            $tableClass,
            $tableName,
            $triggerKey,
            $event->value,
            $rowId,
            $tenantScope,
            $errorMessage,
            $failures,
        ));

        $maxFailures = ContainerConfig::int('tabula.row_triggers.max_consecutive_failures', 5, 1);

        if ($failures >= $maxFailures) {
            $shouldEmitPaused = false;
            $pauseReason = sprintf('Auto-paused after %d consecutive failures: %s', $failures, $errorMessage);
            $transition = static function () use ($store, $tableName, $triggerKey, $pauseReason, $now, $tenantScope, &$shouldEmitPaused): void {
                if (! $store->isPaused($tableName, $triggerKey, $tenantScope)) {
                    $store->pauseTrigger($tableName, $triggerKey, $pauseReason, $now, $tenantScope);
                    $shouldEmitPaused = true;
                }
            };

            $cache = ContainerConfig::optionalCacheStore(null, 'tabula.row_triggers.cache_store');
            $cacheStoreImpl = $cache?->getStore();

            if ($cacheStoreImpl instanceof LockProvider) {
                $pauseLockKey = 'tabula:row_triggers:pause_lock:'.hash('sha256', implode("\0", [$tableName, $triggerKey, $tenantScope ?? '']));
                $cacheStoreImpl->lock($pauseLockKey, 10)->block(3, $transition);
            } else {
                $transition();
            }

            if ($shouldEmitPaused) {
                $this->dispatchEvent(new RowTriggerAutoPaused(
                    $tableClass,
                    $tableName,
                    $triggerKey,
                    $tenantScope,
                    $pauseReason,
                    $failures,
                ));
            }
        }

        return $record;
    }

    private function dispatchEvent(object $event): void
    {
        if (! ContainerConfig::bool('tabula.observability.events', true)) {
            return;
        }

        $container = Container::getInstance();

        if ($container->bound('events')) {
            $container->make('events')->dispatch($event);
        }
    }

    private function logTriggerFailure(
        string $tableName,
        string $triggerKey,
        ?string $tenantScope,
        string $rowId,
        RowTriggerEvent $event,
        Throwable $exception,
        string $errorMessage,
    ): void {
        $container = Container::getInstance();

        if (! $container->bound('log')) {
            return;
        }

        $logger = $container->make('log');

        if (is_object($logger) && method_exists($logger, 'error')) {
            $logger->error('Tabula row trigger execution failed.', [
                'table_name' => $tableName,
                'trigger_key' => $triggerKey,
                'tenant_scope' => $tenantScope,
                'row_id' => $rowId,
                'event' => $event->value,
                'exception_class' => $exception::class,
                'error' => $errorMessage,
            ]);
        }
    }

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  list<array<string, mixed>>  $actionsExecuted
     */
    private function recordOutcome(
        RowTriggerStore $store,
        string $tableName,
        string $tableClass,
        string $triggerKey,
        ?string $tenantScope,
        string $rowId,
        RowTriggerEvent $event,
        ?string $dedupHash,
        string $outcome,
        int $depth,
        array $actionsExecuted,
        ?string $error,
        CarbonImmutable $executedAt,
    ): RowTriggerRunRecord {
        $record = $this->makeRunRecord(
            $tableName,
            $tableClass,
            $triggerKey,
            $tenantScope,
            $rowId,
            $event,
            $dedupHash,
            $outcome,
            $depth,
            $actionsExecuted,
            $error,
            $executedAt,
        );

        $store->recordRun($record);

        return $record;
    }

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  list<array<string, mixed>>  $actionsExecuted
     */
    private function makeRunRecord(
        string $tableName,
        string $tableClass,
        string $triggerKey,
        ?string $tenantScope,
        string $rowId,
        RowTriggerEvent $event,
        ?string $dedupHash,
        string $outcome,
        int $depth,
        array $actionsExecuted,
        ?string $error,
        CarbonImmutable $executedAt,
    ): RowTriggerRunRecord {
        return new RowTriggerRunRecord(
            id: (string) Str::ulid(),
            tableName: $tableName,
            tableClass: $tableClass,
            triggerKey: $triggerKey,
            tenantScope: $tenantScope,
            rowId: $rowId,
            event: $event->value,
            dedupHash: $dedupHash,
            outcome: $outcome,
            depth: max(0, $depth),
            actionsExecuted: $actionsExecuted,
            error: $error,
            executedAt: $executedAt->utc(),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveApprovalChain(
        ApprovalEngine $approvalEngine,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        string $chainKey,
    ): ?ApprovalChain {
        $registered = $approvalEngine->registeredChains();

        if (isset($registered[$chainKey])) {
            return $registered[$chainKey];
        }

        $builder = TableBuilder::resolve($table, $config, $request);

        foreach ([$builder->rowActions(), $builder->bulkActions()] as $group) {
            foreach ($group as $item) {
                $candidates = $item instanceof ActionGroup ? $item->getActions() : [$item];

                foreach ($candidates as $candidate) {
                    if ($candidate instanceof ApprovalAction && $candidate->getChain()?->getKey() === $chainKey) {
                        return $candidate->getChain();
                    }

                    if ($candidate instanceof Action && method_exists($candidate, 'getChain')) {
                        $chain = $candidate->getChain();

                        if ($chain instanceof ApprovalChain && $chain->getKey() === $chainKey) {
                            return $chain;
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function captureExecutionContext(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        CarbonImmutable $now,
    ): TableExecutionContext {
        $state = new TableQueryState(
            now: $now->toIso8601ZuluString(),
            timezone: $config->resolveTimezone($request),
        );
        $container = Container::getInstance();
        $actorResolver = $container->bound(ActorResolver::class)
            ? $container->make(ActorResolver::class)
            : new ActorResolver;

        return TableExecutionContext::capture(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            actorId: $actorResolver->resolve($request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function makeSyntheticRequest(AbstractTable $table, TableConfig $config, ?string $tenantScope): Request
    {
        $request = Request::create('/', 'POST');
        $request->attributes->set('tabula.table', $table);
        $request->attributes->set('tabula.config', $config);

        if ($tenantScope !== null) {
            $request->attributes->set('tabula.tenant_scope', $tenantScope);
        }

        return $request;
    }

    private function extractRowId(Model $row, TableConfig $config): ?string
    {
        $keyName = $config->getRowKey();
        $raw = $keyName === $row->getKeyName()
            ? $row->getKey()
            : $row->getAttribute($keyName);

        $normalized = ScalarNormalizer::toNullableString($raw, allowBool: false);

        return $normalized !== null && $normalized !== '' ? $normalized : null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function encodeRowKey(AbstractTable $table, TableConfig $config, string $rowId, Request $request): string
    {
        if ($rowId === '') {
            return '';
        }

        $encoders = $this->resolveRowKeyEncoders();

        return $encoders
            ->encoder($config->getRowKeyEncoder())
            ->encode(
                $rowId,
                $encoders->tableScope($table),
                $encoders->routeScope($table),
                $encoders->actorScope($request),
            );
    }

    private function readTimestampAttribute(Model $row, string $column): mixed
    {
        $parts = explode('.', $column);
        $attr = end($parts);

        return $row->getAttribute(is_string($attr) && $attr !== '' ? $attr : $column);
    }

    private function parseTimestamp(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc();
        }

        if (! is_string($value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($value), 'UTC')->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function validateSqlIdentifier(string $identifier): string
    {
        $trimmed = trim($identifier);

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $trimmed) !== 1) {
            throw new InvalidArgumentException("Invalid SQL timestamp column identifier [{$identifier}].");
        }

        return $trimmed;
    }

    private function resolveTriggerManager(): RowTriggerManager
    {
        if ($this->triggerManager !== null) {
            return $this->triggerManager;
        }

        $container = Container::getInstance();

        return $container->bound(RowTriggerManager::class)
            ? $container->make(RowTriggerManager::class)
            : new RowTriggerManager;
    }

    private function resolveChannelManager(): DeliveryChannelManager
    {
        if ($this->channelManager !== null) {
            return $this->channelManager;
        }

        $container = Container::getInstance();

        return $container->bound(DeliveryChannelManager::class)
            ? $container->make(DeliveryChannelManager::class)
            : new DeliveryChannelManager;
    }

    private function resolveRowKeyEncoders(): RowKeyEncoderManager
    {
        if ($this->rowKeyEncoders !== null) {
            return $this->rowKeyEncoders;
        }

        $container = Container::getInstance();

        return $container->bound(RowKeyEncoderManager::class)
            ? $container->make(RowKeyEncoderManager::class)
            : new RowKeyEncoderManager;
    }

    private function resolveApprovalEngine(): ApprovalEngine
    {
        if ($this->approvalEngine !== null) {
            return $this->approvalEngine;
        }

        return ApprovalEngine::resolveInstance();
    }
}
