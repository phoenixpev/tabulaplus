<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use ReflectionMethod;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalManager;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\MakerCheckerGuard;
use Tabula\Approvals\MakerCheckerResult;
use Tabula\Contracts\ApprovalStore;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableConfig;
use Throwable;
use UnitEnum;

/**
 * Decoupled runtime inspection bridge for FEAT-03 MakerCheckerGuard and ApprovalChain/ApprovalStage controls
 * using class_exists() and method_exists() guards with zero hard FEAT-03 package dependencies.
 */
final class ApprovalDiagnosticBridge
{
    /** @var list<string> */
    private const array STORE_CANDIDATES = [
        'Tabula\Approvals\Contracts\ApprovalStore',
        'Tabula\Contracts\ApprovalStore',
        'Tabula\Approvals\ApprovalStore',
    ];

    /**
     * Batch-preload approval requests when FEAT-03 store/action hooks are attached to prevent N+1 queries.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  Collection<int, mixed>  $models
     * @return array<string|int, mixed>
     */
    public function preload(
        AbstractTable $table,
        TableConfig $config,
        Collection $models,
        Request $request,
        ?Action $action = null,
    ): array {
        if ($models->isEmpty() || $action === null) {
            return [];
        }

        $chain = $this->resolveChain($action);
        $store = $this->resolveStore($action, $chain);

        if ($store === null) {
            return [];
        }

        $rowKeyName = $config->getRowKey();
        $rawIds = [];
        $eloquentModels = [];
        $modelIdsByObj = [];

        foreach ($models as $model) {
            $id = data_get($model, $rowKeyName);

            if ((is_int($id) || is_string($id)) && $id !== '') {
                $rawIds[] = $id;

                if ($model instanceof Model) {
                    $eloquentModels[] = $model;
                    $modelIdsByObj[spl_object_id($model)] = $id;
                }
            }
        }

        if ($rawIds === []) {
            return [];
        }

        try {
            if (class_exists(ApprovalChain::class)
                && $chain instanceof ApprovalChain
                && $eloquentModels !== []
            ) {
                $hasOverrideStore = method_exists($action, 'getApprovalStore') && is_object($action->getApprovalStore());

                if (! $hasOverrideStore && class_exists(ApprovalEngine::class)) {
                    $engine = ApprovalEngine::resolveInstance();
                    $engine->preloadForPage($chain, $eloquentModels, $request);
                    $preloaded = [];

                    foreach ($eloquentModels as $model) {
                        $reqData = $engine->findRequest($chain, $model, $request);

                        if ($reqData !== null) {
                            $rowId = $modelIdsByObj[spl_object_id($model)] ?? $model->getKey();

                            if (is_int($rowId) || is_string($rowId)) {
                                $preloaded[$rowId] = $reqData;
                            }
                        }
                    }

                    return $preloaded;
                }

                if ($store instanceof ApprovalStore) {
                    $tenantScope = $this->resolveTenantScope($request, $chain);
                    $foundMap = $store->findManyForModels($chain, $eloquentModels, $tenantScope);
                    $preloaded = [];

                    foreach ($eloquentModels as $model) {
                        $mKey = (string) $model->getKey();

                        if (isset($foundMap[$mKey])) {
                            $rowId = $modelIdsByObj[spl_object_id($model)] ?? $model->getKey();

                            if (is_int($rowId) || is_string($rowId)) {
                                $preloaded[$rowId] = $foundMap[$mKey];
                            }
                        }
                    }

                    return $preloaded;
                }
            }

            if (method_exists($store, 'findForRows')) {
                $res = $store->findForRows($table, $models, $request, $chain);

                return is_array($res) ? $res : [];
            }

            if (method_exists($store, 'forRows')) {
                $res = $store->forRows($table->name(), $rawIds, $request, $chain);

                return is_array($res) ? $res : [];
            }

            if (method_exists($store, 'getForRows')) {
                $res = $store->getForRows($table, $rawIds, $request, $chain);

                return is_array($res) ? $res : [];
            }
        } catch (Throwable) {
            return [];
        }

        return [];
    }

    /**
     * Inspect MakerCheckerGuard and ApprovalChain/ApprovalStage controls for a single row.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string|int, mixed>  $preloadedApprovals
     * @return array{
     *     blockers: list<array{
     *         id: string,
     *         category: string,
     *         severity: 'blocking'|'warning'|'info',
     *         title: string,
     *         reason: string,
     *         remediation_hint: ?string,
     *         target_key: ?string,
     *         meta: array<string, mixed>,
     *     }>,
     *     suppress_row_auth: bool,
     * }
     */
    public function inspectActionForRow(
        Action $action,
        AbstractTable $table,
        TableConfig $config,
        mixed $row,
        string|int $rawId,
        Request $request,
        array $preloadedApprovals,
        AiDiagnosticValueRedactor $redactor,
    ): array {
        $blockers = [];
        $suppressRowAuth = false;

        $makerGuard = method_exists($action, 'getMakerChecker') ? $action->getMakerChecker() : null;
        $chain = $this->resolveChain($action);

        if (class_exists(ApprovalChain::class)
            && $chain instanceof ApprovalChain
            && $row instanceof Model
            && class_exists(ApprovalEngine::class)
        ) {
            if (is_object($makerGuard) && ! ($makerGuard instanceof MakerCheckerGuard) && method_exists($makerGuard, 'evaluate')) {
                $evalResult = $this->invokeMakerChecker($makerGuard, $request, $row);
                $mcBlocker = $this->buildMakerCheckerBlocker($evalResult, $redactor);

                if ($mcBlocker !== null) {
                    $blockers[] = $mcBlocker;
                    $suppressRowAuth = true;
                }
            }

            $preloadedEntry = $preloadedApprovals[$rawId] ?? null;
            $requestData = $preloadedEntry instanceof ApprovalRequestData ? $preloadedEntry : null;
            $extraGuard = $makerGuard instanceof MakerCheckerGuard ? $makerGuard : null;

            $eval = ApprovalEngine::resolveInstance()->evaluateActorState(
                $chain,
                $row,
                $request,
                $requestData,
                extraGuard: $extraGuard,
            );

            if ($eval['request'] === null) {
                $rawModelStatus = ScalarNormalizer::toNullableString(data_get($row, $chain->getStatusColumn()), allowBool: false);
                $isPendingModelStatus = $rawModelStatus === $chain->getPendingStatus();
                $state = [
                    'status' => ($rawModelStatus !== null && ! $isPendingModelStatus) ? $rawModelStatus : 'not_pending',
                    'reason' => ($rawModelStatus !== null && ! $isPendingModelStatus)
                        ? null
                        : 'This record is not awaiting approval in the current scope.',
                ];
                $blocker = $this->interpretApprovalState($state, $redactor);

                if ($blocker !== null) {
                    $blockers[] = $blocker;
                    $suppressRowAuth = true;
                }
            } else {
                $reqData = $eval['request'];

                if ($eval['maker_blocked'] && $eval['maker_result'] !== null) {
                    $mcBlocker = $this->buildMakerCheckerBlocker($eval['maker_result'], $redactor);

                    if ($mcBlocker !== null) {
                        $blockers[] = $mcBlocker;
                        $suppressRowAuth = true;
                    }
                }

                $statusVal = ScalarNormalizer::enumValue($reqData->status);
                $activeStage = $eval['active_stage'];
                $stageKey = $activeStage?->getKey() ?? $reqData->currentStageKey;
                $stageLabel = $activeStage?->getLabel() ?? $stageKey;

                $state = [
                    'status' => $statusVal,
                    'stage_key' => $stageKey,
                    'stage_label' => $stageLabel,
                    'stage_index' => $eval['stage_index'] > 0 ? $eval['stage_index'] : null,
                    'total_stages' => $eval['total_stages'] > 0 ? $eval['total_stages'] : null,
                    'quorum_current' => $reqData->quorumCurrent,
                    'quorum_required' => $reqData->quorumRequired,
                    'actor_authorized' => $statusVal === 'pending' ? $eval['stage_authorized'] : null,
                    'already_voted' => $eval['already_voted'],
                ];

                $approvalBlocker = $this->interpretApprovalState($state, $redactor);

                if ($approvalBlocker !== null) {
                    $blockers[] = $approvalBlocker;
                    $suppressRowAuth = true;
                }
            }

            return [
                'blockers' => $blockers,
                'suppress_row_auth' => $suppressRowAuth,
            ];
        }

        if (is_object($makerGuard) && method_exists($makerGuard, 'evaluate')) {
            $evalResult = $this->invokeMakerChecker($makerGuard, $request, $row);
            $mcBlocker = $this->buildMakerCheckerBlocker($evalResult, $redactor);

            if ($mcBlocker !== null) {
                $blockers[] = $mcBlocker;
                $suppressRowAuth = true;
            }
        }

        if (is_object($chain)) {
            $approvalState = $this->resolveApprovalState($action, $chain, $table, $row, $rawId, $request, $preloadedApprovals);

            if ($approvalState !== null) {
                $approvalBlocker = $this->interpretApprovalState($approvalState, $redactor);

                if ($approvalBlocker !== null) {
                    $blockers[] = $approvalBlocker;
                    $suppressRowAuth = true;
                }
            }
        }

        return [
            'blockers' => $blockers,
            'suppress_row_auth' => $suppressRowAuth,
        ];
    }

    private function resolveChain(Action $action): ?object
    {
        if (method_exists($action, 'getApprovalChain')) {
            $chain = $action->getApprovalChain();

            if (is_object($chain)) {
                return $chain;
            }
        }

        if (method_exists($action, 'getChain')) {
            $chain = $action->getChain();

            if (is_object($chain)) {
                return $chain;
            }
        }

        return null;
    }

    private function resolveTenantScope(Request $request, ?ApprovalChain $chain = null): ?string
    {
        if (! class_exists(ApprovalManager::class)) {
            return null;
        }

        try {
            $container = Container::getInstance();
            $manager = $container->bound(ApprovalManager::class)
                ? $container->make(ApprovalManager::class)
                : new ApprovalManager;

            return $manager->resolveTenantScope($request, $chain);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{
     *     id: string,
     *     category: string,
     *     severity: 'blocking'|'warning'|'info',
     *     title: string,
     *     reason: string,
     *     remediation_hint: ?string,
     *     target_key: ?string,
     *     meta: array<string, mixed>,
     * }|null
     */
    private function buildMakerCheckerBlocker(mixed $evalResult, AiDiagnosticValueRedactor $redactor): ?array
    {
        $allowed = $evalResult instanceof MakerCheckerResult
            ? $evalResult->allowed
            : $this->readBool($evalResult, ['allowed', 'isAllowed', 'passed'], default: true);

        if ($allowed) {
            return null;
        }

        if ($evalResult instanceof MakerCheckerResult) {
            $rawReason = $evalResult->reason
                ?? 'Segregation of duties prevents you from performing this action on this record.';
            $rawViolated = $evalResult->violatedColumns;
            $canBreakGlass = $evalResult->canBreakGlass;
        } else {
            $rawReason = $this->readString($evalResult, ['reason', 'message', 'getReason'])
                ?? 'Segregation of duties prevents you from performing this action on this record.';
            $rawViolated = $this->readStringList($evalResult, ['violatedColumns', 'violated_columns', 'columns', 'getViolatedColumns']);
            $canBreakGlass = $this->readBool($evalResult, ['canBreakGlass', 'can_break_glass', 'breakGlassAllowed'], default: false);
        }

        $safeColumns = [];

        foreach ($rawViolated as $col) {
            $safeColumns[] = $redactor->isSensitiveTarget($col)
                ? '[redacted]'
                : $redactor->sanitizeMessage($col, 80);
        }

        return [
            'id' => $canBreakGlass ? 'blk_maker_checker_break_glass' : 'blk_maker_checker',
            'category' => 'maker_checker_blocked',
            'severity' => $canBreakGlass ? 'warning' : 'blocking',
            'title' => 'Maker-checker segregation of duties',
            'reason' => $redactor->sanitizeMessage($rawReason, 240),
            'remediation_hint' => $canBreakGlass
                ? 'You are authorized to use a Break-Glass override by providing a mandatory justification in the action dialog.'
                : 'Have another authorized reviewer perform this action, or deselect this row.',
            'target_key' => $safeColumns[0] ?? null,
            'meta' => [
                'violated_columns' => $safeColumns,
                'can_break_glass' => $canBreakGlass,
            ],
        ];
    }

    private function resolveStore(Action $action, ?object $chain): ?object
    {
        if (method_exists($action, 'getApprovalStore')) {
            $store = $action->getApprovalStore();

            if (is_object($store)) {
                return $store;
            }
        }

        if ($chain !== null && method_exists($chain, 'getStore')) {
            $store = $chain->getStore();

            if (is_object($store)) {
                return $store;
            }
        }

        $container = Container::getInstance();

        if (class_exists(ApprovalChain::class)
            && $chain instanceof ApprovalChain
            && class_exists(ApprovalManager::class)
        ) {
            try {
                $manager = $container->bound(ApprovalManager::class)
                    ? $container->make(ApprovalManager::class)
                    : new ApprovalManager;

                return $manager->resolveForChain($chain);
            } catch (Throwable) {
                // Fall through to container store candidates.
            }
        }

        foreach (self::STORE_CANDIDATES as $candidate) {
            if ((interface_exists($candidate) || class_exists($candidate)) && $container->bound($candidate)) {
                try {
                    $resolved = $container->make($candidate);

                    if (is_object($resolved)) {
                        return $resolved;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    private function invokeMakerChecker(object $guard, Request $request, mixed $row): mixed
    {
        try {
            $ref = new ReflectionMethod($guard, 'evaluate');
            $params = $ref->getParameters();

            if ($params === []) {
                return $guard->evaluate();
            }

            $firstType = $params[0]->getType();

            if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
                return count($params) >= 2 ? $guard->evaluate($row, $request) : $guard->evaluate($row);
            }

            return count($params) >= 2 ? $guard->evaluate($request, $row) : $guard->evaluate($request);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string|int, mixed>  $preloadedApprovals
     * @return array<string, mixed>|object|null
     */
    private function resolveApprovalState(
        Action $action,
        object $chain,
        AbstractTable $table,
        mixed $row,
        string|int $rawId,
        Request $request,
        array $preloadedApprovals,
    ): array|object|null {
        if (array_key_exists($rawId, $preloadedApprovals)) {
            $entry = $preloadedApprovals[$rawId];

            if (is_array($entry) || is_object($entry)) {
                return $entry;
            }
        }

        $store = $this->resolveStore($action, $chain);

        if ($store !== null) {
            try {
                if (method_exists($store, 'findForModel')) {
                    if ($store instanceof ApprovalStore && $chain instanceof ApprovalChain && $row instanceof Model) {
                        $tenantScope = $this->resolveTenantScope($request, $chain);
                        $found = $store->findForModel($chain, $row, $tenantScope, false);
                    } else {
                        $found = $store->findForModel($table, $row, $request, $chain);
                    }

                    if (is_array($found) || is_object($found)) {
                        return $found;
                    }
                } elseif (method_exists($store, 'find')) {
                    $chainKey = $this->readString($chain, ['key', 'getKey']) ?? '';
                    $found = $store->find($chainKey, $rawId, $request);

                    if (is_array($found) || is_object($found)) {
                        return $found;
                    }
                }
            } catch (Throwable) {
                // Fall through to chain evaluation methods.
            }
        }

        try {
            if (method_exists($chain, 'evaluateForRow')) {
                $eval = $chain->evaluateForRow($row, $request);

                if (is_array($eval) || is_object($eval)) {
                    return $eval;
                }
            }

            if (method_exists($chain, 'diagnoseRow')) {
                $eval = $chain->diagnoseRow($row, $request);

                if (is_array($eval) || is_object($eval)) {
                    return $eval;
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|object  $state
     * @return array{
     *     id: string,
     *     category: string,
     *     severity: 'blocking'|'warning'|'info',
     *     title: string,
     *     reason: string,
     *     remediation_hint: ?string,
     *     target_key: ?string,
     *     meta: array<string, mixed>,
     * }|null
     */
    private function interpretApprovalState(array|object $state, AiDiagnosticValueRedactor $redactor): ?array
    {
        $status = $this->readString($state, ['status', 'getStatus']);
        $stageKey = $this->readString($state, ['stageKey', 'stage_key', 'currentStageKey', 'getStageKey']);
        $stageLabel = $this->readString($state, ['stageLabel', 'stage_label', 'currentStageLabel', 'getStageLabel']) ?? $stageKey;
        $stageIndex = $this->readInt($state, ['stageIndex', 'stage_index', 'currentStageIndex']);
        $totalStages = $this->readInt($state, ['totalStages', 'total_stages']);
        $quorumCurrent = $this->readInt($state, ['quorumCurrent', 'quorum_current', 'approvalsCount']);
        $quorumRequired = $this->readInt($state, ['quorumRequired', 'quorum_required', 'requiredApprovals']);
        $actorAuthorized = $this->readNullableBool($state, ['actorAuthorized', 'actor_authorized', 'stageAuthorized', 'stage_authorized']);
        $alreadyVoted = $this->readBool($state, ['alreadyVoted', 'already_voted', 'hasVoted', 'has_voted'], default: false);
        $customReason = $this->readString($state, ['reason', 'message']);

        if ($status !== null && ! in_array(strtolower($status), ['pending', 'awaiting_approval', ''], true)) {
            $safeStatus = $redactor->sanitizeMessage($status, 40);

            return [
                'id' => 'blk_approval_status_'.$safeStatus,
                'category' => 'approval_status_invalid',
                'severity' => 'blocking',
                'title' => "Approval status is {$safeStatus}",
                'reason' => $customReason !== null
                    ? $redactor->sanitizeMessage($customReason, 240)
                    : "Record approval status is currently '{$safeStatus}'; only pending approval requests can be acted on.",
                'remediation_hint' => 'Deselect records that are not awaiting approval.',
                'target_key' => $stageKey !== null ? $redactor->sanitizeMessage($stageKey, 80) : null,
                'meta' => array_filter([
                    'approval_status' => $safeStatus,
                    'stage_key' => $stageKey,
                ], static fn (mixed $v): bool => $v !== null),
            ];
        }

        if ($actorAuthorized === false) {
            $safeStageLabel = $stageLabel !== null ? $redactor->sanitizeMessage($stageLabel, 80) : 'current stage';
            $stagePosition = ($stageIndex !== null && $totalStages !== null)
                ? " (Stage {$stageIndex} of {$totalStages})"
                : '';

            return [
                'id' => 'blk_approval_stage_'.($stageKey !== null ? $redactor->sanitizeMessage($stageKey, 40) : 'current'),
                'category' => 'approval_stage_blocked',
                'severity' => 'blocking',
                'title' => "Blocked at approval stage: {$safeStageLabel}",
                'reason' => $customReason !== null
                    ? $redactor->sanitizeMessage($customReason, 240)
                    : "Current stage is {$safeStageLabel}{$stagePosition}; your role or delegation scope is not authorized for this stage.",
                'remediation_hint' => 'Have an authorized reviewer for this approval stage act on the record, or deselect it.',
                'target_key' => $stageKey !== null ? $redactor->sanitizeMessage($stageKey, 80) : null,
                'meta' => array_filter([
                    'stage_key' => $stageKey,
                    'stage_label' => $stageLabel,
                    'stage_index' => $stageIndex,
                    'total_stages' => $totalStages,
                ], static fn (mixed $v): bool => $v !== null),
            ];
        }

        if ($alreadyVoted) {
            $safeStageLabel = $stageLabel !== null ? $redactor->sanitizeMessage($stageLabel, 80) : 'current stage';
            $current = $quorumCurrent ?? 1;
            $required = $quorumRequired ?? max(2, $current + 1);
            $remaining = max(1, $required - $current);

            return [
                'id' => 'blk_approval_quorum_'.($stageKey !== null ? $redactor->sanitizeMessage($stageKey, 40) : 'voted'),
                'category' => 'approval_quorum_voted',
                'severity' => 'blocking',
                'title' => "Already voted on {$safeStageLabel}",
                'reason' => $customReason !== null
                    ? $redactor->sanitizeMessage($customReason, 240)
                    : "You already approved {$safeStageLabel} ({$current} of {$required} approvals recorded); awaiting {$remaining} more distinct approver(s).",
                'remediation_hint' => 'Await approval from another distinct reviewer, or deselect this row.',
                'target_key' => $stageKey !== null ? $redactor->sanitizeMessage($stageKey, 80) : null,
                'meta' => array_filter([
                    'stage_key' => $stageKey,
                    'quorum_current' => $quorumCurrent,
                    'quorum_required' => $quorumRequired,
                ], static fn (mixed $v): bool => $v !== null),
            ];
        }

        return null;
    }

    /**
     * @param  list<string>  $names
     */
    private function readBool(mixed $source, array $names, bool $default): bool
    {
        return $this->readNullableBool($source, $names) ?? $default;
    }

    /**
     * @param  list<string>  $names
     */
    private function readNullableBool(mixed $source, array $names): ?bool
    {
        foreach ($names as $name) {
            if (is_array($source) && array_key_exists($name, $source) && $source[$name] !== null) {
                return (bool) $source[$name];
            }

            if (is_object($source)) {
                if (method_exists($source, $name)) {
                    $val = $source->{$name}();

                    if ($val !== null) {
                        return (bool) $val;
                    }
                }

                if (property_exists($source, $name) && $source->{$name} !== null) {
                    return (bool) $source->{$name};
                }
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $names
     */
    private function readString(mixed $source, array $names): ?string
    {
        foreach ($names as $name) {
            $raw = null;

            if (is_array($source) && array_key_exists($name, $source)) {
                $raw = $source[$name];
            } elseif (is_object($source)) {
                if (method_exists($source, $name)) {
                    $raw = $source->{$name}();
                } elseif (property_exists($source, $name)) {
                    $raw = $source->{$name};
                }
            }

            if ($raw instanceof UnitEnum) {
                $raw = ScalarNormalizer::enumValue($raw);
            }

            if (is_string($raw) && trim($raw) !== '') {
                return trim($raw);
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $names
     */
    private function readInt(mixed $source, array $names): ?int
    {
        foreach ($names as $name) {
            $raw = null;

            if (is_array($source) && array_key_exists($name, $source)) {
                $raw = $source[$name];
            } elseif (is_object($source)) {
                if (method_exists($source, $name)) {
                    $raw = $source->{$name}();
                } elseif (property_exists($source, $name)) {
                    $raw = $source->{$name};
                }
            }

            if (is_numeric($raw)) {
                return (int) $raw;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function readStringList(mixed $source, array $names): array
    {
        foreach ($names as $name) {
            $raw = null;

            if (is_array($source) && array_key_exists($name, $source)) {
                $raw = $source[$name];
            } elseif (is_object($source)) {
                if (method_exists($source, $name)) {
                    $raw = $source->{$name}();
                } elseif (property_exists($source, $name)) {
                    $raw = $source->{$name};
                }
            }

            if (is_array($raw)) {
                return array_values(array_filter(array_map(
                    static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '',
                    $raw,
                ), static fn (string $s): bool => $s !== ''));
            }
        }

        return [];
    }
}
