<?php

declare(strict_types=1);

namespace Tabula\History;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalStatus;
use Tabula\Approvals\ApprovalSubmissionContext;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Components\ComponentInteraction;
use Tabula\Events\TableChangeHistoryReverted;
use Tabula\Events\TableChangeHistoryRevertQueuedForApproval;
use Tabula\Exceptions\ApprovalConflictException;
use Tabula\Exceptions\ApprovalSubmissionException;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\History\DTO\ChangeHistoryActor;
use Tabula\History\DTO\ChangeHistoryEntry;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ContainerConfig;
use Tabula\Support\SchemaColumnCache;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Validates and executes opt-in single-field reverts and point-in-time snapshot restores with locking, validation reuse, and FEAT-03 approvals.
 */
final class ChangeHistoryRevertService
{
    public function __construct(
        private readonly ChangeHistoryManager $manager,
        private readonly ChangeHistoryRecorder $recorder,
        private readonly ChangeHistorySerializer $serializer,
        private readonly PointInTimeSnapshotReconstructor $reconstructor,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly TablePayloadSerializer $tableSerializer,
        private readonly RowLockManager $rowLocks,
    ) {}

    public function handleRevert(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
        string $encodedRowKey,
    ): Response {
        $history = $config->getChangeHistoryConfig();

        if ($history === null) {
            return $this->notFoundResponse();
        }

        try {
            $decodedId = $this->rowKeyEncoders
                ->encoder($config->getRowKeyEncoder())
                ->decode(
                    $encodedRowKey,
                    $this->rowKeyEncoders->tableScope($table),
                    $this->rowKeyEncoders->routeScope($table),
                    $this->rowKeyEncoders->actorScope($request),
                );
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse($request, 'access this row');
        }

        $model = $this->loadScopedModel($table, $config, $builder, $decodedId, $request);

        if (! $model instanceof Model) {
            return $this->notFoundResponse();
        }

        $rawField = $request->input('field');

        // Security invariant: authorization check BEFORE RowLockManager or _version checks
        if (! PolicyResolver::authorizeChangeHistoryRevert(
            $history,
            $table,
            $config,
            $request,
            $model,
            is_string($rawField) ? $rawField : null,
        )) {
            return $this->unauthorizedResponse($request, 'revert changes');
        }

        $versionColumn = $config->getVersionColumn();
        $rules = [
            'entry_id' => ['required', 'string', 'max:64'],
            'mode' => ['required', 'string', 'in:field,snapshot'],
            'field' => ['required_if:mode,field', 'nullable', 'string', 'max:120'],
            'target' => ['nullable', 'string', 'in:before,after'],
            'fields' => ['nullable', 'array'],
            'fields.*' => ['string', 'max:120'],
            'version' => $versionColumn !== null ? ['required', 'string', 'max:128'] : ['nullable', 'string', 'max:128'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'ticket_id' => ['nullable', 'string', 'max:80'],
        ];

        $validated = Validator::make($request->all(), $rules)->validate();

        $mode = (string) $validated['mode'];

        if ($mode === 'field' && ! $history->allowsFieldRevert()) {
            return $this->unauthorizedResponse($request, 'revert changes');
        }

        if ($mode === 'snapshot' && ! $history->allowsVersionRestore()) {
            return $this->unauthorizedResponse($request, 'revert changes');
        }

        // Check soft row lock before _version conflict (returns 423 Locked per FEAT-36 contract)
        if ($config->usesLockOnEdit() && $config->shouldBlockOtherEditors() && $request->user() !== null) {
            $holder = $this->rowLocks->otherHolder($table->name(), $decodedId, $request);

            if ($holder !== null) {
                return response()->json([
                    'message' => trans('tabula::tabula.errors.row_locked', ['name' => $holder['name']]),
                    'code' => 'row_locked',
                    'locked_by' => $holder,
                ], 423);
            }
        }

        // Optimistic concurrency (_version check -> 409 Conflict with fresh row)
        $serverVersion = null;

        if ($versionColumn !== null) {
            $serverVersion = $this->tableSerializer->resolveRowVersion($config, $model);

            if (($validated['version'] ?? null) !== $serverVersion) {
                return response()->json([
                    'message' => trans('tabula::tabula.errors.version_conflict'),
                    'code' => 'version_conflict',
                    'row' => $this->tableSerializer->serializeRow($table, $config, $model, $request),
                ], 409);
            }
        }

        // Mandatory reason enforcement
        $reason = isset($validated['reason']) && is_string($validated['reason']) && trim($validated['reason']) !== ''
            ? trim($validated['reason'])
            : null;

        if ($history->isRevertReasonRequired()) {
            $minLength = $history->getRevertReasonMinLength();

            if ($reason === null || mb_strlen($reason, 'UTF-8') < $minLength) {
                $message = trans('tabula::tabula.history.reason_required', ['min' => $minLength]);

                return response()->json([
                    'message' => $message,
                    'code' => 'validation_failed',
                    'errors' => ['reason' => [$message]],
                ], 422);
            }
        }

        $ticketId = isset($validated['ticket_id']) && is_string($validated['ticket_id']) && trim($validated['ticket_id']) !== ''
            ? trim($validated['ticket_id'])
            : null;

        // Tenant-scoped entry lookup
        $driver = $this->manager->driver($history->getDriver());
        $tenantScope = $this->manager->resolveTenantScope($request, $history);
        $entryId = (string) $validated['entry_id'];
        $entry = $driver->findEntry($entryId, $model->getMorphClass(), (string) $model->getKey(), $tenantScope);

        if ($entry === null) {
            return $this->notFoundResponse();
        }

        $allColumnsByKey = $this->columnsByKey($builder);
        $targetValues = [];

        if ($mode === 'field') {
            $field = (string) $validated['field'];
            $column = $allColumnsByKey[$field] ?? null;

            $reject = $this->validateRevertibleColumn($field, $column, $table, $config, $history, $model, $request);

            if ($reject !== null) {
                return $reject;
            }

            $matchedChange = null;

            foreach ($entry->changes as $change) {
                if ($change->field === $field) {
                    $matchedChange = $change;

                    break;
                }
            }

            if ($matchedChange === null || $matchedChange->redacted) {
                return $this->notRevertibleResponse(
                    'field',
                    trans('tabula::tabula.history.field_not_revertible'),
                );
            }

            $targetSide = ($validated['target'] ?? 'before') === 'after' ? 'after' : 'before';
            $targetValues[$field] = $targetSide === 'after' ? $matchedChange->newValue : $matchedChange->oldValue;
        } else {
            $diff = $this->reconstructor->reconstruct(
                table: $table,
                config: $config,
                builder: $builder,
                row: $model,
                targetEntryId: $entry->id,
                compareEntryId: null,
                request: $request,
            );

            if ($diff === null) {
                return $this->notFoundResponse();
            }

            if ($diff->truncated) {
                $message = trans('tabula::tabula.history.snapshot_truncated_warning', [
                    'max' => $history->getMaxSnapshotWalkEntries(),
                ]);

                return response()->json([
                    'message' => $message,
                    'code' => 'snapshot_truncated',
                    'errors' => ['entry_id' => [$message]],
                ], 422);
            }

            $fieldsByKey = [];

            foreach ($diff->fields as $diffField) {
                $fieldsByKey[$diffField['field']] = $diffField;
            }

            $requestedFields = is_array($validated['fields'] ?? null) && $validated['fields'] !== []
                ? array_values(array_unique(array_map('strval', $validated['fields'])))
                : null;

            if ($requestedFields !== null) {
                foreach ($requestedFields as $field) {
                    $column = $allColumnsByKey[$field] ?? null;
                    $reject = $this->validateRevertibleColumn($field, $column, $table, $config, $history, $model, $request);

                    if ($reject !== null) {
                        return $reject;
                    }

                    $diffField = $fieldsByKey[$field] ?? null;

                    if ($diffField === null || $diffField['redacted'] || ! $diffField['revertible'] || ! $diffField['reconstructed']) {
                        return $this->notRevertibleResponse(
                            'fields',
                            trans('tabula::tabula.history.field_not_revertible'),
                        );
                    }

                    $targetValues[$field] = $diffField['snapshot_value'];
                }
            } else {
                foreach ($diff->fields as $diffField) {
                    if (! $diffField['changed'] || $diffField['redacted'] || ! $diffField['revertible'] || ! $diffField['reconstructed']) {
                        continue;
                    }

                    $targetValues[$diffField['field']] = $diffField['snapshot_value'];
                }

                if ($targetValues === []) {
                    return $this->notRevertibleResponse(
                        'fields',
                        trans('tabula::tabula.history.field_not_revertible'),
                    );
                }
            }
        }

        // Validate and normalize every target field through ComponentInteraction rules or schema verification
        try {
            $prepared = $this->prepareFieldAssignments(
                targetValues: $targetValues,
                columnsByKey: $allColumnsByKey,
                table: $table,
                config: $config,
                history: $history,
                model: $model,
                request: $request,
                enforceInteractionAuth: true,
            );
        } catch (AuthorizationException $e) {
            return $this->unauthorizedResponse($request, 'revert changes', $e);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => 'validation_failed',
                'errors' => $e->errors(),
            ], 422);
        }

        $coercedValues = [];

        foreach ($prepared as $field => $plan) {
            $coercedValues[$field] = $plan['value'];
        }

        // Optional FEAT-03 approval workflow routing
        $chain = $history->getRevertApprovalChain();
        $condition = $history->getRevertApprovalCondition();

        if ($chain !== null && ($condition === null || (bool) $condition($model, $coercedValues, $request))) {
            return $this->routeThroughApproval(
                chain: $chain,
                table: $table,
                config: $config,
                builder: $builder,
                history: $history,
                model: $model,
                entry: $entry,
                mode: $mode,
                targetValues: $coercedValues,
                reason: $reason,
                ticketId: $ticketId,
                serverVersion: $serverVersion !== null ? (string) $serverVersion : null,
                encodedRowKey: $encodedRowKey,
                request: $request,
            );
        }

        // Execute direct atomic revert
        try {
            $revertOutcome = $this->executeAtomicRevert(
                table: $table,
                config: $config,
                builder: $builder,
                history: $history,
                model: $model,
                prepared: $prepared,
                mode: $mode,
                sourceEntryId: $entry->id,
                reason: $reason,
                ticketId: $ticketId,
                encodedRowKey: $encodedRowKey,
                request: $request,
                sourceEntry: $entry,
                expectedVersion: $serverVersion !== null ? (string) $serverVersion : null,
            );
        } catch (AuthorizationException $e) {
            return $this->unauthorizedResponse($request, 'revert changes', $e);
        }

        if ($revertOutcome['not_found']) {
            return $this->notFoundResponse();
        }

        if ($revertOutcome['conflict'] instanceof Model) {
            $freshConflictModel = $this->loadScopedModel($table, $config, $builder, $decodedId, $request)
                ?? $revertOutcome['conflict'];

            return response()->json([
                'message' => trans('tabula::tabula.errors.version_conflict'),
                'code' => 'version_conflict',
                'row' => $this->tableSerializer->serializeRow($table, $config, $freshConflictModel, $request),
            ], 409);
        }

        $newEntry = $revertOutcome['entry'];

        $freshModel = $this->loadScopedModel($table, $config, $builder, $decodedId, $request) ?? ($model->fresh() ?? $model);
        $serializedRow = $this->tableSerializer->serializeRow($table, $config, $freshModel, $request);
        $serializedEntry = $newEntry !== null
            ? $this->serializer->serializeEntry($newEntry, $table, $config, $history, $builder, $freshModel, $encodedRowKey, $request)
            : null;

        $message = $mode === 'snapshot'
            ? trans('tabula::tabula.history.restored_success')
            : trans('tabula::tabula.history.reverted_success', [
                'field' => $allColumnsByKey[array_key_first($coercedValues)]?->getLabel() ?? (string) array_key_first($coercedValues),
            ]);

        return response()->json([
            'status' => 'reverted',
            'message' => $message,
            'row' => $serializedRow,
            'entry' => $serializedEntry,
        ]);
    }

    /**
     * Execute an already-approved revert from FEAT-03 ApprovalChainCompleted meta['tabula_revert'].
     *
     * @param  array<string, mixed>  $payload
     */
    public function executeApprovedRevert(
        AbstractTable $table,
        TableConfig $config,
        ChangeHistoryConfig $history,
        Model $model,
        array $payload,
        string $approvalRequestId,
        string $approvalChainKey,
        ?ChangeHistoryActor $approverActor = null,
        ?Request $request = null,
    ): ?ChangeHistoryEntry {
        $req = $request ?? Request::create('/');
        $builder = TableBuilder::resolve($table, $config, $req);
        $columnsByKey = $this->columnsByKey($builder);
        $rawFields = is_array($payload['fields'] ?? null) ? $payload['fields'] : [];

        if ($rawFields === []) {
            return null;
        }

        $targetValues = [];

        foreach ($rawFields as $field => $value) {
            $field = (string) $field;
            $column = $columnsByKey[$field] ?? null;

            if (! $column instanceof Column || $column instanceof ComputedColumn || $column->isRelationAggregate()) {
                continue;
            }

            if ($this->serializer->isFieldSensitive($field, $column, $history) || ! $history->isFieldRevertible($field)) {
                continue;
            }

            $targetValues[$field] = $value;
        }

        if ($targetValues === []) {
            return null;
        }

        $prepared = $this->prepareFieldAssignments(
            targetValues: $targetValues,
            columnsByKey: $columnsByKey,
            table: $table,
            config: $config,
            history: $history,
            model: $model,
            request: $req,
            enforceInteractionAuth: false,
        );

        $mode = ($payload['mode'] ?? 'field') === 'snapshot' ? 'snapshot' : 'field';
        $sourceEntryId = (string) ($payload['entry_id'] ?? '');
        $reason = is_string($payload['reason'] ?? null) && trim($payload['reason']) !== '' ? trim($payload['reason']) : null;
        $ticketId = is_string($payload['ticket_id'] ?? null) && trim($payload['ticket_id']) !== '' ? trim($payload['ticket_id']) : null;
        $rawRowKey = $model->getAttribute($config->getRowKey());
        $encodedRowKey = $rawRowKey !== null && (is_string($rawRowKey) || is_int($rawRowKey))
            ? $this->rowKeyEncoders->encoder($config->getRowKeyEncoder())->encode(
                $rawRowKey,
                $this->rowKeyEncoders->tableScope($table),
                $this->rowKeyEncoders->routeScope($table),
                $this->rowKeyEncoders->actorScope($req),
            )
            : '';

        $outcome = $this->executeAtomicRevert(
            table: $table,
            config: $config,
            builder: $builder,
            history: $history,
            model: $model,
            prepared: $prepared,
            mode: $mode,
            sourceEntryId: $sourceEntryId,
            reason: $reason,
            ticketId: $ticketId,
            encodedRowKey: $encodedRowKey,
            request: $req,
            approvalRequestId: $approvalRequestId,
            approvalChainKey: $approvalChainKey,
            approvalStatus: 'approved',
            explicitActor: $approverActor,
        );
        $entry = $outcome['entry'];

        ChangeHistoryContext::markApprovalRecorded(
            request: $request,
            subjectType: $model->getMorphClass(),
            subjectId: (string) $model->getKey(),
            approvalRequestId: $approvalRequestId,
            approvalChainKey: $approvalChainKey,
            fields: array_keys($prepared),
            revertApplied: true,
            entryId: $entry?->id,
        );

        return $entry;
    }

    /**
     * @param  array<string, array{column: Column<mixed>, interaction: ?ComponentInteraction<mixed>, validated: array<string, mixed>, value: mixed}>  $prepared
     * @return array{entry: ?ChangeHistoryEntry, conflict: ?Model, not_found: bool}
     */
    private function executeAtomicRevert(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        ChangeHistoryConfig $history,
        Model $model,
        array $prepared,
        string $mode,
        string $sourceEntryId,
        ?string $reason,
        ?string $ticketId,
        string $encodedRowKey,
        Request $request,
        ?string $approvalRequestId = null,
        ?string $approvalChainKey = null,
        ?string $approvalStatus = null,
        ?ChangeHistoryActor $explicitActor = null,
        ?ChangeHistoryEntry $sourceEntry = null,
        ?string $expectedVersion = null,
    ): array {
        $event = $mode === 'snapshot' ? 'restore_snapshot' : 'revert_field';
        $writer = $history->getRevertWriter();
        $connectionName = $model->getConnectionName();
        $entryMeta = $approvalStatus !== null ? ['approval_status' => $approvalStatus] : [];
        $resolvedSourceEntry = $sourceEntry;

        if ($resolvedSourceEntry === null && $writer !== null && $sourceEntryId !== '') {
            $resolvedSourceEntry = $this->manager
                ->driver($history->getDriver())
                ->findEntry(
                    $sourceEntryId,
                    $model->getMorphClass(),
                    (string) $model->getKey(),
                    $this->manager->resolveTenantScope($request, $history),
                );
        }

        $eagerRelations = array_keys($table->query()->getEagerLoads());
        $hadTableAttr = $request->attributes->has('tabula.table');
        $prevTableAttr = $request->attributes->get('tabula.table');
        $hadConfigAttr = $request->attributes->has('tabula.config');
        $prevConfigAttr = $request->attributes->get('tabula.config');
        $request->attributes->set('tabula.table', $table);
        $request->attributes->set('tabula.config', $config);

        try {
            $outcome = DB::connection($connectionName)->transaction(function () use (
                $table,
                $config,
                $builder,
                $history,
                $model,
                $prepared,
                $writer,
                $resolvedSourceEntry,
                $request,
                $event,
                $entryMeta,
                $reason,
                $ticketId,
                $approvalRequestId,
                $approvalChainKey,
                $sourceEntryId,
                $explicitActor,
                $expectedVersion,
                $eagerRelations,
            ): array {
                $lockQuery = $model->newQuery()
                    ->where($model->getQualifiedKeyName(), $model->getKey());

                if ($eagerRelations !== []) {
                    $lockQuery->with($eagerRelations);
                }

                $lockedModel = $lockQuery->lockForUpdate()->first();

                if (! $lockedModel instanceof Model) {
                    return ['entry' => null, 'conflict' => null, 'not_found' => true];
                }

                $versionColumn = $config->getVersionColumn();

                if ($versionColumn !== null && $expectedVersion !== null) {
                    $lockedVersion = $this->tableSerializer->resolveRowVersion($config, $lockedModel);

                    if ($expectedVersion !== $lockedVersion) {
                        return ['entry' => null, 'conflict' => $lockedModel, 'not_found' => false];
                    }
                }

                $beforeSnapshot = $this->recorder->snapshotModel($table, $config, $history, $lockedModel, $request, $builder);

                ChangeHistoryContext::suppressingObserver($request, function () use (&$lockedModel, $prepared, $writer, $resolvedSourceEntry, $request): void {
                    foreach ($prepared as $plan) {
                        $column = $plan['column'];

                        if ($writer !== null) {
                            $writer($lockedModel, $column, $plan['value'], $resolvedSourceEntry, $request);

                            if ($lockedModel->isDirty()) {
                                $lockedModel->save();
                            }

                            continue;
                        }

                        $interaction = $plan['interaction'];

                        if ($interaction !== null) {
                            $result = $interaction->execute($lockedModel, $plan['validated'], $request, $column);
                            $resultRow = $result->getRow();

                            if ($resultRow instanceof Model) {
                                $lockedModel = $resultRow;
                            }

                            continue;
                        }

                        $attr = $column->getAttribute();
                        $lockedModel->forceFill([$attr => $plan['value']])->save();
                    }
                });

                $afterModel = ($eagerRelations !== [] ? $lockedModel->fresh($eagerRelations) : $lockedModel->fresh()) ?? $lockedModel;

                $newEntry = $this->recorder->recordDiff(
                    table: $table,
                    config: $config,
                    event: $event,
                    beforeSnapshot: $beforeSnapshot,
                    afterModel: $afterModel,
                    request: $request,
                    meta: $entryMeta,
                    reason: $reason,
                    ticketId: $ticketId,
                    approvalRequestId: $approvalRequestId,
                    approvalChainKey: $approvalChainKey,
                    revertedFromEntryId: $sourceEntryId !== '' ? $sourceEntryId : null,
                    builder: $builder,
                    explicitActor: $explicitActor,
                );

                return ['entry' => $newEntry, 'conflict' => null, 'not_found' => false];
            });
        } finally {
            if ($hadTableAttr) {
                $request->attributes->set('tabula.table', $prevTableAttr);
            } else {
                $request->attributes->remove('tabula.table');
            }

            if ($hadConfigAttr) {
                $request->attributes->set('tabula.config', $prevConfigAttr);
            } else {
                $request->attributes->remove('tabula.config');
            }
        }

        if ($outcome['not_found'] || $outcome['conflict'] !== null) {
            return $outcome;
        }

        $newEntry = $outcome['entry'];

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        $container = Container::getInstance();

        if ($container->bound('events') && ContainerConfig::bool('tabula.observability.events', true)) {
            $container->make('events')->dispatch(new TableChangeHistoryReverted(
                tableClass: $table::class,
                tableName: $table->name(),
                rowKey: $encodedRowKey,
                mode: $mode,
                sourceEntryId: $sourceEntryId,
                newEntryId: $newEntry?->id ?? '',
                revertedFields: array_keys($prepared),
                user: $request->user() ?? $explicitActor,
                ip: $request->ip(),
            ));
        }

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $targetValues
     */
    private function routeThroughApproval(
        ApprovalChain $chain,
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        ChangeHistoryConfig $history,
        Model $model,
        ChangeHistoryEntry $entry,
        string $mode,
        array $targetValues,
        ?string $reason,
        ?string $ticketId,
        ?string $serverVersion,
        string $encodedRowKey,
        Request $request,
    ): JsonResponse {
        $approvalEngine = ApprovalEngine::resolveInstance();
        $tenantScope = $approvalEngine->resolveTenantScope($request, $chain);

        $meta = [
            'tabula_revert' => [
                'table_class' => $table::class,
                'table_name' => $table->name(),
                'entry_id' => $entry->id,
                'mode' => $mode,
                'fields' => $targetValues,
                'reason' => $reason,
                'ticket_id' => $ticketId,
                'expected_version' => $serverVersion,
            ],
        ];

        try {
            $submission = ChangeHistoryContext::suppressingObserver($request, function () use (
                $approvalEngine,
                $chain,
                $model,
                $request,
                $reason,
                $meta,
                $tenantScope,
            ) {
                return $approvalEngine->submit(new ApprovalSubmissionContext(
                    model: $model,
                    request: $request,
                    actor: $request->user(),
                    input: ['note' => $reason],
                    chain: $chain,
                    tenantScope: $tenantScope,
                    idempotencyKey: (string) ($request->header('Idempotency-Key') ?: Str::ulid()),
                    config: [
                        'skip_from_state_check' => true,
                        'allow_resubmit' => true,
                        'meta' => $meta,
                    ],
                ));
            });
        } catch (ApprovalConflictException $e) {
            $approvalEngine->invalidateRequestCache($request);
            $freshRow = $this->loadScopedModel($table, $config, $builder, $model->getAttribute($config->getRowKey()), $request)
                ?? $e->freshModel
                ?? ($model->fresh() ?? $model);

            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->errorCode,
                'row' => $this->tableSerializer->serializeRow($table, $config, $freshRow, $request),
            ], 409);
        } catch (ApprovalSubmissionException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->errorCode,
            ], 422);
        }

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        $freshModel = $this->loadScopedModel($table, $config, $builder, $model->getAttribute($config->getRowKey()), $request)
            ?? ($model->fresh() ?? $model);
        $serializedRow = $this->tableSerializer->serializeRow($table, $config, $freshModel, $request);

        $approvalReq = $submission->approvalRequest;

        if ($approvalReq !== null && $approvalReq->status === ApprovalStatus::Approved) {
            $recorded = ChangeHistoryContext::consumeApprovalRecorded($request, $model->getMorphClass(), (string) $model->getKey());
            $entryObj = null;

            if ($recorded['entry_id'] !== null) {
                $entryObj = $this->manager->driver($history->getDriver())->findEntry(
                    $recorded['entry_id'],
                    $freshModel->getMorphClass(),
                    (string) $freshModel->getKey(),
                    $this->manager->resolveTenantScope($request, $history),
                );
            }

            return response()->json([
                'status' => 'reverted',
                'message' => trans('tabula::tabula.history.restored_success'),
                'row' => $serializedRow,
                'entry' => $entryObj !== null
                    ? $this->serializer->serializeEntry($entryObj, $table, $config, $history, $builder, $freshModel, $encodedRowKey, $request)
                    : null,
            ]);
        }

        $requestId = $approvalReq?->id ?? '';
        $chainKey = $chain->getKey();
        $container = Container::getInstance();

        if ($container->bound('events') && ContainerConfig::bool('tabula.observability.events', true)) {
            $container->make('events')->dispatch(new TableChangeHistoryRevertQueuedForApproval(
                tableClass: $table::class,
                tableName: $table->name(),
                rowKey: $encodedRowKey,
                approvalRequestId: $requestId,
                chainKey: $chainKey,
                sourceEntryId: $entry->id,
                fields: array_keys($targetValues),
                user: $request->user(),
            ));
        }

        return response()->json([
            'status' => 'pending_approval',
            'message' => trans('tabula::tabula.history.revert_queued_approval'),
            'row' => $serializedRow,
            'approval_request_id' => $requestId,
            'approval_chain_key' => $chainKey,
        ], 202);
    }

    /**
     * @param  array<string, mixed>  $targetValues
     * @param  array<string, Column<mixed>>  $columnsByKey
     * @return array<string, array{column: Column<mixed>, interaction: ?ComponentInteraction<mixed>, validated: array<string, mixed>, value: mixed}>
     */
    private function prepareFieldAssignments(
        array $targetValues,
        array $columnsByKey,
        AbstractTable $table,
        TableConfig $config,
        ChangeHistoryConfig $history,
        Model $model,
        Request $request,
        bool $enforceInteractionAuth = true,
    ): array {
        $writer = $history->getRevertWriter();
        $prepared = [];

        foreach ($targetValues as $field => $value) {
            $column = $columnsByKey[$field] ?? null;

            if (! $column instanceof Column) {
                throw ValidationException::withMessages([
                    'field' => [trans('tabula::tabula.history.field_not_revertible')],
                ]);
            }

            if ($writer !== null) {
                $prepared[$field] = [
                    'column' => $column,
                    'interaction' => null,
                    'validated' => ['value' => $value],
                    'value' => $value,
                ];

                continue;
            }

            $interaction = $this->serializer->findEditableInteraction($column);

            if ($interaction !== null) {
                if ($enforceInteractionAuth && ! PolicyResolver::authorizeInteraction($interaction, $table, $config, $request, $model, $column)) {
                    throw UnauthorizedMessageResolver::exception($request, 'revert changes');
                }

                $validated = $interaction->validatePayload(
                    ['value' => $value],
                    $model,
                    $request,
                    null,
                    $column->getLabel(),
                );

                $prepared[$field] = [
                    'column' => $column,
                    'interaction' => $interaction,
                    'validated' => $validated,
                    'value' => $validated['value'] ?? $value,
                ];

                continue;
            }

            $explicitRevertCols = $history->getRevertibleColumns();

            if ($explicitRevertCols === null || ! in_array($field, $explicitRevertCols, true)) {
                throw ValidationException::withMessages([
                    'field' => [trans('tabula::tabula.history.field_not_revertible')],
                ]);
            }

            $attr = $column->getAttribute();
            $baseColumn = explode('.', $attr, 2)[0];
            $schemaCols = SchemaColumnCache::getNullableColumns($model->getConnection(), $model->getTable());

            if ($schemaCols !== [] && ! array_key_exists(strtolower($baseColumn), $schemaCols)) {
                throw ValidationException::withMessages([
                    'field' => [trans('tabula::tabula.history.field_not_revertible')],
                ]);
            }

            $prepared[$field] = [
                'column' => $column,
                'interaction' => null,
                'validated' => ['value' => $value],
                'value' => $value,
            ];
        }

        return $prepared;
    }

    private function validateRevertibleColumn(
        string $field,
        ?Column $column,
        AbstractTable $table,
        TableConfig $config,
        ChangeHistoryConfig $history,
        Model $model,
        Request $request,
    ): ?JsonResponse {
        if (! $column instanceof Column) {
            return $this->notRevertibleResponse('field', trans('tabula::tabula.history.field_not_revertible'));
        }

        if (! $this->serializer->isColumnStructurallyRevertible($column, $config, $history, $request)) {
            return $this->notRevertibleResponse('field', trans('tabula::tabula.history.field_not_revertible'));
        }

        if (! PolicyResolver::authorizeChangeHistoryRevert($history, $table, $config, $request, $model, $field)) {
            return $this->unauthorizedResponse($request, 'revert changes');
        }

        if ($history->getRevertWriter() === null) {
            $interaction = $this->serializer->findEditableInteraction($column);

            if ($interaction !== null && ! PolicyResolver::authorizeInteraction($interaction, $table, $config, $request, $model, $column)) {
                return $this->unauthorizedResponse($request, 'revert changes');
            }
        }

        return null;
    }

    /**
     * @return array<string, Column<mixed>>
     */
    private function columnsByKey(TableBuilder $builder): array
    {
        $map = [];

        foreach ($builder->columns() as $col) {
            $map[$col->getKey()] = $col;
        }

        return $map;
    }

    private function loadScopedModel(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        string|int $decodedId,
        Request $request,
    ): ?Model {
        $query = $table->query();

        foreach ($builder->columns() as $column) {
            if ($column->isVisible($request) && $column->isRelationAggregate()) {
                $column->applyAggregate($query);
            }
        }

        $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());

        return $query->where($qualifiedKey, $decodedId)->first();
    }

    private function notRevertibleResponse(string $errorField, string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'code' => 'field_not_revertible',
            'errors' => [$errorField => [$message]],
        ], 422);
    }

    private function notFoundResponse(): JsonResponse
    {
        return response()->json([
            'message' => trans('tabula::tabula.errors.not_found'),
        ], 404);
    }

    private function unauthorizedResponse(
        ?Request $request = null,
        ?string $action = null,
        ?Throwable $exception = null,
    ): JsonResponse {
        return response()->json([
            'message' => UnauthorizedMessageResolver::resolve($request, $action, $exception),
        ], 403);
    }
}
