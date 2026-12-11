<?php

declare(strict_types=1);

namespace Tabula\Ai\Triage;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use ReflectionFunction;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\DTO\AiApprovalTriageSnapshot;
use Tabula\Ai\DTO\PromptAmountThreshold;
use Tabula\Ai\DTO\ResolvedApprovalTriageContext;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalManager;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\DelegationResolution;
use Tabula\Columns\Column;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Filters\Filter;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ContainerConfig;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;
use UnitEnum;

/**
 * Stateless two-tier server-side aggregator computing strictly PII-free approval queue metrics.
 */
final class AiApprovalTriageAggregator
{
    private const int CHUNK_SIZE = 200;

    private const int SAME_CONNECTION_PROBE_LIMIT = 1001;

    private const int SAME_CONNECTION_PK_IN_THRESHOLD = 1000;

    private const int PK_IN_CHUNK_SIZE = 500;

    private const int CROSS_CONNECTION_ID_BATCH_SIZE = 500;

    public function __construct(
        private readonly TableQueryEngine $engine,
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function aggregate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        ResolvedApprovalTriageContext $context,
        TableQueryState $state,
        Request $request,
        ?PromptAmountThreshold $promptThreshold = null,
    ): AiApprovalTriageSnapshot {
        $actor = $request->user();

        if ($actor === null) {
            throw UnauthorizedMessageResolver::exception($request, 'use the AI assistant');
        }

        $actorType = $actor instanceof Model ? $actor->getMorphClass() : $actor::class;
        $rawActorId = method_exists($actor, 'getAuthIdentifier') ? $actor->getAuthIdentifier() : null;
        $actorId = is_scalar($rawActorId) ? (string) $rawActorId : '';

        if ($actorId === '') {
            throw UnauthorizedMessageResolver::exception($request, 'use the AI assistant');
        }

        $rawTenantScope = $this->resolveTenantScope($request, $context->chain);
        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));
        $hiddenColumnKeys = TableQueryEngine::resolveHiddenSearchColumnKeys($builder, $config, $request, 'ai_approval_triage');

        $queryContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'ai_approval_triage',
        );

        $query = $this->engine->buildScopedQuery(
            context: $queryContext,
            forListing: false,
            hiddenColumnKeys: $hiddenColumnKeys,
            applyTab: true,
        );

        $connection = $query->getConnection();

        return $this->runWithReadOnlyGuardrails(
            connection: $connection,
            config: $config,
            tableClass: $table::class,
            callback: fn (): AiApprovalTriageSnapshot => $this->scanAndAggregate(
                query: $query,
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                context: $context,
                queryContext: $queryContext,
                request: $request,
                promptThreshold: $promptThreshold,
                actor: $actor,
                actorType: $actorType,
                actorId: $actorId,
                rawTenantScope: $rawTenantScope,
            ),
        );
    }

    public function resolveTenantScope(Request $request, ?object $chain = null): ?string
    {
        $resolver = ContainerConfig::get('tabula.approvals.scope_resolver');

        if ($resolver !== null) {
            return $this->invokeScopeResolver($resolver, $request);
        }

        $chainOptions = ($chain !== null && method_exists($chain, 'getStoreOptions'))
            ? $chain->getStoreOptions()
            : [];

        if (is_array($chainOptions) && isset($chainOptions['scope_resolver']) && $chainOptions['scope_resolver'] !== null) {
            return $this->invokeScopeResolver($chainOptions['scope_resolver'], $request);
        }

        if (class_exists(ApprovalChain::class)
            && $chain instanceof ApprovalChain
            && class_exists(ApprovalManager::class)
        ) {
            $container = Container::getInstance();
            $manager = $container->bound(ApprovalManager::class)
                ? $container->make(ApprovalManager::class)
                : new ApprovalManager(preferenceManager: $this->preferenceManager);

            return $manager->resolveTenantScope($request, $chain);
        }

        $dbResolver = ContainerConfig::get('tabula.approvals.drivers.database.scope_resolver');

        if ($dbResolver !== null) {
            return $this->invokeScopeResolver($dbResolver, $request);
        }

        if ($this->preferenceManager !== null) {
            return $this->preferenceManager->resolveTenantScope($request);
        }

        $container = Container::getInstance();

        if ($container->bound(PreferenceManager::class)) {
            return $container->make(PreferenceManager::class)->resolveTenantScope($request);
        }

        return null;
    }

    private function invokeScopeResolver(mixed $resolver, Request $request): ?string
    {
        $value = null;

        if ($resolver instanceof Closure) {
            $value = $resolver($request);
        } elseif (is_string($resolver) && $resolver !== '') {
            $container = Container::getInstance();

            if ($container->bound($resolver) || class_exists($resolver)) {
                $instance = $container->make($resolver);
                $value = is_callable($instance) ? $instance($request) : null;
            }
        } elseif (is_callable($resolver)) {
            $value = $resolver($request);
        }

        $normalized = ScalarNormalizer::toNullableString($value, allowBool: false);

        return $normalized !== null && $normalized !== '' ? $normalized : null;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function runWithReadOnlyGuardrails(
        ConnectionInterface $connection,
        TableConfig $config,
        string $tableClass,
        callable $callback,
    ): mixed {
        $readOnly = ContainerConfig::bool('tabula.ai.approval_triage.read_only_transaction', true);
        $driver = method_exists($connection, 'getDriverName') ? (string) $connection->getDriverName() : 'sqlite';

        return $config->resolveGuardrails()->runWithTimeout(
            $connection,
            static function () use ($connection, $readOnly, $driver, $callback): mixed {
                if (! $readOnly || ! method_exists($connection, 'transaction') || ! method_exists($connection, 'statement')) {
                    return $callback();
                }

                $txLevel = method_exists($connection, 'transactionLevel') ? (int) $connection->transactionLevel() : 0;

                if ($txLevel > 0) {
                    return $callback();
                }

                if (in_array($driver, ['mysql', 'mariadb'], true)) {
                    $connection->statement('SET TRANSACTION READ ONLY');

                    return $connection->transaction(static fn (): mixed => $callback());
                }

                if ($driver === 'pgsql') {
                    return $connection->transaction(static function () use ($connection, $callback): mixed {
                        $connection->statement('SET TRANSACTION READ ONLY');

                        return $callback();
                    });
                }

                return $callback();
            },
            $tableClass,
        );
    }

    /**
     * Probe the same-connection pending queue up to 1001 rows; use direct PK whereIn at <= 1000
     * and fall back to whereExists above that threshold.
     *
     * @param  Builder<Model>  $query
     */
    private function applySameConnectionDatabasePendingConstraint(
        Builder $query,
        ConnectionInterface $queryConnection,
        Model $model,
        string $requestsTable,
        string $tenantScope,
        string $chainKey,
        string $subjectType,
    ): void {
        $rawIds = $queryConnection->table($requestsTable)
            ->where('tenant_scope', '=', $tenantScope)
            ->where('chain_key', '=', $chainKey)
            ->where('status', '=', 'pending')
            ->where('subject_type', '=', $subjectType)
            ->limit(self::SAME_CONNECTION_PROBE_LIMIT)
            ->pluck('subject_id')
            ->all();

        if ($rawIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        if (count($rawIds) <= self::SAME_CONNECTION_PK_IN_THRESHOLD) {
            $typedIds = self::convertSubjectIdsForModel($model, $rawIds);

            if ($typedIds === []) {
                $query->whereRaw('1 = 0');

                return;
            }

            $qualifiedPk = $model->getQualifiedKeyName();

            if (count($typedIds) <= self::PK_IN_CHUNK_SIZE) {
                $query->whereIn($qualifiedPk, $typedIds);
            } else {
                $query->where(static function (Builder $sub) use ($qualifiedPk, $typedIds): void {
                    foreach (array_chunk($typedIds, self::PK_IN_CHUNK_SIZE) as $idChunk) {
                        $sub->orWhereIn($qualifiedPk, $idChunk);
                    }
                });
            }

            return;
        }

        $grammar = $query->getQuery()->getGrammar();
        $driver = method_exists($queryConnection, 'getDriverName')
            ? (string) $queryConnection->getDriverName()
            : 'sqlite';
        $wrappedPk = $grammar->wrap($model->getQualifiedKeyName());
        $pkExpr = $this->resolveWhereExistsPkExpression($queryConnection, $model, $driver, $wrappedPk);
        $wrappedSubjectId = $grammar->wrap('r.subject_id');

        $query->whereExists(static function ($sub) use ($requestsTable, $tenantScope, $chainKey, $subjectType, $wrappedSubjectId, $pkExpr): void {
            $sub->selectRaw('1')
                ->from("{$requestsTable} as r")
                ->where('r.tenant_scope', '=', $tenantScope)
                ->where('r.chain_key', '=', $chainKey)
                ->where('r.status', '=', 'pending')
                ->where('r.subject_type', '=', $subjectType)
                ->whereRaw("{$wrappedSubjectId} = {$pkExpr}");
        });
    }

    /**
     * Stream pending subject IDs from a separate approval connection in <= 500-row keyset batches
     * so each subject-table scan stays bounded and within SQL parameter limits.
     *
     * @param  Builder<Model>  $query
     * @param  AbstractTable<mixed>  $table
     * @param  Closure(Collection<int, Model>): bool  $chunkCallback
     */
    private function streamCrossConnectionDatabaseStore(
        Builder $query,
        ConnectionInterface $approvalConn,
        TableConfig $config,
        AbstractTable $table,
        Model $model,
        string $qualifiedPk,
        string $requestsTable,
        string $tenantScope,
        string $chainKey,
        string $subjectType,
        int $maxScanRows,
        int &$scannedRawRows,
        bool &$isTruncated,
        Closure $chunkCallback,
    ): void {
        $lastRequestId = null;

        while (true) {
            $batchRows = $config->resolveGuardrails()->runWithTimeout(
                $approvalConn,
                static function () use ($approvalConn, $requestsTable, $tenantScope, $chainKey, $subjectType, $lastRequestId): Collection {
                    $pendingQuery = $approvalConn->table($requestsTable)
                        ->select(['id', 'subject_id'])
                        ->where('tenant_scope', '=', $tenantScope)
                        ->where('chain_key', '=', $chainKey)
                        ->where('status', '=', 'pending')
                        ->where('subject_type', '=', $subjectType);

                    if ($lastRequestId !== null) {
                        $pendingQuery->where('id', '>', $lastRequestId);
                    }

                    return $pendingQuery
                        ->orderBy('id')
                        ->limit(self::CROSS_CONNECTION_ID_BATCH_SIZE)
                        ->get();
                },
                $table::class,
            );

            if ($batchRows->isEmpty()) {
                break;
            }

            $lastRow = $batchRows->last();
            $nextLastId = is_object($lastRow) ? ($lastRow->id ?? null) : null;
            $rawBatchIds = [];

            foreach ($batchRows as $row) {
                if (is_object($row) && isset($row->subject_id)) {
                    $rawBatchIds[] = $row->subject_id;
                }
            }

            $typedBatchIds = self::convertSubjectIdsForModel($model, $rawBatchIds);

            if ($typedBatchIds !== []) {
                $remaining = max(0, $maxScanRows - $scannedRawRows);
                $batchQuery = (clone $query)->whereIn($qualifiedPk, $typedBatchIds);
                $this->scanQueryChunks($batchQuery, $remaining + 1, $chunkCallback);

                if ($isTruncated) {
                    break;
                }
            }

            if ($batchRows->count() < self::CROSS_CONNECTION_ID_BATCH_SIZE
                || ! is_scalar($nextLastId)
                || (string) $nextLastId === ''
                || $nextLastId === $lastRequestId
            ) {
                break;
            }

            $lastRequestId = $nextLastId;
        }
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyNonDatabasePendingConstraint(
        Builder $query,
        ResolvedApprovalTriageContext $context,
        ?string $rawTenantScope,
    ): void {
        $store = $context->store;
        $chain = $context->chain;
        $chainKey = $context->chainKey;
        $jsonStoreFqcn = AiApprovalBridge::className('json_column_approval_store');

        if ($jsonStoreFqcn !== '' && is_a($store, $jsonStoreFqcn)) {
            $jsonCol = $this->resolveJsonColumnName($store, $chain);

            $query
                ->where(JsonPathSql::expression($query, "{$jsonCol}->status"), '=', 'pending')
                ->where(JsonPathSql::expression($query, "{$jsonCol}->chain_key"), '=', $chainKey);

            return;
        }

        $allStageKeys = array_values(array_map(
            static fn (array $s): string => $s['key'],
            $context->stages,
        ));

        if (method_exists($store, 'applyPendingFilter')
            && $store->applyPendingFilter($query, $chain, $allStageKeys, $rawTenantScope)
        ) {
            return;
        }

        if (method_exists($chain, 'getStatusColumn') && method_exists($chain, 'getPendingStatus')) {
            $statusCol = $chain->getStatusColumn();
            $pendingStatus = $chain->getPendingStatus();

            if (is_string($statusCol) && $statusCol !== '' && is_scalar($pendingStatus)) {
                $query->where($query->getModel()->qualifyColumn($statusCol), '=', (string) $pendingStatus);
            }
        }
    }

    /**
     * @param  Builder<Model>  $query
     * @param  AbstractTable<mixed>  $table
     */
    private function scanAndAggregate(
        Builder $query,
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        ResolvedApprovalTriageContext $context,
        TableQueryContext $queryContext,
        Request $request,
        ?PromptAmountThreshold $promptThreshold,
        mixed $actor,
        string $actorType,
        string $actorId,
        ?string $rawTenantScope,
    ): AiApprovalTriageSnapshot {
        $dueSoonHours = $aiConfig->getApprovalTriageDueSoonHours();
        $maxScanRows = $aiConfig->getApprovalTriageMaxScanRows();
        $thresholdsByCurrency = $aiConfig->getApprovalTriageHighValueThresholds();
        $defaultThreshold = $aiConfig->getApprovalTriageDefaultHighValueThreshold();

        $nowTs = CarbonImmutable::now('UTC')->getTimestamp();
        $dueSoonCutoffTs = $nowTs + ($dueSoonHours * 3600);

        $pendingMyApproval = 0;
        $overdueSlaCount = 0;
        $dueSoonSlaCount = 0;
        $maxOverdueHours = null;
        $oldestPendingHours = null;
        $blockedByMakerCheckerCount = 0;
        $breakGlassEligibleCount = 0;
        $alreadyVotedByActorCount = 0;
        $delegatedActionableCount = 0;
        $quorumInProgressCount = 0;
        $otherStagePendingCount = 0;
        $totalPendingVisible = 0;
        $evaluatedPendingRows = 0;
        $scannedRawRows = 0;
        $isTruncated = false;

        /** @var array<string, array{count: int, sum: float, overdue_count: int, overdue_sum: float, max: float, high_value_count: int}> */
        $currencyBuckets = [];

        /** @var array<string, array{
         *     stage_key: string,
         *     stage_label: string,
         *     actionable_count: int,
         *     overdue_count: int,
         *     due_soon_count: int,
         *     quorum_in_progress_count: int,
         *     maker_blocked_count: int,
         *     already_voted_count: int,
         *     currencies: array<string, array{count: int, sum: float, overdue_count: int, overdue_sum: float, max: float, high_value_count: int}>,
         * }> */
        $stageBuckets = [];
        $stagesByKey = [];

        foreach ($context->stages as $stageDesc) {
            $sKey = $stageDesc['key'];
            $stageBuckets[$sKey] = [
                'stage_key' => $sKey,
                'stage_label' => $stageDesc['label'],
                'actionable_count' => 0,
                'overdue_count' => 0,
                'due_soon_count' => 0,
                'quorum_in_progress_count' => 0,
                'maker_blocked_count' => 0,
                'already_voted_count' => 0,
                'currencies' => [],
            ];
        }

        if (method_exists($context->chain, 'getStages')) {
            foreach ($context->chain->getStages() as $stageObj) {
                if (is_object($stageObj) && method_exists($stageObj, 'getKey')) {
                    $stagesByKey[(string) $stageObj->getKey()] = $stageObj;
                }
            }
        }

        $promptActionableCount = 0;
        $promptOverdueCount = 0;
        $promptSum = 0.0;

        $chain = $context->chain;
        $store = $context->store;
        $makerChecker = method_exists($chain, 'getMakerChecker') ? $chain->getMakerChecker() : null;
        $delegateResolver = method_exists($chain, 'getDelegateResolver') ? $chain->getDelegateResolver() : null;

        $queryModel = $query->getModel();
        $qualifiedPk = $queryModel->getQualifiedKeyName();
        $queryConnection = $query->getConnection();

        $chunkCallback = function (Collection $chunk) use (
            $table,
            $config,
            $context,
            $queryContext,
            $request,
            $chain,
            $store,
            $makerChecker,
            $delegateResolver,
            $stagesByKey,
            $actor,
            $actorType,
            $actorId,
            $rawTenantScope,
            $queryModel,
            $queryConnection,
            $nowTs,
            $dueSoonCutoffTs,
            $maxScanRows,
            $thresholdsByCurrency,
            $defaultThreshold,
            $promptThreshold,
            &$scannedRawRows,
            &$isTruncated,
            &$pendingMyApproval,
            &$overdueSlaCount,
            &$dueSoonSlaCount,
            &$maxOverdueHours,
            &$oldestPendingHours,
            &$blockedByMakerCheckerCount,
            &$breakGlassEligibleCount,
            &$alreadyVotedByActorCount,
            &$delegatedActionableCount,
            &$quorumInProgressCount,
            &$otherStagePendingCount,
            &$totalPendingVisible,
            &$evaluatedPendingRows,
            &$currencyBuckets,
            &$stageBuckets,
            &$promptActionableCount,
            &$promptOverdueCount,
            &$promptSum,
        ): bool {
            if ($scannedRawRows >= $maxScanRows) {
                $isTruncated = true;

                return false;
            }

            $remaining = $maxScanRows - $scannedRawRows;
            $hitLimitInChunk = false;

            if ($chunk->count() > $remaining) {
                $chunk = $chunk->take($remaining);
                $isTruncated = true;
                $hitLimitInChunk = true;
            }

            $scannedRawRows += $chunk->count();

            if ($chunk->isEmpty()) {
                return false;
            }

            $pageData = $table->afterPaginate($chunk, $queryContext);
            $chunkContext = $pageData !== [] ? $queryContext->withPageData($pageData) : $queryContext;
            unset($chunkContext);

            $authorizedModels = $this->filterAuthorizedModels($table, $chunk, $request);

            if ($authorizedModels->isEmpty()) {
                return ! $hitLimitInChunk;
            }

            /** @var array<string, object> $requestsByModelKey */
            $requestsByModelKey = method_exists($store, 'findManyForModels')
                ? $store->findManyForModels($chain, $authorizedModels, $rawTenantScope)
                : [];

            $votedRequestIds = $this->batchCheckActorVotes(
                store: $store,
                chain: $chain,
                requestsByModelKey: $requestsByModelKey,
                authorizedModels: $authorizedModels,
                actor: $actor,
                actorType: $actorType,
                actorId: $actorId,
                config: $config,
                model: $queryModel,
                tableClass: $table::class,
                queryConnection: $queryConnection,
            );

            foreach ($authorizedModels as $model) {
                $modelKey = (string) $model->getKey();
                $reqData = $requestsByModelKey[$modelKey] ?? null;

                if (! is_object($reqData)) {
                    continue;
                }

                $rawStatus = self::readProp($reqData, 'status');

                if ($rawStatus instanceof UnitEnum) {
                    $rawStatus = ScalarNormalizer::enumValue($rawStatus);
                }

                $reqStatus = strtolower((string) ($rawStatus ?? ''));

                if ($reqStatus !== 'pending') {
                    continue;
                }

                $evaluatedPendingRows++;
                $totalPendingVisible++;

                $stageKey = self::readProp($reqData, 'currentStageKey', 'current_stage_key');
                $stageKeyStr = is_string($stageKey) ? $stageKey : '';
                $stageObj = $stageKeyStr !== '' ? ($stagesByKey[$stageKeyStr] ?? null) : null;

                if ($stageObj === null) {
                    $otherStagePendingCount++;

                    continue;
                }

                $delegation = null;

                if ($delegateResolver instanceof Closure) {
                    $delegation = $delegateResolver($request, $model, $stageObj);
                }

                $directAuthorized = $this->evaluateStageAuth($stageObj, $request, $model, null, $config, $table);
                $isDelegated = false;

                if (! $directAuthorized) {
                    if ($delegation === null || ! $this->evaluateDelegatedStageAuth($stageObj, $request, $model, $delegation, $config, $table)) {
                        $otherStagePendingCount++;

                        continue;
                    }

                    $isDelegated = true;
                }

                $reqId = self::readProp($reqData, 'id');
                $voteLookupKey = is_string($reqId) && $reqId !== '' ? $reqId : $modelKey;

                if (isset($votedRequestIds[$voteLookupKey])) {
                    $alreadyVotedByActorCount++;
                    $stageBuckets[$stageKeyStr]['already_voted_count']++;

                    continue;
                }

                if (class_exists(ApprovalChain::class) && $chain instanceof ApprovalChain && class_exists(ApprovalEngine::class)) {
                    $mcResult = ApprovalEngine::resolveInstance()->evaluateMakerChecker(
                        $chain,
                        $model,
                        $request,
                        $reqData instanceof ApprovalRequestData ? $reqData : null,
                    );

                    if (! $mcResult->allowed) {
                        $blockedByMakerCheckerCount++;
                        $stageBuckets[$stageKeyStr]['maker_blocked_count']++;

                        if ($mcResult->canBreakGlass) {
                            $breakGlassEligibleCount++;
                        }

                        continue;
                    }
                } elseif ($makerChecker !== null && method_exists($makerChecker, 'evaluate')) {
                    $mcResult = $makerChecker->evaluate($request, $model);
                    $allowed = (bool) (self::readProp($mcResult, 'allowed') ?? true);

                    if (! $allowed) {
                        $blockedByMakerCheckerCount++;
                        $stageBuckets[$stageKeyStr]['maker_blocked_count']++;

                        if ((bool) (self::readProp($mcResult, 'canBreakGlass', 'can_break_glass') ?? false)) {
                            $breakGlassEligibleCount++;
                        }

                        continue;
                    }
                }

                // Actionable item for the acting user.
                $pendingMyApproval++;
                $stageBuckets[$stageKeyStr]['actionable_count']++;

                if ($isDelegated) {
                    $delegatedActionableCount++;
                }

                $dueAt = $this->parseTimestamp(self::readProp($reqData, 'stageDueAt', 'stage_due_at'));
                $isOverdue = false;

                if ($dueAt !== null) {
                    $dueTs = $dueAt->getTimestamp();

                    if ($dueTs <= $nowTs) {
                        $isOverdue = true;
                        $overdueHours = max(0.0, ($nowTs - $dueTs) / 3600.0);
                        $overdueSlaCount++;
                        $stageBuckets[$stageKeyStr]['overdue_count']++;
                        $maxOverdueHours = $maxOverdueHours === null ? $overdueHours : max($maxOverdueHours, $overdueHours);
                    } elseif ($dueTs <= $dueSoonCutoffTs) {
                        $dueSoonSlaCount++;
                        $stageBuckets[$stageKeyStr]['due_soon_count']++;
                    }
                }

                $startedAt = $this->parseTimestamp(self::readProp($reqData, 'stageStartedAt', 'stage_started_at'))
                    ?? $this->parseTimestamp(self::readProp($reqData, 'submittedAt', 'submitted_at'));

                if ($startedAt !== null) {
                    $pendingHours = max(0.0, ($nowTs - $startedAt->getTimestamp()) / 3600.0);
                    $oldestPendingHours = $oldestPendingHours === null ? $pendingHours : max($oldestPendingHours, $pendingHours);
                }

                $quorumRequired = max(1, (int) (self::readProp($reqData, 'quorumRequired', 'quorum_required') ?? (method_exists($stageObj, 'getMinApprovals') ? $stageObj->getMinApprovals() : 1)));
                $quorumCurrent = max(0, (int) (self::readProp($reqData, 'quorumCurrent', 'quorum_current') ?? 0));

                if ($quorumRequired > 1 && $quorumCurrent > 0) {
                    $quorumInProgressCount++;
                    $stageBuckets[$stageKeyStr]['quorum_in_progress_count']++;
                }

                if ($context->amountColumnKey !== null) {
                    $rawAmount = $this->extractSafeAmount($model, $context);

                    if ($rawAmount !== null) {
                        $majorAmount = $rawAmount / $context->amountDivisor;
                        $currency = $this->extractSafeCurrency($model, $context);
                        $threshold = $thresholdsByCurrency[$currency] ?? $defaultThreshold;
                        $isHighValue = $threshold !== null && $majorAmount >= $threshold;

                        $this->accumulateCurrencyMetric($currencyBuckets, $currency, $majorAmount, $isOverdue, $isHighValue);
                        $this->accumulateCurrencyMetric($stageBuckets[$stageKeyStr]['currencies'], $currency, $majorAmount, $isOverdue, $isHighValue);

                        if ($promptThreshold !== null && $promptThreshold->matches($majorAmount, $currency)) {
                            $promptActionableCount++;

                            if ($isOverdue) {
                                $promptOverdueCount++;
                            }

                            $promptSum += $majorAmount;
                        }
                    }
                }
            }

            return ! $hitLimitInChunk;
        };

        $dbStoreFqcn = AiApprovalBridge::className('database_approval_store');

        if ($dbStoreFqcn !== '' && is_a($store, $dbStoreFqcn)) {
            $storeConnName = $this->resolveDatabaseConnection($store, $chain);
            $requestsTable = $this->resolveDatabaseRequestsTable($store);
            $tenantScope = self::normalizeTenantScope($rawTenantScope);
            $subjectType = $queryModel->getMorphClass();
            $chainKey = $context->chainKey;
            $approvalConn = $this->resolveStoreConnection($storeConnName, $queryConnection, $queryModel, $config);

            if ($approvalConn === $queryConnection) {
                $this->applySameConnectionDatabasePendingConstraint(
                    query: $query,
                    queryConnection: $queryConnection,
                    model: $queryModel,
                    requestsTable: $requestsTable,
                    tenantScope: $tenantScope,
                    chainKey: $chainKey,
                    subjectType: $subjectType,
                );
                $this->scanQueryChunks($query, $maxScanRows + 1, $chunkCallback);
            } else {
                $this->streamCrossConnectionDatabaseStore(
                    query: $query,
                    approvalConn: $approvalConn,
                    config: $config,
                    table: $table,
                    model: $queryModel,
                    qualifiedPk: $qualifiedPk,
                    requestsTable: $requestsTable,
                    tenantScope: $tenantScope,
                    chainKey: $chainKey,
                    subjectType: $subjectType,
                    maxScanRows: $maxScanRows,
                    scannedRawRows: $scannedRawRows,
                    isTruncated: $isTruncated,
                    chunkCallback: $chunkCallback,
                );
            }
        } else {
            $this->applyNonDatabasePendingConstraint($query, $context, $rawTenantScope);
            $this->scanQueryChunks($query, $maxScanRows + 1, $chunkCallback);
        }

        $formattedCurrencyTotals = $this->finalizeCurrencyBuckets($currencyBuckets, $thresholdsByCurrency, $defaultThreshold);
        $formattedStages = [];

        foreach ($stageBuckets as $stageBucket) {
            $formattedStages[] = [
                'stage_key' => $stageBucket['stage_key'],
                'stage_label' => $stageBucket['stage_label'],
                'actionable_count' => $stageBucket['actionable_count'],
                'overdue_count' => $stageBucket['overdue_count'],
                'due_soon_count' => $stageBucket['due_soon_count'],
                'quorum_in_progress_count' => $stageBucket['quorum_in_progress_count'],
                'maker_blocked_count' => $stageBucket['maker_blocked_count'],
                'already_voted_count' => $stageBucket['already_voted_count'],
                'amount_by_currency' => $this->finalizeCurrencyBuckets($stageBucket['currencies'], $thresholdsByCurrency, $defaultThreshold),
            ];
        }

        $promptBucket = ($promptThreshold !== null && $context->amountColumnKey !== null)
            ? [
                'operator' => $promptThreshold->operator,
                'min_or_max_amount' => $promptThreshold->amountMajor,
                'currency' => $promptThreshold->currencyHint,
                'actionable_count' => $promptActionableCount,
                'overdue_count' => $promptOverdueCount,
                'sum' => round($promptSum, 4),
            ]
            : null;

        return new AiApprovalTriageSnapshot(
            pendingMyApproval: $pendingMyApproval,
            overdueSlaCount: $overdueSlaCount,
            dueSoonSlaCount: $dueSoonSlaCount,
            dueSoonWindowHours: $dueSoonHours,
            maxOverdueHours: $maxOverdueHours !== null ? round($maxOverdueHours, 2) : null,
            oldestPendingHours: $oldestPendingHours !== null ? round($oldestPendingHours, 2) : null,
            blockedByMakerCheckerCount: $blockedByMakerCheckerCount,
            breakGlassEligibleCount: $breakGlassEligibleCount,
            alreadyVotedByActorCount: $alreadyVotedByActorCount,
            delegatedActionableCount: $delegatedActionableCount,
            quorumInProgressCount: $quorumInProgressCount,
            otherStagePendingCount: $otherStagePendingCount,
            totalPendingVisible: $totalPendingVisible,
            evaluatedPendingRows: $evaluatedPendingRows,
            isTruncated: $isTruncated,
            amountTotalsByCurrency: $formattedCurrencyTotals,
            stageBreakdown: $formattedStages,
            promptThresholdBucket: $promptBucket,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  Collection<int, Model>  $chunk
     * @return Collection<int, Model>
     */
    private function filterAuthorizedModels(AbstractTable $table, Collection $chunk, Request $request): Collection
    {
        try {
            $table->authorizeMany($chunk, $request);

            return $chunk;
        } catch (AuthorizationException) {
            $authorized = [];

            foreach ($chunk as $model) {
                try {
                    $table->authorizeMany(new Collection([$model]), $request);
                    $authorized[] = $model;
                } catch (AuthorizationException) {
                    // Discard unauthorized models completely.
                }
            }

            return new Collection($authorized);
        }
    }

    /**
     * @param  Builder<Model>  $query
     * @param  Closure(Collection<int, Model>): bool  $chunkCallback
     */
    private function scanQueryChunks(Builder $query, int $targetLimit, Closure $chunkCallback): void
    {
        $model = $query->getModel();
        $pkName = $model->getKeyName();
        $qualifiedPk = $model->getQualifiedKeyName();
        $orderedQuery = clone $query;

        $existingLimit = $orderedQuery->getQuery()->limit;

        if ($existingLimit === null || $existingLimit > $targetLimit) {
            $orderedQuery->limit($targetLimit);
        }

        $orders = is_array($orderedQuery->getQuery()->orders) ? $orderedQuery->getQuery()->orders : [];
        $unions = is_array($orderedQuery->getQuery()->unions) ? $orderedQuery->getQuery()->unions : [];
        [$ordersOnlyByPk, $pkDirection] = $this->inspectPrimaryKeyOrdering($orders, $pkName, $qualifiedPk);

        if ($ordersOnlyByPk && $unions === []) {
            if ($orders !== []) {
                $orderedQuery->reorder();
            }

            if ($pkDirection === 'desc') {
                $orderedQuery->chunkByIdDesc(self::CHUNK_SIZE, $chunkCallback, $qualifiedPk, $pkName);
            } else {
                $orderedQuery->chunkById(self::CHUNK_SIZE, $chunkCallback, $qualifiedPk, $pkName);
            }

            return;
        }

        if (! $this->hasPrimaryKeyOrder($orders, $pkName, $qualifiedPk)) {
            $orderedQuery->orderBy($qualifiedPk);
        }

        $orderedQuery->chunk(self::CHUNK_SIZE, $chunkCallback);
    }

    /**
     * @param  array<string, object>  $requestsByModelKey
     * @param  Collection<int, Model>  $authorizedModels
     * @return array<string, true>
     */
    private function batchCheckActorVotes(
        object $store,
        object $chain,
        array $requestsByModelKey,
        Collection $authorizedModels,
        mixed $actor,
        string $actorType,
        string $actorId,
        TableConfig $config,
        Model $model,
        string $tableClass,
        ?ConnectionInterface $queryConnection = null,
    ): array {
        $voted = [];

        if ($requestsByModelKey === []) {
            return $voted;
        }

        $actorTypes = ($actor instanceof Model && $actor->getMorphClass() !== $actor::class)
            ? [$actor->getMorphClass(), $actor::class]
            : [$actorType];

        $dbStoreFqcn = AiApprovalBridge::className('database_approval_store');

        if ($dbStoreFqcn !== '' && is_a($store, $dbStoreFqcn)) {
            $requestMeta = [];
            $requestIds = [];

            foreach ($requestsByModelKey as $reqData) {
                $reqId = self::readProp($reqData, 'id');
                $stageKey = self::readProp($reqData, 'currentStageKey', 'current_stage_key');

                if (! is_string($reqId) || $reqId === '' || ! is_string($stageKey) || $stageKey === '') {
                    continue;
                }

                $subAttempt = (int) (self::readProp($reqData, 'submissionAttempt', 'submission_attempt') ?? 1);
                $stageAttempt = (int) (self::readProp($reqData, 'stageAttempt', 'stage_attempt') ?? 1);
                $requestIds[] = $reqId;
                $requestMeta[$reqId] = [$subAttempt, $stageKey, $stageAttempt];
            }

            if ($requestIds === []) {
                return $voted;
            }

            $stepsTable = $this->resolveDatabaseStepsTable($store);
            $storeConnName = $this->resolveDatabaseConnection($store, $chain);
            $conn = $this->resolveStoreConnection($storeConnName, $queryConnection, $model, $config);
            $uniqueRequestIds = array_values(array_unique($requestIds));

            $fetchRows = static fn (): Collection => $conn->table($stepsTable)
                ->select(['approval_request_id', 'submission_attempt', 'stage_key', 'stage_attempt'])
                ->whereIn('approval_request_id', $uniqueRequestIds)
                ->where('decision', '=', 'approve')
                ->whereIn('actor_type', $actorTypes)
                ->where('actor_id', '=', $actorId)
                ->get();

            $rows = ($queryConnection !== null && $conn === $queryConnection)
                ? $fetchRows()
                : $config->resolveGuardrails()->runWithTimeout($conn, $fetchRows, $tableClass);

            foreach ($rows as $row) {
                $rId = (string) $row->approval_request_id;
                $expected = $requestMeta[$rId] ?? null;

                if ($expected !== null
                    && (int) $row->submission_attempt === $expected[0]
                    && (string) $row->stage_key === $expected[1]
                    && (int) $row->stage_attempt === $expected[2]
                ) {
                    $voted[$rId] = true;
                }
            }

            return $voted;
        }

        // JsonColumnApprovalStore or custom store with in-memory steps on model / request DTO.
        $jsonStoreFqcn = AiApprovalBridge::className('json_column_approval_store');
        $jsonCol = ($jsonStoreFqcn !== '' && is_a($store, $jsonStoreFqcn))
            ? $this->resolveJsonColumnName($store, $chain)
            : null;

        $modelsByKey = [];

        foreach ($authorizedModels as $model) {
            $modelsByKey[(string) $model->getKey()] = $model;
        }

        foreach ($requestsByModelKey as $modelKey => $reqData) {
            $stageKey = self::readProp($reqData, 'currentStageKey', 'current_stage_key');

            if (! is_string($stageKey) || $stageKey === '') {
                continue;
            }

            $subAttempt = (int) (self::readProp($reqData, 'submissionAttempt', 'submission_attempt') ?? 1);
            $stageAttempt = (int) (self::readProp($reqData, 'stageAttempt', 'stage_attempt') ?? 1);
            $reqId = self::readProp($reqData, 'id');
            $lookupKey = is_string($reqId) && $reqId !== '' ? $reqId : (string) $modelKey;

            $steps = self::readProp($reqData, 'steps');

            if (! is_array($steps) && $jsonCol !== null && isset($modelsByKey[(string) $modelKey])) {
                $rawState = $modelsByKey[(string) $modelKey]->getAttribute($jsonCol);

                if (is_string($rawState) && $rawState !== '') {
                    $decodedState = json_decode($rawState, true);
                    $rawState = is_array($decodedState) ? $decodedState : [];
                }

                $steps = is_array($rawState) && is_array($rawState['steps'] ?? null) ? $rawState['steps'] : [];
            }

            if (is_array($steps)) {
                foreach ($steps as $step) {
                    $stepDecision = is_object($step)
                        ? self::readProp($step, 'decision')
                        : ($step['decision'] ?? null);
                    $stepSub = is_object($step)
                        ? self::readProp($step, 'submissionAttempt', 'submission_attempt')
                        : ($step['submission_attempt'] ?? 1);
                    $stepStage = is_object($step)
                        ? self::readProp($step, 'stageKey', 'stage_key')
                        : ($step['stage_key'] ?? null);
                    $stepAttempt = is_object($step)
                        ? self::readProp($step, 'stageAttempt', 'stage_attempt')
                        : ($step['stage_attempt'] ?? 1);
                    $stepActorId = is_object($step)
                        ? self::readProp($step, 'actorId', 'actor_id')
                        : ($step['actor_id'] ?? null);
                    $stepActorType = is_object($step)
                        ? self::readProp($step, 'actorType', 'actor_type')
                        : ($step['actor_type'] ?? null);

                    if ($stepDecision instanceof UnitEnum) {
                        $stepDecision = ScalarNormalizer::enumValue($stepDecision);
                    }

                    if ($stepDecision === 'approve'
                        && (int) $stepSub === $subAttempt
                        && (string) $stepStage === $stageKey
                        && (int) $stepAttempt === $stageAttempt
                        && is_scalar($stepActorId)
                        && (string) $stepActorId === $actorId
                        && ($stepActorType === null || $stepActorType === '' || in_array((string) $stepActorType, $actorTypes, true))
                    ) {
                        $voted[$lookupKey] = true;

                        break;
                    }
                }

                continue;
            }

            if (method_exists($store, 'hasActorApprovedStage')
                && $store->hasActorApprovedStage($reqData, $subAttempt, $stageKey, $stageAttempt, $actorType, $actorId)
            ) {
                $voted[$lookupKey] = true;
            }
        }

        return $voted;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function evaluateStageAuth(
        object $stage,
        Request $request,
        Model $model,
        ?object $delegation,
        TableConfig $config,
        AbstractTable $table,
    ): bool {
        if (method_exists($stage, 'isUserAuthorized')) {
            return (bool) $stage->isUserAuthorized(
                $request,
                $model,
                $delegation instanceof DelegationResolution ? $delegation : null,
            );
        }

        if (method_exists($stage, 'isAuthorized')) {
            return (bool) $stage->isAuthorized($request, $model, $delegation);
        }

        $cb = $this->resolveStageAuthorizeCallback($stage);

        if ($cb instanceof Closure) {
            return (bool) $cb($request, $model, $delegation);
        }

        $ability = null;

        if (method_exists($stage, 'getAuthorizeAbility') && is_string($stage->getAuthorizeAbility())) {
            $ability = $stage->getAuthorizeAbility();
        } elseif (method_exists($stage, 'getAbility') && is_string($stage->getAbility())) {
            $ability = $stage->getAbility();
        }

        if ($ability !== null && $ability !== '') {
            return $config->usesPolicy()
                ? PolicyResolver::allows($request, $config, $table, $ability, $model)
                : Gate::forUser($request->user())->allows($ability, $model);
        }

        $roles = method_exists($stage, 'getRoles') ? $stage->getRoles() : [];

        if (is_array($roles) && $roles !== []) {
            return $this->actorHasAnyRole($request->user(), array_values(array_map('strval', $roles)));
        }

        return false;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function evaluateDelegatedStageAuth(
        object $stage,
        Request $request,
        Model $model,
        object $delegation,
        TableConfig $config,
        AbstractTable $table,
    ): bool {
        if (method_exists($stage, 'allowsDelegation') && ! $stage->allowsDelegation()) {
            return false;
        }

        if (method_exists($stage, 'isUserAuthorized')) {
            $delegationObj = $delegation instanceof DelegationResolution ? $delegation : null;

            if (method_exists($stage, 'authorizeAcceptsDelegationParameter') && $stage->authorizeAcceptsDelegationParameter()) {
                return (bool) $stage->isUserAuthorized($request, $model, $delegationObj);
            }

            if ($delegationObj !== null) {
                $delegatorRequest = $this->cloneRequestWithDelegatorUser($request, $delegationObj);

                return (bool) $stage->isUserAuthorized($delegatorRequest, $model, $delegationObj);
            }
        }

        // If the stage explicitly accepts a 3-argument authorization closure ($request, $model, $delegation), honor its decision.
        if (method_exists($stage, 'hasExplicitThreeArgAuthorize') && $stage->hasExplicitThreeArgAuthorize()) {
            return $this->evaluateStageAuth($stage, $request, $model, $delegation, $config, $table);
        }

        $cb = $this->resolveStageAuthorizeCallback($stage);

        if ($cb instanceof Closure && (new ReflectionFunction($cb))->getNumberOfParameters() >= 3) {
            return (bool) $cb($request, $model, $delegation);
        }

        // Otherwise a non-null DelegationResolution from ApprovalChain::delegateResolver authorizes the acting delegate.
        $delegatedFromId = self::readProp($delegation, 'delegatedFromId', 'delegated_from_id');

        if ($delegatedFromId !== null && $delegatedFromId !== '') {
            return true;
        }

        return $this->evaluateStageAuth($stage, $request, $model, $delegation, $config, $table);
    }

    private function cloneRequestWithDelegatorUser(Request $request, DelegationResolution $delegation): Request
    {
        $delegatorUser = $delegation->delegatedFromUser;

        if ($delegatorUser === null) {
            $user = $request->user();
            $fromType = $delegation->delegatedFromType
                ?? ($user instanceof Model ? $user::class : null);

            if ($fromType !== null && class_exists($fromType) && is_subclass_of($fromType, Model::class)) {
                $delegatorUser = $fromType::find($delegation->delegatedFromId);
            }

            if ($delegatorUser === null) {
                $delegatorUser = new GenericUser([
                    'id' => $delegation->delegatedFromId,
                    'name' => $delegation->delegatedFromLabel,
                ]);
            }
        }

        $cloned = clone $request;
        $cloned->setUserResolver(static fn (): mixed => $delegatorUser);

        return $cloned;
    }

    private function resolveStageAuthorizeCallback(object $stage): ?Closure
    {
        if (method_exists($stage, 'getAuthorizeCallback')) {
            $cb = $stage->getAuthorizeCallback();

            if ($cb instanceof Closure) {
                return $cb;
            }
        }

        if (method_exists($stage, 'getAuthorize')) {
            $cb = $stage->getAuthorize();

            if ($cb instanceof Closure) {
                return $cb;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $roles
     */
    private function actorHasAnyRole(mixed $user, array $roles): bool
    {
        if ($user === null || $roles === []) {
            return false;
        }

        $checker = ContainerConfig::get('tabula.approvals.role_checker');

        if ($checker instanceof Closure) {
            foreach ($roles as $role) {
                if ($checker($user, $role)) {
                    return true;
                }
            }

            return false;
        }

        if (is_object($user)) {
            if (method_exists($user, 'hasAnyRole')) {
                return (bool) $user->hasAnyRole($roles);
            }

            if (method_exists($user, 'hasRole')) {
                foreach ($roles as $role) {
                    if ($user->hasRole($role)) {
                        return true;
                    }
                }

                return false;
            }
        }

        $rawRoles = data_get($user, 'roles');

        if (is_array($rawRoles)) {
            foreach ($roles as $role) {
                if (in_array($role, $rawRoles, true)) {
                    return true;
                }
            }
        }

        $singleRole = data_get($user, 'role');

        return is_string($singleRole) && in_array($singleRole, $roles, true);
    }

    private function extractSafeAmount(Model $model, ResolvedApprovalTriageContext $context): ?float
    {
        if ($context->amountJsonPath !== null) {
            $raw = data_get($model, str_replace('->', '.', $context->amountJsonPath));
        } else {
            $attr = $context->amountAttribute ?? $context->amountColumnKey;

            if ($attr === null) {
                return null;
            }

            $raw = str_contains($attr, '.') ? data_get($model, $attr) : $model->getAttribute($attr);
        }

        if (! is_numeric($raw)) {
            return null;
        }

        $float = (float) $raw;

        return is_finite($float) ? $float : null;
    }

    private function extractSafeCurrency(Model $model, ResolvedApprovalTriageContext $context): string
    {
        if ($context->currencyAttribute !== null) {
            $raw = str_contains($context->currencyAttribute, '.')
                ? data_get($model, $context->currencyAttribute)
                : $model->getAttribute($context->currencyAttribute);

            if ($raw instanceof UnitEnum) {
                $raw = ScalarNormalizer::toString($raw);
            }

            if (is_string($raw)) {
                $clean = strtoupper(substr((string) preg_replace('/[^A-Za-z]/', '', trim($raw)), 0, 6));

                if ($clean !== '') {
                    return $clean;
                }
            }
        }

        return $context->defaultCurrency;
    }

    /**
     * @param  array<string, array{count: int, sum: float, overdue_count: int, overdue_sum: float, max: float, high_value_count: int}>  $buckets
     */
    private function accumulateCurrencyMetric(
        array &$buckets,
        string $currency,
        float $majorAmount,
        bool $isOverdue,
        bool $isHighValue,
    ): void {
        if (! isset($buckets[$currency])) {
            $buckets[$currency] = [
                'count' => 0,
                'sum' => 0.0,
                'overdue_count' => 0,
                'overdue_sum' => 0.0,
                'max' => $majorAmount,
                'high_value_count' => 0,
            ];
        }

        $buckets[$currency]['count']++;
        $buckets[$currency]['sum'] += $majorAmount;
        $buckets[$currency]['max'] = max($buckets[$currency]['max'], $majorAmount);

        if ($isOverdue) {
            $buckets[$currency]['overdue_count']++;
            $buckets[$currency]['overdue_sum'] += $majorAmount;
        }

        if ($isHighValue) {
            $buckets[$currency]['high_value_count']++;
        }
    }

    /**
     * @param  array<string, array{count: int, sum: float, overdue_count: int, overdue_sum: float, max: float, high_value_count: int}>  $buckets
     * @param  array<string, float>  $thresholdsByCurrency
     * @return list<array{
     *     currency: string,
     *     count: int,
     *     sum: float,
     *     overdue_count: int,
     *     overdue_sum: float,
     *     max: float,
     *     avg: float,
     *     high_value_count: int,
     *     high_value_threshold: float|null,
     * }>
     */
    private function finalizeCurrencyBuckets(array $buckets, array $thresholdsByCurrency, ?float $defaultThreshold): array
    {
        if ($buckets === []) {
            return [];
        }

        $rows = [];

        foreach ($buckets as $currency => $stats) {
            $count = $stats['count'];
            $sum = round($stats['sum'], 4);
            $avg = $count > 0 ? round($stats['sum'] / $count, 4) : 0.0;
            $threshold = $thresholdsByCurrency[$currency] ?? $defaultThreshold;

            $rows[] = [
                'currency' => $currency,
                'count' => $count,
                'sum' => $sum,
                'overdue_count' => $stats['overdue_count'],
                'overdue_sum' => round($stats['overdue_sum'], 4),
                'max' => round($stats['max'], 4),
                'avg' => $avg,
                'high_value_count' => $stats['high_value_count'],
                'high_value_threshold' => $threshold,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $sumCmp = $b['sum'] <=> $a['sum'];

            return $sumCmp !== 0 ? $sumCmp : strcmp($a['currency'], $b['currency']);
        });

        return $rows;
    }

    private function parseTimestamp(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof CarbonImmutable) {
            return $value->utc();
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc();
        }

        if (is_string($value) && trim($value) !== '') {
            try {
                return CarbonImmutable::parse($value)->utc();
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     * @return array{0: bool, 1: 'asc'|'desc'}
     */
    private function inspectPrimaryKeyOrdering(array $orders, string $pkName, string $qualifiedPk): array
    {
        if ($orders === []) {
            return [true, 'asc'];
        }

        $firstDir = null;

        foreach ($orders as $order) {
            if (isset($order['type'])) {
                return [false, 'asc'];
            }

            $col = $order['column'] ?? null;

            if (! is_string($col) || ($col !== $pkName && $col !== $qualifiedPk)) {
                return [false, 'asc'];
            }

            $dir = strtolower((string) ($order['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
            $firstDir ??= $dir;

            if ($dir !== $firstDir) {
                return [false, 'asc'];
            }
        }

        return [true, $firstDir ?? 'asc'];
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     */
    private function hasPrimaryKeyOrder(array $orders, string $pkName, string $qualifiedPk): bool
    {
        foreach ($orders as $order) {
            $col = $order['column'] ?? null;

            if (is_string($col) && ($col === $pkName || $col === $qualifiedPk)) {
                return true;
            }
        }

        return false;
    }

    private function resolveDatabaseRequestsTable(object $store): string
    {
        if (method_exists($store, 'getRequestsTable')) {
            $table = $store->getRequestsTable();

            if (is_string($table) && $table !== '') {
                return $table;
            }
        }

        return ContainerConfig::string('tabula.approvals.drivers.database.requests_table', 'tabula_approval_requests');
    }

    private function resolveDatabaseStepsTable(object $store): string
    {
        if (method_exists($store, 'getStepsTable')) {
            $table = $store->getStepsTable();

            if (is_string($table) && $table !== '') {
                return $table;
            }
        }

        return ContainerConfig::string('tabula.approvals.drivers.database.steps_table', 'tabula_approval_steps');
    }

    private function resolveDatabaseConnection(object $store, ?object $chain = null): ?string
    {
        if (method_exists($store, 'getConnectionName')) {
            $conn = $store->getConnectionName();

            if (is_string($conn) && $conn !== '') {
                return $conn;
            }
        }

        if ($chain !== null && method_exists($chain, 'getStoreOptions')) {
            $opts = $chain->getStoreOptions();

            if (is_array($opts) && is_string($opts['connection'] ?? null) && $opts['connection'] !== '') {
                return $opts['connection'];
            }
        }

        return ContainerConfig::nullableString('tabula.approvals.drivers.database.connection');
    }

    private function resolveJsonColumnName(object $store, object $chain): string
    {
        if (method_exists($store, 'getColumn')) {
            $col = $store->getColumn();

            if (is_string($col) && $col !== '') {
                return $col;
            }
        }

        if (method_exists($chain, 'getStoreOptions')) {
            $opts = $chain->getStoreOptions();

            if (is_array($opts) && is_string($opts['column'] ?? null) && $opts['column'] !== '') {
                return $opts['column'];
            }
        }

        return ContainerConfig::string('tabula.approvals.drivers.json_column.column', 'approval_state');
    }

    private function storeMatchesQueryConnection(
        ?string $storeConnName,
        ?ConnectionInterface $queryConn,
        Model $model,
        TableConfig $config,
    ): bool {
        $queryConnName = ($queryConn !== null && method_exists($queryConn, 'getName'))
            ? $queryConn->getName()
            : null;

        if ($storeConnName !== null) {
            return $queryConnName !== null && $storeConnName === $queryConnName;
        }

        if ($queryConnName === null) {
            return false;
        }

        $defaultConn = DB::getDefaultConnection();

        if ($queryConnName === $defaultConn) {
            return true;
        }

        $readConn = $config->getReadConnection();

        if ($readConn !== null && $queryConnName === $readConn) {
            // TableQueryEngine::applyReadConnectionToBuilder mutates $model->setConnection($readConn),
            // so inspect a fresh model instance to distinguish default-connection models from dedicated-DB models.
            try {
                $freshModel = new ($model::class);
                $modelConn = $freshModel instanceof Model ? $freshModel->getConnectionName() : $model->getConnectionName();
            } catch (Throwable) {
                $modelConn = $model->getConnectionName();
            }

            return $modelConn === null || $modelConn === '' || $modelConn === $defaultConn;
        }

        return false;
    }

    private function resolveStoreConnection(
        ?string $storeConnName,
        ?ConnectionInterface $queryConn,
        Model $model,
        TableConfig $config,
    ): ConnectionInterface {
        if ($this->storeMatchesQueryConnection($storeConnName, $queryConn, $model, $config)) {
            return $queryConn ?? DB::connection();
        }

        return $storeConnName !== null ? DB::connection($storeConnName) : DB::connection();
    }

    private function resolveWhereExistsPkExpression(
        ConnectionInterface $connection,
        Model $model,
        string $driver,
        string $wrappedPk,
    ): string {
        if ($model->getKeyType() !== 'string') {
            return self::castColumnToStringSql($driver, $wrappedPk);
        }

        if ($driver === 'pgsql' && $this->isPostgresNativeUuidColumn($connection, $model->getTable(), $model->getKeyName())) {
            return self::castColumnToStringSql($driver, $wrappedPk);
        }

        return $wrappedPk;
    }

    private function isPostgresNativeUuidColumn(
        ConnectionInterface $connection,
        string $table,
        string $column,
    ): bool {
        if ($table === '' || $column === '' || ! method_exists($connection, 'getSchemaBuilder')) {
            return false;
        }

        try {
            $columns = $connection->getSchemaBuilder()->getColumns($table);

            foreach ($columns as $colMeta) {
                if (! is_array($colMeta) || ($colMeta['name'] ?? null) !== $column) {
                    continue;
                }

                $typeName = strtolower((string) ($colMeta['type_name'] ?? ''));
                $type = strtolower((string) ($colMeta['type'] ?? ''));

                return $typeName === 'uuid' || $type === 'uuid';
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    private static function normalizeTenantScope(?string $rawTenantScope): string
    {
        return ($rawTenantScope !== null && $rawTenantScope !== '') ? $rawTenantScope : '__global__';
    }

    /**
     * @param  array<int, mixed>  $rawIds
     * @return list<int|string>
     */
    private static function convertSubjectIdsForModel(Model $model, array $rawIds): array
    {
        $isIntKey = in_array($model->getKeyType(), ['int', 'integer'], true);
        $seen = [];
        $ids = [];

        foreach ($rawIds as $rawId) {
            if (! is_scalar($rawId) || (string) $rawId === '') {
                continue;
            }

            $strId = (string) $rawId;

            if ($isIntKey) {
                $intId = filter_var($strId, FILTER_VALIDATE_INT);

                if ($intId === false) {
                    continue;
                }

                if (! isset($seen[$intId])) {
                    $seen[$intId] = true;
                    $ids[] = $intId;
                }

                continue;
            }

            $dedupKey = "s:{$strId}";

            if (! isset($seen[$dedupKey])) {
                $seen[$dedupKey] = true;
                $ids[] = $strId;
            }
        }

        return $ids;
    }

    private static function castColumnToStringSql(string $driver, string $wrappedColumn): string
    {
        return match ($driver) {
            'mysql', 'mariadb' => "CAST({$wrappedColumn} AS CHAR)",
            'pgsql', 'sqlite' => "CAST({$wrappedColumn} AS TEXT)",
            'sqlsrv' => "CAST({$wrappedColumn} AS NVARCHAR(64))",
            default => "CAST({$wrappedColumn} AS CHAR)",
        };
    }

    private static function readProp(object $object, string $camelProp, ?string $snakeProp = null): mixed
    {
        $getter = 'get'.ucfirst($camelProp);

        if (method_exists($object, $getter)) {
            return $object->{$getter}();
        }

        if (property_exists($object, $camelProp)) {
            return $object->{$camelProp};
        }

        if ($snakeProp !== null && property_exists($object, $snakeProp)) {
            return $object->{$snakeProp};
        }

        return null;
    }
}
