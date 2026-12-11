<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use ReflectionProperty;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\CompareRowsAction;
use Tabula\Actions\SelectionConfig;
use Tabula\Actions\TransitionAction;
use Tabula\Ai\DTO\AiDiagnosticBlocker;
use Tabula\Ai\DTO\AiDiagnosticRemediation;
use Tabula\Ai\DTO\AiDiagnosticResult;
use Tabula\Ai\DTO\AiDiagnosticRowReport;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Components\ExpandableRow;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Filters\TrashedFilter;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Deterministic, 0-LLM-capable Mode 2 inspector diagnosing selection rules, cohorts,
 * action eligibility, TransitionAction states, PolicyResolver, RowLockManager, cardinality caps,
 * and decoupled FEAT-03 MakerChecker / ApprovalChain gates.
 */
final class ActionEligibilityDiagnosticEngine
{
    public function __construct(
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly ActionExecutor $actionExecutor,
        private readonly AiDiagnosticValueRedactor $redactor,
        private readonly ApprovalDiagnosticBridge $approvalBridge,
        private readonly ?RowLockManager $rowLockManager = null,
    ) {}

    /**
     * Build zero-PII list of schema-authorized action specs for LLM intent resolution.
     *
     * @param  AbstractTable<mixed>  $table
     * @return list<array{key: string, label: string, scope: string, has_eligibility_rules: bool, has_cohort_constraint: bool}>
     */
    public function resolveAuthorizedActionsSpec(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): array {
        $builder = TableBuilder::resolve($table, $config, $request);
        $specs = [];

        $groups = [
            'bulk' => $builder->bulkActions(),
            'row' => $builder->rowActions(),
            'table' => $builder->headerActions(),
        ];

        foreach ($groups as $scope => $items) {
            foreach ($items as $item) {
                if ($item instanceof ActionGroup) {
                    if (! $item->isAuthorized($request)) {
                        continue;
                    }

                    foreach ($item->getActions() as $child) {
                        if (PolicyResolver::authorizeActionForSchema($child, $table, $config, $request)) {
                            $specs[] = [
                                'key' => $child->getKey(),
                                'label' => $child->getLabel(null, $request),
                                'scope' => $scope,
                                'has_eligibility_rules' => $child->hasEligiblePredicate(),
                                'has_cohort_constraint' => $child->hasCohortConstraint(),
                            ];
                        }
                    }

                    continue;
                }

                if ($item instanceof Action && PolicyResolver::authorizeActionForSchema($item, $table, $config, $request)) {
                    $specs[] = [
                        'key' => $item->getKey(),
                        'label' => $item->getLabel(null, $request),
                        'scope' => $scope,
                        'has_eligibility_rules' => $item->hasEligiblePredicate(),
                        'has_cohort_constraint' => $item->hasCohortConstraint(),
                    ];
                }
            }
        }

        return $specs;
    }

    /**
     * Execute Mode 2 action & selection eligibility diagnosis deterministically across all 10 gates.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $rowKeys
     */
    public function diagnose(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        array $rowKeys,
        ?string $actionKey = null,
        ?string $actionScope = null,
        bool $selectAllMatching = false,
        bool $usedAi = false,
        bool $cached = false,
        ?AiTokenUsage $usage = null,
    ): AiDiagnosticResult {
        $redactor = $this->redactor->forTable($table, $config, $aiConfig, $request);

        // 1. Validate & decode every tb1_ token first (tampered / cross-table -> 403).
        $decodedByToken = [];
        $uniqueIds = [];
        $seenIdStrings = [];

        foreach ($rowKeys as $token) {
            try {
                $decoded = $this->decodeRowKey($table, $config, $request, $token);
            } catch (InvalidRowKeyException) {
                throw UnauthorizedMessageResolver::exception($request, 'access this row');
            }

            $decodedByToken[$token] = $decoded;
            $strId = (string) $decoded;

            if (! isset($seenIdStrings[$strId])) {
                $seenIdStrings[$strId] = true;
                $uniqueIds[] = $decoded;
            }
        }

        $isSelectionOnly = $actionScope === 'selection' && ($actionKey === null || trim($actionKey) === '');
        $action = null;

        if (! $isSelectionOnly) {
            if ($actionKey === null || trim($actionKey) === '') {
                return $this->makeResult(
                    status: 'action_unresolved',
                    headline: trans('tabula::tabula.ai.diagnostics_action_unresolved_headline'),
                    summary: trans('tabula::tabula.ai.diagnostics_action_unresolved_summary'),
                    resolvedAction: null,
                    matchedCount: count($rowKeys),
                    usedAi: $usedAi,
                    cached: $cached,
                    usage: $usage,
                );
            }

            $action = $this->actionExecutor->findAction($table, $actionKey, $actionScope, $request);
        }

        // 2. Pre-verify schema-level authorization BEFORE fetching models so unauthorized actors
        // cannot trigger withTrashed() via $action->includesTrashed() (soft-delete existence oracle).
        $builder = TableBuilder::resolve($table, $config, $request);
        $preFetchSchemaAuthOk = $action !== null
            && PolicyResolver::authorizeTable($table, $config, $request)
            && PolicyResolver::authorizeActionForSchema($action, $table, $config, $request)
            && PolicyResolver::authorizeAction($action, $table, $config, $request, null);

        // Fetch scoped models via $table->query() + beforeQuery() or CollectionDataSource::cursor().
        $modelsByRawId = $this->fetchScopedModels(
            $table,
            $config,
            $aiConfig,
            $builder,
            $request,
            $uniqueIds,
            $action,
            allowActionTrashed: $preFetchSchemaAuthOk,
        );

        // 3. Evaluate table authorizeMany BEFORE detail-scope discovery so unauthorized rows cannot
        // invoke ExpandableRow::buildDetail() or leak existence across selection/action/detail scopes.
        $foundModelsCollection = new EloquentCollection(array_values($modelsByRawId));
        $tableAuthError = false;

        if ($foundModelsCollection->isNotEmpty()) {
            try {
                $table->authorizeMany($foundModelsCollection, $request);
            } catch (AuthorizationException) {
                $tableAuthError = true;
                $modelsByRawId = [];
                $foundModelsCollection = new EloquentCollection([]);
            }
        }

        // Detail-scope fallback action discovery inside ExpandableRow when a single authorized model was found.
        if (! $isSelectionOnly && $action === null && $actionScope === 'detail' && count($modelsByRawId) === 1) {
            $singleModel = reset($modelsByRawId);
            $rowComponent = $table->rowComponent();

            if ($rowComponent instanceof ExpandableRow
                && PolicyResolver::authorizeExpandableRow($rowComponent, $table, $config, $request, $singleModel)) {
                $detailAction = $rowComponent->buildDetail($singleModel, $request)->findAction((string) $actionKey);

                if ($detailAction !== null) {
                    $action = $detailAction;
                }
            }
        }

        if (! $isSelectionOnly && $action === null) {
            return $this->makeResult(
                status: 'action_unresolved',
                headline: trans('tabula::tabula.ai.diagnostics_action_unresolved_headline'),
                summary: trans('tabula::tabula.ai.diagnostics_action_unresolved_summary'),
                resolvedAction: null,
                matchedCount: count($rowKeys),
                usedAi: $usedAi,
                cached: $cached,
                usage: $usage,
            );
        }

        $resolvedScope = $isSelectionOnly ? 'selection' : $this->resolveActionScope($builder, $action, $actionScope);
        $resolvedActionMeta = $action !== null
            ? [
                'key' => $action->getKey(),
                'label' => $action->getLabel(null, $request),
                'scope' => $resolvedScope,
            ]
            : null;

        $actionAuthManyMap = (! $tableAuthError && $action !== null && $action->hasAuthorizeMany() && ! $action->hasExplicitAuthorize() && $foundModelsCollection->isNotEmpty())
            ? $action->evaluateAuthorizeMany($request, $foundModelsCollection)
            : null;

        // Evict soft-deleted rows when TrashedFilter is unavailable and the action or per-row authorization denies them
        // (e.g. 2-parameter Policy::restore(User, Model) where schema-level auth passed before fetch).
        if (! $this->hasAuthorizedTrashedFilter($builder, $aiConfig, $request) && $modelsByRawId !== []) {
            $tokenByStrId = [];

            foreach ($rowKeys as $token) {
                $strId = (string) $decodedByToken[$token];

                if (! isset($tokenByStrId[$strId])) {
                    $tokenByStrId[$strId] = $token;
                }
            }

            $evictedAny = false;

            foreach ($modelsByRawId as $strId => $model) {
                if (! (is_object($model) && method_exists($model, 'trashed') && (bool) $model->trashed())) {
                    continue;
                }

                $token = $tokenByStrId[$strId] ?? '';
                $rawId = $token !== '' ? $decodedByToken[$token] : $strId;

                $shouldEvict = $action === null
                    || ! $action->includesTrashed()
                    || $this->inspectRowActionAuthorization(
                        action: $action,
                        table: $table,
                        config: $config,
                        request: $request,
                        model: $model,
                        rawId: $rawId,
                        token: $token,
                        actionAuthManyMap: $actionAuthManyMap,
                        skipTransitionFromStates: true,
                    )['allowed'] === false;

                if ($shouldEvict) {
                    unset($modelsByRawId[$strId]);
                    $evictedAny = true;
                }
            }

            if ($evictedAny) {
                $foundModelsCollection = new EloquentCollection(array_values($modelsByRawId));
            }
        }

        $rowLabelsByToken = [];

        foreach ($rowKeys as $index => $token) {
            $rawId = $decodedByToken[$token];
            $model = $tableAuthError ? null : ($modelsByRawId[(string) $rawId] ?? null);
            $rowLabelsByToken[$token] = $redactor->formatRowLabel($model, $token, $index, $config->getRowKey());
        }

        $foundRawIds = [];
        if (! $tableAuthError) {
            foreach ($modelsByRawId as $model) {
                $id = data_get($model, $config->getRowKey());
                if (is_int($id) || is_string($id)) {
                    $foundRawIds[] = $id;
                }
            }
        }

        $lockMap = (! $tableAuthError && $config->usesLockOnEdit() && $foundRawIds !== [] && $request->user() !== null)
            ? $this->resolveRowLockManager()->locksForRows($table->name(), $foundRawIds, $request)
            : [];

        $preloadedApprovals = (! $tableAuthError && $action !== null && $foundModelsCollection->isNotEmpty())
            ? $this->approvalBridge->preload($table, $config, $foundModelsCollection, $request, $action)
            : [];

        // Track per-row blocker IDs & reasons cleanly.
        $rowBlockerIds = array_fill_keys($rowKeys, []);
        $rowReasons = array_fill_keys($rowKeys, []);
        $blockingRowSet = [];
        $blockers = [];
        $remediations = [];
        $schemaBlocked = false;

        $recordRowBlocker = static function (string $rowKey, string $blockerId, string $reason, bool $isBlocking) use (&$rowBlockerIds, &$rowReasons, &$blockingRowSet): void {
            if (! in_array($blockerId, $rowBlockerIds[$rowKey], true)) {
                $rowBlockerIds[$rowKey][] = $blockerId;
            }

            if (! in_array($reason, $rowReasons[$rowKey], true)) {
                $rowReasons[$rowKey][] = $reason;
            }

            if ($isBlocking) {
                $blockingRowSet[$rowKey] = true;
            }
        };

        // --- GATE 1: Missing / out-of-scope rows ---
        $missingRowKeys = [];
        foreach ($rowKeys as $token) {
            $strId = (string) $decodedByToken[$token];

            if (! array_key_exists($strId, $modelsByRawId)) {
                $missingRowKeys[] = $token;
            }
        }

        if ($missingRowKeys !== []) {
            $reason = trans('tabula::tabula.ai.diagnostics_record_not_in_scope');
            $blockerId = 'blk_record_not_in_scope';
            $blockers[] = new AiDiagnosticBlocker(
                id: $blockerId,
                category: 'record_not_in_scope',
                severity: 'blocking',
                title: 'Record not in scope',
                reason: $reason,
                remediationHint: 'Deselect records that were deleted or moved out of your accessible view.',
                affectedRowKeys: $missingRowKeys,
            );

            foreach ($missingRowKeys as $rk) {
                $recordRowBlocker($rk, $blockerId, $reason, true);
            }
        }

        // --- GATE 2: Schema-level action authorization ---
        if ($action !== null) {
            $schemaAuthOk = PolicyResolver::authorizeTable($table, $config, $request)
                && PolicyResolver::authorizeActionForSchema($action, $table, $config, $request)
                && PolicyResolver::authorizeAction($action, $table, $config, $request, null);

            if (! $schemaAuthOk) {
                $schemaBlocked = true;
                $actionLabel = $action->getLabel(null, $request);
                $policyCheck = PolicyResolver::inspectActionAuthorization($action, $table, $config, $request, null);
                $reason = ($aiConfig->shouldRevealDiagnosticPolicyMessages() && $policyCheck['message'] !== null)
                    ? $redactor->sanitizeMessage($policyCheck['message'], 240)
                    : trans('tabula::tabula.ai.diagnostics_unauthorized_schema_default', ['action' => $actionLabel]);

                $blockerId = 'blk_action_unauthorized_schema';
                $ability = $action->getPolicyAbility();

                $blockers[] = new AiDiagnosticBlocker(
                    id: $blockerId,
                    category: 'action_unauthorized_schema',
                    severity: 'blocking',
                    title: "Unauthorized action: {$actionLabel}",
                    reason: $reason,
                    remediationHint: 'Request the required permission from an administrator.',
                    targetKey: $action->getKey(),
                    affectedRowKeys: $rowKeys,
                    meta: $ability !== null ? ['policy_ability' => $ability] : [],
                );

                foreach ($rowKeys as $rk) {
                    $recordRowBlocker($rk, $blockerId, $reason, true);
                }
            }
        }

        // --- GATE 3: Table Selection Predicate (SelectionConfig::selectableWhen) ---
        $selectionConfig = $config->getSelectionConfig();

        if (! $tableAuthError && $selectionConfig !== null && $selectionConfig->hasSelectablePredicate()) {
            $groupedUnselectable = [];

            foreach ($rowKeys as $token) {
                $model = $modelsByRawId[(string) $decodedByToken[$token]] ?? null;

                if ($model === null || $selectionConfig->isRowSelectable($model, $request)) {
                    continue;
                }

                $rawReason = $selectionConfig->unselectableReason($model, $request)
                    ?? trans('tabula::tabula.ai.diagnostics_unselectable_default');
                $reason = $redactor->sanitizeMessage($rawReason, 240);
                $groupedUnselectable[$reason][] = $token;
            }

            $groupIndex = 0;
            foreach ($groupedUnselectable as $reason => $affected) {
                $groupIndex++;
                $blockerId = $groupIndex === 1 ? 'blk_row_unselectable' : "blk_row_unselectable_{$groupIndex}";
                $blockers[] = new AiDiagnosticBlocker(
                    id: $blockerId,
                    category: 'row_unselectable',
                    severity: 'blocking',
                    title: 'Row cannot be selected',
                    reason: $reason,
                    remediationHint: 'Deselect unselectable rows to continue.',
                    affectedRowKeys: $affected,
                );

                foreach ($affected as $rk) {
                    $recordRowBlocker($rk, $blockerId, $reason, true);
                }
            }
        }

        // --- GATE 4: Selection Cohort Constraint (SelectionConfig::matchSelectedBy) ---
        $cohortKeepRemediations = [];

        if (! $tableAuthError && $selectionConfig !== null && $selectionConfig->hasCohortConstraint() && count($modelsByRawId) >= 2) {
            $cohortEval = $this->evaluateCohortMismatch(
                category: 'selection_cohort_mismatch',
                baseBlockerId: 'blk_cohort_selection',
                title: 'Selected rows belong to different cohorts',
                matchReason: $selectionConfig->getMatchReason(),
                rowKeys: $rowKeys,
                decodedByToken: $decodedByToken,
                modelsByRawId: $modelsByRawId,
                cohortResolver: static fn (mixed $model): array => $selectionConfig->resolveCohort($model),
                redactor: $redactor,
                remediationPrefix: 'rem_keep_sel_cohort',
            );

            if ($cohortEval !== null) {
                $blockers[] = $cohortEval['blocker'];

                foreach ($cohortEval['affected'] as $rk) {
                    $recordRowBlocker($rk, $cohortEval['blocker']->id, $cohortEval['blocker']->reason, true);
                }

                foreach ($cohortEval['remediations'] as $rem) {
                    $cohortKeepRemediations[] = $rem;
                }
            }
        }

        // --- GATE 5: Action Row Eligibility (Action::eligibleWhen & TransitionAction::$fromStates) ---
        $transitionColumn = null;
        $transitionFromStates = [];
        $failedFromStatesByToken = [];

        if ($action instanceof TransitionAction) {
            [$transitionColumn, $transitionFromStates] = $this->extractTransitionConstraints($action);
        }

        if (! $tableAuthError && $action !== null) {
            $groupedIneligible = [];

            foreach ($rowKeys as $token) {
                $model = $modelsByRawId[(string) $decodedByToken[$token]] ?? null;

                if ($model === null) {
                    continue;
                }

                if ($transitionFromStates !== [] && $transitionColumn !== null && ! $this->rowMatchesStates($model, $transitionColumn, $transitionFromStates)) {
                    $failedFromStatesByToken[$token] = true;
                }

                if ($action->isRowEligible($model, $request)) {
                    continue;
                }

                $reason = $redactor->sanitizeMessage($action->getIneligibleReason($model, $request), 240);
                $groupedIneligible[$reason][] = $token;
            }

            $idx = 0;
            foreach ($groupedIneligible as $reason => $affected) {
                $idx++;
                $blockerId = $idx === 1 ? 'blk_action_ineligible' : "blk_action_ineligible_{$idx}";
                $blockers[] = new AiDiagnosticBlocker(
                    id: $blockerId,
                    category: 'action_ineligible',
                    severity: 'blocking',
                    title: 'Row is not eligible for action',
                    reason: $reason,
                    remediationHint: 'Deselect ineligible rows before running this action.',
                    targetKey: $action->getKey(),
                    affectedRowKeys: $affected,
                );

                foreach ($affected as $rk) {
                    $recordRowBlocker($rk, $blockerId, $reason, true);
                }
            }
        }

        // --- GATE 6: Action Cohort Constraint (Action::matchSelectedBy) ---
        if (! $tableAuthError && $action !== null && $action->hasCohortConstraint() && count($modelsByRawId) >= 2) {
            $actionCohortEval = $this->evaluateCohortMismatch(
                category: 'action_cohort_mismatch',
                baseBlockerId: 'blk_cohort_action',
                title: 'Action requires matching cohort across selected rows',
                matchReason: $action->getMatchReason(),
                rowKeys: $rowKeys,
                decodedByToken: $decodedByToken,
                modelsByRawId: $modelsByRawId,
                cohortResolver: static fn (mixed $model): array => $action->resolveCohort($model),
                redactor: $redactor,
                remediationPrefix: 'rem_keep_action_cohort',
            );

            if ($actionCohortEval !== null) {
                $blockers[] = $actionCohortEval['blocker'];

                foreach ($actionCohortEval['affected'] as $rk) {
                    $recordRowBlocker($rk, $actionCohortEval['blocker']->id, $actionCohortEval['blocker']->reason, true);
                }

                foreach ($actionCohortEval['remediations'] as $rem) {
                    $cohortKeepRemediations[] = $rem;
                }
            }
        }

        // --- GATE 9 FIRST (pre-evaluate FEAT-03 so Gate 7 can deduplicate exclusive MakerChecker / Approval blockers cleanly) ---
        $feat03ResultsByToken = [];
        $suppressRowAuthTokens = [];

        if (! $tableAuthError && $action !== null) {
            foreach ($rowKeys as $token) {
                $rawId = $decodedByToken[$token];
                $model = $modelsByRawId[(string) $rawId] ?? null;

                if ($model === null) {
                    continue;
                }

                $inspection = $this->approvalBridge->inspectActionForRow(
                    action: $action,
                    table: $table,
                    config: $config,
                    row: $model,
                    rawId: $rawId,
                    request: $request,
                    preloadedApprovals: $preloadedApprovals,
                    redactor: $redactor,
                );

                if ($inspection['blockers'] !== []) {
                    $feat03ResultsByToken[$token] = $inspection['blockers'];

                    if ($inspection['suppress_row_auth']) {
                        $suppressRowAuthTokens[$token] = true;
                    }
                }
            }
        }

        // --- GATE 7: Per-row Action Authorization (Action::authorizeMany / authorize / PolicyResolver) ---
        if ($action !== null && ! $schemaBlocked) {
            $groupedUnauth = [];
            $revealPolicy = $aiConfig->shouldRevealDiagnosticPolicyMessages();
            $actionLabel = $action->getLabel(null, $request);

            foreach ($rowKeys as $token) {
                $rawId = $decodedByToken[$token];
                $model = $modelsByRawId[(string) $rawId] ?? null;

                if ($model === null) {
                    continue;
                }

                $authCheck = $this->inspectRowActionAuthorization(
                    action: $action,
                    table: $table,
                    config: $config,
                    request: $request,
                    model: $model,
                    rawId: $rawId,
                    token: $token,
                    actionAuthManyMap: $actionAuthManyMap,
                    skipTransitionFromStates: isset($failedFromStatesByToken[$token]),
                );

                if (! $authCheck['allowed']) {
                    // Suppress generic unauthorized blocker when failure is solely from FEAT-03 MakerChecker / ApprovalStage
                    // and the Laravel policy itself has not denied with a separate reason.
                    if (isset($suppressRowAuthTokens[$token]) && (! $revealPolicy || $authCheck['message'] === null)) {
                        $separatePolicyDenied = $config->usesPolicy()
                            && ! $action->hasExplicitAuthorize()
                            && $action->getPolicyAbility() !== null
                            && ! PolicyResolver::allows($request, $config, $table, $action->getPolicyAbility(), $model);

                        if (! $separatePolicyDenied) {
                            continue;
                        }
                    }

                    $reason = ($revealPolicy && $authCheck['message'] !== null)
                        ? $redactor->sanitizeMessage($authCheck['message'], 240)
                        : trans('tabula::tabula.ai.diagnostics_unauthorized_action_default', ['action' => $actionLabel]);

                    $groupedUnauth[$reason][] = $token;
                }
            }

            $idx = 0;
            foreach ($groupedUnauth as $reason => $affected) {
                $idx++;
                $blockerId = $idx === 1 ? 'blk_action_unauthorized_row' : "blk_action_unauthorized_row_{$idx}";
                $blockers[] = new AiDiagnosticBlocker(
                    id: $blockerId,
                    category: 'action_unauthorized_row',
                    severity: 'blocking',
                    title: 'Row action unauthorized',
                    reason: $reason,
                    remediationHint: 'Deselect unauthorized rows before proceeding.',
                    targetKey: $action->getKey(),
                    affectedRowKeys: $affected,
                );

                foreach ($affected as $rk) {
                    $recordRowBlocker($rk, $blockerId, $reason, true);
                }
            }
        }

        // --- GATE 8: Active Row Edit Locks (RowLockManager) ---
        if ($config->usesLockOnEdit() && $lockMap !== []) {
            $revealHolders = $aiConfig->shouldRevealDiagnosticLockHolders();
            $isBlockingLock = $config->shouldBlockOtherEditors();
            $severity = $isBlockingLock ? 'blocking' : 'warning';
            $groupedLocks = [];

            foreach ($rowKeys as $token) {
                $rawId = (string) $decodedByToken[$token];
                $lock = $lockMap[$rawId] ?? null;

                if ($lock === null) {
                    continue;
                }

                $holderName = $revealHolders
                    ? $redactor->sanitizeMessage((string) $lock['name'], 60)
                    : trans('tabula::tabula.ai.diagnostics_another_user');
                $expiresAt = (string) ($lock['expires_at'] ?? '');
                $remainingSeconds = 0;

                if ($expiresAt !== '') {
                    $remainingSeconds = max(0, (int) CarbonImmutable::now('UTC')->diffInSeconds(CarbonImmutable::parse($expiresAt), false));
                }

                $signature = "{$holderName}|{$expiresAt}";
                $groupedLocks[$signature]['tokens'][] = $token;
                $groupedLocks[$signature]['holder'] = $holderName;
                $groupedLocks[$signature]['expires_at'] = $expiresAt;
                $groupedLocks[$signature]['remaining'] = $remainingSeconds;
            }

            $idx = 0;
            foreach ($groupedLocks as $entry) {
                $idx++;
                $blockerId = $idx === 1 ? 'blk_row_locked' : "blk_row_locked_{$idx}";
                $secondsStr = $entry['remaining'].'s';
                $reason = "Currently being edited by {$entry['holder']} (lock expires in ~{$secondsStr}).";

                $blockers[] = new AiDiagnosticBlocker(
                    id: $blockerId,
                    category: 'row_locked',
                    severity: $severity,
                    title: $isBlockingLock ? 'Row locked by another editor' : 'Advisory row lock active',
                    reason: $reason,
                    remediationHint: $isBlockingLock ? 'Wait for the edit lock to expire or deselect this row.' : null,
                    affectedRowKeys: $entry['tokens'],
                    meta: [
                        'lock_expires_at' => $entry['expires_at'],
                        'lock_remaining_seconds' => $entry['remaining'],
                    ],
                );

                foreach ($entry['tokens'] as $rk) {
                    $recordRowBlocker($rk, $blockerId, $reason, $isBlockingLock);
                }
            }
        }

        // --- GATE 9 EMISSION: FEAT-03 MakerChecker & ApprovalStage / Quorum Blockers ---
        if ($feat03ResultsByToken !== []) {
            $groupedFeat03 = [];

            foreach ($feat03ResultsByToken as $token => $items) {
                foreach ($items as $item) {
                    $sig = $item['category'].'|'.$item['severity'].'|'.$item['reason'];
                    $groupedFeat03[$sig]['item'] = $item;
                    $groupedFeat03[$sig]['tokens'][] = $token;
                }
            }

            $counters = [];
            foreach ($groupedFeat03 as $entry) {
                $item = $entry['item'];
                $cat = $item['category'];
                $counters[$cat] = ($counters[$cat] ?? 0) + 1;
                $blockerId = $counters[$cat] === 1 ? $item['id'] : $item['id'].'_'.$counters[$cat];
                $isBlocking = $item['severity'] === 'blocking';

                $blockers[] = new AiDiagnosticBlocker(
                    id: $blockerId,
                    category: $cat,
                    severity: $item['severity'],
                    title: $item['title'],
                    reason: $item['reason'],
                    remediationHint: $item['remediation_hint'],
                    targetKey: $item['target_key'],
                    affectedRowKeys: $entry['tokens'],
                    meta: $item['meta'],
                );

                foreach ($entry['tokens'] as $rk) {
                    $recordRowBlocker($rk, $blockerId, $item['reason'], $isBlocking);
                }
            }
        }

        // --- GATE 10: Batch Cardinality & Select-All-Matching ---
        $foundCount = count($modelsByRawId);

        if ($action !== null) {
            $maxRecords = $action->getMaxRecords();

            if ($foundCount > $maxRecords) {
                $reason = "Selected {$foundCount} rows, exceeding maximum batch size of {$maxRecords}.";
                $blockers[] = new AiDiagnosticBlocker(
                    id: 'blk_batch_max_records',
                    category: 'batch_limit_exceeded',
                    severity: 'blocking',
                    title: "Maximum batch size exceeded ({$maxRecords})",
                    reason: $reason,
                    remediationHint: "Select {$maxRecords} or fewer rows.",
                    targetKey: $action->getKey(),
                    expectedValue: (string) $maxRecords,
                    actualValue: (string) $foundCount,
                );
                $schemaBlocked = true;
            }

            if ($action instanceof CompareRowsAction) {
                $minRows = $action->getMinRows();
                $maxRows = $action->getMaxRows();

                if ($foundCount < $minRows) {
                    $reason = "Select at least {$minRows} rows to compare (currently {$foundCount}).";
                    $blockers[] = new AiDiagnosticBlocker(
                        id: 'blk_compare_min_rows',
                        category: 'batch_limit_exceeded',
                        severity: 'blocking',
                        title: "Minimum {$minRows} rows required",
                        reason: $reason,
                        remediationHint: 'Select additional eligible rows.',
                        targetKey: $action->getKey(),
                        expectedValue: (string) $minRows,
                        actualValue: (string) $foundCount,
                    );
                    $schemaBlocked = true;
                } elseif ($foundCount > $maxRows) {
                    $reason = "Cannot compare more than {$maxRows} rows (currently {$foundCount}).";
                    $blockers[] = new AiDiagnosticBlocker(
                        id: 'blk_compare_max_rows',
                        category: 'batch_limit_exceeded',
                        severity: 'blocking',
                        title: "Maximum {$maxRows} rows allowed",
                        reason: $reason,
                        remediationHint: "Keep at most {$maxRows} rows selected.",
                        targetKey: $action->getKey(),
                        expectedValue: (string) $maxRows,
                        actualValue: (string) $foundCount,
                    );
                    $schemaBlocked = true;
                }
            }
        }

        if ($selectAllMatching && (! $config->allowsSelectAllMatching() || ($selectionConfig !== null && $selectionConfig->getAllowSelectAllMatching() === false))) {
            $blockers[] = new AiDiagnosticBlocker(
                id: 'blk_select_all_disabled',
                category: 'batch_limit_exceeded',
                severity: 'blocking',
                title: 'Select-all-matching is disabled',
                reason: 'This table does not allow select-all-matching operations across pages.',
                remediationHint: 'Select specific rows on the current page instead.',
            );
            $schemaBlocked = true;
        }

        // Build per-row diagnostic breakdown.
        $rowDiagnostics = [];
        $blockedRowKeys = array_keys($blockingRowSet);

        foreach ($rowKeys as $token) {
            $isEligible = ! $schemaBlocked && ! isset($blockingRowSet[$token]);
            $rowDiagnostics[] = new AiDiagnosticRowReport(
                rowKey: $token,
                rowLabel: $rowLabelsByToken[$token],
                eligible: $isEligible,
                blockerIds: $rowBlockerIds[$token],
                reasons: $rowReasons[$token],
            );
        }

        // 4. Synthesize verified 1-click selection remediations.
        $eligibleRowKeys = array_values(array_diff($rowKeys, $blockedRowKeys));
        $minRequired = $action instanceof CompareRowsAction ? $action->getMinRows() : 1;

        if (! $schemaBlocked && $blockedRowKeys !== [] && count($eligibleRowKeys) >= $minRequired) {
            $blockedCount = count($blockedRowKeys);
            $eligibleCount = count($eligibleRowKeys);
            $remediations[] = new AiDiagnosticRemediation(
                id: 'rem_deselect_blocked',
                kind: 'selection_patch',
                label: "Deselect {$blockedCount} blocked row(s) (keep {$eligibleCount} eligible)",
                primary: true,
                verified: true,
                selectionPatch: [
                    'operation' => 'deselect_rows',
                    'row_keys' => array_values($blockedRowKeys),
                ],
            );
        }

        foreach ($cohortKeepRemediations as $cohortRem) {
            // Avoid duplicating identical primary button when deselect already yields exact same remaining keys.
            $cohortKeys = $cohortRem['selection_patch']['row_keys'] ?? [];
            sort($cohortKeys);
            $sortedEligible = $eligibleRowKeys;
            sort($sortedEligible);

            if ($remediations !== [] && $cohortKeys === $sortedEligible) {
                continue;
            }

            $remediations[] = new AiDiagnosticRemediation(
                id: $cohortRem['id'],
                kind: 'selection_patch',
                label: $cohortRem['label'],
                primary: $remediations === [],
                verified: count($cohortKeys) >= $minRequired,
                selectionPatch: $cohortRem['selection_patch'],
            );
        }

        $hasBlocking = false;
        foreach ($blockers as $b) {
            if ($b->severity === 'blocking') {
                $hasBlocking = true;

                break;
            }
        }

        $status = $hasBlocking ? 'blocked' : 'eligible';
        $actionName = $resolvedActionMeta['label'] ?? 'Selection';

        if (! $hasBlocking) {
            $headline = $rowKeys === []
                ? "{$actionName} is permitted for your account."
                : 'All '.count($rowKeys)." selected row(s) are eligible for {$actionName}.";
            $summary = $blockers !== []
                ? 'Rows are eligible, with advisory warnings listed below.'
                : 'No blocking constraints detected.';
        } else {
            $blockedCount = $schemaBlocked ? count($rowKeys) : count($blockedRowKeys);
            $headline = "{$actionName} cannot run on {$blockedCount} of ".count($rowKeys).' selected row(s).';
            $blockerTitles = array_slice(array_map(static fn (AiDiagnosticBlocker $b): string => $b->title, $blockers), 0, 3);
            $summary = count($eligibleRowKeys).' row(s) are eligible. Blocked by: '.implode('; ', $blockerTitles).'.';
        }

        return $this->makeResult(
            status: $status,
            headline: $headline,
            summary: $summary,
            resolvedAction: $resolvedActionMeta,
            matchedCount: count($rowKeys),
            blockers: $blockers,
            remediations: $remediations,
            rowDiagnostics: $rowDiagnostics,
            usedAi: $usedAi,
            cached: $cached,
            usage: $usage,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string|int>  $uniqueIds
     * @return array<string, mixed>
     */
    private function fetchScopedModels(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        TableBuilder $builder,
        Request $request,
        array $uniqueIds,
        ?Action $action,
        bool $allowActionTrashed = false,
    ): array {
        if ($uniqueIds === []) {
            return [];
        }

        $rowKeyName = $config->getRowKey();
        $customDs = $table->dataSource();
        $isEloquent = $customDs === null || $customDs instanceof EloquentDataSource;

        if (! $isEloquent) {
            $emptyContext = new TableQueryContext(
                table: $table,
                config: $config,
                state: new TableQueryState(timezone: $config->resolveTimezone($request)),
                request: $request,
                visibleColumns: [],
                visibleFilters: [],
                endpoint: 'ai_diagnose',
            );

            $lookup = array_flip(array_map('strval', $uniqueIds));
            $modelsByRawId = [];

            foreach ($customDs->cursor($emptyContext) as $row) {
                $id = data_get($row, $rowKeyName);

                if ((is_int($id) || is_string($id)) && isset($lookup[(string) $id])) {
                    $modelsByRawId[(string) $id] = $row;
                }
            }

            return $modelsByRawId;
        }

        $query = $table->query();
        TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);

        $includeTrashed = ($allowActionTrashed && $action !== null && $action->includesTrashed())
            || $this->hasAuthorizedTrashedFilter($builder, $aiConfig, $request);

        if ($includeTrashed && $query->hasMacro('withTrashed')) {
            $query->withTrashed();
        }

        $emptyContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState(timezone: $config->resolveTimezone($request)),
            request: $request,
            visibleColumns: [],
            visibleFilters: [],
            endpoint: 'ai_diagnose',
        );

        $table->beforeQuery($query, $emptyContext);

        $qualifiedKey = $query->getModel()->qualifyColumn($rowKeyName);
        $models = $query->whereIn($qualifiedKey, $uniqueIds)->get();
        $modelsByRawId = [];

        foreach ($models as $model) {
            $id = data_get($model, $rowKeyName);

            if ((is_int($id) || is_string($id)) && $id !== '') {
                $modelsByRawId[(string) $id] = $model;
            }
        }

        return $modelsByRawId;
    }

    /**
     * Evaluate cohort mismatch across selected rows with strict MaskedTextCell & hidden-column redaction.
     *
     * @param  list<string>  $rowKeys
     * @param  array<string, string|int>  $decodedByToken
     * @param  array<string, mixed>  $modelsByRawId
     * @param  callable(mixed): array<string, bool|float|int|string|null>  $cohortResolver
     * @return array{
     *     blocker: AiDiagnosticBlocker,
     *     affected: list<string>,
     *     remediations: list<array{id: string, label: string, selection_patch: array{operation: 'keep_rows', row_keys: list<string>}}>,
     * }|null
     */
    private function evaluateCohortMismatch(
        string $category,
        string $baseBlockerId,
        string $title,
        ?string $matchReason,
        array $rowKeys,
        array $decodedByToken,
        array $modelsByRawId,
        callable $cohortResolver,
        AiDiagnosticValueRedactor $redactor,
        string $remediationPrefix,
    ): ?array {
        $groups = [];

        foreach ($rowKeys as $token) {
            $model = $modelsByRawId[(string) $decodedByToken[$token]] ?? null;

            if ($model === null) {
                continue;
            }

            $cohort = $cohortResolver($model);
            ksort($cohort);
            $sig = json_encode($cohort, JSON_THROW_ON_ERROR);

            if (! isset($groups[$sig])) {
                $labelParts = [];
                $anyRedacted = false;

                foreach ($cohort as $cKey => $cVal) {
                    $formatted = $redactor->formatCohortValue($model, $cKey, $cVal);

                    if ($formatted['redacted']) {
                        $anyRedacted = true;
                        $display = $formatted['value'] ?? '[Redacted]';
                    } else {
                        $display = $formatted['value'] ?? 'null';
                    }

                    $labelParts[] = "{$cKey} = {$display}";
                }

                $groups[$sig] = [
                    'label' => $labelParts !== [] ? implode(', ', $labelParts) : 'Default cohort',
                    'redacted' => $anyRedacted,
                    'tokens' => [],
                ];
            }

            $groups[$sig]['tokens'][] = $token;
        }

        if (count($groups) <= 1) {
            return null;
        }

        $groupList = array_values($groups);
        usort($groupList, static fn (array $a, array $b): int => count($b['tokens']) <=> count($a['tokens']));

        $anyGroupRedacted = false;
        $breakdownParts = [];
        $remediations = [];

        foreach ($groupList as $idx => $grp) {
            if ($grp['redacted']) {
                $anyGroupRedacted = true;
            }

            $count = count($grp['tokens']);
            $breakdownParts[] = "{$count} row(s) have {$grp['label']}";

            if ($idx < 2) {
                $remediations[] = [
                    'id' => "{$remediationPrefix}_{$idx}",
                    'label' => "Keep only {$grp['label']} ({$count} row(s))",
                    'selection_patch' => [
                        'operation' => 'keep_rows',
                        'row_keys' => array_values($grp['tokens']),
                    ],
                ];
            }
        }

        $affected = [];
        for ($i = 1, $total = count($groupList); $i < $total; $i++) {
            foreach ($groupList[$i]['tokens'] as $tk) {
                $affected[] = $tk;
            }
        }

        $prefixReason = is_string($matchReason) && trim($matchReason) !== ''
            ? rtrim(trim($matchReason), '.').'. '
            : '';

        $blocker = new AiDiagnosticBlocker(
            id: $baseBlockerId,
            category: $category,
            severity: 'blocking',
            title: $title,
            reason: $redactor->sanitizeMessage($prefixReason.implode('; ', $breakdownParts).'.', 240),
            remediationHint: 'Keep only rows belonging to a single matching cohort.',
            redacted: $anyGroupRedacted,
            affectedRowKeys: $affected,
        );

        return [
            'blocker' => $blocker,
            'affected' => $affected,
            'remediations' => $remediations,
        ];
    }

    /**
     * @return array{0: ?string, 1: list<string>}
     */
    private function extractTransitionConstraints(TransitionAction $action): array
    {
        try {
            $col = (new ReflectionProperty(TransitionAction::class, 'transitionColumn'))->getValue($action);
            $states = (new ReflectionProperty(TransitionAction::class, 'fromStates'))->getValue($action);

            return [
                is_string($col) ? $col : null,
                is_array($states) ? array_values(array_map('strval', $states)) : [],
            ];
        } catch (\Throwable) {
            return [null, []];
        }
    }

    /**
     * @param  list<string>  $fromStates
     */
    private function rowMatchesStates(mixed $row, string $column, array $fromStates): bool
    {
        $raw = data_get($row, $column);

        if ($raw === null) {
            return false;
        }

        return in_array(ScalarNormalizer::toString($raw), $fromStates, true);
    }

    private function decodeRowKey(AbstractTable $table, TableConfig $config, Request $request, string $rowKey): string|int
    {
        return $this->rowKeyEncoders
            ->encoder($config->getRowKeyEncoder())
            ->decode(
                $rowKey,
                $this->rowKeyEncoders->tableScope($table),
                $this->rowKeyEncoders->routeScope($table),
                $this->rowKeyEncoders->actorScope($request),
            );
    }

    private function hasAuthorizedTrashedFilter(TableBuilder $builder, AiConfig $aiConfig, Request $request): bool
    {
        $excluded = array_flip($aiConfig->getExcludedFilters());

        foreach ($builder->filters() as $filter) {
            if ($filter instanceof TrashedFilter
                && $filter->isVisible($request)
                && ! isset($excluded[$filter->getKey()])) {
                return true;
            }
        }

        return false;
    }

    private function resolveActionScope(TableBuilder $builder, ?Action $action, ?string $explicitScope): string
    {
        if ($explicitScope !== null && $explicitScope !== '') {
            return $explicitScope;
        }

        if ($action === null) {
            return 'selection';
        }

        $targetKey = $action->getKey();

        foreach ($builder->bulkActions() as $item) {
            if ($this->actionMatchesItem($item, $targetKey)) {
                return 'bulk';
            }
        }

        foreach ($builder->rowActions() as $item) {
            if ($this->actionMatchesItem($item, $targetKey)) {
                return 'row';
            }
        }

        return 'bulk';
    }

    private function actionMatchesItem(mixed $item, string $targetKey): bool
    {
        if ($item instanceof ActionGroup) {
            foreach ($item->getActions() as $child) {
                if ($child->getKey() === $targetKey) {
                    return true;
                }
            }

            return false;
        }

        return $item instanceof Action && $item->getKey() === $targetKey;
    }

    private function resolveRowLockManager(): RowLockManager
    {
        return $this->rowLockManager ?? new RowLockManager;
    }

    /**
     * Evaluate per-row action authorization using batch authorizeMany map when available, then PolicyResolver.
     *
     * @param  Action<mixed>  $action
     * @param  AbstractTable<mixed>  $table
     * @param  array<string|int, bool>|null  $actionAuthManyMap
     * @return array{allowed: bool, message: ?string}
     */
    private function inspectRowActionAuthorization(
        Action $action,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $model,
        string|int $rawId,
        string $token,
        ?array $actionAuthManyMap,
        bool $skipTransitionFromStates,
    ): array {
        // Batch-evaluated authorizeMany check first (zero N+1, nullable lookup parity without reset()).
        $usesActionAuthMany = $actionAuthManyMap !== null && ! $action->hasExplicitAuthorize();
        $batchAllowed = $usesActionAuthMany
            ? $this->resolveBatchAuthorization($actionAuthManyMap, $rawId, $token)
            : null;

        if ($usesActionAuthMany && $batchAllowed !== true) {
            return ['allowed' => false, 'message' => null];
        }

        return PolicyResolver::inspectActionAuthorization(
            action: $action,
            table: $table,
            config: $config,
            request: $request,
            row: $model,
            skipTransitionFromStates: $skipTransitionFromStates,
            skipAuthorizeMany: $batchAllowed === true,
        );
    }

    /**
     * @param  array<string|int, bool>|null  $batchMap
     */
    private function resolveBatchAuthorization(
        ?array $batchMap,
        string|int $rawKey,
        string $encodedKey,
    ): ?bool {
        if ($batchMap === null) {
            return null;
        }

        if (array_key_exists($encodedKey, $batchMap)) {
            return (bool) $batchMap[$encodedKey];
        }

        if (array_key_exists($rawKey, $batchMap)) {
            return (bool) $batchMap[$rawKey];
        }

        $stringRawKey = (string) $rawKey;

        if (array_key_exists($stringRawKey, $batchMap)) {
            return (bool) $batchMap[$stringRawKey];
        }

        return null;
    }

    /**
     * @param  array{key: string, label: string, scope: string}|null  $resolvedAction
     * @param  list<AiDiagnosticBlocker>  $blockers
     * @param  list<AiDiagnosticRemediation>  $remediations
     * @param  list<AiDiagnosticRowReport>  $rowDiagnostics
     */
    private function makeResult(
        string $status,
        string $headline,
        string $summary,
        ?array $resolvedAction,
        int $matchedCount,
        array $blockers = [],
        array $remediations = [],
        array $rowDiagnostics = [],
        bool $usedAi = false,
        bool $cached = false,
        ?AiTokenUsage $usage = null,
    ): AiDiagnosticResult {
        return new AiDiagnosticResult(
            diagnosticId: Str::uuid7()->toString(),
            mode: 'action_eligibility',
            status: $status,
            headline: $headline,
            summary: $summary,
            resolvedLookup: [],
            resolvedAction: $resolvedAction,
            matchedCount: $matchedCount,
            blockers: $blockers,
            remediations: $remediations,
            rowDiagnostics: $rowDiagnostics,
            usedAi: $usedAi,
            cached: $cached,
            generatedAt: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            usage: $usage,
        );
    }
}
