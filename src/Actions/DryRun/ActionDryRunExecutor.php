<?php

declare(strict_types=1);

namespace Tabula\Actions\DryRun;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\BulkAction;
use Tabula\Actions\CompareRowsAction;
use Tabula\Actions\SelectionConfig;
use Tabula\Columns\Column;
use Tabula\Components\Cells\ActionButtonCell;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Summaries\Count;
use Tabula\Summaries\CustomSummary;
use Tabula\Summaries\Summarizer;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\Support\SchemaColumnCache;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Read-only dry-run evaluation and TOCTOU verification engine for opt-in BulkActions.
 *
 * @internal
 */
final class ActionDryRunExecutor
{
    use InteractsWithTableRequests {
        decodeRowKey as public;
    }

    private const int ID_CHUNK_SIZE = 500;

    /** @var array<class-string<AbstractTable<mixed>>, bool> */
    private static array $overriddenAuthorizeManyCache = [];

    public function __construct(
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly TableRequestValidator $validator,
        private readonly TableQueryEngine $engine,
        private readonly DryRunTokenCodec $tokenCodec,
        private readonly ActorResolver $actorResolver,
        private readonly PreferenceManager $preferenceManager,
    ) {}

    public function preview(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $scope = $request->input('scope');

        if ($scope !== null && $scope !== 'bulk') {
            throw ValidationException::withMessages([
                'scope' => ['Dry-run preview is only supported for bulk actions.'],
            ]);
        }

        $actionKey = $request->input('action');

        if (! is_string($actionKey) || $actionKey === '') {
            throw ValidationException::withMessages([
                'action' => ['Please choose a valid action.'],
            ]);
        }

        $action = ActionExecutor::resolveAction($table, $actionKey, 'bulk', $request);

        if ($action === null) {
            return $this->notFoundResponse();
        }

        if (! $action instanceof BulkAction || ! $action->hasDryRun()) {
            $message = trans('tabula::tabula.dry_run.errors.dry_run_not_enabled');

            return response()->json([
                'message' => $message,
                'code' => 'dry_run_not_enabled',
                'errors' => [
                    'action' => [$message],
                ],
            ], 422);
        }

        if (! PolicyResolver::authorizeAction($action, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'preview this action');
        }

        $rawInput = $this->extractInputArray($request);
        $validatedInput = $action->validateInput($rawInput, $request, $this->precognitionValidateOnly($request));

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        $dryRunConfig = $action->getDryRunConfig();

        if ($dryRunConfig === null) {
            $message = trans('tabula::tabula.dry_run.errors.dry_run_not_enabled');

            return response()->json([
                'message' => $message,
                'code' => 'dry_run_not_enabled',
                'errors' => [
                    'action' => [$message],
                ],
            ], 422);
        }

        $selectAllMatching = (bool) $request->boolean('select_all_matching', false);
        $selectionConfig = $config->getSelectionConfig();

        $explicitIds = [];
        $excludedIds = [];
        $cohort = null;
        $state = null;

        if (! $selectAllMatching) {
            $explicitIds = $this->parseAndDecodeExplicitIds($table, $config, $request);

            if ($explicitIds instanceof JsonResponse) {
                return $explicitIds;
            }
        } else {
            $allowAllMatching = $config->allowsSelectAllMatching()
                && ($selectionConfig === null || $selectionConfig->getAllowSelectAllMatching() !== false);

            if (! $allowAllMatching) {
                throw ValidationException::withMessages([
                    'select_all_matching' => ['Select-all-matching is disabled for this table.'],
                ]);
            }

            $queryInput = $request->input('query', []);

            if (! is_array($queryInput)) {
                $queryInput = [];
            }

            $state = $this->validator->validateQueryStateArray($table, $config, $queryInput, $request);

            $decodedExcluded = $this->parseAndDecodeExcludedIds($table, $config, $request);

            if ($decodedExcluded instanceof JsonResponse) {
                return $decodedExcluded;
            }

            $excludedIds = $decodedExcluded;
            $rawCohort = $request->input('cohort');

            if ($rawCohort !== null && ! is_array($rawCohort)) {
                throw ValidationException::withMessages([
                    'cohort' => ['The cohort must be an object.'],
                ]);
            }

            $cohort = is_array($rawCohort) ? $rawCohort : null;
            ActionExecutor::validateCohortKeys($selectionConfig, $action, $cohort);
        }

        $evaluation = $this->evaluateSelection(
            table: $table,
            config: $config,
            action: $action,
            dryRunConfig: $dryRunConfig,
            request: $request,
            validatedInput: $validatedInput,
            selectAllMatching: $selectAllMatching,
            explicitIds: $explicitIds,
            excludedIds: $excludedIds,
            cohort: $cohort,
            state: $state,
            includeSamples: true,
        );

        if ($evaluation instanceof JsonResponse) {
            return $evaluation;
        }

        /** @var DryRunResult $result */
        $result = $evaluation['result'];

        $inputHash = $this->computeInputHash($validatedInput);
        $selectionHash = $this->computeSelectionHash(
            actionKey: $action->getKey(),
            selectAllMatching: $selectAllMatching,
            explicitIds: $explicitIds,
            excludedIds: $excludedIds,
            cohort: $cohort,
            state: $state,
        );

        $ttl = $dryRunConfig->getTokenTtlSeconds();
        $scopeMeta = $this->resolveTokenScope($table, $request);
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $now->addSeconds($ttl)->toIso8601String();

        $impactToken = $this->tokenCodec->encode(
            actorId: $scopeMeta['actor_id'],
            tenantScope: $scopeMeta['tenant_scope'],
            tableName: $scopeMeta['table_name'],
            routeScope: $scopeMeta['route_scope'],
            actionKey: $action->getKey(),
            eligibleCount: $result->eligibleCount,
            selectionHash: $selectionHash,
            inputHash: $inputHash,
            stateHash: $result->stateHash,
            canExecute: $result->canExecute,
            isSampled: $result->isSampled,
            evaluationMode: $result->evaluationMode,
            ttlSeconds: $ttl,
        );

        $finalResult = $result->with(
            impactToken: $impactToken,
            expiresAt: $expiresAt,
        );

        return response()->json($finalResult->toArray());
    }

    /**
     * @param  array{actor_id: string, tenant_scope: string, table_name: string, route_scope: string}  $scopeMeta
     * @return array{
     *     v: int,
     *     iat: int,
     *     exp: int,
     *     eligible_count: int,
     *     selection_hash: string,
     *     input_hash: string,
     *     state_hash: string,
     *     can_execute: bool,
     *     is_sampled: bool,
     *     evaluation_mode: string,
     * }
     */
    public function decodeImpactToken(string $token, array $scopeMeta, string $actionKey): array
    {
        return $this->tokenCodec->decode(
            token: $token,
            actorId: $scopeMeta['actor_id'],
            tenantScope: $scopeMeta['tenant_scope'],
            tableName: $scopeMeta['table_name'],
            routeScope: $scopeMeta['route_scope'],
            actionKey: $actionKey,
        );
    }

    /**
     * Collect all eligible IDs across an uncapped chunked scan (used when committing a sampled select_all_matching preview).
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $validatedInput
     * @param  list<int|string>  $excludedIds
     * @param  array<string, mixed>|null  $cohort
     * @return list<int|string>
     */
    public function collectAllEligibleIds(
        AbstractTable $table,
        TableConfig $config,
        BulkAction $action,
        DryRunConfig $dryRunConfig,
        Request $request,
        array $validatedInput,
        array $excludedIds,
        ?array $cohort,
        TableQueryState $state,
        bool $useReadConnection = true,
    ): array {
        $selectionConfig = $config->getSelectionConfig();
        $queryContext = ActionExecutor::buildQueryContext($table, $config, $state, $request);
        $query = ActionExecutor::buildTargetQuery(
            table: $table,
            config: $config,
            queryContext: $queryContext,
            engine: $this->engine,
            action: $action,
            selectAllMatching: true,
            rawIds: [],
            excludedIds: $excludedIds,
            cohort: $cohort,
            forceWriteConnection: ! $useReadConnection,
        );

        $rowKey = $config->getRowKey();
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);
        $eligibleIds = [];
        $skippedBuckets = [];
        $skippedCount = 0;
        $unauthorizedCount = 0;
        $eligibleModels = [];
        $sampleModels = [];
        $expectedSelectionCohort = null;
        $expectedActionCohort = null;

        (clone $query)->reorder()->chunkById(max(1, $action->getChunkSize()), function (EloquentCollection $chunk) use (
            $table,
            $config,
            $queryContext,
            $selectionConfig,
            $action,
            $dryRunConfig,
            $validatedInput,
            $request,
            $cohort,
            $rowKey,
            &$skippedBuckets,
            &$skippedCount,
            &$unauthorizedCount,
            &$eligibleIds,
            &$eligibleModels,
            &$sampleModels,
            &$expectedSelectionCohort,
            &$expectedActionCohort,
        ): void {
            $table->afterPaginate($chunk, $queryContext);
            $table->authorizeMany($chunk, $request);

            $this->classifyChunk(
                chunk: $chunk,
                table: $table,
                config: $config,
                selectionConfig: $selectionConfig,
                action: $action,
                dryRunConfig: $dryRunConfig,
                validatedInput: $validatedInput,
                request: $request,
                selectAllMatching: true,
                targetCohort: $cohort,
                rowKey: $rowKey,
                skippedBuckets: $skippedBuckets,
                skippedCount: $skippedCount,
                unauthorizedCount: $unauthorizedCount,
                eligibleIds: $eligibleIds,
                eligibleModels: $eligibleModels,
                sampleModels: $sampleModels,
                sampleLimit: 0,
                expectedSelectionCohort: $expectedSelectionCohort,
                expectedActionCohort: $expectedActionCohort,
                collectModels: false,
            );
        }, $qualifiedKey, $rowKey);

        return $eligibleIds;
    }

    /**
     * Recompute eligible_count, state_hash, and eligible_ids using the identical read-only evaluation pipeline.
     *
     * @param  array<string, mixed>  $validatedInput
     * @param  list<int|string>  $explicitIds
     * @param  list<int|string>  $excludedIds
     * @param  array<string, mixed>|null  $cohort
     * @return array{
     *     eligible_count: int,
     *     state_hash: string,
     *     is_sampled: bool,
     *     eligible_ids: list<int|string>|null,
     *     models: EloquentCollection<int, Model>|null,
     * }|JsonResponse
     */
    public function computeCommitVerification(
        AbstractTable $table,
        TableConfig $config,
        BulkAction $action,
        DryRunConfig $dryRunConfig,
        Request $request,
        array $validatedInput,
        bool $selectAllMatching,
        array $explicitIds,
        array $excludedIds,
        ?array $cohort,
        ?TableQueryState $state,
        bool $useReadConnection = true,
    ): array|JsonResponse {
        $evaluation = $this->evaluateSelection(
            table: $table,
            config: $config,
            action: $action,
            dryRunConfig: $dryRunConfig,
            request: $request,
            validatedInput: $validatedInput,
            selectAllMatching: $selectAllMatching,
            explicitIds: $explicitIds,
            excludedIds: $excludedIds,
            cohort: $cohort,
            state: $state,
            includeSamples: false,
            useReadConnection: $useReadConnection,
        );

        if ($evaluation instanceof JsonResponse) {
            return $evaluation;
        }

        /** @var DryRunResult $result */
        $result = $evaluation['result'];

        return [
            'eligible_count' => $result->eligibleCount,
            'state_hash' => $result->stateHash,
            'is_sampled' => $result->isSampled,
            'eligible_ids' => $evaluation['eligible_ids'],
            'models' => $evaluation['models'],
        ];
    }

    /**
     * Classify a hydrated collection of models using strict dry-run authorization and eligibility ordering.
     *
     * @param  EloquentCollection<int, Model>  $chunk
     * @param  array<string, mixed>  $validatedInput
     * @param  array<string, mixed>|null  $targetCohort
     * @param  array<string, array{code: string, label: string, count: int}>  $skippedBuckets
     * @param  list<int|string>  $eligibleIds
     * @param  list<Model>  $eligibleModels
     * @param  list<Model>  $sampleModels
     * @param  array<string, bool|float|int|string|null>|null  $expectedSelectionCohort
     * @param  array<string, bool|float|int|string|null>|null  $expectedActionCohort
     */
    public function classifyChunk(
        EloquentCollection $chunk,
        AbstractTable $table,
        TableConfig $config,
        ?SelectionConfig $selectionConfig,
        Action $action,
        ?DryRunConfig $dryRunConfig,
        array $validatedInput,
        Request $request,
        bool $selectAllMatching,
        ?array $targetCohort,
        string $rowKey,
        array &$skippedBuckets,
        int &$skippedCount,
        int &$unauthorizedCount,
        array &$eligibleIds,
        array &$eligibleModels,
        array &$sampleModels,
        int $sampleLimit,
        ?array &$expectedSelectionCohort,
        ?array &$expectedActionCohort,
        bool $collectModels = false,
        ?\HashContext $rowHashContext = null,
        ?string $versionColumn = null,
    ): void {
        if ($chunk->isEmpty()) {
            return;
        }

        $authManyMap = null;
        $usesActionAuthMany = $action->hasAuthorizeMany() && ! $action->hasExplicitAuthorize();

        if ($usesActionAuthMany) {
            $authManyMap = $action->evaluateAuthorizeMany($request, $chunk);
        }

        $useRowHash = $rowHashContext !== null;
        $hasSkipPredicates = $dryRunConfig !== null && $dryRunConfig->hasSkipPredicates();
        $skipPredicates = $hasSkipPredicates ? $dryRunConfig->getSkipPredicates() : [];

        foreach ($chunk as $model) {
            $rawId = data_get($model, $rowKey);
            $normalizedId = is_int($rawId) || is_string($rawId) ? $rawId : (string) $rawId;

            $isAuthorized = $this->isModelAuthorizedForAction(
                $action,
                $table,
                $config,
                $request,
                $model,
                $normalizedId,
                $usesActionAuthMany,
                $authManyMap,
            );

            if (! $isAuthorized) {
                $unauthorizedCount++;
                $skippedCount++;
                $this->incrementSkippedBucket(
                    $skippedBuckets,
                    'unauthorized',
                    trans('tabula::tabula.dry_run.reasons.unauthorized'),
                );
                $this->updateRowHash($rowHashContext, $useRowHash, $normalizedId, 'unauthorized', $model, $versionColumn);

                continue;
            }

            if ($selectionConfig !== null && ! $selectionConfig->isRowSelectable($model, $request)) {
                $reason = $selectionConfig->unselectableReason($model, $request);
                $code = $reason !== null
                    ? 'unselectable:'.substr(sha1($reason), 0, 8)
                    : 'unselectable';
                $label = $reason ?? trans('tabula::tabula.dry_run.reasons.unselectable');

                $skippedCount++;
                $this->incrementSkippedBucket($skippedBuckets, $code, $label);
                $this->updateRowHash($rowHashContext, $useRowHash, $normalizedId, $code, $model, $versionColumn);

                continue;
            }

            if (! $action->isRowEligible($model, $request)) {
                $reason = $action->resolveIneligibleReason($model, $request);
                $code = $reason !== null
                    ? 'ineligible:'.substr(sha1($reason), 0, 8)
                    : 'ineligible';
                $label = $reason ?? trans('tabula::tabula.dry_run.reasons.ineligible');

                $skippedCount++;
                $this->incrementSkippedBucket($skippedBuckets, $code, $label);
                $this->updateRowHash($rowHashContext, $useRowHash, $normalizedId, $code, $model, $versionColumn);

                continue;
            }

            if ($this->failsCohortConstraint(
                $model,
                $selectionConfig,
                $action,
                $selectAllMatching,
                $targetCohort,
                $expectedSelectionCohort,
                $expectedActionCohort,
            )) {
                $label = $action->getMatchReason()
                    ?? $selectionConfig?->getMatchReason()
                    ?? trans('tabula::tabula.dry_run.reasons.cohort_mismatch');

                $skippedCount++;
                $this->incrementSkippedBucket($skippedBuckets, 'cohort_mismatch', $label);
                $this->updateRowHash($rowHashContext, $useRowHash, $normalizedId, 'cohort_mismatch', $model, $versionColumn);

                continue;
            }

            $customSkip = $this->evaluateCustomSkipPredicates($skipPredicates, $model, $validatedInput, $request);

            if ($customSkip !== null) {
                $skippedCount++;
                $this->incrementSkippedBucket($skippedBuckets, $customSkip['code'], $customSkip['label']);
                $this->updateRowHash($rowHashContext, $useRowHash, $normalizedId, $customSkip['code'], $model, $versionColumn);

                continue;
            }

            $eligibleIds[] = is_int($rawId) || is_string($rawId) ? $rawId : (string) $rawId;

            if ($collectModels) {
                $eligibleModels[] = $model;
            }

            if ($sampleLimit > 0 && count($sampleModels) < $sampleLimit) {
                $sampleModels[] = $model;
            }

            $this->updateRowHash($rowHashContext, $useRowHash, $normalizedId, 'eligible', $model, $versionColumn);
        }
    }

    /**
     * @param  array<string, mixed>  $validatedInput
     */
    public function computeInputHash(array $validatedInput): string
    {
        $canonical = $this->canonicalizeForHash($validatedInput);

        return hash('sha256', (string) json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<int|string>  $explicitIds
     * @param  list<int|string>  $excludedIds
     * @param  array<string, mixed>|null  $cohort
     */
    public function computeSelectionHash(
        string $actionKey,
        bool $selectAllMatching,
        array $explicitIds,
        array $excludedIds,
        ?array $cohort,
        ?TableQueryState $state,
    ): string {
        $sortedExplicit = array_map('strval', $explicitIds);
        sort($sortedExplicit);

        $sortedExcluded = array_map('strval', $excludedIds);
        sort($sortedExcluded);

        $statePayload = null;

        if ($selectAllMatching && $state !== null) {
            $full = $state->toArray();
            unset($full['page'], $full['cursor'], $full['per_page'], $full['now']);
            $statePayload = $this->canonicalizeForHash($full);
        }

        $payload = $this->canonicalizeForHash([
            'action' => $actionKey,
            'select_all_matching' => $selectAllMatching,
            'explicit_ids' => $sortedExplicit,
            'excluded_ids' => $sortedExcluded,
            'cohort' => $cohort ?? [],
            'state' => $statePayload,
        ]);

        return hash('sha256', (string) json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{actor_id: string, tenant_scope: string, table_name: string, route_scope: string}
     */
    public function resolveTokenScope(AbstractTable $table, Request $request): array
    {
        $routeParams = $table->context()->routeParameters();
        $normalizedParams = [];

        foreach ($routeParams as $key => $value) {
            if ($value instanceof Model) {
                $normalizedParams[(string) $key] = $value->getRouteKey();
            } else {
                $normalizedParams[(string) $key] = ScalarNormalizer::enumValue($value);
            }
        }

        ksort($normalizedParams);
        $paramsJson = (string) json_encode($normalizedParams, JSON_THROW_ON_ERROR);
        $scopeToken = $table->context()->scopeToken() ?? '';
        $routeScope = $scopeToken !== '' ? "{$paramsJson}|scope:{$scopeToken}" : $paramsJson;

        return [
            'actor_id' => $this->actorResolver->resolve($request),
            'tenant_scope' => $this->preferenceManager->resolveTenantScope($request) ?? '',
            'table_name' => $table->name(),
            'route_scope' => $routeScope,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $validatedInput
     * @param  list<int|string>  $explicitIds
     * @param  list<int|string>  $excludedIds
     * @param  array<string, mixed>|null  $cohort
     * @return array{
     *     result: DryRunResult,
     *     eligible_ids: list<int|string>|null,
     *     models: EloquentCollection<int, Model>|null,
     * }|JsonResponse
     */
    private function evaluateSelection(
        AbstractTable $table,
        TableConfig $config,
        BulkAction $action,
        DryRunConfig $dryRunConfig,
        Request $request,
        array $validatedInput,
        bool $selectAllMatching,
        array $explicitIds,
        array $excludedIds,
        ?array $cohort,
        ?TableQueryState $state,
        bool $includeSamples,
        bool $useReadConnection = true,
    ): array|JsonResponse {
        $probeQuery = $table->query();

        if ($useReadConnection) {
            TableQueryEngine::applyReadConnectionToBuilder($probeQuery, $config, $request, $table);
        }

        $connection = $probeQuery->getConnection();

        $guardrails = $config->resolveGuardrails();

        return $guardrails->runWithTimeout(
            $connection,
            fn (): array|JsonResponse => $this->runInReadOnlyTransaction(
                $connection,
                fn (): array|JsonResponse => $this->performEvaluation(
                    table: $table,
                    config: $config,
                    action: $action,
                    dryRunConfig: $dryRunConfig,
                    request: $request,
                    validatedInput: $validatedInput,
                    selectAllMatching: $selectAllMatching,
                    explicitIds: $explicitIds,
                    excludedIds: $excludedIds,
                    cohort: $cohort,
                    state: $state,
                    includeSamples: $includeSamples,
                    useReadConnection: $useReadConnection,
                ),
            ),
            $table::class,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $validatedInput
     * @param  list<int|string>  $explicitIds
     * @param  list<int|string>  $excludedIds
     * @param  array<string, mixed>|null  $cohort
     * @return array{
     *     result: DryRunResult,
     *     eligible_ids: list<int|string>|null,
     *     models: EloquentCollection<int, Model>|null,
     * }|JsonResponse
     */
    private function performEvaluation(
        AbstractTable $table,
        TableConfig $config,
        BulkAction $action,
        DryRunConfig $dryRunConfig,
        Request $request,
        array $validatedInput,
        bool $selectAllMatching,
        array $explicitIds,
        array $excludedIds,
        ?array $cohort,
        ?TableQueryState $state,
        bool $includeSamples,
        bool $useReadConnection = true,
    ): array|JsonResponse {
        $selectionConfig = $config->getSelectionConfig();
        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $sampleLimit = $includeSamples ? $dryRunConfig->getSampleLimit() : 0;
        $sampleCols = $includeSamples ? $this->resolveSampleColumns($visibleColumns, $dryRunConfig, $table, $config, $request) : [];
        $rowKey = $config->getRowKey();

        $skippedBuckets = [];
        $skippedCount = 0;
        $unauthorizedCount = 0;
        $eligibleIds = [];
        $eligibleModels = [];
        $sampleModels = [];
        $evaluatedCount = 0;
        $totalMatchedCount = 0;
        $isSampled = false;
        $evaluationMode = 'row_scan_exact';
        $rowHashDigest = null;
        $sqlProbe = null;
        $loadedExplicitModels = null;

        if (! $selectAllMatching) {
            $query = $table->query();

            if ($action->includesTrashed() && $query->hasMacro('withTrashed')) {
                $query->withTrashed();
            }

            if ($useReadConnection) {
                TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);
            }

            $modelInstance = $query->getModel();
            $qualifiedKey = $modelInstance->qualifyColumn($rowKey);
            $versionCol = $this->resolveFingerprintVersionColumn($config, $modelInstance);

            $models = self::loadOrderedExplicitModels($query, $qualifiedKey, $explicitIds, $rowKey);

            if ($models->count() < count($explicitIds)) {
                return $this->notFoundResponse();
            }

            $loadedExplicitModels = $models;
            $explicitState = $state ?? new TableQueryState(timezone: $config->resolveTimezone($request));
            $queryContext = ActionExecutor::buildQueryContext($table, $config, $explicitState, $request);

            $table->afterPaginate($models, $queryContext);
            $table->authorizeMany($models, $request);

            $rowHashContext = hash_init('sha256');
            $expectedSelectionCohort = null;
            $expectedActionCohort = null;

            $this->classifyChunk(
                chunk: $models,
                table: $table,
                config: $config,
                selectionConfig: $selectionConfig,
                action: $action,
                dryRunConfig: $dryRunConfig,
                validatedInput: $validatedInput,
                request: $request,
                selectAllMatching: false,
                targetCohort: null,
                rowKey: $rowKey,
                skippedBuckets: $skippedBuckets,
                skippedCount: $skippedCount,
                unauthorizedCount: $unauthorizedCount,
                eligibleIds: $eligibleIds,
                eligibleModels: $eligibleModels,
                sampleModels: $sampleModels,
                sampleLimit: $sampleLimit,
                expectedSelectionCohort: $expectedSelectionCohort,
                expectedActionCohort: $expectedActionCohort,
                collectModels: false,
                rowHashContext: $rowHashContext,
                versionColumn: $versionCol,
            );

            $evaluatedCount = $models->count();
            $totalMatchedCount = $evaluatedCount;
            $rowHashDigest = hash_final($rowHashContext);
            $sqlProbe = $this->computeSqlProbeFromModels($models, $rowKey, $versionCol);
            $baseQuery = clone $query;
            $resultEligibleIds = $eligibleIds;
            $eligibleCount = count($eligibleIds);
        } else {
            /** @var TableQueryState $resolvedState */
            $resolvedState = $state ?? $this->validator->validateQueryStateArray($table, $config, [], $request);
            $queryContext = ActionExecutor::buildQueryContext($table, $config, $resolvedState, $request);

            $query = ActionExecutor::buildTargetQuery(
                table: $table,
                config: $config,
                queryContext: $queryContext,
                engine: $this->engine,
                action: $action,
                selectAllMatching: true,
                rawIds: [],
                excludedIds: $excludedIds,
                cohort: $cohort,
                forceWriteConnection: ! $useReadConnection,
            );

            $modelInstance = $query->getModel();
            $qualifiedKey = $modelInstance->qualifyColumn($rowKey);
            $versionCol = $this->resolveFingerprintVersionColumn($config, $modelInstance);

            $probeResult = $this->executeSqlProbe($query, $rowKey, $versionCol);
            $totalMatchedCount = $probeResult['cnt'];
            $sqlProbe = $probeResult;
            $baseQuery = clone $query;

            $needsRowEvaluation = $this->needsRowEvaluation(
                $table,
                $config,
                $selectionConfig,
                $action,
                $dryRunConfig,
                $request,
            );

            if (! $needsRowEvaluation) {
                $evaluationMode = 'sql_exact';
                $evaluatedCount = $totalMatchedCount;
                $eligibleCount = $totalMatchedCount;
                $resultEligibleIds = null;

                if ($includeSamples && $sampleLimit > 0 && $eligibleCount > 0 && $sampleCols !== []) {
                    $sampleQuery = clone $query;
                    $eagerLoads = $this->collectSampleEagerLoads($sampleCols);

                    if ($eagerLoads !== []) {
                        $sampleQuery->with($eagerLoads);
                    }

                    /** @var EloquentCollection<int, Model> $loadedSamples */
                    $loadedSamples = $sampleQuery->limit($sampleLimit)->get();
                    $table->afterPaginate($loadedSamples, $queryContext);
                    $sampleModels = $loadedSamples->all();
                }
            } else {
                $maxEvaluatedRows = $dryRunConfig->getMaxEvaluatedRows();
                $rowHashContext = hash_init('sha256');

                if ($totalMatchedCount > 0) {
                    $chunkSize = min(max(1, $action->getChunkSize()), $maxEvaluatedRows);
                    $scanQuery = (clone $query)->reorder();
                    $expectedSelectionCohort = null;
                    $expectedActionCohort = null;

                    $scanQuery->chunkById($chunkSize, function (EloquentCollection $chunk) use (
                        &$evaluatedCount,
                        $maxEvaluatedRows,
                        $table,
                        $config,
                        $queryContext,
                        $selectionConfig,
                        $action,
                        $dryRunConfig,
                        $validatedInput,
                        $request,
                        $cohort,
                        $rowKey,
                        &$skippedBuckets,
                        &$skippedCount,
                        &$unauthorizedCount,
                        &$eligibleIds,
                        &$eligibleModels,
                        &$sampleModels,
                        $sampleLimit,
                        &$expectedSelectionCohort,
                        &$expectedActionCohort,
                        $rowHashContext,
                        $versionCol,
                    ): bool {
                        $remaining = $maxEvaluatedRows - $evaluatedCount;

                        if ($remaining <= 0) {
                            return false;
                        }

                        if ($chunk->count() > $remaining) {
                            /** @var EloquentCollection<int, Model> $trimmed */
                            $trimmed = $chunk->take($remaining)->values();
                            $chunk = $trimmed;
                        }

                        $table->afterPaginate($chunk, $queryContext);
                        $table->authorizeMany($chunk, $request);

                        $this->classifyChunk(
                            chunk: $chunk,
                            table: $table,
                            config: $config,
                            selectionConfig: $selectionConfig,
                            action: $action,
                            dryRunConfig: $dryRunConfig,
                            validatedInput: $validatedInput,
                            request: $request,
                            selectAllMatching: true,
                            targetCohort: $cohort,
                            rowKey: $rowKey,
                            skippedBuckets: $skippedBuckets,
                            skippedCount: $skippedCount,
                            unauthorizedCount: $unauthorizedCount,
                            eligibleIds: $eligibleIds,
                            eligibleModels: $eligibleModels,
                            sampleModels: $sampleModels,
                            sampleLimit: $sampleLimit,
                            expectedSelectionCohort: $expectedSelectionCohort,
                            expectedActionCohort: $expectedActionCohort,
                            collectModels: false,
                            rowHashContext: $rowHashContext,
                            versionColumn: $versionCol,
                        );

                        $evaluatedCount += $chunk->count();

                        return $evaluatedCount < $maxEvaluatedRows;
                    }, $qualifiedKey, $rowKey);
                }

                $isSampled = $totalMatchedCount > $maxEvaluatedRows;
                $evaluationMode = $isSampled ? 'row_scan_capped' : 'row_scan_exact';
                $rowHashDigest = hash_final($rowHashContext);
                $resultEligibleIds = $eligibleIds;
                $eligibleCount = count($eligibleIds);
            }
        }

        $willQueue = ActionExecutor::shouldQueue($action, $eligibleCount);

        $skippedReasons = array_values(array_map(
            static fn (array $bucket): DryRunSkippedReason => DryRunSkippedReason::make(
                $bucket['code'],
                $bucket['label'],
                $bucket['count'],
            ),
            $skippedBuckets,
        ));

        $sampleColumnsMeta = $sampleLimit > 0
            ? array_map(
                static fn (Column $col): array => [
                    'key' => $col->getKey(),
                    'label' => $col->getLabel(),
                ],
                $sampleCols,
            )
            : [];

        if ($includeSamples && $sampleLimit > 0 && $sampleModels !== [] && $sampleCols !== []) {
            if ($evaluationMode !== 'sql_exact') {
                $eagerLoads = $this->collectSampleEagerLoads($sampleCols);

                if ($eagerLoads !== []) {
                    $query->getModel()->newCollection($sampleModels)->loadMissing($eagerLoads);
                }
            }

            $sampleRows = $this->serializeSampleRows($table, $config, $request, $sampleModels, $sampleCols);
        } else {
            $sampleRows = [];
        }

        $context = new DryRunContext(
            baseQuery: $baseQuery,
            qualifiedKey: $qualifiedKey,
            eligibleIds: $resultEligibleIds,
            eligibleCount: $eligibleCount,
            skippedCount: $skippedCount,
            totalMatchedCount: $totalMatchedCount,
            evaluatedCount: $evaluatedCount,
            isSampled: $isSampled,
            evaluationMode: $evaluationMode,
            willQueue: $willQueue,
            input: $validatedInput,
            request: $request,
            table: $table,
            config: $config,
            action: $action,
            skippedReasons: $skippedReasons,
            sampleColumns: $sampleColumnsMeta,
            sampleRows: $sampleRows,
            visibleColumns: $visibleColumns,
        );

        $impacts = [];
        $warnings = [];
        $blockers = [];
        $customCanExecute = null;
        $customResult = null;

        if ($dryRunConfig->hasEvaluator()) {
            $evaluator = $dryRunConfig->getEvaluator();

            if ($evaluator !== null) {
                $evaluated = $evaluator($context);

                if ($evaluated instanceof DryRunResult) {
                    $customResult = $evaluated;
                }
            }
        } elseif ($dryRunConfig->getImpacts() !== null) {
            $impactSpec = $dryRunConfig->getImpacts();

            if ($impactSpec instanceof Closure) {
                $resolved = $impactSpec($context);

                if ($resolved instanceof DryRunResult) {
                    $customResult = $resolved;
                } elseif (is_array($resolved)) {
                    $impacts = array_values(array_filter(
                        $resolved,
                        static fn (mixed $item): bool => $item instanceof DryRunImpact,
                    ));
                }
            } elseif (is_array($impactSpec)) {
                $impacts = $this->evaluateDeclarativeImpacts(
                    $impactSpec,
                    $context,
                    $baseQuery,
                    $qualifiedKey,
                    $resultEligibleIds,
                    $eligibleCount,
                    $visibleColumns,
                );
            }
        }

        if ($customResult !== null) {
            $impacts = $customResult->impacts;
            $warnings = $customResult->warnings;
            $blockers = $customResult->blockers;
            $customCanExecute = $customResult->canExecute;
            $skippedReasons = $customResult->skippedReasons;
            $sampleColumnsMeta = $customResult->sampleColumns;
            $sampleRows = $customResult->sampleRows;
        }

        $this->appendSystemBlockersAndWarnings(
            action: $action,
            dryRunConfig: $dryRunConfig,
            context: $context,
            selectAllMatching: $selectAllMatching,
            eligibleCount: $eligibleCount,
            skippedCount: $skippedCount,
            evaluatedCount: $evaluatedCount,
            totalMatchedCount: $totalMatchedCount,
            willQueue: $willQueue,
            isSampled: $isSampled,
            warnings: $warnings,
            blockers: $blockers,
        );

        $canExecute = ($customCanExecute ?? true) && $blockers === [] && $eligibleCount > 0;

        $impactFingerprint = array_map(
            static fn (DryRunImpact $impact): array => [
                'key' => $impact->key,
                'value' => $impact->value,
            ],
            $impacts,
        );

        $stateHash = hash('sha256', (string) json_encode($this->canonicalizeForHash([
            'eligible_count' => $eligibleCount,
            'total_matched_count' => $totalMatchedCount,
            'sql_probe' => $sqlProbe,
            'row_hash' => $rowHashDigest,
            'impacts' => $impactFingerprint,
            'can_execute' => $canExecute,
        ]), JSON_THROW_ON_ERROR));

        return [
            'result' => new DryRunResult(
                action: $action->getKey(),
                eligibleCount: $eligibleCount,
                skippedCount: $skippedCount,
                totalMatchedCount: $totalMatchedCount,
                evaluatedCount: $evaluatedCount,
                isSampled: $isSampled,
                evaluationMode: $evaluationMode,
                willQueue: $willQueue,
                canExecute: $canExecute,
                skippedReasons: $skippedReasons,
                impacts: $impacts,
                sampleColumns: $sampleColumnsMeta,
                sampleRows: $sampleRows,
                warnings: $warnings,
                blockers: $blockers,
                stateHash: $stateHash,
            ),
            'eligible_ids' => $resultEligibleIds,
            'models' => $loadedExplicitModels,
        ];
    }

    /**
     * @param  array<int|string, Summarizer|list<Summarizer>|DryRunImpact>  $definitions
     * @param  Builder<Model>  $baseQuery
     * @param  list<int|string>|null  $eligibleIds
     * @param  list<Column<mixed>>  $visibleColumns
     * @return list<DryRunImpact>
     */
    private function evaluateDeclarativeImpacts(
        array $definitions,
        DryRunContext $context,
        Builder $baseQuery,
        string $qualifiedKey,
        ?array $eligibleIds,
        int $eligibleCount,
        array $visibleColumns,
    ): array {
        $columnsByKey = [];

        foreach ($visibleColumns as $col) {
            $columnsByKey[$col->getKey()] = $col;
        }

        $orderedItems = [];
        $scalarTasks = [];
        $currencyTasks = [];

        foreach ($definitions as $key => $entry) {
            if ($entry instanceof DryRunImpact) {
                $orderedItems[] = ['type' => 'direct', 'impact' => $entry];

                continue;
            }

            $columnKey = (string) $key;
            $summarizers = is_array($entry) ? $entry : [$entry];

            foreach ($summarizers as $summarizer) {
                if (! $summarizer instanceof Summarizer) {
                    continue;
                }

                $columnObj = $columnsByKey[$columnKey] ?? null;

                if ($eligibleCount === 0) {
                    $emptyVal = $summarizer instanceof Count
                        ? 0
                        : ($summarizer->isGroupByCurrency() ? [] : null);

                    $orderedItems[] = [
                        'type' => 'direct',
                        'impact' => DryRunImpact::fromSummarizer($columnKey, $summarizer, $emptyVal, column: $columnObj),
                    ];

                    continue;
                }

                if ($summarizer instanceof CustomSummary) {
                    $val = ($summarizer->getResolver())($context->eligibleQuery(), $columnKey);
                    $orderedItems[] = [
                        'type' => 'direct',
                        'impact' => DryRunImpact::fromSummarizer($columnKey, $summarizer, $val, column: $columnObj),
                    ];

                    continue;
                }

                $sqlFn = SqlSummaryCompiler::resolveSqlFunction($summarizer);

                if ($sqlFn === null) {
                    continue;
                }

                $pos = count($orderedItems);
                $orderedItems[] = ['type' => 'pending', 'columnKey' => $columnKey, 'summarizer' => $summarizer, 'column' => $columnObj];

                if ($summarizer->isGroupByCurrency()) {
                    $component = $columnObj?->getComponent();
                    $currencyCol = $component instanceof MoneyCell ? $component->getCurrencyColumn() : null;

                    if ($currencyCol === null) {
                        $model = $baseQuery->getModel();

                        if (SchemaColumnCache::nullable($baseQuery->getConnection(), $model->getTable(), 'currency') !== null) {
                            $currencyCol = 'currency';
                        }
                    }

                    if ($currencyCol !== null && $currencyCol !== '') {
                        $currencyTasks[$currencyCol][] = [
                            'pos' => $pos,
                            'columnKey' => $columnKey,
                            'summarizer' => $summarizer,
                            'sqlFn' => $sqlFn,
                            'column' => $columnObj,
                        ];

                        continue;
                    }
                }

                $scalarTasks[] = [
                    'pos' => $pos,
                    'columnKey' => $columnKey,
                    'summarizer' => $summarizer,
                    'sqlFn' => $sqlFn,
                    'column' => $columnObj,
                ];
            }
        }

        $chunkQueries = $this->chunkQueriesForIds($baseQuery, $qualifiedKey, $eligibleIds);
        $resolvedValues = [];

        if ($scalarTasks !== [] && $chunkQueries !== []) {
            $scalarResults = $this->runBatchedScalarSummaries($chunkQueries, $scalarTasks);

            foreach ($scalarResults as $pos => $val) {
                $resolvedValues[$pos] = $val;
            }
        }

        if ($currencyTasks !== [] && $chunkQueries !== []) {
            foreach ($currencyTasks as $currencyCol => $tasks) {
                $currencyResults = $this->runBatchedCurrencySummaries($chunkQueries, $currencyCol, $tasks);

                foreach ($currencyResults as $pos => $val) {
                    $resolvedValues[$pos] = $val;
                }
            }
        }

        $impacts = [];

        foreach ($orderedItems as $idx => $item) {
            if ($item['type'] === 'direct') {
                $impacts[] = $item['impact'];

                continue;
            }

            /** @var Summarizer $summarizer */
            $summarizer = $item['summarizer'];
            /** @var Column<mixed>|null $colObj */
            $colObj = $item['column'];
            $val = $resolvedValues[$idx] ?? null;

            if ($summarizer->isGroupByCurrency() && ! is_array($val)) {
                $component = $colObj?->getComponent();
                $currency = $component instanceof MoneyCell ? $component->getCurrency() : 'USD';
                $val = $val === null ? [] : [$currency => $val];
            }

            $impacts[] = DryRunImpact::fromSummarizer(
                (string) $item['columnKey'],
                $summarizer,
                $val,
                column: $colObj,
            );
        }

        return $impacts;
    }

    /**
     * @param  list<Builder<Model>>  $chunkQueries
     * @param  list<array{pos: int, columnKey: string, summarizer: Summarizer, sqlFn: string, column: Column<mixed>|null}>  $tasks
     * @return array<int, mixed>
     */
    private function runBatchedScalarSummaries(array $chunkQueries, array $tasks): array
    {
        $accumulators = [];

        foreach ($tasks as $idx => $task) {
            $accumulators[$idx] = [
                'pos' => $task['pos'],
                'sqlFn' => $task['sqlFn'],
                'sum' => 0.0,
                'count' => 0,
                'hasFloat' => false,
                'hasValue' => false,
                'min' => null,
                'max' => null,
            ];
        }

        foreach ($chunkQueries as $chunkQuery) {
            $base = SqlQueryHelpers::stripOrderingAndSelects($chunkQuery);
            $grammar = $base->getGrammar();
            $selects = [];
            $aliasMap = [];

            foreach ($tasks as $idx => $task) {
                $targetSql = SqlSummaryCompiler::resolveTargetSql(
                    $chunkQuery,
                    $task['column'],
                    $task['columnKey'],
                    $task['summarizer'] instanceof Count,
                );

                if ($task['sqlFn'] === 'AVG') {
                    $sumAlias = "tabula_dr_s_{$idx}";
                    $cntAlias = "tabula_dr_c_{$idx}";
                    $selects[] = "SUM({$targetSql}) AS {$grammar->wrap($sumAlias)}";
                    $selects[] = "COUNT({$targetSql}) AS {$grammar->wrap($cntAlias)}";
                    $aliasMap[$idx] = [$sumAlias, $cntAlias];
                } else {
                    $alias = "tabula_dr_v_{$idx}";
                    $selects[] = "{$task['sqlFn']}({$targetSql}) AS {$grammar->wrap($alias)}";
                    $aliasMap[$idx] = [$alias];
                }
            }

            $row = $base->selectRaw(implode(', ', $selects))->first();

            foreach ($tasks as $idx => $task) {
                if ($task['sqlFn'] === 'AVG') {
                    [$sumAlias, $cntAlias] = $aliasMap[$idx];
                    $sumVal = SqlSummaryCompiler::normalizeNumeric($row?->{$sumAlias} ?? null);
                    $cntVal = (int) ($row?->{$cntAlias} ?? 0);

                    if ($sumVal !== null && $cntVal > 0) {
                        $accumulators[$idx]['sum'] += (float) $sumVal;
                        $accumulators[$idx]['count'] += $cntVal;
                        $accumulators[$idx]['hasValue'] = true;
                    }

                    continue;
                }

                [$alias] = $aliasMap[$idx];
                $val = SqlSummaryCompiler::normalizeNumeric($row?->{$alias} ?? null);

                if ($val === null) {
                    continue;
                }

                $accumulators[$idx]['hasValue'] = true;

                if (is_float($val)) {
                    $accumulators[$idx]['hasFloat'] = true;
                }

                if ($task['sqlFn'] === 'SUM' || $task['sqlFn'] === 'COUNT') {
                    $accumulators[$idx]['sum'] += $val;
                } elseif ($task['sqlFn'] === 'MIN') {
                    if ($accumulators[$idx]['min'] === null || $val < $accumulators[$idx]['min']) {
                        $accumulators[$idx]['min'] = $val;
                    }
                } elseif ($task['sqlFn'] === 'MAX') {
                    if ($accumulators[$idx]['max'] === null || $val > $accumulators[$idx]['max']) {
                        $accumulators[$idx]['max'] = $val;
                    }
                }
            }
        }

        $results = [];

        foreach ($accumulators as $acc) {
            $pos = $acc['pos'];
            $fn = $acc['sqlFn'];

            if ($fn === 'COUNT') {
                $results[$pos] = (int) $acc['sum'];
            } elseif (! $acc['hasValue']) {
                $results[$pos] = null;
            } elseif ($fn === 'AVG') {
                $results[$pos] = $acc['count'] > 0 ? $acc['sum'] / $acc['count'] : null;
            } elseif ($fn === 'SUM') {
                $results[$pos] = $acc['hasFloat'] ? (float) $acc['sum'] : (int) $acc['sum'];
            } elseif ($fn === 'MIN') {
                $results[$pos] = $acc['min'];
            } elseif ($fn === 'MAX') {
                $results[$pos] = $acc['max'];
            }
        }

        return $results;
    }

    /**
     * @param  list<Builder<Model>>  $chunkQueries
     * @param  list<array{pos: int, columnKey: string, summarizer: Summarizer, sqlFn: string, column: Column<mixed>|null}>  $tasks
     * @return array<int, array<string, int|float>>
     */
    private function runBatchedCurrencySummaries(array $chunkQueries, string $currencyCol, array $tasks): array
    {
        $byCurrency = [];

        foreach ($tasks as $idx => $task) {
            $byCurrency[$idx] = [];
        }

        foreach ($chunkQueries as $chunkQuery) {
            $base = SqlQueryHelpers::stripOrderingAndSelects($chunkQuery);
            $grammar = $base->getGrammar();
            $qualifiedCurrency = $chunkQuery->getModel()->qualifyColumn($currencyCol);
            $wrappedCurrency = $grammar->wrap($qualifiedCurrency);
            $selects = ["{$wrappedCurrency} AS tabula_dr_currency"];
            $aliasMap = [];

            foreach ($tasks as $idx => $task) {
                $targetSql = SqlSummaryCompiler::resolveTargetSql(
                    $chunkQuery,
                    $task['column'],
                    $task['columnKey'],
                    $task['summarizer'] instanceof Count,
                );

                if ($task['sqlFn'] === 'AVG') {
                    $sumAlias = "tabula_dr_gs_{$idx}";
                    $cntAlias = "tabula_dr_gc_{$idx}";
                    $selects[] = "SUM({$targetSql}) AS {$grammar->wrap($sumAlias)}";
                    $selects[] = "COUNT({$targetSql}) AS {$grammar->wrap($cntAlias)}";
                    $aliasMap[$idx] = [$sumAlias, $cntAlias];
                } else {
                    $alias = "tabula_dr_gv_{$idx}";
                    $selects[] = "{$task['sqlFn']}({$targetSql}) AS {$grammar->wrap($alias)}";
                    $aliasMap[$idx] = [$alias];
                }
            }

            $rows = $base
                ->selectRaw(implode(', ', $selects))
                ->groupBy($qualifiedCurrency)
                ->get();

            foreach ($rows as $row) {
                $rawCur = $row->tabula_dr_currency ?? null;
                $currencyKey = is_string($rawCur) && $rawCur !== '' ? $rawCur : 'UNKNOWN';

                foreach ($tasks as $idx => $task) {
                    if ($task['sqlFn'] === 'AVG') {
                        [$sumAlias, $cntAlias] = $aliasMap[$idx];
                        $sumVal = SqlSummaryCompiler::normalizeNumeric($row->{$sumAlias} ?? null);
                        $cntVal = (int) ($row->{$cntAlias} ?? 0);

                        if ($sumVal !== null && $cntVal > 0) {
                            $existing = $byCurrency[$idx][$currencyKey] ?? ['sum' => 0.0, 'count' => 0];
                            $byCurrency[$idx][$currencyKey] = [
                                'sum' => $existing['sum'] + (float) $sumVal,
                                'count' => $existing['count'] + $cntVal,
                            ];
                        }

                        continue;
                    }

                    [$alias] = $aliasMap[$idx];
                    $val = SqlSummaryCompiler::normalizeNumeric($row->{$alias} ?? null);

                    if ($val === null) {
                        continue;
                    }

                    if ($task['sqlFn'] === 'SUM' || $task['sqlFn'] === 'COUNT') {
                        $byCurrency[$idx][$currencyKey] = ($byCurrency[$idx][$currencyKey] ?? 0) + $val;
                    } elseif ($task['sqlFn'] === 'MIN') {
                        if (! isset($byCurrency[$idx][$currencyKey]) || $val < $byCurrency[$idx][$currencyKey]) {
                            $byCurrency[$idx][$currencyKey] = $val;
                        }
                    } elseif ($task['sqlFn'] === 'MAX') {
                        if (! isset($byCurrency[$idx][$currencyKey]) || $val > $byCurrency[$idx][$currencyKey]) {
                            $byCurrency[$idx][$currencyKey] = $val;
                        }
                    }
                }
            }
        }

        $results = [];

        foreach ($tasks as $idx => $task) {
            $pos = $task['pos'];

            if ($task['sqlFn'] === 'AVG') {
                $averages = [];

                foreach ($byCurrency[$idx] as $currencyKey => $pair) {
                    if ($pair['count'] > 0) {
                        $averages[$currencyKey] = $pair['sum'] / $pair['count'];
                    }
                }

                ksort($averages);
                $results[$pos] = $averages;
            } else {
                ksort($byCurrency[$idx]);
                $results[$pos] = $byCurrency[$idx];
            }
        }

        return $results;
    }

    /**
     * @param  Builder<Model>  $baseQuery
     * @param  list<int|string>|null  $eligibleIds
     * @return list<Builder<Model>>
     */
    private function chunkQueriesForIds(Builder $baseQuery, string $qualifiedKey, ?array $eligibleIds): array
    {
        if ($eligibleIds === null) {
            return [clone $baseQuery];
        }

        if ($eligibleIds === []) {
            return [];
        }

        $chunks = [];

        foreach (array_chunk($eligibleIds, self::ID_CHUNK_SIZE) as $idChunk) {
            $chunks[] = (clone $baseQuery)->whereIn($qualifiedKey, $idChunk);
        }

        return $chunks;
    }

    /**
     * @param  list<DryRunMessage>  $warnings
     * @param  list<DryRunMessage>  $blockers
     */
    private function appendSystemBlockersAndWarnings(
        BulkAction $action,
        DryRunConfig $dryRunConfig,
        DryRunContext $context,
        bool $selectAllMatching,
        int $eligibleCount,
        int $skippedCount,
        int $evaluatedCount,
        int $totalMatchedCount,
        bool $willQueue,
        bool $isSampled,
        array &$warnings,
        array &$blockers,
    ): void {
        if ($eligibleCount === 0) {
            $this->appendUniqueMessage(
                $blockers,
                DryRunMessage::blocker('no_eligible_rows', trans('tabula::tabula.dry_run.errors.no_eligible_rows')),
            );
        }

        if (! $selectAllMatching && ! $action->skipsIneligible() && $skippedCount > 0) {
            $this->appendUniqueMessage(
                $blockers,
                DryRunMessage::blocker('ineligible_rows_selected', trans('tabula::tabula.dry_run.errors.ineligible_rows_selected')),
            );
        }

        if ($eligibleCount > $action->getMaxRecords()) {
            $this->appendUniqueMessage(
                $blockers,
                DryRunMessage::blocker(
                    'max_records_exceeded',
                    trans('tabula::tabula.dry_run.errors.max_records_exceeded', [
                        'count' => $eligibleCount,
                        'max' => $action->getMaxRecords(),
                    ]),
                ),
            );
        }

        if ($action instanceof CompareRowsAction && $eligibleCount > 0 && ($eligibleCount < $action->getMinRows() || $eligibleCount > $action->getMaxRows())) {
            $this->appendUniqueMessage(
                $blockers,
                DryRunMessage::blocker(
                    'compare_rows_out_of_range',
                    "Select between {$action->getMinRows()} and {$action->getMaxRows()} rows to compare.",
                ),
            );
        }

        foreach ($dryRunConfig->getWarnPredicates() as $rule) {
            if (($rule['predicate'])($context)) {
                $message = $rule['message'] instanceof Closure
                    ? (string) ($rule['message'])($context)
                    : $rule['message'];

                if ($message !== '') {
                    $this->appendUniqueMessage($warnings, DryRunMessage::warning($rule['code'], $message));
                }
            }
        }

        foreach ($dryRunConfig->getBlockPredicates() as $rule) {
            if (($rule['predicate'])($context)) {
                $message = $rule['message'] instanceof Closure
                    ? (string) ($rule['message'])($context)
                    : $rule['message'];

                if ($message !== '') {
                    $this->appendUniqueMessage($blockers, DryRunMessage::blocker($rule['code'], $message));
                }
            }
        }

        if ($willQueue && $eligibleCount > 0) {
            $this->appendUniqueMessage(
                $warnings,
                DryRunMessage::warning('queued_execution', trans('tabula::tabula.dry_run.queued_notice')),
            );
        }

        if ($isSampled) {
            $this->appendUniqueMessage(
                $warnings,
                DryRunMessage::warning(
                    'preview_sampled',
                    trans('tabula::tabula.dry_run.sampled_notice', [
                        'evaluated' => $evaluatedCount,
                        'total' => $totalMatchedCount,
                    ]),
                ),
            );
        }
    }

    /**
     * @param  list<DryRunMessage>  $list
     */
    private function appendUniqueMessage(array &$list, DryRunMessage $candidate): void
    {
        foreach ($list as $existing) {
            if ($existing->code === $candidate->code && $existing->message === $candidate->message) {
                return;
            }
        }

        $list[] = $candidate;
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  AbstractTable<mixed>|null  $table
     * @return list<Column<mixed>>
     */
    private function resolveSampleColumns(
        array $visibleColumns,
        DryRunConfig $dryRunConfig,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
        ?Request $request = null,
    ): array {
        $nonActionByKey = [];
        $nonActionOrdered = [];

        foreach ($visibleColumns as $col) {
            $component = $col->getComponent();

            if ($component instanceof ActionButtonCell) {
                continue;
            }

            if ($component instanceof AttachmentCell
                && ($table === null || $config === null || $request === null || ! PolicyResolver::authorizeAttachmentAction('view', $component, $table, $config, $request))
            ) {
                continue;
            }

            $nonActionByKey[$col->getKey()] = $col;
            $nonActionOrdered[] = $col;
        }

        $requested = $dryRunConfig->getSampleColumns();

        if ($requested === null) {
            return array_slice($nonActionOrdered, 0, 3);
        }

        $resolved = [];

        foreach ($requested as $key) {
            if (isset($nonActionByKey[$key])) {
                $resolved[] = $nonActionByKey[$key];
            }
        }

        return $resolved;
    }

    /**
     * @param  list<Column<mixed>>  $sampleCols
     * @return list<string>
     */
    private function collectSampleEagerLoads(array $sampleCols): array
    {
        $eager = [];

        foreach ($sampleCols as $col) {
            foreach ($col->getEagerLoads() as $rel) {
                $eager[] = $rel;
            }
        }

        return array_values(array_unique($eager));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Model>  $models
     * @param  list<Column<mixed>>  $sampleColumns
     * @return list<array{_key: string, cells: array<string, mixed>}>
     */
    private function serializeSampleRows(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $models,
        array $sampleColumns,
    ): array {
        $encoder = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder());
        $tableScope = $this->rowKeyEncoders->tableScope($table);
        $routeScope = $this->rowKeyEncoders->routeScope($table);
        $actorScope = $this->rowKeyEncoders->actorScope($request);
        $rowKeyCol = $config->getRowKey();

        $rows = [];

        foreach ($models as $model) {
            $rawId = data_get($model, $rowKeyCol);
            $encodedKey = $encoder->encode(
                is_int($rawId) || is_string($rawId) ? $rawId : (string) $rawId,
                $tableScope,
                $routeScope,
                $actorScope,
            );

            $cells = [];

            foreach ($sampleColumns as $column) {
                $component = $column->getComponent();

                if ($component instanceof AttachmentCell) {
                    $cells[$column->getKey()] = $column->formatForExport($model, $request, $table, $config);

                    continue;
                }

                $rawValue = $column->extractValue($model);
                $cells[$column->getKey()] = $component->serializeValue($rawValue, $model);
            }

            $rows[] = [
                '_key' => $encodedKey,
                'cells' => $cells,
            ];
        }

        return $rows;
    }

    /**
     * Load explicit-key models deterministically ordered by primary/row key across 500-ID chunks.
     *
     * @param  Builder<Model>  $query
     * @param  list<int|string>  $explicitIds
     * @return EloquentCollection<int, Model>
     */
    public static function loadOrderedExplicitModels(Builder $query, string $qualifiedKey, array $explicitIds, string $rowKey): EloquentCollection
    {
        if (count($explicitIds) <= self::ID_CHUNK_SIZE) {
            /** @var EloquentCollection<int, Model> $models */
            $models = (clone $query)->whereIn($qualifiedKey, $explicitIds)->reorder()->orderBy($qualifiedKey)->get();

            return $models;
        }

        $collected = [];

        foreach (array_chunk($explicitIds, self::ID_CHUNK_SIZE) as $idChunk) {
            foreach ((clone $query)->whereIn($qualifiedKey, $idChunk)->reorder()->orderBy($qualifiedKey)->get() as $model) {
                $collected[] = $model;
            }
        }

        usort($collected, static function (Model $a, Model $b) use ($rowKey): int {
            $ka = data_get($a, $rowKey);
            $kb = data_get($b, $rowKey);

            if (is_int($ka) && is_int($kb)) {
                return $ka <=> $kb;
            }

            if (is_string($ka) && is_string($kb)) {
                return strcmp($ka, $kb);
            }

            return $ka <=> $kb;
        });

        return $query->getModel()->newCollection($collected);
    }

    /**
     * @param  Builder<Model>  $query
     * @return array{cnt: int, min_pk: mixed, max_pk: mixed, max_ver: mixed}
     */
    private function executeSqlProbe(Builder $query, string $rowKey, ?string $versionCol): array
    {
        $base = $query->getQuery();
        $hasGroupOrDistinct = ($base->groups !== null && $base->groups !== [])
            || ($base->havings !== null && $base->havings !== [])
            || (bool) $base->distinct;

        if ($hasGroupOrDistinct) {
            $cnt = (int) (clone $query)->toBase()->getCountForPagination();

            return [
                'cnt' => $cnt,
                'min_pk' => null,
                'max_pk' => null,
                'max_ver' => null,
            ];
        }

        $probeBase = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $probeBase->getGrammar();
        $wrappedPk = SqlSummaryCompiler::wrapColumn($query, $rowKey);

        $selects = [
            "COUNT(*) AS {$grammar->wrap('tabula_cnt')}",
            "MIN({$wrappedPk}) AS {$grammar->wrap('tabula_min_pk')}",
            "MAX({$wrappedPk}) AS {$grammar->wrap('tabula_max_pk')}",
        ];

        if ($versionCol !== null && $versionCol !== '') {
            $wrappedVer = SqlSummaryCompiler::wrapColumn($query, $versionCol);
            $selects[] = "MAX({$wrappedVer}) AS {$grammar->wrap('tabula_max_ver')}";
        }

        $row = $probeBase->selectRaw(implode(', ', $selects))->first();

        return [
            'cnt' => (int) ($row?->tabula_cnt ?? 0),
            'min_pk' => $this->normalizeScalarForHash($row?->tabula_min_pk ?? null),
            'max_pk' => $this->normalizeScalarForHash($row?->tabula_max_pk ?? null),
            'max_ver' => $versionCol !== null && $versionCol !== ''
                ? $this->normalizeScalarForHash($row?->tabula_max_ver ?? null)
                : null,
        ];
    }

    /**
     * @param  EloquentCollection<int, Model>  $models
     * @return array{cnt: int, min_pk: mixed, max_pk: mixed, max_ver: mixed}
     */
    private function computeSqlProbeFromModels(EloquentCollection $models, string $rowKey, ?string $versionCol): array
    {
        $minPk = null;
        $maxPk = null;
        $maxVer = null;

        foreach ($models as $model) {
            $pk = $this->normalizeScalarForHash(data_get($model, $rowKey));

            if ($pk !== null) {
                if ($minPk === null || $pk < $minPk) {
                    $minPk = $pk;
                }

                if ($maxPk === null || $pk > $maxPk) {
                    $maxPk = $pk;
                }
            }

            if ($versionCol !== null && $versionCol !== '') {
                $ver = $this->normalizeScalarForHash(data_get($model, $versionCol));

                if ($ver !== null && ($maxVer === null || $ver > $maxVer)) {
                    $maxVer = $ver;
                }
            }
        }

        return [
            'cnt' => $models->count(),
            'min_pk' => $minPk,
            'max_pk' => $maxPk,
            'max_ver' => $maxVer,
        ];
    }

    private function resolveFingerprintVersionColumn(TableConfig $config, Model $model): ?string
    {
        if ($config->hasExplicitVersionColumn()) {
            return $config->getVersionColumn();
        }

        if ($model->usesTimestamps()) {
            $updatedAtColumn = $model->getUpdatedAtColumn();

            return is_string($updatedAtColumn) && $updatedAtColumn !== ''
                ? $updatedAtColumn
                : null;
        }

        return null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function needsRowEvaluation(
        AbstractTable $table,
        TableConfig $config,
        ?SelectionConfig $selectionConfig,
        BulkAction $action,
        DryRunConfig $dryRunConfig,
        Request $request,
    ): bool {
        if ($selectionConfig !== null && ($selectionConfig->hasSelectablePredicate() || $selectionConfig->hasClosureCohort())) {
            return true;
        }

        if ($action->hasEligiblePredicate() || $action->hasClosureCohort()) {
            return true;
        }

        if ($this->hasOverriddenAuthorizeMany($table)) {
            return true;
        }

        if ($action->hasAuthorizeMany() || $action->hasRowScopedAuthorization()) {
            return true;
        }

        if (PolicyResolver::hasRowScopedActionPolicy($action, $table, $config, $request)) {
            return true;
        }

        return $dryRunConfig->hasSkipPredicates();
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function hasOverriddenAuthorizeMany(AbstractTable $table): bool
    {
        $class = $table::class;

        return self::$overriddenAuthorizeManyCache[$class]
            ??= (new ReflectionMethod($class, 'authorizeMany'))->getDeclaringClass()->getName() !== AbstractTable::class;
    }

    /**
     * @param  array<string|int, bool>|null  $authManyMap
     */
    private function isModelAuthorizedForAction(
        Action $action,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        Model $model,
        int|string $rawId,
        bool $usesActionAuthMany,
        ?array $authManyMap,
    ): bool {
        if ($usesActionAuthMany && $authManyMap !== null) {
            $batchAuth = null;

            if (array_key_exists($rawId, $authManyMap)) {
                $batchAuth = (bool) $authManyMap[$rawId];
            } elseif (array_key_exists((string) $rawId, $authManyMap)) {
                $batchAuth = (bool) $authManyMap[(string) $rawId];
            } else {
                $modelKey = $model->getKey();

                if ($modelKey !== null && array_key_exists($modelKey, $authManyMap)) {
                    $batchAuth = (bool) $authManyMap[$modelKey];
                } else {
                    $firstKey = array_key_first($authManyMap);

                    if (is_string($firstKey) && str_starts_with($firstKey, 'tb1_')) {
                        $encodedKey = $this->rowKeyEncoders
                            ->encoder($config->getRowKeyEncoder())
                            ->encode(
                                $rawId,
                                $this->rowKeyEncoders->tableScope($table),
                                $this->rowKeyEncoders->routeScope($table),
                                $this->rowKeyEncoders->actorScope($request),
                            );

                        if (array_key_exists($encodedKey, $authManyMap)) {
                            $batchAuth = (bool) $authManyMap[$encodedKey];
                        }
                    }
                }
            }

            if ($batchAuth === false) {
                return false;
            }

            if ($batchAuth === true) {
                if (! $action->hasExplicitAuthorize() && $config->usesPolicy()) {
                    $ability = $action->getPolicyAbility();

                    if ($ability !== null) {
                        return PolicyResolver::allows($request, $config, $table, $ability, $model);
                    }
                }

                return true;
            }
        }

        return PolicyResolver::authorizeAction($action, $table, $config, $request, $model);
    }

    /**
     * @param  array<string, bool|float|int|string|null>|null  $targetCohort
     * @param  array<string, bool|float|int|string|null>|null  $expectedSelectionCohort
     * @param  array<string, bool|float|int|string|null>|null  $expectedActionCohort
     */
    private function failsCohortConstraint(
        Model $model,
        ?SelectionConfig $selectionConfig,
        Action $action,
        bool $selectAllMatching,
        ?array $targetCohort,
        ?array &$expectedSelectionCohort,
        ?array &$expectedActionCohort,
    ): bool {
        if ($selectAllMatching) {
            if ($targetCohort !== null && $targetCohort !== []) {
                if ($selectionConfig !== null && $selectionConfig->hasClosureCohort() && $selectionConfig->resolveCohort($model) !== $targetCohort) {
                    return true;
                }

                if ($action->hasClosureCohort() && $action->resolveCohort($model) !== $targetCohort) {
                    return true;
                }
            }

            return false;
        }

        if ($selectionConfig !== null && $selectionConfig->hasCohortConstraint()) {
            $resolved = $selectionConfig->resolveCohort($model);
            $expectedSelectionCohort ??= $resolved;

            if ($resolved !== $expectedSelectionCohort) {
                return true;
            }
        }

        if ($action->hasCohortConstraint()) {
            $resolved = $action->resolveCohort($model);
            $expectedActionCohort ??= $resolved;

            if ($resolved !== $expectedActionCohort) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{predicate: Closure, reason: string|Closure, code: ?string}>  $skipPredicates
     * @param  array<string, mixed>  $validatedInput
     * @return array{code: string, label: string}|null
     */
    private function evaluateCustomSkipPredicates(
        array $skipPredicates,
        Model $model,
        array $validatedInput,
        Request $request,
    ): ?array {
        foreach ($skipPredicates as $rule) {
            if (($rule['predicate'])($model, $validatedInput, $request) !== true) {
                continue;
            }

            $rawReason = $rule['reason'];
            $label = $rawReason instanceof Closure
                ? (string) ($rawReason($model, $validatedInput, $request) ?? '')
                : $rawReason;

            if ($label === '') {
                $label = trans('tabula::tabula.dry_run.reasons.ineligible');
            }

            $explicitCode = $rule['code'];

            if ($explicitCode !== null && $explicitCode !== '') {
                $code = str_starts_with($explicitCode, 'custom:') ? $explicitCode : "custom:{$explicitCode}";
            } else {
                $code = 'custom:'.substr(sha1($label), 0, 8);
            }

            return ['code' => $code, 'label' => $label];
        }

        return null;
    }

    /**
     * @param  array<string, array{code: string, label: string, count: int}>  $buckets
     */
    private function incrementSkippedBucket(array &$buckets, string $code, string $label): void
    {
        if (! isset($buckets[$code])) {
            $buckets[$code] = [
                'code' => $code,
                'label' => $label,
                'count' => 0,
            ];
        }

        $buckets[$code]['count']++;
    }

    private function updateRowHash(
        ?\HashContext $context,
        bool $enabled,
        int|string $rawId,
        string $bucketCode,
        Model $model,
        ?string $versionColumn,
    ): void {
        if (! $enabled || $context === null) {
            return;
        }

        $attributes = $model->getAttributes();
        ksort($attributes);

        $payload = json_encode([
            'id' => (string) $rawId,
            'bucket' => $bucketCode,
            'ver' => $versionColumn !== null && $versionColumn !== ''
                ? $this->normalizeScalarForHash(data_get($model, $versionColumn))
                : null,
            'attrs' => $this->canonicalizeForHash($attributes),
        ], JSON_THROW_ON_ERROR);

        hash_update($context, $payload."\n");
    }

    /**
     * @return list<int|string>|JsonResponse
     */
    private function parseAndDecodeExplicitIds(AbstractTable $table, TableConfig $config, Request $request): array|JsonResponse
    {
        $rawKeys = $request->input('keys', []);

        if (! is_array($rawKeys) || $rawKeys === []) {
            throw ValidationException::withMessages([
                'keys' => ['At least one row must be selected.'],
            ]);
        }

        $decodedIds = [];

        foreach ($rawKeys as $index => $rawToken) {
            if (! is_string($rawToken) || $rawToken === '') {
                throw ValidationException::withMessages([
                    "keys.{$index}" => ['Each selected row key must be a non-empty string.'],
                ]);
            }

            try {
                $decodedIds[] = $this->decodeRowKey($table, $config, $request, $rawToken);
            } catch (InvalidRowKeyException) {
                return $this->unauthorizedResponse($request, 'access this row');
            }
        }

        return array_values(array_unique($decodedIds));
    }

    /**
     * @return list<int|string>|JsonResponse
     */
    private function parseAndDecodeExcludedIds(AbstractTable $table, TableConfig $config, Request $request): array|JsonResponse
    {
        $excludedRaw = $request->input('excluded_keys', []);

        if ($excludedRaw !== null && ! is_array($excludedRaw)) {
            throw ValidationException::withMessages([
                'excluded_keys' => ['Excluded row keys must be an array.'],
            ]);
        }

        $excludedIds = [];

        if (is_array($excludedRaw)) {
            foreach ($excludedRaw as $index => $token) {
                if (! is_string($token) || $token === '') {
                    throw ValidationException::withMessages([
                        "excluded_keys.{$index}" => ['Each excluded row key must be a non-empty string.'],
                    ]);
                }

                try {
                    $excludedIds[] = $this->decodeRowKey($table, $config, $request, $token);
                } catch (InvalidRowKeyException) {
                    return $this->unauthorizedResponse($request, 'access this row');
                }
            }
        }

        return array_values(array_unique($excludedIds));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function runInReadOnlyTransaction(ConnectionInterface $connection, callable $callback): mixed
    {
        if (! ContainerConfig::bool('tabula.actions.dry_run.read_only_transaction', true)) {
            return $callback();
        }

        $driver = method_exists($connection, 'getDriverName')
            ? (string) $connection->getDriverName()
            : 'sqlite';

        $transactionLevel = method_exists($connection, 'transactionLevel')
            ? (int) $connection->transactionLevel()
            : 0;

        if ($transactionLevel > 0) {
            return $callback();
        }

        if ($driver === 'pgsql' && method_exists($connection, 'transaction') && method_exists($connection, 'statement')) {
            return $connection->transaction(static function () use ($connection, $callback): mixed {
                if (method_exists($connection, 'transactionLevel') && (int) $connection->transactionLevel() === 1) {
                    $connection->statement('SET TRANSACTION READ ONLY');
                }

                return $callback();
            });
        }

        if (in_array($driver, ['mysql', 'mariadb'], true) && method_exists($connection, 'transaction') && method_exists($connection, 'statement')) {
            $connection->statement('SET TRANSACTION READ ONLY');

            return $connection->transaction(
                $callback instanceof Closure ? $callback : Closure::fromCallable($callback),
            );
        }

        return $callback();
    }

    /**
     * @return array<string, mixed>
     */
    private function extractInputArray(Request $request): array
    {
        $input = $request->input('input', []);

        return is_array($input) ? $input : [];
    }

    private function canonicalizeForHash(mixed $value): mixed
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                $sorted = [];

                foreach ($value as $k => $v) {
                    $sorted[(string) $k] = $this->canonicalizeForHash($v);
                }

                ksort($sorted);

                return $sorted;
            }

            return array_map(fn (mixed $item): mixed => $this->canonicalizeForHash($item), $value);
        }

        return $this->normalizeScalarForHash($value);
    }

    private function normalizeScalarForHash(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        if ($value instanceof \UnitEnum) {
            return ScalarNormalizer::enumValue($value);
        }

        if (is_object($value)) {
            return method_exists($value, '__toString') ? (string) $value : get_debug_type($value);
        }

        return $value;
    }
}
