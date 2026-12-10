<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\BulkAction;
use Tabula\Actions\BulkEditAction;
use Tabula\Actions\CompareRowsAction;
use Tabula\Actions\DryRun\DryRunConfig;
use Tabula\Actions\DryRun\DryRunContext;
use Tabula\Actions\DryRun\DryRunImpact;
use Tabula\Actions\DryRun\DryRunResult;
use Tabula\Actions\DryRun\DryRunSkippedReason;
use Tabula\Actions\SelectionConfig;
use Tabula\Ai\DTO\AiActionAffectedItemsPage;
use Tabula\Ai\DTO\AiActionCatalog;
use Tabula\Ai\DTO\AiActionProposal;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Columns\Column;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Enums\ExecutionMode;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Filters\Filter;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Search\SearchConfig;
use Tabula\Search\SearchQueryApplier;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\CustomSummary;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\Summaries\Summarizer;
use Tabula\Support\ContainerConfig;
use Tabula\Support\SchemaColumnCache;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Read-only target resolution, per-row auth/eligibility/lock classification, masked-column-safe pagination/search,
 * deterministic state hashing, optional FEAT-02 dry-run bridge, and TOCTOU commit verification for AI actions.
 */
final class AiActionResolver
{
    /** @var array<class-string<AbstractTable<mixed>>, bool> */
    private static array $overriddenAuthorizeManyCache = [];

    public function __construct(
        private readonly TableQueryEngine $engine,
        private readonly TableRequestValidator $requestValidator,
        private readonly SearchQueryApplier $searchApplier,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly ActorResolver $actorResolver,
        private readonly PreferenceManager $preferenceManager,
        private readonly AiActionTokenCodec $tokenCodec,
        private readonly ?RowLockManager $rowLockManager = null,
        private readonly ?AiActionProposalValidator $proposalValidator = null,
    ) {}

    /**
     * Resolve a validated AI proposal into affected items, KPIs, warnings/blockers, and a signed confirmation token.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array{
     *     action: Action<mixed>,
     *     scope: 'row'|'bulk',
     *     target_mode: 'query'|'current_selection'|'context_row',
     *     target_state: TableQueryState,
     *     input_values: array<string, mixed>,
     *     checked_fields: list<string>,
     *     input_errors: array<string, list<string>>,
     *     fields: list<array<string, mixed>>,
     *     is_bulk_edit: bool,
     *     dropped_fields: list<string>,
     *     explanation: string,
     *     confidence: float,
     *     ambiguities: list<string>,
     * }  $validated
     * @param  list<string|int>  $baseIds
     * @param  list<string|int>  $baseExcludedIds
     * @param  array<string, mixed>|null  $cohort
     */
    public function resolveProposal(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        array $validated,
        array $baseIds,
        array $baseExcludedIds,
        ?array $cohort,
        string|int|null $contextRowId,
        string $promptHash,
        int $page,
        int $perPage,
        Request $request,
        ?AiTokenUsage $usage = null,
    ): AiActionProposal {
        if ($table->dataSource() !== null) {
            throw AiProposalException::dataSourceUnsupported();
        }

        $action = $validated['action'];
        $scope = $validated['scope'];
        $targetMode = $validated['target_mode'];
        $targetState = $validated['target_state'];

        $effectiveBaseIds = match (true) {
            $targetMode === 'current_selection' => $baseIds,
            $targetMode === 'context_row' && $contextRowId !== null && $scope === 'bulk' => [$contextRowId],
            default => [],
        };
        $effectiveBaseExcludedIds = $targetMode === 'current_selection' ? $baseExcludedIds : [];
        $effectiveInputCohort = $targetMode === 'current_selection' ? $cohort : null;
        $selectionMode = $this->determineSelectionMode($scope, $targetMode, $effectiveBaseIds, $contextRowId);

        $resolved = $this->evaluateAndBuildPage(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            action: $action,
            scope: $scope,
            targetMode: $targetMode,
            selectionMode: $selectionMode,
            targetState: $targetState,
            baseIds: $effectiveBaseIds,
            baseExcludedIds: $effectiveBaseExcludedIds,
            cohort: $effectiveInputCohort,
            contextRowId: $contextRowId,
            inputValues: $validated['input_values'],
            isBulkEdit: $validated['is_bulk_edit'],
            page: $page,
            perPage: $perPage,
            search: '',
            request: $request,
            includeAffectedItems: true,
            strictExplicitKeysExistence: true,
        );

        $ttl = $aiConfig->getActionTokenTtlSeconds();
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $now->addSeconds($ttl);

        $token = $this->mintToken(
            table: $table,
            config: $config,
            action: $action,
            scope: $scope,
            targetMode: $targetMode,
            selectionMode: $selectionMode,
            targetState: $targetState,
            baseIds: $effectiveBaseIds,
            baseExcludedIds: $effectiveBaseExcludedIds,
            cohort: $resolved['effective_cohort'],
            contextRowId: $contextRowId,
            inputValues: $validated['input_values'],
            isBulkEdit: $validated['is_bulk_edit'],
            promptHash: $promptHash,
            eligibleCount: $resolved['eligible_count'],
            stateHash: $resolved['state_hash'],
            rowCandidates: $resolved['row_candidates'],
            lockedHoldersById: $resolved['locked_holders_by_id'],
            hasInputDependentRules: $resolved['has_input_dependent_rules'],
            impactToken: $resolved['impact_token'],
            requiresDangerAck: $action->requiresAiDangerConfirm($aiConfig),
            dangerConfirmPhrase: $action->getAiDangerConfirmPhrase(),
            canExecute: $resolved['can_execute'],
            issuedAt: $now->getTimestamp(),
            expiresAt: $expiresAt->getTimestamp(),
            request: $request,
        );

        $requiresRowChoice = $scope === 'row' && $resolved['eligible_count'] > 1;
        $firstPageFields = $scope === 'row' && $resolved['first_row'] instanceof Model
            ? $action->resolveFieldsForTable($table, $request, $resolved['first_row'])
            : $validated['fields'];

        return new AiActionProposal(
            proposalId: (string) Str::ulid(),
            actionKey: $action->getKey(),
            actionLabel: $action->getLabel(null, $request),
            actionDescription: $action->getAiDescription(),
            actionVariant: $action->getVariant()->value,
            scope: $scope,
            isBulkEdit: $validated['is_bulk_edit'],
            fields: $firstPageFields,
            confirm: $action->getConfirm()?->toArray(),
            targetMode: $targetMode,
            selectionMode: $selectionMode,
            explanation: $validated['explanation'],
            confidence: $validated['confidence'],
            ambiguities: $validated['ambiguities'],
            droppedFields: $validated['dropped_fields'],
            inputValues: $validated['input_values'],
            checkedFields: $validated['checked_fields'],
            inputErrors: $validated['input_errors'],
            hasInputDependentRules: $resolved['has_input_dependent_rules'],
            requiresDangerAck: $action->requiresAiDangerConfirm($aiConfig),
            dangerConfirmPhrase: $action->getAiDangerConfirmPhrase(),
            requiresRowChoice: $requiresRowChoice,
            canExecute: $resolved['can_execute'],
            willQueue: $resolved['will_queue'],
            eligibleCount: $resolved['eligible_count'],
            skippedCount: $resolved['skipped_count'],
            skippedReasons: $resolved['skipped_reasons'],
            impacts: $resolved['impacts'],
            warnings: $resolved['warnings'],
            blockers: $resolved['blockers'],
            affectedItems: $resolved['affected_items'],
            aiActionToken: $token,
            impactToken: $resolved['impact_token'],
            expiresAt: $expiresAt->toIso8601ZuluString(),
            stateHash: $resolved['state_hash'],
            usage: $usage,
        );
    }

    /**
     * Paginate, search, or zero-LLM refresh affected items for an existing tb_ai_act_... token.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>|null  $rawInput
     * @param  list<string>|null  $excludedKeys
     * @return array<string, mixed>
     */
    public function listItems(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiActionCatalogBuilder $catalogBuilder,
        Request $request,
        string $token,
        AiActionCatalog $catalog,
        int $page,
        int $perPage,
        string $search,
        bool $refresh,
        ?array $rawInput = null,
        ?array $excludedKeys = null,
        ?string $selectedRowKey = null,
    ): array {
        if ($table->dataSource() !== null) {
            throw AiProposalException::dataSourceUnsupported();
        }

        $actorId = $this->actorResolver->resolve($request);
        $tenantScope = $this->preferenceManager->resolveTenantScope($request);
        $routeScope = AiActionTokenCodec::resolveTableRouteScope($table);

        $tokenPayload = $this->tokenCodec->decodeForCatalog(
            token: $token,
            actorId: $actorId,
            tenantScope: $tenantScope,
            tableName: $table->name(),
            routeScope: $routeScope,
            catalog: $catalog,
            allowRefreshGrace: $refresh,
        );

        $scope = (string) ($tokenPayload['scope'] ?? 'bulk');
        $actionKey = (string) ($tokenPayload['action'] ?? '');

        if (! in_array($scope, ['row', 'bulk'], true)) {
            throw AiProposalException::invalidToken();
        }

        $action = $catalogBuilder->findCallableAction($table, $config, $request, $actionKey, $scope);

        if ($action === null || ! $action->isAiCallable() || ! PolicyResolver::authorizeAction($action, $table, $config, $request, null)) {
            throw AiProposalException::actionNotAllowed();
        }

        $targetMode = (string) ($tokenPayload['target_mode'] ?? 'query');
        $selectionMode = (string) ($tokenPayload['selection_mode'] ?? 'matching');
        /** @var list<string|int> $baseIds */
        $baseIds = is_array($tokenPayload['base_ids'] ?? null) ? array_values($tokenPayload['base_ids']) : [];
        /** @var list<string|int> $baseExcludedIds */
        $baseExcludedIds = is_array($tokenPayload['base_excluded_ids'] ?? null) ? array_values($tokenPayload['base_excluded_ids']) : [];
        /** @var array<string, mixed>|null $cohort */
        $cohort = is_array($tokenPayload['cohort'] ?? null) ? $tokenPayload['cohort'] : null;
        $rawContextId = $tokenPayload['context_id'] ?? null;
        $contextRowId = (is_int($rawContextId) || (is_string($rawContextId) && $rawContextId !== '')) ? $rawContextId : null;

        /** @var array<string, mixed> $storedState */
        $storedState = is_array($tokenPayload['target_state'] ?? null) ? $tokenPayload['target_state'] : [];
        $targetState = $this->rehydrateTargetState($table, $config, $storedState, $request);

        /** @var array<string, mixed> $effectiveRawInput */
        $effectiveRawInput = $rawInput ?? (is_array($tokenPayload['input_values'] ?? null) ? $tokenPayload['input_values'] : []);
        $validatedInputInfo = $this->sanitizeInputForItems($action, $effectiveRawInput, $table, $request);

        if (! $refresh) {
            $pageOnly = $this->fetchPaginatedItemsOnly(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                action: $action,
                scope: $scope,
                targetMode: $targetMode,
                selectionMode: $selectionMode,
                targetState: $targetState,
                baseIds: $baseIds,
                baseExcludedIds: $baseExcludedIds,
                cohort: $cohort,
                contextRowId: $contextRowId,
                inputValues: $validatedInputInfo['input_values'],
                isBulkEdit: $action instanceof BulkEditAction,
                page: $page,
                perPage: $perPage,
                search: $search,
                request: $request,
            );

            return [
                'affected_items' => $pageOnly->toArray(),
            ];
        }

        $encoder = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder());
        $tableScope = $this->rowKeyEncoders->tableScope($table);
        $keyRouteScope = $this->rowKeyEncoders->routeScope($table);
        $actorScope = $this->rowKeyEncoders->actorScope($request);

        /** @var array<string, string|int> $decodedExcludedByKey */
        $decodedExcludedByKey = [];

        if ($excludedKeys !== null) {
            foreach ($excludedKeys as $rawExKey) {
                $cleanExKey = trim((string) $rawExKey);

                if ($cleanExKey === '' || array_key_exists($cleanExKey, $decodedExcludedByKey)) {
                    continue;
                }

                try {
                    $decodedExcludedByKey[$cleanExKey] = $encoder->decode($cleanExKey, $tableScope, $keyRouteScope, $actorScope);
                } catch (InvalidRowKeyException) {
                    throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
                }
            }
        }

        $decodedSelectedRowId = null;

        if ($selectedRowKey !== null && trim($selectedRowKey) !== '') {
            try {
                $decodedSelectedRowId = $encoder->decode(trim($selectedRowKey), $tableScope, $keyRouteScope, $actorScope);
            } catch (InvalidRowKeyException) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }
        }

        $resolved = $this->evaluateAndBuildPage(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            action: $action,
            scope: $scope,
            targetMode: $targetMode,
            selectionMode: $selectionMode,
            targetState: $targetState,
            baseIds: $baseIds,
            baseExcludedIds: $baseExcludedIds,
            cohort: $cohort,
            contextRowId: $contextRowId,
            inputValues: $validatedInputInfo['input_values'],
            isBulkEdit: $action instanceof BulkEditAction,
            page: $page,
            perPage: $perPage,
            search: $search,
            request: $request,
            includeAffectedItems: true,
            strictExplicitKeysExistence: false,
        );

        $ttl = $aiConfig->getActionTokenTtlSeconds();
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $now->addSeconds($ttl);

        $freshToken = $this->mintToken(
            table: $table,
            config: $config,
            action: $action,
            scope: $scope,
            targetMode: $targetMode,
            selectionMode: $selectionMode,
            targetState: $targetState,
            baseIds: $baseIds,
            baseExcludedIds: $baseExcludedIds,
            cohort: $resolved['effective_cohort'],
            contextRowId: $contextRowId,
            inputValues: $validatedInputInfo['input_values'],
            isBulkEdit: $action instanceof BulkEditAction,
            promptHash: (string) ($tokenPayload['prompt_hash'] ?? ''),
            eligibleCount: $resolved['eligible_count'],
            stateHash: $resolved['state_hash'],
            rowCandidates: $resolved['row_candidates'],
            lockedHoldersById: $resolved['locked_holders_by_id'],
            hasInputDependentRules: $resolved['has_input_dependent_rules'],
            impactToken: $resolved['impact_token'],
            requiresDangerAck: $action->requiresAiDangerConfirm($aiConfig),
            dangerConfirmPhrase: $action->getAiDangerConfirmPhrase(),
            canExecute: $resolved['can_execute'],
            issuedAt: $now->getTimestamp(),
            expiresAt: $expiresAt->getTimestamp(),
            request: $request,
        );

        $response = [
            'affected_items' => $resolved['affected_items']->toArray(),
            'ai_action_token' => $freshToken,
            'impact_token' => $resolved['impact_token'],
            'expires_at' => $expiresAt->toIso8601ZuluString(),
            'state_hash' => $resolved['state_hash'],
            'eligible_count' => $resolved['eligible_count'],
            'skipped_count' => $resolved['skipped_count'],
            'skipped_reasons' => $resolved['skipped_reasons'],
            'impacts' => $resolved['impacts'],
            'warnings' => $resolved['warnings'],
            'blockers' => $resolved['blockers'],
            'input_errors' => $validatedInputInfo['input_errors'],
            'can_execute' => $resolved['can_execute'],
            'will_queue' => $resolved['will_queue'],
        ];

        if ($excludedKeys !== null) {
            $response['excluded_keys'] = $scope === 'bulk'
                ? $this->pruneExcludedKeysAgainstResolved($table, $config, $resolved, $decodedExcludedByKey)
                : [];
        }

        if ($decodedSelectedRowId !== null) {
            $response['selected_row_valid'] = $scope === 'row'
                && isset($resolved['row_candidates'][hash('sha256', (string) $decodedSelectedRowId)]);
        }

        return $response;
    }

    /**
     * Re-evaluate base state on POST /action commit to enforce zero TOCTOU drift before any mutation.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $tokenPayload
     * @param  array<string, mixed>  $rawInput
     * @return array{
     *     target_state: TableQueryState,
     *     selection_mode: string,
     *     base_ids: list<string|int>,
     *     base_excluded_ids: list<string|int>,
     *     cohort: array<string, mixed>|null,
     *     eligible_count: int,
     *     used_row_scan: bool,
     *     eligible_ids: list<string|int>|null,
     *     base_query: Builder<Model>,
     * }
     */
    public function verifyBulkTokenStateForCommit(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Action $action,
        array $tokenPayload,
        array $rawInput,
        Request $request,
    ): array {
        if ($table->dataSource() !== null) {
            throw AiProposalException::dataSourceUnsupported();
        }

        $targetMode = (string) ($tokenPayload['target_mode'] ?? 'query');
        $selectionMode = (string) ($tokenPayload['selection_mode'] ?? 'matching');
        /** @var list<string|int> $baseIds */
        $baseIds = is_array($tokenPayload['base_ids'] ?? null) ? array_values($tokenPayload['base_ids']) : [];
        /** @var list<string|int> $baseExcludedIds */
        $baseExcludedIds = is_array($tokenPayload['base_excluded_ids'] ?? null) ? array_values($tokenPayload['base_excluded_ids']) : [];
        /** @var array<string, mixed>|null $cohort */
        $cohort = is_array($tokenPayload['cohort'] ?? null) ? $tokenPayload['cohort'] : null;
        $rawContextId = $tokenPayload['context_id'] ?? null;
        $contextRowId = (is_int($rawContextId) || (is_string($rawContextId) && $rawContextId !== '')) ? $rawContextId : null;

        /** @var array<string, mixed> $storedState */
        $storedState = is_array($tokenPayload['target_state'] ?? null) ? $tokenPayload['target_state'] : [];
        $targetState = $this->rehydrateTargetState($table, $config, $storedState, $request);

        $expectedQueryHash = $this->hashState($targetState);

        if (! hash_equals((string) ($tokenPayload['query_hash'] ?? ''), $expectedQueryHash)) {
            throw AiProposalException::invalidToken(reason: 'query_hash_mismatch');
        }

        $validatedInput = $this->sanitizeInputForItems($action, $rawInput, $table, $request);

        $live = $this->evaluateAndBuildPage(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            action: $action,
            scope: 'bulk',
            targetMode: $targetMode,
            selectionMode: $selectionMode,
            targetState: $targetState,
            baseIds: $baseIds,
            baseExcludedIds: $baseExcludedIds,
            cohort: $cohort,
            contextRowId: $contextRowId,
            inputValues: $validatedInput['input_values'],
            isBulkEdit: $action instanceof BulkEditAction,
            page: 1,
            perPage: 1,
            search: '',
            request: $request,
            includeAffectedItems: false,
            strictExplicitKeysExistence: false,
        );

        $expectedEligibleCount = (int) ($tokenPayload['eligible_count'] ?? -1);
        $expectedStateHash = (string) ($tokenPayload['state_hash'] ?? '');

        if ($live['eligible_count'] !== $expectedEligibleCount || $expectedStateHash === '' || ! hash_equals($expectedStateHash, $live['state_hash'])) {
            $newHolder = $this->findNewlyLockedHolder($tokenPayload, $live['locked_holders_by_id']);

            if ($newHolder !== null) {
                throw AiProposalException::rowLocked($newHolder);
            }
        }

        if ($live['eligible_count'] !== $expectedEligibleCount) {
            throw AiProposalException::selectionDrift(
                expectedCount: $expectedEligibleCount,
                actualCount: $live['eligible_count'],
                driftReason: 'count_changed',
            );
        }

        if ($expectedStateHash === '' || ! hash_equals($expectedStateHash, $live['state_hash'])) {
            throw AiProposalException::selectionDrift(
                expectedCount: $expectedEligibleCount,
                actualCount: $live['eligible_count'],
                driftReason: 'state_changed',
            );
        }

        return [
            'target_state' => $targetState,
            'selection_mode' => $selectionMode,
            'base_ids' => $baseIds,
            'base_excluded_ids' => $baseExcludedIds,
            'cohort' => $live['effective_cohort'] ?? $cohort,
            'eligible_count' => $live['eligible_count'],
            'used_row_scan' => $live['used_row_scan'],
            'eligible_ids' => $live['eligible_ids'],
            'base_query' => $live['base_query'],
        ];
    }

    public function computeRowFingerprint(Model $model, TableConfig $config): string
    {
        $attrs = $model->getAttributes();
        ksort($attrs);
        $normalized = [];

        foreach ($attrs as $key => $val) {
            if ($val instanceof DateTimeInterface) {
                $normalized[(string) $key] = CarbonImmutable::instance($val)->utc()->toIso8601String();
            } elseif (is_object($val)) {
                $normalized[(string) $key] = method_exists($val, '__toString') ? (string) $val : get_debug_type($val);
            } else {
                $normalized[(string) $key] = $val;
            }
        }

        $rowKeyCol = $config->getRowKey();
        $pk = $model->getAttribute($rowKeyCol) ?? $model->getKey();

        return substr(hash('sha256', json_encode([
            'pk' => is_scalar($pk) ? (string) $pk : '',
            'attrs' => $normalized,
        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)), 0, 32);
    }

    /**
     * @param  array<string, mixed>  $rawInput
     */
    public function computeInputHash(Action $action, array $rawInput): string
    {
        $normalized = $rawInput;

        if ($action instanceof BulkEditAction
            && array_key_exists('fields', $rawInput)
            && is_array($rawInput['fields'])
            && count($rawInput) === 1
        ) {
            $normalized = $rawInput['fields'];
        }

        $sorted = $this->sortRecursive($normalized);

        return hash('sha256', json_encode($sorted, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  'row'|'bulk'  $scope
     * @param  list<string|int>  $baseIds
     * @param  list<string|int>  $baseExcludedIds
     * @param  array<string, mixed>|null  $cohort
     * @param  array<string, mixed>  $inputValues
     * @return array{
     *     eligible_count: int,
     *     skipped_count: int,
     *     skipped_reasons: list<array{code: string, label: string, count: int}>,
     *     impacts: list<array{key: string, label: string, value: mixed, format: 'number'|'money'|'text'|'percent', currency?: string, in_cents?: bool, tone?: 'neutral'|'info'|'warning'|'danger'}>,
     *     warnings: list<array{code: string, message: string}>,
     *     blockers: list<array{code: string, message: string}>,
     *     affected_items: AiActionAffectedItemsPage,
     *     can_execute: bool,
     *     will_queue: bool,
     *     state_hash: string,
     *     row_candidates: array<string, string>,
     *     locked_holders_by_id: array<string, array{user_id: string|int, name: string, expires_at: string}>,
     *     effective_cohort: array<string, mixed>|null,
     *     has_input_dependent_rules: bool,
     *     impact_token: string|null,
     *     used_row_scan: bool,
     *     eligible_ids: list<string|int>|null,
     *     base_query: Builder<Model>,
     *     first_row: Model|null,
     * }
     */
    private function evaluateAndBuildPage(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Action $action,
        string $scope,
        string $targetMode,
        string $selectionMode,
        TableQueryState $targetState,
        array $baseIds,
        array $baseExcludedIds,
        ?array $cohort,
        string|int|null $contextRowId,
        array $inputValues,
        bool $isBulkEdit,
        int $page,
        int $perPage,
        string $search,
        Request $request,
        bool $includeAffectedItems,
        bool $strictExplicitKeysExistence,
    ): array {
        $builder = TableBuilder::resolve($table, $config, $request);
        $colContext = self::resolveSafeSearchContext($builder, $config, $aiConfig, $request, $action);
        $previewColumns = $colContext['preview_columns'];
        $safeSearchVisibleColumns = $colContext['search_visible_columns'];
        $hiddenSearchColumnKeys = $colContext['hidden_search_keys'];

        $allVisibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        $queryContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: $targetState,
            request: $request,
            visibleColumns: $safeSearchVisibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'action',
        );

        $baseQuery = $this->buildTargetQuery(
            table: $table,
            config: $config,
            queryContext: $queryContext,
            action: $action,
            targetMode: $targetMode,
            selectionMode: $selectionMode,
            baseIds: $baseIds,
            baseExcludedIds: $baseExcludedIds,
            cohort: $cohort,
            contextRowId: $contextRowId,
            hiddenSearchColumnKeys: $hiddenSearchColumnKeys,
            applyMissingExplicitKeysGuard: $strictExplicitKeysExistence,
        );

        $connection = $baseQuery->getConnection();
        $readOnlyTxn = ContainerConfig::bool('tabula.ai.actions.read_only_transaction', true);

        return $this->runReadOnlyWithTimeout(
            connection: $connection,
            config: $config,
            tableClass: $table::class,
            useReadOnlyTransaction: $readOnlyTxn,
            callback: function () use (
                $table,
                $config,
                $aiConfig,
                $action,
                $scope,
                $cohort,
                $inputValues,
                $page,
                $perPage,
                $search,
                $request,
                $includeAffectedItems,
                $previewColumns,
                $allVisibleColumns,
                $safeSearchVisibleColumns,
                $hiddenSearchColumnKeys,
                $queryContext,
                $baseQuery,
            ): array {
                $rowKeyCol = $config->getRowKey();
                $model = $baseQuery->getModel();
                $qualifiedKey = $model->qualifyColumn($rowKeyCol);
                $selectionConfig = $config->getSelectionConfig();

                $dryRunMeta = $this->inspectDryRunConfig($action);
                $hasInputDependentRules = $dryRunMeta['has_input_dependent_rules'];
                $checkLocks = $config->usesLockOnEdit() && $config->shouldBlockOtherEditors() && $this->rowLockManager !== null;

                $requiresRowScan = $scope === 'row'
                    || $action->hasAuthorizeMany()
                    || $this->tableHasOverriddenAuthorizeMany($table)
                    || $action->hasEligiblePredicate()
                    || ($selectionConfig !== null && ($selectionConfig->hasSelectablePredicate() || $selectionConfig->hasClosureCohort()))
                    || $action->hasClosureCohort()
                    || $checkLocks
                    || $this->actionRequiresPerRowPolicyCheck($action, $table, $config, $request)
                    || ($scope === 'bulk' && (($selectionConfig?->hasCohortConstraint() ?? false) || $action->hasCohortConstraint()))
                    || $dryRunMeta['requires_row_scan'];

                $maxAffectedRows = $aiConfig->getMaxActionAffectedRows();
                $maxRowCandidates = ContainerConfig::int('tabula.ai.actions.max_row_candidates', 200, min: 1);

                $eligibleCount = 0;
                $skippedCount = 0;
                $skipBuckets = [];
                $isCapped = false;
                $effectiveCohort = $cohort;
                $rowCandidates = [];
                $lockedHoldersById = [];
                $firstRow = null;
                $eligibleIds = null;
                $matchedModelsForDryRun = null;

                if ($requiresRowScan) {
                    $eligibleIds = [];
                    $matchedModelsForDryRun = new EloquentCollection;
                    $hashCtx = hash_init('sha256');
                    $scannedCount = 0;
                    $pageModels = [];
                    $offsetStart = ($page - 1) * $perPage;
                    $offsetEnd = $offsetStart + $perPage;
                    $capturePageDirectly = $includeAffectedItems && trim($search) === '';
                    $rowCandidatesOverflow = false;

                    (clone $baseQuery)->chunkById(
                        max(1, $action->getChunkSize()),
                        function (EloquentCollection $chunk) use (
                            $table,
                            $config,
                            $action,
                            $scope,
                            $selectionConfig,
                            $queryContext,
                            $request,
                            $rowKeyCol,
                            $checkLocks,
                            $dryRunMeta,
                            $inputValues,
                            $maxAffectedRows,
                            $maxRowCandidates,
                            $capturePageDirectly,
                            $offsetStart,
                            $offsetEnd,
                            &$scannedCount,
                            &$isCapped,
                            &$eligibleCount,
                            &$skippedCount,
                            &$skipBuckets,
                            &$effectiveCohort,
                            &$rowCandidates,
                            &$lockedHoldersById,
                            &$rowCandidatesOverflow,
                            &$firstRow,
                            &$eligibleIds,
                            &$matchedModelsForDryRun,
                            &$pageModels,
                            $hashCtx,
                        ): bool {
                            $remainingBudget = $maxAffectedRows - $scannedCount;

                            if ($remainingBudget <= 0) {
                                $isCapped = true;

                                return false;
                            }

                            if ($chunk->count() > $remainingBudget) {
                                $chunk = $chunk->take($remainingBudget)->values();
                                $truncatedThisChunk = true;
                            } else {
                                $truncatedThisChunk = false;
                            }

                            $scannedCount += $chunk->count();

                            $table->afterPaginate($chunk, $queryContext);
                            $table->authorizeMany($chunk, $request);

                            $batchAuthMap = $action->hasAuthorizeMany()
                                ? $action->evaluateAuthorizeMany($request, $chunk)
                                : null;

                            $authorizedModels = [];
                            $authorizedIds = [];

                            foreach ($chunk as $chunkModel) {
                                $rawId = $chunkModel->getAttribute($rowKeyCol) ?? $chunkModel->getKey();
                                $authorized = true;

                                if ($batchAuthMap !== null) {
                                    $authorized = (bool) ($batchAuthMap[$rawId] ?? $batchAuthMap[(string) $rawId] ?? false);
                                }

                                if ($authorized && ! PolicyResolver::authorizeAction($action, $table, $config, $request, $chunkModel)) {
                                    $authorized = false;
                                }

                                if (! $authorized) {
                                    $skippedCount++;
                                    $this->recordSkipReason($skipBuckets, 'unauthorized', trans('tabula::tabula.ai.actions.skipped_unauthorized'));

                                    continue;
                                }

                                $authorizedModels[] = $chunkModel;
                                $authorizedIds[] = $rawId;
                            }

                            $lockMap = ($checkLocks && $authorizedIds !== [])
                                ? $this->rowLockManager->locksForRows($table->name(), $authorizedIds, $request)
                                : [];

                            foreach ($authorizedModels as $chunkModel) {
                                $rawId = $chunkModel->getAttribute($rowKeyCol) ?? $chunkModel->getKey();

                                if ($checkLocks && ($lockMap[(string) $rawId] ?? null) !== null) {
                                    $lockedHoldersById[(string) $rawId] = $lockMap[(string) $rawId];
                                    $skippedCount++;
                                    $this->recordSkipReason($skipBuckets, 'row_locked', trans('tabula::tabula.ai.actions.skipped_row_locked'));

                                    continue;
                                }

                                if ($scope === 'bulk' && $selectionConfig !== null && ! $selectionConfig->isRowSelectable($chunkModel, $request)) {
                                    $skippedCount++;
                                    $this->recordSkipReason($skipBuckets, 'not_selectable', trans('tabula::tabula.ai.actions.skipped_not_selectable'));

                                    continue;
                                }

                                if (! $action->isRowEligible($chunkModel, $request)) {
                                    $skippedCount++;
                                    $this->recordSkipReason($skipBuckets, 'ineligible', $action->getIneligibleReason($chunkModel, $request));

                                    continue;
                                }

                                if ($scope === 'bulk' && (($selectionConfig?->hasCohortConstraint() ?? false) || $action->hasCohortConstraint())) {
                                    $rowCohort = $this->resolveCombinedRowCohort($chunkModel, $selectionConfig, $action);

                                    if ($effectiveCohort === null) {
                                        if ($rowCohort !== []) {
                                            $effectiveCohort = $rowCohort;
                                        }
                                    } elseif (! $this->cohortsMatch($effectiveCohort, $rowCohort)) {
                                        $skippedCount++;
                                        $this->recordSkipReason(
                                            $skipBuckets,
                                            'cohort_excluded',
                                            $action->getMatchReason() ?? $selectionConfig?->getMatchReason() ?? trans('tabula::tabula.ai.actions.skipped_cohort_excluded'),
                                        );

                                        continue;
                                    }
                                }

                                $drySkip = $this->evaluateDryRunSkip($dryRunMeta['config'], $chunkModel, $inputValues, $request);

                                if ($drySkip !== null) {
                                    $skippedCount++;
                                    $this->recordSkipReason($skipBuckets, 'dry_run_skip', $drySkip);

                                    continue;
                                }

                                $fingerprint = $this->computeRowFingerprint($chunkModel, $config);
                                hash_update($hashCtx, (string) $rawId.'|'.$fingerprint."\n");

                                if ($firstRow === null) {
                                    $firstRow = $chunkModel;
                                }

                                if ($scope === 'row' && ! $rowCandidatesOverflow) {
                                    if (count($rowCandidates) < $maxRowCandidates) {
                                        $rowCandidates[hash('sha256', (string) $rawId)] = $fingerprint;
                                    } else {
                                        $rowCandidates = [];
                                        $rowCandidatesOverflow = true;
                                    }
                                }

                                if ($capturePageDirectly && $eligibleCount >= $offsetStart && $eligibleCount < $offsetEnd) {
                                    $pageModels[] = $chunkModel;
                                }

                                $eligibleIds[] = $rawId;
                                $eligibleCount++;

                                if ($dryRunMeta['config'] !== null && $matchedModelsForDryRun->count() < $maxAffectedRows) {
                                    $matchedModelsForDryRun->push($chunkModel);
                                }
                            }

                            if ($truncatedThisChunk) {
                                $isCapped = true;

                                return false;
                            }

                            return true;
                        },
                        $qualifiedKey,
                        $rowKeyCol,
                    );

                    if ($isCapped) {
                        // Confirm there actually are rows beyond the cap (vs exactly hitting maxAffectedRows).
                        $exactCount = (int) (clone $baseQuery)->limit($maxAffectedRows + 1)->toBase()->getCountForPagination();
                        $isCapped = $exactCount > $maxAffectedRows;
                    }

                    $dryEval = $this->evaluateDryRunBridge(
                        dryRunConfig: $dryRunMeta['config'],
                        table: $table,
                        config: $config,
                        action: $action,
                        baseQuery: $baseQuery,
                        qualifiedKey: $qualifiedKey,
                        eligibleIds: $eligibleIds,
                        matchedModels: $matchedModelsForDryRun,
                        eligibleCount: $eligibleCount,
                        skippedCount: $skippedCount,
                        skippedReasons: array_values($skipBuckets),
                        willQueue: $scope === 'bulk' && $this->shouldQueueBulk($action, $eligibleCount),
                        visibleColumns: $allVisibleColumns,
                        inputValues: $inputValues,
                        request: $request,
                    );

                    $stateHash = hash_final($hashCtx);

                    if ($dryEval['impacts'] !== []) {
                        $stateHash = hash('sha256', $stateHash.'|'.json_encode($dryEval['impacts'], JSON_THROW_ON_ERROR));
                    }

                    if ($includeAffectedItems) {
                        if (trim($search) !== '') {
                            $affectedItems = $this->fetchSearchedRowScanPage(
                                table: $table,
                                config: $config,
                                aiConfig: $aiConfig,
                                action: $action,
                                scope: $scope,
                                selectionConfig: $selectionConfig,
                                baseQuery: $baseQuery,
                                queryContext: $queryContext,
                                safeSearchVisibleColumns: $safeSearchVisibleColumns,
                                hiddenSearchColumnKeys: $hiddenSearchColumnKeys,
                                previewColumns: $previewColumns,
                                effectiveCohort: $effectiveCohort,
                                dryRunConfig: $dryRunMeta['config'],
                                inputValues: $inputValues,
                                checkLocks: $checkLocks,
                                page: $page,
                                perPage: $perPage,
                                search: $search,
                                request: $request,
                            );
                        } else {
                            $affectedItems = $this->buildAffectedItemsPage(
                                table: $table,
                                config: $config,
                                previewColumns: $previewColumns,
                                models: $pageModels,
                                total: $eligibleCount,
                                page: $page,
                                perPage: $perPage,
                                search: '',
                                request: $request,
                            );
                        }
                    } else {
                        $affectedItems = new AiActionAffectedItemsPage([], [], $page, $perPage, $eligibleCount, max(1, (int) ceil(max(1, $eligibleCount) / $perPage)), $search, false);
                    }
                } else {
                    // sql_exact fast path: aggregate digest + paginated slice without hydrating all models
                    $selects = [
                        'COUNT(*) as agg_count',
                        "MIN({$this->wrapQualified($baseQuery, $qualifiedKey)}) as agg_min_id",
                        "MAX({$this->wrapQualified($baseQuery, $qualifiedKey)}) as agg_max_id",
                    ];

                    $versionCol = $config->getVersionColumn();
                    $hasVersionCol = $versionCol !== null
                        && SchemaColumnCache::nullable($baseQuery->getConnection(), $model->getTable(), $versionCol) !== null;

                    if ($hasVersionCol) {
                        $qualifiedVersion = $model->qualifyColumn($versionCol);
                        $selects[] = "MAX({$this->wrapQualified($baseQuery, $qualifiedVersion)}) as agg_max_ver";
                    }

                    $aggRow = (clone $baseQuery)->toBase()->selectRaw(implode(', ', $selects))->first();
                    $eligibleCount = (int) ($aggRow->agg_count ?? 0);

                    if ($eligibleCount > $maxAffectedRows) {
                        $isCapped = true;
                    }

                    $dryEval = $this->evaluateDryRunBridge(
                        dryRunConfig: $dryRunMeta['config'],
                        table: $table,
                        config: $config,
                        action: $action,
                        baseQuery: $baseQuery,
                        qualifiedKey: $qualifiedKey,
                        eligibleIds: null,
                        matchedModels: null,
                        eligibleCount: $eligibleCount,
                        skippedCount: 0,
                        skippedReasons: [],
                        willQueue: $scope === 'bulk' && $this->shouldQueueBulk($action, $eligibleCount),
                        visibleColumns: $allVisibleColumns,
                        inputValues: $inputValues,
                        request: $request,
                    );

                    $digestPayload = [
                        'count' => $eligibleCount,
                        'min_id' => $aggRow->agg_min_id ?? null,
                        'max_id' => $aggRow->agg_max_id ?? null,
                        'max_ver' => $hasVersionCol ? ($aggRow->agg_max_ver ?? null) : null,
                        'impacts' => $dryEval['impacts'],
                    ];
                    $stateHash = hash('sha256', json_encode($digestPayload, JSON_THROW_ON_ERROR));

                    if ($includeAffectedItems) {
                        $searchQuery = clone $baseQuery;
                        $trimmedSearch = trim($search);
                        $listTotal = $eligibleCount;

                        if ($trimmedSearch !== '') {
                            $this->applySafeModalSearch(
                                searchQuery: $searchQuery,
                                table: $table,
                                search: $trimmedSearch,
                                safeSearchVisibleColumns: $safeSearchVisibleColumns,
                                searchQueryContext: $queryContext,
                                hiddenSearchColumnKeys: $hiddenSearchColumnKeys,
                            );
                            $listTotal = (int) (clone $searchQuery)->toBase()->getCountForPagination();
                        }

                        /** @var EloquentCollection<int, Model> $slice */
                        $slice = (clone $searchQuery)
                            ->orderBy($qualifiedKey, 'asc')
                            ->forPage($page, $perPage)
                            ->get();

                        if ($slice->isNotEmpty()) {
                            $table->afterPaginate($slice, $queryContext);
                            $table->authorizeMany($slice, $request);
                            $firstRow = $slice->first();
                        }

                        $affectedItems = $this->buildAffectedItemsPage(
                            table: $table,
                            config: $config,
                            previewColumns: $previewColumns,
                            models: $slice->all(),
                            total: $listTotal,
                            page: $page,
                            perPage: $perPage,
                            search: $trimmedSearch,
                            request: $request,
                        );
                    } else {
                        $affectedItems = new AiActionAffectedItemsPage([], [], $page, $perPage, $eligibleCount, max(1, (int) ceil(max(1, $eligibleCount) / $perPage)), $search, false);
                    }
                }

                $willQueue = $scope === 'bulk' && $this->shouldQueueBulk($action, $eligibleCount);

                $blockers = [];

                if ($eligibleCount === 0) {
                    $blockers[] = [
                        'code' => 'no_eligible_rows',
                        'message' => trans('tabula::tabula.ai.actions.no_eligible_rows'),
                    ];
                }

                if ($isCapped) {
                    $blockers[] = [
                        'code' => 'affected_items_capped',
                        'message' => trans('tabula::tabula.ai.actions.affected_items_capped', ['max' => $maxAffectedRows]),
                    ];
                }

                if ($scope === 'row' && $eligibleCount > $maxRowCandidates) {
                    $blockers[] = [
                        'code' => 'too_many_row_candidates',
                        'message' => trans('tabula::tabula.ai.actions.too_many_row_candidates', [
                            'count' => $eligibleCount,
                            'max' => $maxRowCandidates,
                        ]),
                    ];
                }

                if ($scope === 'bulk' && $eligibleCount > $action->getMaxRecords()) {
                    $blockers[] = [
                        'code' => 'max_records_exceeded',
                        'message' => trans('tabula::tabula.ai.actions.max_records_exceeded', [
                            'count' => $eligibleCount,
                            'max' => $action->getMaxRecords(),
                        ]),
                    ];
                }

                if ($action instanceof CompareRowsAction && $eligibleCount < $action->getMinRows()) {
                    $blockers[] = [
                        'code' => 'min_rows_not_met',
                        'message' => "Select at least {$action->getMinRows()} rows to compare.",
                    ];
                }

                if ($action instanceof CompareRowsAction && $eligibleCount > $action->getMaxRows()) {
                    $blockers[] = [
                        'code' => 'max_rows_exceeded',
                        'message' => "You can compare at most {$action->getMaxRows()} rows at once.",
                    ];
                }

                foreach ($dryEval['blockers'] as $dryBlocker) {
                    $blockers[] = $dryBlocker;
                }

                $warnings = [];

                if ($scope === 'row' && $eligibleCount > 1 && $eligibleCount <= $maxRowCandidates) {
                    $warnings[] = [
                        'code' => 'multiple_row_candidates',
                        'message' => trans('tabula::tabula.ai.actions.multiple_row_candidates'),
                    ];
                }

                if ($willQueue && $eligibleCount > 0) {
                    $warnings[] = [
                        'code' => 'queued_execution',
                        'message' => trans('tabula::tabula.ai.actions.queued_execution'),
                    ];
                }

                foreach ($dryEval['warnings'] as $dryWarning) {
                    $warnings[] = $dryWarning;
                }

                $impacts = $this->buildImpacts($eligibleCount, $skippedCount, $scope, $willQueue, $dryEval['impacts']);
                $canExecute = $blockers === [];

                return [
                    'eligible_count' => $eligibleCount,
                    'skipped_count' => $skippedCount,
                    'skipped_reasons' => array_values($skipBuckets),
                    'impacts' => $impacts,
                    'warnings' => $warnings,
                    'blockers' => $blockers,
                    'affected_items' => $affectedItems,
                    'can_execute' => $canExecute,
                    'will_queue' => $willQueue,
                    'state_hash' => $stateHash,
                    'row_candidates' => $rowCandidates,
                    'locked_holders_by_id' => $lockedHoldersById,
                    'effective_cohort' => $effectiveCohort,
                    'has_input_dependent_rules' => $hasInputDependentRules,
                    'impact_token' => $dryEval['impact_token'],
                    'used_row_scan' => $requiresRowScan,
                    'eligible_ids' => $eligibleIds,
                    'base_query' => $baseQuery,
                    'first_row' => $firstRow,
                ];
            },
        );
    }

    /**
     * Lightweight pagination/search-only fetch when refresh === false.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<string|int>  $baseIds
     * @param  list<string|int>  $baseExcludedIds
     * @param  array<string, mixed>|null  $cohort
     * @param  array<string, mixed>  $inputValues
     */
    private function fetchPaginatedItemsOnly(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Action $action,
        string $scope,
        string $targetMode,
        string $selectionMode,
        TableQueryState $targetState,
        array $baseIds,
        array $baseExcludedIds,
        ?array $cohort,
        string|int|null $contextRowId,
        array $inputValues,
        bool $isBulkEdit,
        int $page,
        int $perPage,
        string $search,
        Request $request,
    ): AiActionAffectedItemsPage {
        $resolved = $this->evaluateAndBuildPage(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            action: $action,
            scope: $scope,
            targetMode: $targetMode,
            selectionMode: $selectionMode,
            targetState: $targetState,
            baseIds: $baseIds,
            baseExcludedIds: $baseExcludedIds,
            cohort: $cohort,
            contextRowId: $contextRowId,
            inputValues: $inputValues,
            isBulkEdit: $isBulkEdit,
            page: $page,
            perPage: $perPage,
            search: $search,
            request: $request,
            includeAffectedItems: true,
            strictExplicitKeysExistence: false,
        );

        return $resolved['affected_items'];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $safeSearchVisibleColumns
     * @param  list<string>  $hiddenSearchColumnKeys
     * @param  list<Column<mixed>>  $previewColumns
     * @param  array<string, mixed>|null  $effectiveCohort
     * @param  array<string, mixed>  $inputValues
     * @param  Builder<Model>  $baseQuery
     */
    private function fetchSearchedRowScanPage(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Action $action,
        string $scope,
        ?SelectionConfig $selectionConfig,
        Builder $baseQuery,
        TableQueryContext $queryContext,
        array $safeSearchVisibleColumns,
        array $hiddenSearchColumnKeys,
        array $previewColumns,
        ?array $effectiveCohort,
        ?object $dryRunConfig,
        array $inputValues,
        bool $checkLocks,
        int $page,
        int $perPage,
        string $search,
        Request $request,
    ): AiActionAffectedItemsPage {
        $searchQuery = clone $baseQuery;
        $trimmedSearch = trim($search);
        $this->applySafeModalSearch(
            searchQuery: $searchQuery,
            table: $table,
            search: $trimmedSearch,
            safeSearchVisibleColumns: $safeSearchVisibleColumns,
            searchQueryContext: $queryContext,
            hiddenSearchColumnKeys: $hiddenSearchColumnKeys,
        );

        $rowKeyCol = $config->getRowKey();
        $qualifiedKey = $searchQuery->getModel()->qualifyColumn($rowKeyCol);
        $maxAffectedRows = $aiConfig->getMaxActionAffectedRows();

        $searchTotal = 0;
        $offsetStart = ($page - 1) * $perPage;
        $offsetEnd = $offsetStart + $perPage;
        $pageModels = [];
        $scanned = 0;

        $searchQuery->chunkById(
            max(1, $action->getChunkSize()),
            function (EloquentCollection $chunk) use (
                $table,
                $config,
                $action,
                $scope,
                $selectionConfig,
                $queryContext,
                $request,
                $rowKeyCol,
                $checkLocks,
                $effectiveCohort,
                $dryRunConfig,
                $inputValues,
                $maxAffectedRows,
                $offsetStart,
                $offsetEnd,
                &$scanned,
                &$searchTotal,
                &$pageModels,
            ): bool {
                $remaining = $maxAffectedRows - $scanned;

                if ($remaining <= 0) {
                    return false;
                }

                if ($chunk->count() > $remaining) {
                    $chunk = $chunk->take($remaining)->values();
                }

                $scanned += $chunk->count();
                $table->afterPaginate($chunk, $queryContext);
                $table->authorizeMany($chunk, $request);

                $batchAuthMap = $action->hasAuthorizeMany()
                    ? $action->evaluateAuthorizeMany($request, $chunk)
                    : null;

                $authModels = [];
                $authIds = [];

                foreach ($chunk as $model) {
                    $rawId = $model->getAttribute($rowKeyCol) ?? $model->getKey();
                    $ok = $batchAuthMap === null || (bool) ($batchAuthMap[$rawId] ?? $batchAuthMap[(string) $rawId] ?? false);

                    if ($ok && PolicyResolver::authorizeAction($action, $table, $config, $request, $model)) {
                        $authModels[] = $model;
                        $authIds[] = $rawId;
                    }
                }

                $lockMap = ($checkLocks && $authIds !== [])
                    ? $this->rowLockManager->locksForRows($table->name(), $authIds, $request)
                    : [];

                foreach ($authModels as $model) {
                    $rawId = $model->getAttribute($rowKeyCol) ?? $model->getKey();

                    if ($checkLocks && ($lockMap[(string) $rawId] ?? null) !== null) {
                        continue;
                    }

                    if ($scope === 'bulk' && $selectionConfig !== null && ! $selectionConfig->isRowSelectable($model, $request)) {
                        continue;
                    }

                    if (! $action->isRowEligible($model, $request)) {
                        continue;
                    }

                    if ($scope === 'bulk' && $effectiveCohort !== null && (($selectionConfig?->hasCohortConstraint() ?? false) || $action->hasCohortConstraint())) {
                        $rowCohort = $this->resolveCombinedRowCohort($model, $selectionConfig, $action);

                        if (! $this->cohortsMatch($effectiveCohort, $rowCohort)) {
                            continue;
                        }
                    }

                    if ($this->evaluateDryRunSkip($dryRunConfig, $model, $inputValues, $request) !== null) {
                        continue;
                    }

                    if ($searchTotal >= $offsetStart && $searchTotal < $offsetEnd) {
                        $pageModels[] = $model;
                    }

                    $searchTotal++;
                }

                return $scanned < $maxAffectedRows;
            },
            $qualifiedKey,
            $rowKeyCol,
        );

        return $this->buildAffectedItemsPage(
            table: $table,
            config: $config,
            previewColumns: $previewColumns,
            models: $pageModels,
            total: $searchTotal,
            page: $page,
            perPage: $perPage,
            search: $trimmedSearch,
            request: $request,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string|int>  $baseIds
     * @param  list<string|int>  $baseExcludedIds
     * @param  array<string, mixed>|null  $cohort
     * @param  list<string>  $hiddenSearchColumnKeys
     * @return Builder<Model>
     */
    private function buildTargetQuery(
        AbstractTable $table,
        TableConfig $config,
        TableQueryContext $queryContext,
        Action $action,
        string $targetMode,
        string $selectionMode,
        array $baseIds,
        array $baseExcludedIds,
        ?array $cohort,
        string|int|null $contextRowId,
        array $hiddenSearchColumnKeys,
        bool $applyMissingExplicitKeysGuard,
    ): Builder {
        $rowKeyCol = $config->getRowKey();

        if ($targetMode === 'context_row') {
            $query = $table->query();

            if ($action->includesTrashed() && $query->hasMacro('withTrashed')) {
                $query->withTrashed();
            }

            if ($contextRowId === null) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            $qualifiedKey = $query->getModel()->qualifyColumn($rowKeyCol);
            $query->where($qualifiedKey, $contextRowId);

            if ($applyMissingExplicitKeysGuard && ! (clone $query)->exists()) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            return $query;
        }

        if ($selectionMode === 'keys' || ($targetMode === 'current_selection' && $baseIds !== [])) {
            $excludedLookup = [];

            foreach ($baseExcludedIds as $exId) {
                $excludedLookup[(string) $exId] = true;
            }

            $effectiveIds = array_values(array_filter(
                $baseIds,
                static fn (string|int $id): bool => ! isset($excludedLookup[(string) $id]),
            ));

            $query = $table->query();

            if ($action->includesTrashed() && $query->hasMacro('withTrashed')) {
                $query->withTrashed();
            }

            $qualifiedKey = $query->getModel()->qualifyColumn($rowKeyCol);

            if ($effectiveIds === []) {
                return $query->whereRaw('1 = 0');
            }

            $query->whereIn($qualifiedKey, $effectiveIds);

            if ($applyMissingExplicitKeysGuard && (clone $query)->count() < count($effectiveIds)) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            return $query;
        }

        $query = $this->engine->buildScopedQuery(
            context: $queryContext,
            forListing: false,
            hiddenColumnKeys: $hiddenSearchColumnKeys,
        );

        if ($action->includesTrashed() && $query->hasMacro('withTrashed')) {
            $query->withTrashed();
        }

        $qualifiedKey = $query->getModel()->qualifyColumn($rowKeyCol);

        if ($baseExcludedIds !== []) {
            $query->whereNotIn($qualifiedKey, $baseExcludedIds);
        }

        if ($cohort !== null && $cohort !== []) {
            $selectionConfig = $config->getSelectionConfig();
            $allowedCols = array_values(array_unique(array_merge(
                $selectionConfig?->getMatchColumns() ?? [],
                $action->getMatchColumns(),
            )));

            foreach ($allowedCols as $col) {
                if (! array_key_exists($col, $cohort)) {
                    continue;
                }

                $val = $cohort[$col];
                $qualifiedCol = $query->getModel()->qualifyColumn($col);

                if ($val === null) {
                    $query->whereNull($qualifiedCol);
                } else {
                    $query->where($qualifiedCol, $val);
                }
            }
        }

        return $query;
    }

    /**
     * Resolve safe non-masked, non-excluded preview columns and search column contexts shared by modal preview and queued AI jobs.
     *
     * @param  Action<mixed>|null  $action
     * @return array{
     *     preview_columns: list<Column<mixed>>,
     *     search_visible_columns: list<Column<mixed>>,
     *     hidden_search_keys: list<string>,
     * }
     */
    public static function resolveSafeSearchContext(
        TableBuilder $builder,
        TableConfig $config,
        ?AiConfig $aiConfig,
        Request $request,
        ?Action $action = null,
    ): array {
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $excludedColumns = $aiConfig?->getExcludedColumns() ?? [];
        $excludedColsLookup = array_flip($excludedColumns);

        $safeColumnsByKey = [];
        $safeSearchVisibleColumns = [];
        $hiddenSearchKeys = TableQueryEngine::resolveHiddenSearchColumnKeys($builder, $config, $request, 'embed');

        foreach ($builder->columns() as $column) {
            if (! $column instanceof Column) {
                continue;
            }

            $key = $column->getKey();
            $attr = $column->getAttribute();
            $jsonPath = $column->getJsonPath();
            $component = $column->getComponent();
            $isRestrictedAttachment = $component instanceof AttachmentCell
                && ! PolicyResolver::authorizeAttachmentAction('view', $component, $builder->table(), $config, $request);
            $isMasked = $component instanceof MaskedTextCell || isset($sensitiveKeys[$key]);
            $isExcluded = isset($excludedColsLookup[$key]) || isset($excludedColsLookup[$attr]);
            $isVisible = $column->isVisible($request);

            if ($isMasked || $isRestrictedAttachment || $isExcluded || ! $isVisible) {
                $hiddenSearchKeys[] = $key;
                $hiddenSearchKeys[] = $attr;

                if ($jsonPath !== null) {
                    $hiddenSearchKeys[] = (string) $jsonPath;
                }

                continue;
            }

            $safeColumnsByKey[$key] = $column;

            if ($column->isSearchable()) {
                $safeSearchVisibleColumns[] = $column;
            } else {
                $hiddenSearchKeys[] = $key;
                $hiddenSearchKeys[] = $attr;

                if ($jsonPath !== null) {
                    $hiddenSearchKeys[] = (string) $jsonPath;
                }
            }
        }

        foreach ($excludedColumns as $exCol) {
            $hiddenSearchKeys[] = $exCol;
        }

        $hiddenSearchKeys = array_values(array_unique(array_filter($hiddenSearchKeys, static fn (string $k): bool => $k !== '')));

        $allowlist = $action?->getAiPreviewColumns() ?? $aiConfig?->getActionPreviewColumns();
        $maxPreview = ContainerConfig::int('tabula.ai.actions.max_preview_columns', 6, min: 1);

        $previewColumns = [];

        if ($allowlist !== null && $allowlist !== []) {
            foreach ($allowlist as $colKey) {
                if (isset($safeColumnsByKey[$colKey])) {
                    $previewColumns[] = $safeColumnsByKey[$colKey];
                }
            }
        } else {
            foreach ($safeColumnsByKey as $column) {
                $previewColumns[] = $column;

                if (count($previewColumns) >= $maxPreview) {
                    break;
                }
            }
        }

        return [
            'preview_columns' => $previewColumns,
            'search_visible_columns' => $safeSearchVisibleColumns,
            'hidden_search_keys' => $hiddenSearchKeys,
        ];
    }

    /**
     * @param  Builder<Model>  $searchQuery
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $safeSearchVisibleColumns
     * @param  list<string>  $hiddenSearchColumnKeys
     */
    private function applySafeModalSearch(
        Builder $searchQuery,
        AbstractTable $table,
        string $search,
        array $safeSearchVisibleColumns,
        TableQueryContext $searchQueryContext,
        array $hiddenSearchColumnKeys,
    ): void {
        if ($search === '') {
            return;
        }

        if ($safeSearchVisibleColumns === []) {
            $searchQuery->whereRaw('1 = 0');

            return;
        }

        $tableSearch = $table->search();
        $effectiveSearchConfig = $tableSearch ?? SearchConfig::make()->auto(true);

        if ($tableSearch !== null && ! $tableSearch->isAuto() && $tableSearch->getColumns() !== []) {
            $hiddenLookup = array_flip($hiddenSearchColumnKeys);
            $safeKeys = [];

            foreach ($safeSearchVisibleColumns as $col) {
                $safeKeys[$col->getKey()] = true;
            }

            $surviving = 0;

            foreach ($tableSearch->getColumns() as $colKey) {
                if (! isset($hiddenLookup[$colKey]) && isset($safeKeys[$colKey])) {
                    $surviving++;
                }
            }

            if ($surviving === 0 && $tableSearch->getQueryCallback() === null) {
                $searchQuery->whereRaw('1 = 0');

                return;
            }
        }

        $this->searchApplier->apply(
            query: $searchQuery,
            config: $effectiveSearchConfig,
            term: $search,
            visibleColumns: $safeSearchVisibleColumns,
            context: $searchQueryContext,
            hiddenColumnKeys: $hiddenSearchColumnKeys,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $previewColumns
     * @param  list<Model>  $models
     */
    private function buildAffectedItemsPage(
        AbstractTable $table,
        TableConfig $config,
        array $previewColumns,
        array $models,
        int $total,
        int $page,
        int $perPage,
        string $search,
        Request $request,
    ): AiActionAffectedItemsPage {
        $encoder = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder());
        $tableScope = $this->rowKeyEncoders->tableScope($table);
        $routeScope = $this->rowKeyEncoders->routeScope($table);
        $actorScope = $this->rowKeyEncoders->actorScope($request);
        $rowKeyCol = $config->getRowKey();

        $columns = array_values(array_map(
            static fn (Column $col): array => [
                'key' => $col->getKey(),
                'label' => $col->getLabel(),
            ],
            $previewColumns,
        ));

        $rows = [];

        foreach ($models as $model) {
            $rawId = $model->getAttribute($rowKeyCol) ?? $model->getKey();

            if ((! is_int($rawId) && ! is_string($rawId)) || $rawId === '') {
                continue;
            }

            $encodedKey = $encoder->encode($rawId, $tableScope, $routeScope, $actorScope);
            $cells = [];

            foreach ($previewColumns as $col) {
                $component = $col->getComponent();

                if ($component instanceof AttachmentCell) {
                    $cells[$col->getKey()] = $col->formatForExport($model, $request, $table, $config);

                    continue;
                }

                $rawValue = $col->extractValue($model);
                $cells[$col->getKey()] = $component->serializeValue($rawValue, $model);
            }

            $rows[] = [
                '_key' => $encodedKey,
                'cells' => $cells,
            ];
        }

        $lastPage = max(1, (int) ceil(max(1, $total) / max(1, $perPage)));
        $hasMore = $page < $lastPage;

        return new AiActionAffectedItemsPage(
            columns: $columns,
            rows: $rows,
            page: $page,
            perPage: $perPage,
            total: $total,
            lastPage: $lastPage,
            search: $search,
            hasMore: $hasMore,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  'row'|'bulk'  $scope
     * @param  'query'|'current_selection'|'context_row'  $targetMode
     * @param  'matching'|'keys'|'single_row'  $selectionMode
     * @param  list<string|int>  $baseIds
     * @param  list<string|int>  $baseExcludedIds
     * @param  array<string, mixed>|null  $cohort
     * @param  array<string, mixed>  $inputValues
     * @param  array<string, string>  $rowCandidates
     * @param  array<string, array{user_id: string|int, name: string, expires_at: string}>  $lockedHoldersById
     */
    private function mintToken(
        AbstractTable $table,
        TableConfig $config,
        Action $action,
        string $scope,
        string $targetMode,
        string $selectionMode,
        TableQueryState $targetState,
        array $baseIds,
        array $baseExcludedIds,
        ?array $cohort,
        string|int|null $contextRowId,
        array $inputValues,
        bool $isBulkEdit,
        string $promptHash,
        int $eligibleCount,
        string $stateHash,
        array $rowCandidates,
        array $lockedHoldersById,
        bool $hasInputDependentRules,
        ?string $impactToken,
        bool $requiresDangerAck,
        ?string $dangerConfirmPhrase,
        bool $canExecute,
        int $issuedAt,
        int $expiresAt,
        Request $request,
    ): string {
        $actorId = $this->actorResolver->resolve($request);
        $tenantScope = $this->preferenceManager->resolveTenantScope($request);
        $routeScope = AiActionTokenCodec::resolveTableRouteScope($table);

        $sortedBaseIds = array_values(array_map('strval', $baseIds));
        sort($sortedBaseIds, SORT_STRING);

        $sortedExcludedIds = array_values(array_map('strval', $baseExcludedIds));
        sort($sortedExcludedIds, SORT_STRING);

        $compactState = $this->compactStateForToken($targetState);

        $storedInput = json_encode($inputValues, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $cappedStoredInput = strlen($storedInput) <= 1024 ? $inputValues : [];

        $lockedKeys = array_keys($lockedHoldersById);
        sort($lockedKeys, SORT_STRING);
        $lockedHash = hash('sha256', json_encode($lockedKeys, JSON_THROW_ON_ERROR));
        $lockedDigests = count($lockedKeys) <= 100
            ? array_values(array_map(static fn (string $id): string => substr(hash('sha256', $id), 0, 16), $lockedKeys))
            : null;

        return $this->tokenCodec->encode([
            'table' => $table->name(),
            'route_scope' => $routeScope,
            'actor' => $actorId,
            'tenant' => $tenantScope,
            'scope' => $scope,
            'action' => $action->getKey(),
            'target_mode' => $targetMode,
            'target_state' => $compactState,
            'query_hash' => $this->hashState($targetState),
            'selection_mode' => $selectionMode,
            'base_ids' => $baseIds,
            'base_keys_hash' => hash('sha256', json_encode($sortedBaseIds, JSON_THROW_ON_ERROR)),
            'base_excluded_ids' => $baseExcludedIds,
            'base_excluded_hash' => hash('sha256', json_encode($sortedExcludedIds, JSON_THROW_ON_ERROR)),
            'cohort' => $live['effective_cohort'] ?? $cohort,
            'cohort_hash' => hash('sha256', json_encode($this->sortRecursive($cohort), JSON_THROW_ON_ERROR)),
            'context_id' => $contextRowId,
            'eligible_count' => $eligibleCount,
            'state_hash' => $stateHash,
            'input_hash' => $this->computeInputHash($action, $inputValues),
            'input_values' => $cappedStoredInput,
            'impact_token' => $impactToken,
            'has_input_dependent_rules' => $hasInputDependentRules,
            'requires_danger_ack' => $requiresDangerAck,
            'danger_confirm_phrase' => $dangerConfirmPhrase,
            'can_execute' => $canExecute,
            'is_bulk_edit' => $isBulkEdit,
            'prompt_hash' => $promptHash,
            'row_candidates' => $rowCandidates,
            'locked_hash' => $lockedHash,
            'locked_count' => count($lockedKeys),
            'locked_digests' => $lockedDigests,
            'iat' => $issuedAt,
            'exp' => $expiresAt,
        ]);
    }

    /**
     * @param  list<string|int>  $baseIds
     * @return 'matching'|'keys'|'single_row'
     */
    private function determineSelectionMode(
        string $scope,
        string $targetMode,
        array $baseIds,
        string|int|null $contextRowId,
    ): string {
        if ($scope === 'row') {
            return 'single_row';
        }

        if ($targetMode === 'context_row' && $contextRowId !== null) {
            return 'keys';
        }

        if ($targetMode === 'current_selection' && $baseIds !== []) {
            return 'keys';
        }

        return 'matching';
    }

    /**
     * @return array<string, mixed>
     */
    private function compactStateForToken(TableQueryState $state): array
    {
        return [
            'search' => $state->search,
            'filters' => $state->filters,
            'tab' => $state->tab,
            'filter_presets' => $state->filterPresets,
            'date_start' => $state->dateStart,
            'date_end' => $state->dateEnd,
            'date_period' => $state->datePeriod,
            'now' => $state->now,
            'timezone' => $state->timezone,
        ];
    }

    private function hashState(TableQueryState $state): string
    {
        return hash('sha256', json_encode($this->sortRecursive($this->compactStateForToken($state)), JSON_THROW_ON_ERROR));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $stored
     */
    private function rehydrateTargetState(
        AbstractTable $table,
        TableConfig $config,
        array $stored,
        Request $request,
    ): TableQueryState {
        return $this->requestValidator->validateQueryStateArray(
            $table,
            (clone $config)->strictApiValidation(false),
            $stored,
            $request,
        );
    }

    /**
     * @param  Action<mixed>  $action
     * @param  array<string, mixed>  $rawInput
     * @param  AbstractTable<mixed>  $table
     * @return array{input_values: array<string, mixed>, input_errors: array<string, list<string>>}
     */
    private function sanitizeInputForItems(
        Action $action,
        array $rawInput,
        AbstractTable $table,
        Request $request,
    ): array {
        if ($this->proposalValidator !== null) {
            $res = $this->proposalValidator->sanitizeAndValidateActionInputs($action, $rawInput, $table, $request);

            return [
                'input_values' => $res['input_values'],
                'input_errors' => $res['input_errors'],
            ];
        }

        return [
            'input_values' => $rawInput,
            'input_errors' => [],
        ];
    }

    /**
     * @param  array<string, array{code: string, label: string, count: int}>  $buckets
     */
    private function recordSkipReason(array &$buckets, string $code, string $label): void
    {
        $cleanLabel = AiQueryProposalValidator::sanitizePlainText($label, 200);

        if ($cleanLabel === '') {
            $cleanLabel = $code;
        }

        if (! isset($buckets[$code])) {
            $buckets[$code] = [
                'code' => $code,
                'label' => $cleanLabel,
                'count' => 0,
            ];
        }

        $buckets[$code]['count']++;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveCombinedRowCohort(mixed $model, ?SelectionConfig $selectionConfig, Action $action): array
    {
        $cohort = $selectionConfig !== null ? $selectionConfig->resolveCohort($model) : [];

        if ($action->hasCohortConstraint()) {
            $cohort = array_merge($cohort, $action->resolveCohort($model));
        }

        return $cohort;
    }

    /**
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $actual
     */
    private function cohortsMatch(array $expected, array $actual): bool
    {
        if (count($expected) !== count($actual)) {
            return false;
        }

        foreach ($expected as $k => $v) {
            $strKey = (string) $k;

            if (! array_key_exists($strKey, $actual) || $actual[$strKey] !== SelectionConfig::normalizeCohortValue($v)) {
                return false;
            }
        }

        return true;
    }

    private function shouldQueueBulk(Action $action, int $rowCount): bool
    {
        return match ($action->getExecutionMode()) {
            ExecutionMode::Queued => true,
            ExecutionMode::Auto => $rowCount > $action->getQueueThreshold(),
            ExecutionMode::Sync => false,
        };
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function tableHasOverriddenAuthorizeMany(AbstractTable $table): bool
    {
        $class = $table::class;

        return self::$overriddenAuthorizeManyCache[$class]
            ??= (new ReflectionMethod($class, 'authorizeMany'))->getDeclaringClass()->getName() !== AbstractTable::class;
    }

    /**
     * Detect whether authorizing the action can depend on an individual model row.
     *
     * @param  Action<mixed>  $action
     * @param  AbstractTable<mixed>  $table
     */
    private function actionRequiresPerRowPolicyCheck(
        Action $action,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        if ($action->hasExplicitAuthorize()) {
            $ref = new \ReflectionObject($action);
            $prop = $ref->getProperty('authorize');
            $auth = $prop->getValue($action);

            if ($auth instanceof Closure) {
                $fn = new ReflectionFunction($auth);
                $params = $fn->getParameters();

                if (count($params) >= 2) {
                    return true;
                }

                if ($params !== []) {
                    $firstType = $params[0]->getType();

                    if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
                        return true;
                    }
                }
            }
        }

        if ($config->usesPolicy() && ! $action->hasExplicitAuthorize()) {
            return true;
        }

        return false;
    }

    /**
     * Inspect optional FEAT-02 DryRunConfig without hard-importing FEAT-02 classes.
     *
     * @param  Action<mixed>  $action
     * @return array{config: ?object, requires_row_scan: bool, has_input_dependent_rules: bool}
     */
    private function inspectDryRunConfig(Action $action): array
    {
        $dryRunAvailable = class_exists('Tabula\\Actions\\DryRun\\DryRunConfig')
            || class_exists('Tabula\\Actions\\DryRunConfig');

        if (! $dryRunAvailable || ! method_exists($action, 'hasDryRun') || ! $action->hasDryRun() || ! method_exists($action, 'getDryRunConfig')) {
            return [
                'config' => null,
                'requires_row_scan' => false,
                'has_input_dependent_rules' => false,
            ];
        }

        $dryRunConfig = $action->getDryRunConfig();

        if (! is_object($dryRunConfig)) {
            return [
                'config' => null,
                'requires_row_scan' => false,
                'has_input_dependent_rules' => false,
            ];
        }

        if ($dryRunConfig instanceof DryRunConfig) {
            $hasSkip = $dryRunConfig->hasSkipPredicates();
            $hasClosureImpact = $dryRunConfig->hasEvaluator() || $dryRunConfig->getImpacts() instanceof Closure;
            $hasInputDependent = $hasSkip
                || $hasClosureImpact
                || $dryRunConfig->getWarnPredicates() !== []
                || $dryRunConfig->getBlockPredicates() !== [];

            return [
                'config' => $dryRunConfig,
                'requires_row_scan' => $hasSkip || $hasClosureImpact,
                'has_input_dependent_rules' => $hasInputDependent,
            ];
        }

        $hasSkip = method_exists($dryRunConfig, 'hasSkipPredicates') && (bool) $dryRunConfig->hasSkipPredicates();
        $hasClosureImpact = method_exists($dryRunConfig, 'hasClosureImpact') && (bool) $dryRunConfig->hasClosureImpact();
        $hasInputDependent = (method_exists($dryRunConfig, 'hasInputDependentRules') && (bool) $dryRunConfig->hasInputDependentRules())
            || $hasSkip
            || $hasClosureImpact
            || (method_exists($dryRunConfig, 'getWarnings') && $dryRunConfig->getWarnings() !== [])
            || (method_exists($dryRunConfig, 'getBlockers') && $dryRunConfig->getBlockers() !== []);

        return [
            'config' => $dryRunConfig,
            'requires_row_scan' => $hasSkip || $hasClosureImpact,
            'has_input_dependent_rules' => $hasInputDependent,
        ];
    }

    /**
     * @param  array<string, mixed>  $inputValues
     */
    private function evaluateDryRunSkip(?object $dryRunConfig, Model $model, array $inputValues, Request $request): ?string
    {
        if ($dryRunConfig instanceof DryRunConfig) {
            foreach ($dryRunConfig->getSkipPredicates() as $rule) {
                if (($rule['predicate'])($model, $inputValues, $request) !== true) {
                    continue;
                }

                $rawReason = $rule['reason'];
                $label = $rawReason instanceof Closure
                    ? (string) ($rawReason($model, $inputValues, $request) ?? '')
                    : $rawReason;

                return $label !== '' ? $label : trans('tabula::tabula.dry_run.reasons.ineligible');
            }

            return null;
        }

        if ($dryRunConfig === null || ! method_exists($dryRunConfig, 'evaluateSkip')) {
            return null;
        }

        $result = $dryRunConfig->evaluateSkip($model, $inputValues, $request);

        return is_string($result) && $result !== '' ? $result : null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  Action<mixed>  $action
     * @param  Builder<Model>  $baseQuery
     * @param  list<string|int>|null  $eligibleIds
     * @param  EloquentCollection<int, Model>|null  $matchedModels
     * @param  list<array{code: string, label: string, count: int}>  $skippedReasons
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  array<string, mixed>  $inputValues
     * @return array{
     *     impacts: list<array{key: string, label: string, value: mixed, format: 'number'|'money'|'text'|'percent', currency?: string, in_cents?: bool, tone?: 'neutral'|'info'|'warning'|'danger'}>,
     *     warnings: list<array{code: string, message: string}>,
     *     blockers: list<array{code: string, message: string}>,
     *     impact_token: string|null,
     * }
     */
    private function evaluateDryRunBridge(
        ?object $dryRunConfig,
        AbstractTable $table,
        TableConfig $config,
        Action $action,
        Builder $baseQuery,
        string $qualifiedKey,
        ?array $eligibleIds,
        ?EloquentCollection $matchedModels,
        int $eligibleCount,
        int $skippedCount,
        array $skippedReasons,
        bool $willQueue,
        array $visibleColumns,
        array $inputValues,
        Request $request,
    ): array {
        $empty = [
            'impacts' => [],
            'warnings' => [],
            'blockers' => [],
            'impact_token' => null,
        ];

        if ($dryRunConfig === null) {
            return $empty;
        }

        if ($dryRunConfig instanceof DryRunConfig && $action instanceof BulkAction) {
            $reasonObjects = array_values(array_map(
                static fn (array $r): DryRunSkippedReason => DryRunSkippedReason::make($r['code'], $r['label'], $r['count']),
                $skippedReasons,
            ));

            $context = new DryRunContext(
                baseQuery: $baseQuery,
                qualifiedKey: $qualifiedKey,
                eligibleIds: $eligibleIds,
                eligibleCount: $eligibleCount,
                skippedCount: $skippedCount,
                totalMatchedCount: $eligibleCount + $skippedCount,
                evaluatedCount: $eligibleCount + $skippedCount,
                isSampled: false,
                evaluationMode: $eligibleIds !== null ? 'row_scan_exact' : 'sql_exact',
                willQueue: $willQueue,
                input: $inputValues,
                request: $request,
                table: $table,
                config: $config,
                action: $action,
                skippedReasons: $reasonObjects,
                visibleColumns: $visibleColumns,
            );

            $impacts = [];
            $warnings = [];
            $blockers = [];
            $impactToken = null;
            $customResult = null;

            if ($dryRunConfig->hasEvaluator() && $dryRunConfig->getEvaluator() !== null) {
                $evaluated = ($dryRunConfig->getEvaluator())($context);

                if ($evaluated instanceof DryRunResult) {
                    $customResult = $evaluated;
                }
            } elseif ($dryRunConfig->getImpacts() !== null) {
                $impactSpec = $dryRunConfig->getImpacts();

                if ($impactSpec instanceof Closure) {
                    $resolved = $impactSpec($context);

                    if ($resolved instanceof DryRunResult) {
                        $customResult = $resolved;
                    } elseif (is_array($resolved)) {
                        foreach ($resolved as $item) {
                            if ($item instanceof DryRunImpact) {
                                /** @var array{key: string, label: string, value: mixed, format: 'number'|'money'|'text'|'percent', currency?: string, in_cents?: bool, tone?: 'neutral'|'info'|'warning'|'danger'} $arr */
                                $arr = $item->toArray();
                                $impacts[] = $arr;
                            }
                        }
                    }
                } elseif (is_array($impactSpec)) {
                    $impacts = $this->evaluateDeclarativeImpactsForBridge($impactSpec, $context, $visibleColumns);
                }
            }

            if ($customResult !== null) {
                foreach ($customResult->impacts as $impact) {
                    /** @var array{key: string, label: string, value: mixed, format: 'number'|'money'|'text'|'percent', currency?: string, in_cents?: bool, tone?: 'neutral'|'info'|'warning'|'danger'} $arr */
                    $arr = $impact->toArray();
                    $impacts[] = $arr;
                }

                foreach ($customResult->warnings as $warn) {
                    $warnings[] = ['code' => $warn->code, 'message' => $warn->message];
                }

                foreach ($customResult->blockers as $blocker) {
                    $blockers[] = ['code' => $blocker->code, 'message' => $blocker->message];
                }

                $impactToken = $customResult->impactToken !== '' ? $customResult->impactToken : null;
            }

            foreach ($dryRunConfig->getWarnPredicates() as $rule) {
                if (($rule['predicate'])($context)) {
                    $message = $rule['message'] instanceof Closure
                        ? (string) ($rule['message'])($context)
                        : $rule['message'];

                    if ($message !== '') {
                        $warnings[] = ['code' => $rule['code'], 'message' => $message];
                    }
                }
            }

            foreach ($dryRunConfig->getBlockPredicates() as $rule) {
                if (($rule['predicate'])($context)) {
                    $message = $rule['message'] instanceof Closure
                        ? (string) ($rule['message'])($context)
                        : $rule['message'];

                    if ($message !== '') {
                        $blockers[] = ['code' => $rule['code'], 'message' => $message];
                    }
                }
            }

            return [
                'impacts' => $impacts,
                'warnings' => $warnings,
                'blockers' => $blockers,
                'impact_token' => $impactToken,
            ];
        }

        $ctxClass = class_exists('Tabula\\Actions\\DryRun\\DryRunContext')
            ? 'Tabula\\Actions\\DryRun\\DryRunContext'
            : (class_exists('Tabula\\Actions\\DryRunContext') ? 'Tabula\\Actions\\DryRunContext' : null);

        if ($ctxClass === null || ! method_exists($dryRunConfig, 'evaluate')) {
            return $empty;
        }

        $result = $dryRunConfig->evaluate(
            table: $table,
            config: $config,
            action: $action,
            baseQuery: $baseQuery,
            matchedModels: $matchedModels,
            eligibleCount: $eligibleCount,
            skippedCount: $skippedCount,
            inputValues: $inputValues,
            request: $request,
        );

        if (! is_object($result)) {
            return $empty;
        }

        $impacts = method_exists($result, 'getImpactsArray') ? $result->getImpactsArray() : [];
        $warnings = method_exists($result, 'getWarningsArray') ? $result->getWarningsArray() : [];
        $blockers = method_exists($result, 'getBlockersArray') ? $result->getBlockersArray() : [];
        $impactToken = method_exists($result, 'getImpactToken') ? $result->getImpactToken() : null;

        return [
            'impacts' => is_array($impacts) ? array_values($impacts) : [],
            'warnings' => is_array($warnings) ? array_values($warnings) : [],
            'blockers' => is_array($blockers) ? array_values($blockers) : [],
            'impact_token' => is_string($impactToken) ? $impactToken : null,
        ];
    }

    /**
     * @param  array<int|string, mixed>  $definitions
     * @param  list<Column<mixed>>  $visibleColumns
     * @return list<array{key: string, label: string, value: mixed, format: 'number'|'money'|'text'|'percent', currency?: string, in_cents?: bool, tone?: 'neutral'|'info'|'warning'|'danger'}>
     */
    private function evaluateDeclarativeImpactsForBridge(
        array $definitions,
        DryRunContext $context,
        array $visibleColumns,
    ): array {
        $columnsByKey = [];

        foreach ($visibleColumns as $col) {
            $columnsByKey[$col->getKey()] = $col;
        }

        $impacts = [];

        foreach ($definitions as $key => $entry) {
            if ($entry instanceof DryRunImpact) {
                /** @var array{key: string, label: string, value: mixed, format: 'number'|'money'|'text'|'percent', currency?: string, in_cents?: bool, tone?: 'neutral'|'info'|'warning'|'danger'} $arr */
                $arr = $entry->toArray();
                $impacts[] = $arr;

                continue;
            }

            $columnKey = (string) $key;
            $columnObj = $columnsByKey[$columnKey] ?? null;
            $summarizers = is_array($entry) ? $entry : [$entry];

            foreach ($summarizers as $summarizer) {
                if (! $summarizer instanceof Summarizer) {
                    continue;
                }

                $val = match (true) {
                    $summarizer instanceof Count => $context->eligibleCount(),
                    $summarizer instanceof CustomSummary => ($summarizer->getResolver())($context->eligibleQuery(), $columnKey),
                    $summarizer instanceof Sum && $summarizer->isGroupByCurrency() => $context->sumByCurrency($columnKey),
                    $summarizer instanceof Sum => $context->sum($columnKey),
                    $summarizer instanceof Average => $context->avg($columnKey),
                    $summarizer instanceof Min => $context->min($columnKey),
                    $summarizer instanceof Max => $context->max($columnKey),
                    default => null,
                };

                /** @var array{key: string, label: string, value: mixed, format: 'number'|'money'|'text'|'percent', currency?: string, in_cents?: bool, tone?: 'neutral'|'info'|'warning'|'danger'} $arr */
                $arr = DryRunImpact::fromSummarizer($columnKey, $summarizer, $val, column: $columnObj)->toArray();
                $impacts[] = $arr;
            }
        }

        return $impacts;
    }

    /**
     * @param  list<array{key: string, label: string, value: mixed, format: 'number'|'money'|'text'|'percent', currency?: string, in_cents?: bool, tone?: 'neutral'|'info'|'warning'|'danger'}>  $dryRunImpacts
     * @return list<array{key: string, label: string, value: mixed, format: 'number'|'money'|'text'|'percent', currency?: string, in_cents?: bool, tone?: 'neutral'|'info'|'warning'|'danger'}>
     */
    private function buildImpacts(
        int $eligibleCount,
        int $skippedCount,
        string $scope,
        bool $willQueue,
        array $dryRunImpacts,
    ): array {
        $impacts = [
            [
                'key' => 'eligible_count',
                'label' => trans('tabula::tabula.ai.actions.impact_eligible_count'),
                'value' => $eligibleCount,
                'format' => 'number',
                'tone' => $eligibleCount > 0 ? 'info' : 'warning',
            ],
        ];

        if ($skippedCount > 0) {
            $impacts[] = [
                'key' => 'skipped_count',
                'label' => trans('tabula::tabula.ai.actions.impact_skipped_count'),
                'value' => $skippedCount,
                'format' => 'number',
                'tone' => 'warning',
            ];
        }

        if ($scope === 'bulk') {
            $impacts[] = [
                'key' => 'execution_mode',
                'label' => trans('tabula::tabula.ai.actions.impact_execution_mode'),
                'value' => $willQueue
                    ? trans('tabula::tabula.ai.actions.execution_queued')
                    : trans('tabula::tabula.ai.actions.execution_sync'),
                'format' => 'text',
                'tone' => $willQueue ? 'info' : 'neutral',
            ];
        }

        foreach ($dryRunImpacts as $impact) {
            $impacts[] = $impact;
        }

        return $impacts;
    }

    private function wrapQualified(Builder $query, string $qualified): string
    {
        return $query->getQuery()->getGrammar()->wrap($qualified);
    }

    /**
     * @template T
     *
     * @param  class-string<AbstractTable<mixed>>  $tableClass
     * @param  callable(): T  $callback
     * @return T
     */
    private function runReadOnlyWithTimeout(
        ConnectionInterface $connection,
        TableConfig $config,
        string $tableClass,
        bool $useReadOnlyTransaction,
        callable $callback,
    ): mixed {
        $guardrails = $config->resolveGuardrails();

        return $guardrails->runWithTimeout($connection, static function () use ($connection, $useReadOnlyTransaction, $callback): mixed {
            if ($useReadOnlyTransaction
                && method_exists($connection, 'getDriverName')
                && $connection->getDriverName() === 'pgsql'
                && method_exists($connection, 'transactionLevel')
                && (int) $connection->transactionLevel() === 0
                && method_exists($connection, 'transaction')
            ) {
                return $connection->transaction(static function () use ($connection, $callback): mixed {
                    if (method_exists($connection, 'statement')) {
                        $connection->statement('SET TRANSACTION READ ONLY');
                    }

                    return $callback();
                });
            }

            return $callback();
        }, $tableClass);
    }

    /**
     * @param  array<string, mixed>  $tokenPayload
     * @param  array<string, array{user_id: string|int, name: string, expires_at: string}>  $liveLockedHolders
     * @return array{user_id: string|int, name: string, expires_at: string}|null
     */
    private function findNewlyLockedHolder(array $tokenPayload, array $liveLockedHolders): ?array
    {
        if ($liveLockedHolders === []) {
            return null;
        }

        $baseDigests = is_array($tokenPayload['locked_digests'] ?? null)
            ? array_flip(array_map('strval', $tokenPayload['locked_digests']))
            : null;

        if ($baseDigests !== null) {
            foreach ($liveLockedHolders as $idStr => $holder) {
                $digest = substr(hash('sha256', (string) $idStr), 0, 16);

                if (! isset($baseDigests[$digest])) {
                    return $holder;
                }
            }

            return null;
        }

        $liveKeys = array_keys($liveLockedHolders);
        sort($liveKeys, SORT_STRING);
        $liveLockedHash = hash('sha256', json_encode($liveKeys, JSON_THROW_ON_ERROR));
        $expectedLockedHash = (string) ($tokenPayload['locked_hash'] ?? '');
        $expectedLockedCount = (int) ($tokenPayload['locked_count'] ?? 0);

        if (! hash_equals($expectedLockedHash, $liveLockedHash) && count($liveLockedHolders) >= max(1, $expectedLockedCount)) {
            return reset($liveLockedHolders) ?: null;
        }

        return null;
    }

    private function sortRecursive(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $k => $v) {
            $value[$k] = $this->sortRecursive($v);
        }

        return $value;
    }

    /**
     * Filter modal deselected keys down to rows that remain live-eligible after refresh.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array{
     *     eligible_count: int,
     *     used_row_scan: bool,
     *     eligible_ids: list<string|int>|null,
     *     base_query: Builder<Model>,
     * }  $resolved
     * @param  array<string, string|int>  $decodedExcludedByKey
     * @return list<string>
     */
    private function pruneExcludedKeysAgainstResolved(
        AbstractTable $table,
        TableConfig $config,
        array $resolved,
        array $decodedExcludedByKey,
    ): array {
        if ($decodedExcludedByKey === [] || $resolved['eligible_count'] <= 0) {
            return [];
        }

        if ($resolved['used_row_scan'] && is_array($resolved['eligible_ids'])) {
            $eligibleLookup = array_flip(array_map('strval', $resolved['eligible_ids']));
        } else {
            $baseQuery = $resolved['base_query'];
            $rowKeyCol = $config->getRowKey();
            $qualifiedKey = $baseQuery->getModel()->qualifyColumn($rowKeyCol);
            $uniqueIds = array_values(array_unique(array_values($decodedExcludedByKey), SORT_REGULAR));
            $readOnlyTxn = ContainerConfig::bool('tabula.ai.actions.read_only_transaction', true);

            $eligibleLookup = $this->runReadOnlyWithTimeout(
                connection: $baseQuery->getConnection(),
                config: $config,
                tableClass: $table::class,
                useReadOnlyTransaction: $readOnlyTxn,
                callback: static function () use ($baseQuery, $qualifiedKey, $rowKeyCol, $uniqueIds): array {
                    $lookup = [];

                    foreach (array_chunk($uniqueIds, 500) as $idChunk) {
                        $foundIds = (clone $baseQuery)
                            ->toBase()
                            ->whereIn($qualifiedKey, $idChunk)
                            ->select([$qualifiedKey])
                            ->pluck($rowKeyCol)
                            ->all();

                        foreach ($foundIds as $foundId) {
                            if (is_int($foundId) || is_string($foundId)) {
                                $lookup[(string) $foundId] = true;
                            }
                        }
                    }

                    return $lookup;
                },
            );
        }

        $pruned = [];

        foreach ($decodedExcludedByKey as $encodedKey => $decodedId) {
            if (isset($eligibleLookup[(string) $decodedId])) {
                $pruned[] = $encodedKey;
            }
        }

        return $pruned;
    }
}
