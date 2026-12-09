<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ActionField;
use Tabula\Actions\UndoTokenStore;
use Tabula\Alerts\AlertCondition;
use Tabula\Alerts\AlertConfig;
use Tabula\Alerts\AlertEvaluator;
use Tabula\Alerts\AlertManager;
use Tabula\Alerts\DatabaseAlertStore;
use Tabula\Alerts\TableAlertRecord;
use Tabula\Automations\DeliveryChannelManager;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Automations\RecipientPolicy;
use Tabula\Automations\ScheduleCadence;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Contracts\AlertStore;
use Tabula\Contracts\ScheduledExportStore;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Drivers\State\StateManager;
use Tabula\Enums\AutomationStatus;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TableDensity;
use Tabula\Events\ScheduledExportCreated;
use Tabula\Events\ScheduledExportDeleted;
use Tabula\Events\ScheduledExportUpdated;
use Tabula\Events\TableAlertCreated;
use Tabula\Events\TableAlertDeleted;
use Tabula\Events\TableAlertUpdated;
use Tabula\Events\TableComponentInteracted;
use Tabula\Events\TableSensitiveValueRevealed;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exports\DatabaseScheduledExportStore;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Exports\ScheduledExportManager;
use Tabula\Exports\ScheduledExportRecord;
use Tabula\Exports\ScheduledReportConfig;
use Tabula\Filters\Filter;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Query\TableResponseCache;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\Snapshots\SnapshotManager;
use Tabula\Support\ContainerConfig;
use Tabula\Support\FriendlyValidationMessages;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Views\ColumnPreferences;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\SavedViewData;

/**
 * Handles POST {uri}/set operations: component_interaction, batch_component_interaction, selection_summary, create_row.
 */
final class TableSetController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly IdempotencyStore $idempotency,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly TablePayloadSerializer $serializer,
        private readonly TableRequestValidator $validator,
        private readonly TableQueryEngine $engine,
        private readonly ActionExecutor $actionExecutor,
        private readonly UndoTokenStore $undoStore,
        private readonly ActorResolver $actorResolver,
        private readonly ?PreferenceManager $preferenceManager = null,
        private readonly ?StateManager $stateManager = null,
        private readonly ?SnapshotManager $snapshotManager = null,
        private readonly ?RowLockManager $rowLocks = null,
        private readonly ?ScheduledExportManager $scheduledExportManager = null,
        private readonly ?AlertManager $alertManager = null,
        private readonly ?DeliveryChannelManager $deliveryChannelManager = null,
        private readonly ?AlertEvaluator $alertEvaluator = null,
    ) {}

    public function __invoke(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handleForTable($table, $request),
        );
    }

    /**
     * Execute POST set operations for an already-authorized root or scoped table.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function handleForTable(AbstractTable $table, Request $request): Response
    {
        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request);

        $operation = $request->input('operation');

        if (! is_string($operation) || $operation === '') {
            throw ValidationException::withMessages([
                'operation' => ['Please specify an operation.'],
            ]);
        }

        if ($operation === 'selection_summary') {
            return $this->handleSelectionSummary($table, $config, $request);
        }

        if ($operation === 'list_schedules') {
            return $this->handleListSchedules($table, $config, $builder, $request);
        }

        if ($operation === 'list_alerts') {
            return $this->handleListAlerts($table, $config, $builder, $request);
        }

        if ($operation === 'test_alert') {
            return $this->handleTestAlert($table, $config, $builder, $request);
        }

        $supported = [
            'component_interaction',
            'batch_component_interaction',
            'view_mode_action',
            'create_row',
            'acquire_lock',
            'heartbeat_lock',
            'release_lock',
            'reorder',
            'save_preferences',
            'reset_preferences',
            'save_view',
            'update_view',
            'delete_view',
            'duplicate_view',
            'persist_state',
            'reset_state',
            'create_snapshot',
            'create_schedule',
            'update_schedule',
            'delete_schedule',
            'toggle_schedule',
            'run_schedule_now',
            'create_alert',
            'update_alert',
            'delete_alert',
            'toggle_alert',
        ];

        if (! in_array($operation, $supported, true)) {
            throw ValidationException::withMessages([
                'operation' => ["Unsupported set operation [{$operation}]."],
            ]);
        }

        // Step 2: Idempotency check (atomic Cache::lock, skipped for Precognition or when no Idempotency-Key header is sent)
        return $this->idempotency->execute($request, $table->name(), 'set', function () use ($operation, $table, $config, $builder, $request): Response {
            return match ($operation) {
                'component_interaction' => $this->handleComponentInteraction($table, $config, $builder, $request),
                'batch_component_interaction' => $this->handleBatchComponentInteraction($table, $config, $builder, $request),
                'view_mode_action' => $this->handleViewModeAction($table, $config, $builder, $request),
                'create_row' => $this->handleCreateRow($table, $config, $request),
                'acquire_lock' => $this->handleAcquireLock($table, $config, $request),
                'heartbeat_lock' => $this->handleHeartbeatLock($table, $config, $request),
                'release_lock' => $this->handleReleaseLock($table, $config, $request),
                'reorder' => $this->handleReorder($table, $config, $request),
                'save_preferences' => $this->handleSavePreferences($table, $config, $builder, $request),
                'reset_preferences' => $this->handleResetPreferences($table, $config, $builder, $request),
                'save_view' => $this->handleSaveView($table, $config, $builder, $request),
                'update_view' => $this->handleUpdateView($table, $config, $builder, $request),
                'delete_view' => $this->handleDeleteView($table, $config, $builder, $request),
                'duplicate_view' => $this->handleDuplicateView($table, $config, $builder, $request),
                'persist_state' => $this->handlePersistState($table, $config, $request),
                'reset_state' => $this->handleResetState($table, $config, $request),
                'create_snapshot' => $this->handleCreateSnapshot($table, $config, $builder, $request),
                'create_schedule' => $this->handleCreateSchedule($table, $config, $builder, $request),
                'update_schedule' => $this->handleUpdateSchedule($table, $config, $builder, $request),
                'delete_schedule' => $this->handleDeleteSchedule($table, $config, $request),
                'toggle_schedule' => $this->handleToggleSchedule($table, $config, $builder, $request),
                'run_schedule_now' => $this->handleRunScheduleNow($table, $config, $builder, $request),
                'create_alert' => $this->handleCreateAlert($table, $config, $builder, $request),
                'update_alert' => $this->handleUpdateAlert($table, $config, $builder, $request),
                'delete_alert' => $this->handleDeleteAlert($table, $config, $request),
                'toggle_alert' => $this->handleToggleAlert($table, $config, $builder, $request),
            };
        });
    }

    private function handleComponentInteraction(AbstractTable $table, TableConfig $config, TableBuilder $builder, Request $request): Response
    {
        $rowKey = $request->input('row_key');
        $columnKey = $request->input('column');
        $interactionName = $request->input('interaction');
        $payload = $request->input('payload', []);

        if (! is_string($rowKey) || $rowKey === '' || ! is_string($interactionName) || $interactionName === '' || ! is_array($payload)) {
            throw ValidationException::withMessages([
                'operation' => ['Invalid component_interaction payload.'],
            ]);
        }

        if ($columnKey !== null && ! is_string($columnKey)) {
            throw ValidationException::withMessages([
                'column' => ['Column must be valid text.'],
            ]);
        }

        // Step 3: Resolve visible column (or row component) & named ComponentInteraction -> 404
        $resolved = $this->resolveComponentInteraction($table, $config, $builder, $columnKey, $interactionName, $request);

        if ($resolved === null) {
            if ($columnKey === null && $this->supportsViewModeInteraction($interactionName)) {
                return $this->handleViewModeAction(
                    $table,
                    $config,
                    $builder,
                    $request,
                    forcedAction: $interactionName,
                );
            }

            return $this->notFoundResponse();
        }

        [$column, $interaction] = $resolved;

        // Step 4: Decode tb1_ key & load strictly via $table->query() -> 403/404
        try {
            $decodedId = $this->decodeRowKey($table, $config, $request, $rowKey);
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse();
        }

        $model = $this->loadScopedModel($table, $config, $decodedId, $request, $builder);

        if (! $model instanceof Model) {
            return $this->notFoundResponse();
        }

        // Step 5: Interaction authorization MUST precede _version check -> 403
        if (! PolicyResolver::authorizeInteraction($interaction, $table, $config, $request, $model, $column)) {
            return $this->unauthorizedResponse();
        }

        $lockResponse = $this->checkRowLockResponse($table, $config, $decodedId, $model, $request);

        if ($lockResponse !== null) {
            return $lockResponse;
        }

        // Step 6: Optimistic _version check -> 409 with fresh row
        $versionColumn = $config->getVersionColumn();
        $body = $request->all();

        if ($versionColumn !== null && array_key_exists('version', $body)) {
            $serverVersion = $this->serializer->resolveRowVersion($config, $model);

            if ($body['version'] !== $serverVersion) {
                return response()->json([
                    'message' => trans('tabula::tabula.errors.version_conflict'),
                    'code' => 'version_conflict',
                    'row' => $this->serializer->serializeRow($table, $config, $model, $request),
                ], 409);
            }
        }

        // Step 7: Validate payload & Precognition gate -> 422 / 204
        $validatedPayload = $interaction->validatePayload(
            $payload,
            $model,
            $request,
            $this->precognitionValidateOnly($request, ['values.', 'payload.']),
            $column?->getLabel(),
        );

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        // Step 8: Execute handler inside DB::transaction() when transactional
        $request->attributes->set('tabula.table', $table);
        $request->attributes->set('tabula.config', $config);
        $execute = static fn (): ComponentInteractionResult => $interaction->execute($model, $validatedPayload, $request, $column);

        try {
            $result = $interaction->isTransactional() ? DB::transaction($execute) : $execute();
        } catch (AuthorizationException) {
            return $this->unauthorizedResponse();
        }

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        // Step 9: Dispatch events, issue undo token if any, and return response
        if ($column !== null && $column->getComponent() instanceof MaskedTextCell && $interaction->getName() === 'reveal' && $column->getComponent()->shouldAuditReveal()) {
            $this->dispatchEvent(new TableSensitiveValueRevealed(
                tableClass: $table::class,
                rowKey: $rowKey,
                columnKey: $column->getKey(),
                user: $request->user(),
                ip: $request->ip(),
            ));
        }

        $this->dispatchEvent(new TableComponentInteracted(
            tableClass: $table::class,
            tableName: $table->name(),
            rowKey: $rowKey,
            columnKey: $column?->getKey(),
            interaction: $interaction->getName(),
            user: $request->user(),
            ip: $request->ip(),
            meta: $result->getMeta(),
        ));

        $serializedUndo = null;
        $undo = $result->getUndo();

        if ($undo !== null) {
            $serializedUndo = $this->undoStore->issue(
                actorId: $this->actorResolver->resolve($request),
                tableName: $table->name(),
                actionKey: 'interaction:'.($column?->getKey() ?? '_row').':'.$interaction->getName(),
                columnKey: $column?->getKey(),
                handler: $undo['handler'],
                payload: $undo['payload'],
                label: $undo['label'],
                ttlSeconds: $undo['ttl_seconds'],
            );
        }

        $serializedRow = null;

        if ($result->getRefresh() === 'row' && $result->getRow() !== null) {
            $rowModel = $result->getRow();

            if ($rowModel instanceof Model) {
                $reloaded = $this->loadScopedModel($table, $config, $rowModel->getAttribute($config->getRowKey()), $request, $builder);
                $rowModel = $reloaded ?? $rowModel;
            }

            $serializedRow = $this->serializer->serializeRow($table, $config, $rowModel, $request);
        }

        return response()->json($result->toArray($serializedRow, $serializedUndo));
    }

    private function handleBatchComponentInteraction(AbstractTable $table, TableConfig $config, TableBuilder $builder, Request $request): Response
    {
        if ($config->hasExplicitBatchCellEditing() && ! $config->allowsBatchCellEditing()) {
            return $this->unauthorizedResponse();
        }

        $changes = $request->input('changes');

        if (! is_array($changes) || $changes === []) {
            throw ValidationException::withMessages([
                'changes' => ['The changes list must not be empty.'],
            ]);
        }

        $maxChanges = $config->getMaxChangesPerBatch();

        if (count($changes) > $maxChanges) {
            throw ValidationException::withMessages([
                'changes' => ["Maximum {$maxChanges} changes allowed per batch."],
            ]);
        }

        // 1. Resolve all components & interactions -> 404
        $resolvedItems = [];
        $decodedIds = [];

        foreach ($changes as $index => $change) {
            if (! is_array($change)) {
                throw ValidationException::withMessages([
                    "changes.{$index}" => ['Each change entry must be an object.'],
                ]);
            }

            $rowKey = $change['row_key'] ?? null;
            $columnKey = $change['column'] ?? null;
            $interactionName = $change['interaction'] ?? null;
            $payload = $change['payload'] ?? [];

            if (! is_string($rowKey) || $rowKey === '' || ! is_string($interactionName) || $interactionName === '' || ! is_array($payload)) {
                throw ValidationException::withMessages([
                    "changes.{$index}" => ['Invalid batch change item.'],
                ]);
            }

            if ($columnKey !== null && ! is_string($columnKey)) {
                throw ValidationException::withMessages([
                    "changes.{$index}.column" => ['Column must be valid text.'],
                ]);
            }

            $resolved = $this->resolveComponentInteraction($table, $config, $builder, $columnKey, $interactionName, $request);

            if ($resolved === null) {
                return $this->notFoundResponse();
            }

            try {
                $decodedId = $this->decodeRowKey($table, $config, $request, $rowKey);
            } catch (InvalidRowKeyException) {
                return $this->unauthorizedResponse();
            }

            $decodedIds[] = $decodedId;
            $resolvedItems[$index] = [
                'row_key' => $rowKey,
                'decoded_id' => $decodedId,
                'column' => $resolved[0],
                'interaction' => $resolved[1],
                'payload' => $payload,
                'has_version' => array_key_exists('version', $change),
                'version' => $change['version'] ?? null,
            ];
        }

        // 2. Load all unique target models strictly through $table->query()
        $uniqueIds = array_values(array_unique($decodedIds));
        $modelsById = $this->loadScopedModelsById($table, $config, $uniqueIds, $request, $builder);

        foreach ($resolvedItems as $item) {
            $idKey = (string) $item['decoded_id'];

            if (! isset($modelsById[$idKey])) {
                return $this->notFoundResponse();
            }
        }

        // 3. Authorize ALL rows FIRST before checking ANY _version or validating ANY payload
        foreach ($resolvedItems as $item) {
            $model = $modelsById[(string) $item['decoded_id']];

            if (! PolicyResolver::authorizeInteraction($item['interaction'], $table, $config, $request, $model, $item['column'])) {
                return $this->unauthorizedResponse();
            }
        }

        $transactional = $config->isBatchCellEditingTransactional();

        if (! $transactional) {
            return $this->executePartialBatchComponentInteraction($table, $config, $builder, $request, $resolvedItems, $modelsById);
        }

        // 4. Check ALL soft locks when blockOtherEditors is enabled -> 409
        $versionColumn = $config->getVersionColumn();
        $conflicts = [];
        $firstConflictRow = null;
        $firstConflictCode = null;
        $firstConflictMessage = null;

        $locks = null;

        if ($config->usesLockOnEdit() && $config->shouldBlockOtherEditors() && $request->user() !== null) {
            $locks = $this->resolveRowLockManager()->locksForRows($table->name(), $uniqueIds, $request);

            foreach ($resolvedItems as $index => $item) {
                $holder = $locks[(string) $item['decoded_id']] ?? null;

                if ($holder !== null) {
                    $model = $modelsById[(string) $item['decoded_id']];
                    $freshRow = $this->serializer->serializeRow($table, $config, $model, $request);
                    $firstConflictRow ??= $freshRow;
                    $firstConflictCode ??= 'row_locked';
                    $firstConflictMessage ??= trans('tabula::tabula.errors.row_locked', ['name' => $holder['name']]);
                    $conflicts[] = [
                        'index' => $index,
                        'row_key' => $item['row_key'],
                        'column' => $item['column']?->getKey(),
                        'code' => 'row_locked',
                        'locked_by' => $holder,
                        'row' => $freshRow,
                    ];
                }
            }
        }

        // 5. Check ALL _version values -> 409
        if ($versionColumn !== null && $conflicts === []) {
            foreach ($resolvedItems as $index => $item) {
                if (! $item['has_version']) {
                    continue;
                }

                $model = $modelsById[(string) $item['decoded_id']];
                $serverVersion = $this->serializer->resolveRowVersion($config, $model);

                if ($item['version'] !== $serverVersion) {
                    $freshRow = $this->serializer->serializeRow($table, $config, $model, $request);
                    $firstConflictRow ??= $freshRow;
                    $firstConflictCode ??= 'version_conflict';
                    $firstConflictMessage ??= trans('tabula::tabula.errors.version_conflict');
                    $conflicts[] = [
                        'index' => $index,
                        'row_key' => $item['row_key'],
                        'column' => $item['column']?->getKey(),
                        'code' => 'version_conflict',
                        'row' => $freshRow,
                    ];
                }
            }
        }

        if ($conflicts !== []) {
            return response()->json([
                'message' => $firstConflictMessage ?? trans('tabula::tabula.errors.version_conflict'),
                'code' => $firstConflictCode ?? 'version_conflict',
                'row' => $firstConflictRow,
                'conflicts' => $conflicts,
            ], 409);
        }

        // 6. Validate ALL payloads -> 422 / Precognition 204
        $validationErrors = [];
        $cellErrors = [];
        $validateOnly = $this->precognitionValidateOnly($request, ['values.', 'payload.']);

        foreach ($resolvedItems as $index => &$item) {
            $model = $modelsById[(string) $item['decoded_id']];

            try {
                $item['validated'] = $item['interaction']->validatePayload(
                    $item['payload'],
                    $model,
                    $request,
                    $validateOnly,
                    $item['column']?->getLabel(),
                );
            } catch (ValidationException $e) {
                $cellKey = $item['row_key'].':'.($item['column']?->getKey() ?? '_row');

                foreach ($e->errors() as $field => $messages) {
                    $validationErrors["changes.{$index}.payload.{$field}"] = $messages;

                    foreach ($messages as $msg) {
                        $cellErrors[$cellKey][] = $msg;
                    }
                }
            }
        }
        unset($item);

        if ($validationErrors !== []) {
            $ex = ValidationException::withMessages($validationErrors);
            $ex->response = response()->json([
                'message' => $ex->getMessage(),
                'errors' => $validationErrors,
                'cell_errors' => $cellErrors,
            ], 422);

            throw $ex;
        }

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        // 7. Execute atomically in a single DB transaction
        $request->attributes->set('tabula.table', $table);
        $request->attributes->set('tabula.config', $config);
        $touchedIds = [];

        try {
            DB::transaction(static function () use (&$resolvedItems, &$modelsById, $request, &$touchedIds): void {
                foreach ($resolvedItems as $item) {
                    $idKey = (string) $item['decoded_id'];
                    $model = $modelsById[$idKey];
                    $res = $item['interaction']->execute($model, $item['validated'], $request, $item['column']);

                    if ($res->getRow() instanceof Model) {
                        $modelsById[$idKey] = $res->getRow();
                    }

                    $touchedIds[$idKey] = $item['decoded_id'];
                }
            });
        } catch (AuthorizationException) {
            return $this->unauthorizedResponse();
        }

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        foreach ($resolvedItems as $item) {
            $this->dispatchEvent(new TableComponentInteracted(
                tableClass: $table::class,
                tableName: $table->name(),
                rowKey: $item['row_key'],
                columnKey: $item['column']?->getKey(),
                interaction: $item['interaction']->getName(),
                user: $request->user(),
                ip: $request->ip(),
            ));
        }

        $updatedRows = $this->serializeTouchedRows($table, $config, $touchedIds, $request, $builder, $locks);

        return response()->json([
            'ok' => true,
            'updated_rows' => $updatedRows,
            'count' => count($updatedRows),
        ]);
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $resolvedItems
     * @param  array<string, Model>  $modelsById
     */
    private function executePartialBatchComponentInteraction(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
        array $resolvedItems,
        array $modelsById,
    ): Response {
        $versionColumn = $config->getVersionColumn();
        $checkLocks = $config->usesLockOnEdit() && $config->shouldBlockOtherEditors() && $request->user() !== null;
        $locks = null;

        if ($checkLocks) {
            $uniqueLockIds = [];

            foreach ($resolvedItems as $item) {
                $uniqueLockIds[(string) $item['decoded_id']] = $item['decoded_id'];
            }

            $locks = $this->resolveRowLockManager()->locksForRows($table->name(), array_values($uniqueLockIds), $request);
        }

        $validateOnly = $this->precognitionValidateOnly($request, ['values.', 'payload.']);

        $conflicts = [];
        $validationErrors = [];
        $cellErrors = [];
        $validItems = [];

        foreach ($resolvedItems as $index => $item) {
            $idKey = (string) $item['decoded_id'];
            $model = $modelsById[$idKey];
            $colKey = $item['column']?->getKey();
            $cellKey = $item['row_key'].':'.($colKey ?? '_row');

            if ($checkLocks) {
                $holder = $locks[$idKey] ?? null;

                if ($holder !== null) {
                    $freshRow = $this->serializer->serializeRow($table, $config, $model, $request);
                    $msg = trans('tabula::tabula.errors.row_locked', ['name' => $holder['name']]);
                    $conflicts[] = [
                        'index' => $index,
                        'row_key' => $item['row_key'],
                        'column' => $colKey,
                        'code' => 'row_locked',
                        'locked_by' => $holder,
                        'row' => $freshRow,
                    ];
                    $cellErrors[$cellKey][] = $msg;

                    continue;
                }
            }

            if ($versionColumn !== null && $item['has_version']) {
                $serverVersion = $this->serializer->resolveRowVersion($config, $model);

                if ($item['version'] !== $serverVersion) {
                    $freshRow = $this->serializer->serializeRow($table, $config, $model, $request);
                    $msg = trans('tabula::tabula.errors.version_conflict');
                    $conflicts[] = [
                        'index' => $index,
                        'row_key' => $item['row_key'],
                        'column' => $colKey,
                        'code' => 'version_conflict',
                        'row' => $freshRow,
                    ];
                    $cellErrors[$cellKey][] = $msg;

                    continue;
                }
            }

            try {
                $item['validated'] = $item['interaction']->validatePayload(
                    $item['payload'],
                    $model,
                    $request,
                    $validateOnly,
                    $item['column']?->getLabel(),
                );
                $validItems[] = $item;
            } catch (ValidationException $e) {
                foreach ($e->errors() as $field => $messages) {
                    $validationErrors["changes.{$index}.payload.{$field}"] = $messages;

                    foreach ($messages as $msg) {
                        $cellErrors[$cellKey][] = $msg;
                    }
                }
            }
        }

        if ($this->isPrecognition($request)) {
            if ($validationErrors !== []) {
                $ex = ValidationException::withMessages($validationErrors);
                $ex->response = response()->json([
                    'message' => $ex->getMessage(),
                    'errors' => $validationErrors,
                    'cell_errors' => $cellErrors,
                ], 422);

                throw $ex;
            }

            return $this->precognitionSuccessResponse();
        }

        $request->attributes->set('tabula.table', $table);
        $request->attributes->set('tabula.config', $config);
        $touchedIds = [];

        foreach ($validItems as $item) {
            $idKey = (string) $item['decoded_id'];
            $model = $modelsById[$idKey];

            try {
                DB::transaction(static function () use ($item, $model, $idKey, &$modelsById, $request): void {
                    $res = $item['interaction']->execute($model, $item['validated'], $request, $item['column']);

                    if ($res->getRow() instanceof Model) {
                        $modelsById[$idKey] = $res->getRow();
                    }
                });
            } catch (AuthorizationException) {
                return $this->unauthorizedResponse();
            }

            $touchedIds[$idKey] = $item['decoded_id'];
            $this->dispatchEvent(new TableComponentInteracted(
                tableClass: $table::class,
                tableName: $table->name(),
                rowKey: $item['row_key'],
                columnKey: $item['column']?->getKey(),
                interaction: $item['interaction']->getName(),
                user: $request->user(),
                ip: $request->ip(),
            ));
        }

        if ($touchedIds !== []) {
            TableQueryEngine::markFreshWriteSession($request, $table, $config);
        }

        $updatedRows = $this->serializeTouchedRows($table, $config, $touchedIds, $request, $builder, $locks);

        if ($updatedRows === [] && $conflicts !== [] && $validationErrors === []) {
            return response()->json([
                'ok' => false,
                'message' => trans('tabula::tabula.errors.version_conflict'),
                'code' => $conflicts[0]['code'] ?? 'version_conflict',
                'row' => $conflicts[0]['row'] ?? null,
                'conflicts' => $conflicts,
                'cell_errors' => $cellErrors,
            ], 409);
        }

        if ($updatedRows === [] && $validationErrors !== []) {
            $ex = ValidationException::withMessages($validationErrors);
            $ex->response = response()->json([
                'ok' => false,
                'message' => $ex->getMessage(),
                'errors' => $validationErrors,
                'cell_errors' => $cellErrors,
                'conflicts' => $conflicts,
            ], 422);

            throw $ex;
        }

        return response()->json([
            'ok' => $conflicts === [] && $cellErrors === [],
            'partial' => $conflicts !== [] || $cellErrors !== [],
            'updated_rows' => $updatedRows,
            'count' => count($updatedRows),
            'errors' => $validationErrors,
            'cell_errors' => $cellErrors,
            'conflicts' => $conflicts,
        ]);
    }

    /**
     * @param  array<string, string|int>  $touchedIds
     * @param  array<string, array{user_id: string|int, name: string, expires_at: string}|null>|null  $rowLockMap
     * @return list<array<string, mixed>>
     */
    private function serializeTouchedRows(
        AbstractTable $table,
        TableConfig $config,
        array $touchedIds,
        Request $request,
        ?TableBuilder $builder = null,
        ?array $rowLockMap = null,
    ): array {
        if ($touchedIds === []) {
            return [];
        }

        $freshModels = $this->loadScopedModelsById($table, $config, array_values($touchedIds), $request, $builder);
        $orderedModels = [];

        foreach ($touchedIds as $idKey => $_) {
            if (isset($freshModels[$idKey])) {
                $orderedModels[] = $freshModels[$idKey];
            }
        }

        if ($orderedModels === []) {
            return [];
        }

        $state = new TableQueryState(
            now: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            timezone: $config->resolveTimezone($request),
        );

        return $this->serializer->serializeRowModels($table, $config, $state, $orderedModels, $request, $builder, $rowLockMap);
    }

    private function handleSelectionSummary(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $selectAllMatching = $request->boolean('select_all_matching', false);
        $rawKeys = $request->input('keys', []);
        $excludedRaw = $request->input('excluded_keys', []);
        $cohort = $request->input('cohort');

        if ($rawKeys !== null && ! is_array($rawKeys)) {
            throw ValidationException::withMessages([
                'keys' => ['The selected keys must be an array.'],
            ]);
        }

        if ($excludedRaw !== null && ! is_array($excludedRaw)) {
            throw ValidationException::withMessages([
                'excluded_keys' => ['The excluded keys must be an array.'],
            ]);
        }

        if ($cohort !== null && ! is_array($cohort)) {
            throw ValidationException::withMessages([
                'cohort' => ['The cohort must be an object.'],
            ]);
        }

        $selectionConfig = $config->getSelectionConfig();
        $this->actionExecutor->assertValidCohortKeys($selectionConfig, null, is_array($cohort) ? $cohort : null);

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
                    return $this->unauthorizedResponse();
                }
            }
        }

        $rawIds = [];

        if (! $selectAllMatching && is_array($rawKeys)) {
            foreach ($rawKeys as $index => $token) {
                if (! is_string($token) || $token === '') {
                    throw ValidationException::withMessages([
                        "keys.{$index}" => ['Each selected row key must be a non-empty string.'],
                    ]);
                }

                try {
                    $rawIds[] = $this->decodeRowKey($table, $config, $request, $token);
                } catch (InvalidRowKeyException) {
                    return $this->unauthorizedResponse();
                }
            }
        }

        $queryInput = $request->input('query', []);

        if ($queryInput !== null && ! is_array($queryInput)) {
            throw ValidationException::withMessages([
                'query' => ['The query payload must be an object.'],
            ]);
        }
        $state = $this->validator->validateQueryStateArray($table, $config, is_array($queryInput) ? $queryInput : [], $request);
        $queryContext = $this->actionExecutor->buildActionQueryContext($table, $config, $state, $request);

        $query = $this->actionExecutor->buildBulkTargetQuery(
            table: $table,
            config: $config,
            queryContext: $queryContext,
            engine: $this->engine,
            action: null,
            selectAllMatching: $selectAllMatching,
            rawIds: array_values(array_unique($rawIds)),
            excludedIds: array_values(array_unique($excludedIds)),
            cohort: is_array($cohort) ? $cohort : null,
        );

        TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);

        $needsRowFiltering = $selectionConfig !== null
            && ($selectionConfig->hasSelectablePredicate() || $selectionConfig->hasClosureCohort());

        $summaryDefinitions = $config->getSelectionSummaries();
        $rowKey = $config->getRowKey();
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);

        if ($needsRowFiltering) {
            /** @var EloquentCollection<int, Model> $matchedModels */
            $matchedModels = new EloquentCollection;

            (clone $query)->chunkById(200, function (EloquentCollection $chunk) use ($table, $config, $request, $selectionConfig, $cohort, &$matchedModels): void {
                $filtered = $this->actionExecutor->filterEligibleChunk($chunk, $request, $selectionConfig, null, is_array($cohort) ? $cohort : null, $table, $config);

                foreach ($filtered as $m) {
                    $matchedModels->push($m);
                }
            }, $qualifiedKey, $rowKey);

            $count = $matchedModels->count();
            $eligibleIds = $matchedModels->map(static fn (Model $m): mixed => $m->getAttribute($rowKey))->values()->all();
            $aggregateQuery = $eligibleIds === []
                ? (clone $query)->whereRaw('1 = 0')
                : $table->query()->whereIn($qualifiedKey, $eligibleIds);

            TableQueryEngine::applyReadConnectionToBuilder($aggregateQuery, $config, $request, $table);

            $summaries = SqlSummaryCompiler::executeSelectionSummaries($aggregateQuery, $summaryDefinitions);
        } else {
            $count = (! $selectAllMatching && $rawIds === [])
                ? 0
                : (int) (clone $query)->toBase()->getCountForPagination();

            $summaries = SqlSummaryCompiler::executeSelectionSummaries($query, $summaryDefinitions, $count === 0);
        }

        return response()->json([
            'ok' => true,
            'count' => $count,
            'summaries' => $summaries,
        ]);
    }

    private function handleCreateRow(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $quickCreate = $table->quickCreate();

        if ($quickCreate === null) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeQuickCreate($quickCreate, $table, $config, $request)) {
            return $this->unauthorizedResponse();
        }

        $values = $request->input('values', []);

        if (! is_array($values)) {
            throw ValidationException::withMessages([
                'values' => ['Please provide valid values.'],
            ]);
        }

        $validated = ActionField::validateFields(
            fields: $quickCreate->getFields(),
            rawInput: $values,
            request: $request,
            errorPrefix: '',
            validateOnly: $this->precognitionValidateOnly($request, ['values.', 'payload.']),
        );

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        $createUsing = $quickCreate->getCreateUsing();

        $created = DB::transaction(static function () use ($createUsing, $table, $validated, $request): mixed {
            if ($createUsing !== null) {
                return $createUsing($validated, $request);
            }

            $modelClass = $table->query()->getModel()::class;
            /** @var Model $model */
            $model = new $modelClass;
            $model->forceFill($validated)->save();

            return $model->fresh() ?? $model;
        });

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        if ($created instanceof Model) {
            $reloaded = $this->loadScopedModel($table, $config, $created->getAttribute($config->getRowKey()), $request);
            $created = $reloaded ?? $created;
        }

        $serializedRow = $this->serializer->serializeRow($table, $config, $created, $request);

        return response()->json([
            'ok' => true,
            'row' => $serializedRow,
            'refresh' => $quickCreate->getRefresh(),
            'message' => $quickCreate->getMessage(),
        ], 201);
    }

    /**
     * @return array{0: Column<mixed>|null, 1: ComponentInteraction<mixed>}|null
     */
    private function resolveComponentInteraction(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        ?string $columnKey,
        string $interactionName,
        Request $request,
    ): ?array {
        if ($columnKey === null) {
            $rowComponent = $table->rowComponent();

            if ($rowComponent === null) {
                return null;
            }

            foreach ($rowComponent->interactions() as $interaction) {
                if ($interaction instanceof ComponentInteraction && $interaction->getName() === $interactionName) {
                    return [null, $interaction];
                }
            }

            return null;
        }

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request) || $column->getKey() !== $columnKey) {
                continue;
            }

            foreach ($column->getComponent()->interactions() as $interaction) {
                if ($interaction->getName() === $interactionName) {
                    return [$column, $interaction];
                }
            }

            return null;
        }

        return null;
    }

    private function loadScopedModel(
        AbstractTable $table,
        TableConfig $config,
        mixed $decodedId,
        Request $request,
        ?TableBuilder $builder = null,
    ): ?Model {
        $query = $this->buildScopedLoadQuery($table, $config, $request, $builder);
        $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());

        return $query->where($qualifiedKey, $decodedId)->first();
    }

    /**
     * @param  list<string|int>  $decodedIds
     * @return array<string, Model>
     */
    private function loadScopedModelsById(
        AbstractTable $table,
        TableConfig $config,
        array $decodedIds,
        Request $request,
        ?TableBuilder $builder = null,
    ): array {
        if ($decodedIds === []) {
            return [];
        }

        $query = $this->buildScopedLoadQuery($table, $config, $request, $builder);
        $rowKey = $config->getRowKey();
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);

        $models = $query->whereIn($qualifiedKey, $decodedIds)->get();
        $map = [];

        foreach ($models as $model) {
            $map[(string) $model->getAttribute($rowKey)] = $model;
        }

        return $map;
    }

    /**
     * @return Builder<Model>
     */
    private function buildScopedLoadQuery(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?TableBuilder $builder = null,
    ): Builder {
        $builder ??= TableBuilder::resolve($table, $config, $request);
        $query = $table->query();
        $visibleColumns = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            $visibleColumns[] = $column;

            if ($column->isRelationAggregate()) {
                $column->applyAggregate($query);
            }
        }

        ExportValueExtractor::applyColumnEagerLoads($query, $visibleColumns, autoLoadDotRelations: true);

        return $query;
    }

    private function supportsViewModeInteraction(string $interactionName): bool
    {
        return in_array(strtolower($interactionName), ['move', 'kanban:move', 'reschedule', 'calendar:reschedule'], true);
    }

    private function handleViewModeAction(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
        ?string $forcedAction = null,
    ): Response {
        $rowKey = $request->input('row_key');
        $rawAction = $forcedAction ?? $request->input('action') ?? $request->input('interaction');
        $rawPayload = $request->input('payload', []);

        if (! is_string($rowKey) || $rowKey === '' || ! is_string($rawAction) || $rawAction === '' || ! is_array($rawPayload)) {
            throw ValidationException::withMessages([
                'operation' => ['Invalid view_mode_action payload.'],
            ]);
        }

        [$modeKey, $normalizedAction] = $this->resolveViewModeAndAction($request->input('mode'), $rawAction);

        if ($modeKey === null) {
            return $this->notFoundResponse();
        }

        $targetMode = null;

        foreach ($builder->viewModes() as $viewMode) {
            if ($viewMode->key() === $modeKey) {
                $targetMode = $viewMode;

                break;
            }
        }

        if ($targetMode === null) {
            return $this->notFoundResponse();
        }

        if (! $targetMode->isAuthorized($request)) {
            return $this->unauthorizedResponse();
        }

        $isSupported = ($targetMode instanceof KanbanView && $normalizedAction === 'move' && $targetMode->hasMoveHandler())
            || ($targetMode instanceof CalendarView && $normalizedAction === 'reschedule' && $targetMode->hasRescheduleHandler());

        if (! $isSupported) {
            return $this->notFoundResponse();
        }

        try {
            $decodedId = $this->decodeRowKey($table, $config, $request, $rowKey);
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse();
        }

        $model = $this->loadScopedModel($table, $config, $decodedId, $request, $builder);

        if (! $model instanceof Model) {
            return $this->notFoundResponse();
        }

        if ($targetMode instanceof KanbanView && ! PolicyResolver::authorizeKanbanMove($targetMode, $table, $config, $request, $model)) {
            return $this->unauthorizedResponse();
        }

        if ($targetMode instanceof CalendarView && ! PolicyResolver::authorizeCalendarReschedule($targetMode, $table, $config, $request, $model)) {
            return $this->unauthorizedResponse();
        }

        $lockResponse = $this->checkRowLockResponse($table, $config, $decodedId, $model, $request);

        if ($lockResponse !== null) {
            return $lockResponse;
        }

        $versionColumn = $config->getVersionColumn();
        $body = $request->all();

        if ($versionColumn !== null && array_key_exists('version', $body)) {
            $serverVersion = $this->serializer->resolveRowVersion($config, $model);

            if ($body['version'] !== $serverVersion) {
                return response()->json([
                    'message' => trans('tabula::tabula.errors.version_conflict'),
                    'code' => 'version_conflict',
                    'row' => $this->serializer->serializeRow($table, $config, $model, $request),
                ], 409);
            }
        }

        if ($targetMode instanceof KanbanView) {
            $groupCol = $targetMode->getGroupByColumn();
            $candidate = $rawPayload['to']
                ?? $rawPayload['value']
                ?? $rawPayload['group']
                ?? $rawPayload['target']
                ?? $rawPayload['column_value']
                ?? ($groupCol !== null ? ($rawPayload[$groupCol] ?? null) : null)
                ?? $request->input('to')
                ?? $request->input('value')
                ?? $request->input('group');

            if (is_int($candidate) || is_float($candidate)) {
                $candidate = (string) $candidate;
            }

            $valueRules = ['required', 'string', 'max:255'];
            $allowedTargets = $targetMode->allowedMoveTargets();

            if ($allowedTargets !== null && $allowedTargets !== []) {
                $valueRules[] = Rule::in($allowedTargets);
            }

            $validated = $this->validateRequestData(
                ['value' => $candidate],
                ['value' => $valueRules],
            );

            if ($this->isPrecognition($request)) {
                return $this->precognitionSuccessResponse();
            }

            $targetValue = (string) $validated['value'];
            $execute = static fn (): ComponentInteractionResult => $targetMode->executeMove($model, $targetValue, $request);
            $result = $targetMode->isTransactionalMove() ? DB::transaction($execute) : $execute();
        } else {
            /** @var CalendarView $targetMode */
            $startCandidate = $rawPayload['date']
                ?? $rawPayload['start']
                ?? $rawPayload['start_date']
                ?? $rawPayload['value']
                ?? $request->input('date')
                ?? $request->input('start');
            $endCandidate = $rawPayload['end_date']
                ?? $rawPayload['end']
                ?? $request->input('end_date')
                ?? $request->input('end');

            $validated = $this->validateRequestData(
                ['date' => $startCandidate, 'end_date' => $endCandidate],
                [
                    'date' => ['required', 'date'],
                    'end_date' => ['nullable', 'date', 'after_or_equal:date'],
                ],
                attributes: ['date' => 'start date', 'end_date' => 'end date'],
            );

            if ($this->isPrecognition($request)) {
                return $this->precognitionSuccessResponse();
            }

            $request->attributes->set('tabula.timezone', $config->resolveTimezone($request));
            $startDate = (string) $validated['date'];
            $endDate = isset($validated['end_date']) && $validated['end_date'] !== '' ? (string) $validated['end_date'] : null;

            $execute = static fn (): ComponentInteractionResult => $targetMode->executeReschedule($model, $startDate, $endDate, $request);
            $result = $targetMode->isTransactionalReschedule() ? DB::transaction($execute) : $execute();
        }

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        $interactionKey = $targetMode->key().':'.$normalizedAction;

        $this->dispatchEvent(new TableComponentInteracted(
            tableClass: $table::class,
            tableName: $table->name(),
            rowKey: $rowKey,
            columnKey: null,
            interaction: $interactionKey,
            user: $request->user(),
            ip: $request->ip(),
            meta: $result->getMeta(),
        ));

        $serializedUndo = null;
        $undo = $result->getUndo();

        if ($undo !== null) {
            $serializedUndo = $this->undoStore->issue(
                actorId: $this->actorResolver->resolve($request),
                tableName: $table->name(),
                actionKey: 'view_mode:'.$interactionKey,
                columnKey: null,
                handler: $undo['handler'],
                payload: $undo['payload'],
                label: $undo['label'],
                ttlSeconds: $undo['ttl_seconds'],
            );
        }

        $serializedRow = null;

        if ($result->getRefresh() === 'row' && $result->getRow() !== null) {
            $rowModel = $result->getRow();

            if ($rowModel instanceof Model) {
                $reloaded = $this->loadScopedModel($table, $config, $rowModel->getAttribute($config->getRowKey()), $request, $builder);
                $rowModel = $reloaded ?? $rowModel;
            }

            $serializedRow = $this->serializer->serializeRow($table, $config, $rowModel, $request);
        }

        return response()->json($result->toArray($serializedRow, $serializedUndo));
    }

    /**
     * @return array{0: string|null, 1: string}
     */
    private function resolveViewModeAndAction(mixed $explicitMode, string $rawAction): array
    {
        $normalized = strtolower($rawAction);

        if (str_contains($normalized, ':')) {
            [$prefix, $action] = explode(':', $normalized, 2);

            return [is_string($explicitMode) && $explicitMode !== '' ? $explicitMode : $prefix, $action];
        }

        if (is_string($explicitMode) && $explicitMode !== '') {
            return [$explicitMode, $normalized];
        }

        return match ($normalized) {
            'move' => ['kanban', 'move'],
            'reschedule' => ['calendar', 'reschedule'],
            default => [null, $normalized],
        };
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleSavePreferences(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        if ($config->getPreferenceDriver() === 'database' && $request->user() === null) {
            return $this->unauthorizedResponse();
        }

        $densities = array_map(static fn (TableDensity $d): string => $d->value, TableDensity::cases());

        $validated = $this->validateRequestData($request->all(), [
            'columns' => ['required', 'array'],
            'columns.visible' => ['present', 'array'],
            'columns.visible.*' => ['string', 'max:128'],
            'columns.order' => ['present', 'array'],
            'columns.order.*' => ['string', 'max:128'],
            'columns.pinned' => ['nullable', 'array'],
            'columns.pinned.left' => ['nullable', 'array'],
            'columns.pinned.left.*' => ['string', 'max:128'],
            'columns.pinned.right' => ['nullable', 'array'],
            'columns.pinned.right.*' => ['string', 'max:128'],
            'columns.widths' => ['nullable', 'array'],
            'columns.widths.*' => ['numeric', 'min:1'],
            'density' => ['nullable', 'string', Rule::in($densities)],
            'per_page' => $config->getPaginationMode() === PaginationMode::None
                ? ['nullable', 'integer', 'min:1']
                : ['nullable', 'integer', Rule::in($config->getPerPageOptions())],
        ], attributes: [
            'columns' => 'columns',
            'columns.visible' => 'visible columns',
            'columns.order' => 'column order',
            'columns.pinned' => 'pinned columns',
            'columns.widths' => 'column widths',
            'density' => 'density',
            'per_page' => 'rows per page',
        ]);

        if (self::hasPrototypePollutionKeys($request->all())) {
            throw ValidationException::withMessages([
                'columns' => ['Invalid prototype key in preferences payload.'],
            ]);
        }

        $visibleColumns = $this->visibleColumns($builder, $request);

        $prefs = ColumnPreferences::fromArray($validated, $table->schemaVersion())
            ->reconcile($visibleColumns, $table, $config);

        $store = $this->resolvePreferenceManager()->resolveForTable($config);
        $store->savePreferences($request, $table->name(), $prefs);

        if ($config->usesResponseCache()) {
            TableResponseCache::flushIfConfigured($table, $config);
        }

        $dynamic = $prefs->toDynamicArray($config, $config->getDefaultPerPage());

        return response()->json([
            'ok' => true,
            'columns' => $dynamic['columns'],
            'density' => $dynamic['density'],
            'per_page' => $dynamic['per_page'],
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleResetPreferences(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        if ($config->getPreferenceDriver() === 'database' && $request->user() === null) {
            return $this->unauthorizedResponse();
        }

        $store = $this->resolvePreferenceManager()->resolveForTable($config);
        $store->resetPreferences($request, $table->name());

        if ($config->usesResponseCache()) {
            TableResponseCache::flushIfConfigured($table, $config);
        }

        $visibleColumns = $this->visibleColumns($builder, $request);
        $defaults = ColumnPreferences::defaults($visibleColumns, $config, $table->schemaVersion());
        $dynamic = $defaults->toDynamicArray($config, $config->getDefaultPerPage());

        return response()->json([
            'ok' => true,
            'columns' => $dynamic['columns'],
            'density' => $dynamic['density'],
            'per_page' => $dynamic['per_page'],
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleSaveView(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        if (! $config->allowsSavedViews()) {
            return $this->unauthorizedResponse();
        }

        if ($config->getPreferenceDriver() === 'database' && $request->user() === null) {
            return $this->unauthorizedResponse();
        }

        $preferenceManager = $this->resolvePreferenceManager();
        $store = $preferenceManager->resolveForTable($config);

        if (! $store->isServerBacked()) {
            return $this->unauthorizedResponse();
        }

        $validated = $this->validateRequestData($request->all(), [
            'name' => ['required', 'string', 'max:120'],
            'group' => ['nullable', 'string', 'max:80'],
            'is_shared' => ['nullable', 'boolean'],
            'is_locked' => ['nullable', 'boolean'],
            'visible_to_roles' => ['nullable', 'array'],
            'visible_to_roles.*' => ['string', 'max:128'],
            'shared_with_users' => ['nullable', 'array'],
            'shared_with_teams' => ['nullable', 'array'],
            'is_default' => ['nullable', 'boolean'],
            'is_pinned' => ['nullable', 'boolean'],
            'state' => ['required', 'array'],
        ], attributes: [
            'name' => 'view name',
            'group' => 'view group',
            'state' => 'view state',
        ]);

        $this->validateViewStateNestedFields($request->all());

        if (self::hasPrototypePollutionKeys($validated['state']) || self::hasPrototypePollutionKeys($request->all())) {
            throw ValidationException::withMessages([
                'state' => ['Invalid prototype key in view state payload.'],
            ]);
        }

        $isShared = (bool) ($validated['is_shared'] ?? false);
        $isLocked = (bool) ($validated['is_locked'] ?? false);

        if ($isShared && ! $config->allowsSharedViews()) {
            return $this->unauthorizedResponse();
        }

        if ($isLocked && ! $config->canManageLockedViews($request)) {
            return $this->unauthorizedResponse();
        }

        $maxViews = $this->maxViewsPerUserPerTable();

        if ($preferenceManager->countOwnedViews($store, $request, $table->name()) >= $maxViews) {
            throw ValidationException::withMessages([
                'name' => ["Maximum saved views limit ({$maxViews}) reached for this table."],
            ]);
        }

        $visibleColumns = $this->visibleColumns($builder, $request);
        $visibleFilters = $this->visibleFilters($builder, $request);
        $sanitizedState = SavedViewData::sanitizeState($validated['state'], $config, $visibleColumns, $visibleFilters, $table, $request, $builder);

        $view = new SavedViewData(
            id: '',
            name: trim((string) $validated['name']),
            group: isset($validated['group']) && is_string($validated['group']) && trim($validated['group']) !== ''
                ? trim($validated['group'])
                : null,
            isPreset: false,
            isShared: $isShared,
            isLocked: $isLocked,
            isPinned: (bool) ($validated['is_pinned'] ?? false),
            isDefault: (bool) ($validated['is_default'] ?? false),
            canEdit: true,
            state: $sanitizedState,
            schemaVersion: $table->schemaVersion(),
            visibleToRoles: $this->normalizeTargetingList($validated['visible_to_roles'] ?? null),
            sharedWithUsers: $this->normalizeTargetingIdList($validated['shared_with_users'] ?? null),
            sharedWithTeams: $this->normalizeTargetingIdList($validated['shared_with_teams'] ?? null),
        );

        $created = $store->createView($request, $table->name(), $view);
        $created = $created->withCanEdit($preferenceManager->canEditView($created, $request, $config));

        if ($config->usesResponseCache()) {
            TableResponseCache::flushIfConfigured($table, $config);
        }

        return response()->json([
            'ok' => true,
            'view' => $created->toWireArray(),
        ], 201);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleUpdateView(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        if (! $config->allowsSavedViews()) {
            return $this->unauthorizedResponse();
        }

        if ($config->getPreferenceDriver() === 'database' && $request->user() === null) {
            return $this->unauthorizedResponse();
        }

        $preferenceManager = $this->resolvePreferenceManager();
        $store = $preferenceManager->resolveForTable($config);

        if (! $store->isServerBacked()) {
            return $this->unauthorizedResponse();
        }

        $validated = $this->validateRequestData($request->all(), [
            'view_id' => ['required', 'string', 'max:128'],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'group' => ['nullable', 'string', 'max:80'],
            'is_shared' => ['sometimes', 'boolean'],
            'is_locked' => ['sometimes', 'boolean'],
            'visible_to_roles' => ['nullable', 'array'],
            'visible_to_roles.*' => ['string', 'max:128'],
            'shared_with_users' => ['nullable', 'array'],
            'shared_with_teams' => ['nullable', 'array'],
            'is_default' => ['sometimes', 'boolean'],
            'is_pinned' => ['sometimes', 'boolean'],
            'state' => ['sometimes', 'array'],
        ], attributes: [
            'view_id' => 'view',
            'name' => 'view name',
            'group' => 'view group',
            'state' => 'view state',
        ]);

        $this->validateViewStateNestedFields($request->all());

        if ((array_key_exists('state', $validated) && self::hasPrototypePollutionKeys($validated['state'])) || self::hasPrototypePollutionKeys($request->all())) {
            throw ValidationException::withMessages([
                'state' => ['Invalid prototype key in view state payload.'],
            ]);
        }

        $viewId = (string) $validated['view_id'];

        if ($this->isPresetViewId($viewId, $builder)) {
            return $this->unauthorizedResponse();
        }

        $existing = $this->findSavedView($store->listViews($request, $table->name()), $viewId);

        if ($existing === null) {
            return $this->notFoundResponse();
        }

        if (! $preferenceManager->canEditView($existing, $request, $config)) {
            return $this->unauthorizedResponse();
        }

        $isShared = array_key_exists('is_shared', $validated) ? (bool) $validated['is_shared'] : $existing->isShared;
        $isLocked = array_key_exists('is_locked', $validated) ? (bool) $validated['is_locked'] : $existing->isLocked;

        if ($isShared && ! $existing->isShared && ! $config->allowsSharedViews()) {
            return $this->unauthorizedResponse();
        }

        if ($isLocked && ! $existing->isLocked && ! $config->canManageLockedViews($request)) {
            return $this->unauthorizedResponse();
        }

        $visibleColumns = $this->visibleColumns($builder, $request);
        $visibleFilters = $this->visibleFilters($builder, $request);
        $state = array_key_exists('state', $validated)
            ? SavedViewData::sanitizeState($validated['state'], $config, $visibleColumns, $visibleFilters, $table, $request, $builder)
            : $existing->migrateAndSanitize($table, $config, $visibleColumns, $visibleFilters, $request, $builder)->state;

        $isOwner = $preferenceManager->isViewOwner($existing, $request);
        $isDefault = $isOwner
            ? (array_key_exists('is_default', $validated) ? (bool) $validated['is_default'] : $existing->isDefault)
            : false;

        $updatedData = new SavedViewData(
            id: $existing->id,
            name: array_key_exists('name', $validated) ? trim((string) $validated['name']) : $existing->name,
            group: array_key_exists('group', $validated)
                ? (is_string($validated['group']) && trim($validated['group']) !== '' ? trim($validated['group']) : null)
                : $existing->group,
            isPreset: false,
            isShared: $isShared,
            isLocked: $isLocked,
            isPinned: array_key_exists('is_pinned', $validated) ? (bool) $validated['is_pinned'] : $existing->isPinned,
            isDefault: $isDefault,
            canEdit: $existing->canEdit,
            state: $state,
            schemaVersion: $table->schemaVersion(),
            ownerType: $existing->ownerType,
            ownerId: $existing->ownerId,
            tenantScope: $existing->tenantScope,
            visibleToRoles: array_key_exists('visible_to_roles', $validated)
                ? $this->normalizeTargetingList($validated['visible_to_roles'])
                : $existing->visibleToRoles,
            sharedWithUsers: array_key_exists('shared_with_users', $validated)
                ? $this->normalizeTargetingIdList($validated['shared_with_users'])
                : $existing->sharedWithUsers,
            sharedWithTeams: array_key_exists('shared_with_teams', $validated)
                ? $this->normalizeTargetingIdList($validated['shared_with_teams'])
                : $existing->sharedWithTeams,
        );

        $updated = $store->updateView($request, $table->name(), $viewId, $updatedData);
        $updated = $updated->withCanEdit($preferenceManager->canEditView($updated, $request, $config));

        if ($config->usesResponseCache()) {
            TableResponseCache::flushIfConfigured($table, $config);
        }

        return response()->json([
            'ok' => true,
            'view' => $updated->toWireArray(),
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleDeleteView(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        if (! $config->allowsSavedViews()) {
            return $this->unauthorizedResponse();
        }

        if ($config->getPreferenceDriver() === 'database' && $request->user() === null) {
            return $this->unauthorizedResponse();
        }

        $preferenceManager = $this->resolvePreferenceManager();
        $store = $preferenceManager->resolveForTable($config);

        if (! $store->isServerBacked()) {
            return $this->unauthorizedResponse();
        }

        $validated = $this->validateRequestData($request->all(), [
            'view_id' => ['required', 'string', 'max:128'],
        ], attributes: [
            'view_id' => 'view',
        ]);

        $viewId = (string) $validated['view_id'];

        if ($this->isPresetViewId($viewId, $builder)) {
            return $this->unauthorizedResponse();
        }

        $existing = $this->findSavedView($store->listViews($request, $table->name()), $viewId);

        if ($existing === null) {
            return $this->notFoundResponse();
        }

        if (! $preferenceManager->canEditView($existing, $request, $config)) {
            return $this->unauthorizedResponse();
        }

        $store->deleteView($request, $table->name(), $viewId);

        if ($config->usesResponseCache()) {
            TableResponseCache::flushIfConfigured($table, $config);
        }

        return response()->json([
            'ok' => true,
            'deleted_id' => $viewId,
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleDuplicateView(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        if (! $config->allowsSavedViews()) {
            return $this->unauthorizedResponse();
        }

        if ($config->getPreferenceDriver() === 'database' && $request->user() === null) {
            return $this->unauthorizedResponse();
        }

        $preferenceManager = $this->resolvePreferenceManager();
        $store = $preferenceManager->resolveForTable($config);

        if (! $store->isServerBacked()) {
            return $this->unauthorizedResponse();
        }

        $validated = $this->validateRequestData($request->all(), [
            'view_id' => ['required', 'string', 'max:128'],
            'name' => ['nullable', 'string', 'max:120'],
        ], attributes: [
            'view_id' => 'view',
            'name' => 'view name',
        ]);

        $viewId = (string) $validated['view_id'];
        $source = null;

        foreach ($builder->presetViews() as $preset) {
            if (! $preset->isAuthorized($request)) {
                continue;
            }

            if ($preset->getId() === $viewId || $preset->getKey() === $viewId) {
                $source = $preset->toSavedViewData($table->schemaVersion());

                break;
            }
        }

        if ($source === null) {
            $source = $this->findSavedView($store->listViews($request, $table->name()), $viewId);
        }

        if ($source === null) {
            return $this->notFoundResponse();
        }

        $maxViews = $this->maxViewsPerUserPerTable();

        if ($preferenceManager->countOwnedViews($store, $request, $table->name()) >= $maxViews) {
            throw ValidationException::withMessages([
                'name' => ["Maximum saved views limit ({$maxViews}) reached for this table."],
            ]);
        }

        $visibleColumns = $this->visibleColumns($builder, $request);
        $visibleFilters = $this->visibleFilters($builder, $request);
        $migratedSource = $source->migrateAndSanitize($table, $config, $visibleColumns, $visibleFilters, $request, $builder);

        $customName = isset($validated['name']) && is_string($validated['name']) ? trim($validated['name']) : '';
        $newName = $customName !== ''
            ? $customName
            : Str::limit($migratedSource->name.' (Copy)', 120, '');

        $clone = new SavedViewData(
            id: '',
            name: $newName,
            group: $migratedSource->group,
            isPreset: false,
            isShared: false,
            isLocked: false,
            isPinned: false,
            isDefault: false,
            canEdit: true,
            state: $migratedSource->state,
            schemaVersion: $table->schemaVersion(),
        );

        $created = $store->createView($request, $table->name(), $clone)->withCanEdit(true);

        if ($config->usesResponseCache()) {
            TableResponseCache::flushIfConfigured($table, $config);
        }

        return response()->json([
            'ok' => true,
            'view' => $created->toWireArray(),
        ], 201);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handlePersistState(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $validated = $this->validateRequestData($request->all(), [
            'state' => ['required', 'array'],
        ], attributes: [
            'state' => 'table state',
        ]);

        $this->validateViewStateNestedFields($request->all());

        if (self::hasPrototypePollutionKeys($validated['state']) || self::hasPrototypePollutionKeys($request->all())) {
            throw ValidationException::withMessages([
                'state' => ['Invalid prototype key in state payload.'],
            ]);
        }

        $allowedKeys = [
            'page',
            'cursor',
            'per_page',
            'sort',
            'search',
            'filters',
            'tab',
            'filter_presets',
            'group_by',
            'view',
            'mode',
        ];

        $filtered = [];

        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $validated['state'])) {
                $filtered[$key] = $validated['state'][$key];
            }
        }

        if (array_key_exists('page', $filtered)) {
            $sanitizedPage = $this->sanitizePageNumber($filtered['page'], $config, $filtered['per_page'] ?? null);

            if ($sanitizedPage !== null) {
                $filtered['page'] = $sanitizedPage;
            } else {
                unset($filtered['page']);
            }
        }

        $this->resolveStateManager()->resolveForTable($config)->put($request, $table->name(), $filtered);

        if ($config->usesResponseCache()) {
            TableResponseCache::flushIfConfigured($table, $config);
        }

        return response()->json([
            'ok' => true,
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleResetState(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $this->resolveStateManager()->resolveForTable($config)->forget($request, $table->name());

        if ($config->usesResponseCache()) {
            TableResponseCache::flushIfConfigured($table, $config);
        }

        return response()->json([
            'ok' => true,
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleCreateSnapshot(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        if (! $config->allowsShareableSnapshots()) {
            return $this->unauthorizedResponse();
        }

        $validated = $this->validateRequestData($request->all(), [
            'state' => ['required', 'array'],
        ], attributes: [
            'state' => 'table state',
        ]);

        $this->validateViewStateNestedFields($request->all());

        if (self::hasPrototypePollutionKeys($validated['state']) || self::hasPrototypePollutionKeys($request->all())) {
            throw ValidationException::withMessages([
                'state' => ['Invalid prototype key in snapshot state payload.'],
            ]);
        }

        $visibleColumns = $this->visibleColumns($builder, $request);
        $visibleFilters = $this->visibleFilters($builder, $request);

        $sanitized = SavedViewData::sanitizeState($validated['state'], $config, $visibleColumns, $visibleFilters, $table, $request, $builder);

        if (array_key_exists('page', $validated['state'])) {
            $page = $this->sanitizePageNumber($validated['state']['page'], $config, $sanitized['per_page'] ?? null);

            if ($page !== null) {
                $sanitized['page'] = $page;
            }
        }

        if (isset($validated['state']['cursor']) && is_string($validated['state']['cursor']) && $validated['state']['cursor'] !== '') {
            $sanitized['cursor'] = $validated['state']['cursor'];
        }

        $sanitized['schema_version'] = $table->schemaVersion();

        $snapshotId = $this->resolveSnapshotManager()->create($table, $config, $request, $sanitized);
        $url = $this->buildSnapshotUrl($table, $config, $request, $snapshotId);

        return response()->json([
            'ok' => true,
            'snapshot_id' => $snapshotId,
            'url' => $url,
        ], 201);
    }

    /**
     * Validate and clamp persisted/snapshot page integers to prevent 64-bit offset multiplication overflow.
     */
    private function sanitizePageNumber(mixed $rawPage, TableConfig $config, mixed $rawPerPage = null): ?int
    {
        if ((! is_int($rawPage) && ! is_string($rawPage)) || filter_var($rawPage, FILTER_VALIDATE_INT) === false) {
            return null;
        }

        $perPage = (is_int($rawPerPage) || is_string($rawPerPage)) && filter_var($rawPerPage, FILTER_VALIDATE_INT) !== false
            ? max(1, (int) $rawPerPage)
            : 1;

        $safeMaxPage = intdiv(PHP_INT_MAX, max(1, $perPage, $config->getMaxPerPage()));
        $page = min($safeMaxPage, max(1, (int) $rawPage));

        if ($config->getMaxPage() !== null) {
            $page = min($config->getMaxPage(), $page);
        }

        return $page;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function buildSnapshotUrl(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        string $snapshotId,
    ): string {
        $endpoints = $this->registry->endpointsFor($table, $config, $request);
        $base = $endpoints['page'] ?? ($endpoints['get'] ?? '');

        if ($base === '') {
            $base = $request->headers->get('Referer') ?: '/';
        }

        $prefix = $config->getUrlParamPrefix();
        $queryString = $prefix !== null && $prefix !== ''
            ? http_build_query([$prefix => ['snapshot' => $snapshotId]])
            : http_build_query(['snapshot' => $snapshotId]);

        $separator = str_contains($base, '?') ? '&' : '?';

        return $base.$separator.$queryString;
    }

    /**
     * @return list<Column<mixed>>
     */
    private function visibleColumns(TableBuilder $builder, Request $request): array
    {
        return array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
    }

    /**
     * @return list<Filter<Model>>
     */
    private function visibleFilters(TableBuilder $builder, Request $request): array
    {
        return array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));
    }

    private function isPresetViewId(string $viewId, TableBuilder $builder): bool
    {
        if (str_starts_with($viewId, 'preset:')) {
            return true;
        }

        foreach ($builder->presetViews() as $preset) {
            if ($preset->getId() === $viewId || $preset->getKey() === $viewId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<SavedViewData>  $views
     */
    private function findSavedView(array $views, string $viewId): ?SavedViewData
    {
        foreach ($views as $view) {
            if ($view->id === $viewId) {
                return $view;
            }
        }

        return null;
    }

    /**
     * @return list<string>|null
     */
    private function normalizeTargetingList(mixed $values): ?array
    {
        if (! is_array($values) || $values === []) {
            return null;
        }

        $clean = [];

        foreach ($values as $value) {
            if (is_string($value) || is_int($value) || is_float($value)) {
                $str = (string) $value;

                if ($str !== '') {
                    $clean[] = $str;
                }
            }
        }

        $clean = array_values(array_unique($clean));

        return $clean !== [] ? $clean : null;
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function hasPrototypePollutionKeys(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true)) {
                return true;
            }

            if (is_array($value) && self::hasPrototypePollutionKeys($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string|int>|null
     */
    private function normalizeTargetingIdList(mixed $values): ?array
    {
        if (! is_array($values) || $values === []) {
            return null;
        }

        $clean = [];

        foreach ($values as $value) {
            if (is_int($value) || (is_string($value) && $value !== '')) {
                $clean[] = $value;
            }
        }

        return $clean !== [] ? array_values($clean) : null;
    }

    private function maxViewsPerUserPerTable(): int
    {
        return ContainerConfig::int('tabula.preferences.max_views_per_user_per_table', 25, 1);
    }

    private function resolvePreferenceManager(): PreferenceManager
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager;
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager;
    }

    private function resolveStateManager(): StateManager
    {
        if ($this->stateManager !== null) {
            return $this->stateManager;
        }

        $container = Container::getInstance();

        return $container->bound(StateManager::class)
            ? $container->make(StateManager::class)
            : new StateManager;
    }

    private function resolveSnapshotManager(): SnapshotManager
    {
        if ($this->snapshotManager !== null) {
            return $this->snapshotManager;
        }

        $container = Container::getInstance();

        return $container->bound(SnapshotManager::class)
            ? $container->make(SnapshotManager::class)
            : new SnapshotManager;
    }

    private function resolveRowLockManager(): RowLockManager
    {
        if ($this->rowLocks !== null) {
            return $this->rowLocks;
        }

        $container = Container::getInstance();

        return $container->bound(RowLockManager::class)
            ? $container->make(RowLockManager::class)
            : new RowLockManager($this->actorResolver);
    }

    private function checkRowLockResponse(
        AbstractTable $table,
        TableConfig $config,
        mixed $decodedId,
        Model $model,
        Request $request,
    ): ?JsonResponse {
        if (! $config->usesLockOnEdit() || ! $config->shouldBlockOtherEditors() || $request->user() === null) {
            return null;
        }

        $holder = $this->resolveRowLockManager()->otherHolder($table->name(), $decodedId, $request);

        if ($holder === null) {
            return null;
        }

        return response()->json([
            'message' => trans('tabula::tabula.errors.row_locked', ['name' => $holder['name']]),
            'code' => 'row_locked',
            'locked_by' => $holder,
            'row' => $this->serializer->serializeRow($table, $config, $model, $request),
        ], 409);
    }

    /**
     * Validate lock capability, user, and decoded row target for lock operations.
     *
     * @return Response|array{id: string|int, model: Model|null}
     */
    private function resolveLockTarget(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        bool $loadModel = true,
    ): Response|array {
        if (! $config->usesLockOnEdit()) {
            return $this->notFoundResponse();
        }

        if ($request->user() === null) {
            return $this->unauthorizedResponse();
        }

        $rowKey = $request->input('row_key');

        if (! is_string($rowKey) || $rowKey === '') {
            throw ValidationException::withMessages([
                'row_key' => ['Row key is required.'],
            ]);
        }

        try {
            $decodedId = $this->decodeRowKey($table, $config, $request, $rowKey);
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse();
        }

        if (! $loadModel) {
            return ['id' => $decodedId, 'model' => null];
        }

        $model = $this->loadScopedModel($table, $config, $decodedId, $request);

        if (! $model instanceof Model) {
            return $this->notFoundResponse();
        }

        if ($config->usesPolicy() && ! PolicyResolver::allows($request, $config, $table, 'update', $model)) {
            return $this->unauthorizedResponse();
        }

        return ['id' => $decodedId, 'model' => $model];
    }

    private function handleAcquireLock(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $target = $this->resolveLockTarget($table, $config, $request, loadModel: true);

        if ($target instanceof Response) {
            return $target;
        }

        $decodedId = $target['id'];
        /** @var Model $model */
        $model = $target['model'];

        $ttl = $config->getLockTtlSeconds();
        $result = $this->resolveRowLockManager()->acquire(
            $table->name(),
            $decodedId,
            $request,
            $ttl,
            $config->shouldBlockOtherEditors(),
        );

        if ($result['status'] === 'locked') {
            return response()->json([
                'ok' => false,
                'message' => trans('tabula::tabula.errors.row_locked', ['name' => $result['locked_by']['name'] ?? 'another user']),
                'code' => 'row_locked',
                'locked_by' => $result['locked_by'],
                'row' => $this->serializer->serializeRow($table, $config, $model, $request),
            ], 409);
        }

        $acquired = $result['status'] === 'acquired';

        return response()->json([
            'ok' => true,
            'acquired' => $acquired,
            'advisory' => $result['status'] === 'advisory',
            'locked_by' => $result['locked_by'],
            'expires_at' => $result['expires_at'],
            'heartbeat_seconds' => $config->getLockHeartbeatSeconds(),
            'release_url' => $acquired ? $this->registry->lockReleaseSignedUrl($table, $config, $ttl + 120) : null,
        ]);
    }

    private function handleHeartbeatLock(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $target = $this->resolveLockTarget($table, $config, $request, loadModel: true);

        if ($target instanceof Response) {
            return $target;
        }

        $decodedId = $target['id'];
        $ttl = $config->getLockTtlSeconds();
        $result = $this->resolveRowLockManager()->heartbeat(
            $table->name(),
            $decodedId,
            $request,
            $ttl,
            $config->shouldBlockOtherEditors(),
        );

        if ($result['status'] === 'locked') {
            return response()->json([
                'ok' => false,
                'message' => trans('tabula::tabula.errors.row_locked', ['name' => $result['locked_by']['name'] ?? 'another user']),
                'code' => 'row_locked',
                'locked_by' => $result['locked_by'],
            ], 409);
        }

        return response()->json([
            'ok' => true,
            'expires_at' => $result['expires_at'],
            'heartbeat_seconds' => $config->getLockHeartbeatSeconds(),
            'release_url' => $this->registry->lockReleaseSignedUrl($table, $config, $ttl + 120),
        ]);
    }

    private function handleReleaseLock(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $target = $this->resolveLockTarget($table, $config, $request, loadModel: false);

        if ($target instanceof Response) {
            return $target;
        }

        $released = $this->resolveRowLockManager()->release($table->name(), $target['id'], $request);

        return response()->json([
            'ok' => true,
            'released' => $released,
        ]);
    }

    private function handleReorder(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        if (! $config->isReorderable()) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeReorder($table, $config, $request)) {
            return $this->unauthorizedResponse();
        }

        $reorderCol = (string) $config->getReorderColumn();

        if (! $config->allowsReorderWhileFiltered() && $this->isFilteredOrCustomSortedForReorder($request, $reorderCol)) {
            throw ValidationException::withMessages([
                'ordered_keys' => [trans('tabula::tabula.errors.reorder_blocked_filtered')],
            ]);
        }

        $validated = $this->validateRequestData($request->all(), [
            'ordered_keys' => ['required', 'array', 'min:1'],
            'ordered_keys.*' => ['required', 'string', 'max:255'],
            'after_key' => ['nullable', 'string', 'max:255'],
            'before_key' => ['nullable', 'string', 'max:255'],
        ], attributes: [
            'ordered_keys' => 'rows',
            'ordered_keys.*' => 'row',
            'after_key' => 'after row',
            'before_key' => 'before row',
        ]);

        $orderedIds = [];
        $allIds = [];

        foreach ($validated['ordered_keys'] as $token) {
            try {
                $decoded = $this->decodeRowKey($table, $config, $request, (string) $token);
            } catch (InvalidRowKeyException) {
                return $this->unauthorizedResponse();
            }

            $orderedIds[] = $decoded;
            $allIds[] = $decoded;
        }

        $afterId = null;

        if (isset($validated['after_key']) && is_string($validated['after_key']) && $validated['after_key'] !== '') {
            try {
                $afterId = $this->decodeRowKey($table, $config, $request, $validated['after_key']);
                $allIds[] = $afterId;
            } catch (InvalidRowKeyException) {
                return $this->unauthorizedResponse();
            }
        }

        $beforeId = null;

        if (isset($validated['before_key']) && is_string($validated['before_key']) && $validated['before_key'] !== '') {
            try {
                $beforeId = $this->decodeRowKey($table, $config, $request, $validated['before_key']);
                $allIds[] = $beforeId;
            } catch (InvalidRowKeyException) {
                return $this->unauthorizedResponse();
            }
        }

        $uniqueIds = array_values(array_unique($allIds));
        $modelsById = $this->loadScopedModelsById($table, $config, $uniqueIds, $request);

        foreach ($uniqueIds as $id) {
            if (! isset($modelsById[(string) $id])) {
                return $this->notFoundResponse();
            }
        }

        if ($config->usesPolicy() && ! $config->hasExplicitReorderAuthorize()) {
            foreach ($orderedIds as $id) {
                $targetModel = $modelsById[(string) $id] ?? null;

                if ($targetModel === null || ! PolicyResolver::allows($request, $config, $table, 'update', $targetModel)) {
                    return $this->unauthorizedResponse();
                }
            }
        }

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        $saveUsing = $config->getReorderSaveUsing();

        DB::transaction(static function () use ($saveUsing, $orderedIds, $afterId, $beforeId, $modelsById, $reorderCol, $request): void {
            if ($saveUsing !== null) {
                $saveUsing($orderedIds, $request, $afterId, $beforeId);

                return;
            }

            $startOrder = null;

            if ($afterId !== null && isset($modelsById[(string) $afterId])) {
                $afterOrder = $modelsById[(string) $afterId]->getAttribute($reorderCol);

                if (is_numeric($afterOrder)) {
                    $startOrder = (int) $afterOrder + 1;
                }
            }

            if ($startOrder === null) {
                $existingOrders = [];

                foreach ($orderedIds as $id) {
                    $val = $modelsById[(string) $id]->getAttribute($reorderCol);

                    if (is_numeric($val)) {
                        $existingOrders[] = (int) $val;
                    }
                }

                if ($existingOrders !== [] && count(array_unique($existingOrders)) > 1) {
                    $startOrder = min($existingOrders);
                } else {
                    $startOrder = 1;
                }
            }

            $position = $startOrder;

            foreach ($orderedIds as $id) {
                $model = $modelsById[(string) $id];
                $model->forceFill([$reorderCol => $position])->save();
                $position++;
            }
        });

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        return response()->json([
            'ok' => true,
            'count' => count($orderedIds),
        ]);
    }

    private function isFilteredOrCustomSortedForReorder(Request $request, string $reorderColumn): bool
    {
        if ($request->boolean('is_filtered', false)) {
            return true;
        }

        $state = $request->input('state');
        $source = is_array($state) ? $state : $request->all();

        if (isset($source['search']) && is_string($source['search']) && trim($source['search']) !== '') {
            return true;
        }

        if (isset($source['filter_presets']) && is_array($source['filter_presets']) && $source['filter_presets'] !== []) {
            return true;
        }

        if (isset($source['filters']) && is_array($source['filters'])) {
            foreach ($source['filters'] as $val) {
                if ($val !== null && $val !== '' && $val !== []) {
                    return true;
                }
            }
        }

        if (isset($source['sort']) && is_array($source['sort']) && $source['sort'] !== []) {
            $first = $source['sort'][0] ?? null;

            if (is_array($first) && isset($first['column']) && $first['column'] !== $reorderColumn) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate nested state list/column keys separately so Validator::validated() does not strip
     * arbitrary top-level state properties such as filters, sort, search, or page.
     *
     * @param  array<string, mixed>  $data
     */
    private function validateViewStateNestedFields(array $data): void
    {
        if (! is_array($data['state'] ?? null)) {
            return;
        }

        $this->validateRequestData($data, [
            'state.filter_presets' => ['nullable', 'array'],
            'state.filter_presets.*' => ['string', 'max:128'],
            'state.columns' => ['nullable', 'array'],
            'state.columns.visible' => ['nullable', 'array'],
            'state.columns.visible.*' => ['string', 'max:128'],
            'state.columns.order' => ['nullable', 'array'],
            'state.columns.order.*' => ['string', 'max:128'],
            'state.columns.pinned' => ['nullable', 'array'],
            'state.columns.pinned.left' => ['nullable', 'array'],
            'state.columns.pinned.left.*' => ['string', 'max:128'],
            'state.columns.pinned.right' => ['nullable', 'array'],
            'state.columns.pinned.right.*' => ['string', 'max:128'],
            'state.columns.widths' => ['nullable', 'array'],
            'state.columns.widths.*' => ['numeric', 'min:1'],
        ]);
    }

    /**
     * Validate request data using friendly plain-English defaults and attribute labels.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $attributes
     * @param  array<string, mixed>  $customMessages
     * @return array<string, mixed>
     */
    private function validateRequestData(
        array $data,
        array $rules,
        array $attributes = [],
        array $customMessages = [],
    ): array {
        $messages = FriendlyValidationMessages::forRules($rules, $customMessages, $attributes);

        return Validator::make($data, $rules, $messages, $attributes)->validate();
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleListSchedules(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        $ctx = $this->requireScheduleContext($table, $config, $request);

        if ($ctx === null) {
            return $this->unauthorizedResponse();
        }

        $store = $ctx['store'];
        $scheduleConfig = $ctx['schedule_config'];
        $records = $store->listForUser($request, $table->name());
        $viewNames = OwnerAuthorizationGuard::visibleSavedViewNames($table, $config, $request, $builder);

        return response()->json([
            'ok' => true,
            'schedules' => array_map(
                static fn (ScheduledExportRecord $record): array => $record->toWireArray(
                    $record->savedViewId !== null ? ($viewNames[$record->savedViewId] ?? null) : null,
                ),
                $records,
            ),
            'quota' => [
                'used' => count($records),
                'max' => $scheduleConfig->getMaxPerUser(),
            ],
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleCreateSchedule(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        $ctx = $this->requireScheduleContext($table, $config, $request);

        if ($ctx === null) {
            return $this->unauthorizedResponse();
        }

        $this->assertSafeAutomationPayload($request);

        $exportConfig = $ctx['export_config'];
        $scheduleConfig = $ctx['schedule_config'];
        $manager = $ctx['manager'];
        $store = $ctx['store'];

        $validated = $this->validateRequestData($request->all(), [
            'name' => ['required', 'string', 'max:120'],
            'saved_view_id' => ['nullable', 'string', 'max:64'],
            'state' => ['present', 'array'],
            'format' => ['required', 'string', Rule::in($exportConfig->getFormatKeys())],
            'columns' => ['nullable', 'array'],
            'columns.*' => ['string', 'max:128'],
            'cadence' => ['required', 'array'],
            'timezone' => ['required', 'string', 'max:64'],
            'channel' => ['required', 'string', Rule::in($scheduleConfig->getChannels())],
            'recipients' => ['nullable', 'array'],
            'recipients.*' => ['string', 'max:255'],
        ], attributes: [
            'name' => 'schedule name',
            'saved_view_id' => 'saved view',
            'state' => 'table state',
        ]);

        $this->validateViewStateNestedFields($request->all());

        $viewMeta = $this->resolveValidatedSavedView($validated['saved_view_id'] ?? null, $table, $config, $builder, $request);
        $sanitizedState = $this->sanitizeAutomationState($validated['state'], $table, $config, $builder, $request);
        $columns = $this->validateAutomationColumns($builder, $config, $request, $validated['columns'] ?? null, $exportConfig, $scheduleConfig);

        ['cadence' => $cadence, 'timezone' => $timezone] = ScheduleCadence::validateInput(
            cadenceInput: $validated['cadence'],
            timezoneInput: $validated['timezone'],
            allowedPresets: $scheduleConfig->getPresets(),
            minIntervalMinutes: $scheduleConfig->getEffectiveMinIntervalMinutes(),
            allowCustomTime: $scheduleConfig->allowsCustomTime(),
        );

        $tenantScope = $manager->resolveTenantScope($request);
        $policy = $scheduleConfig->toRecipientPolicy($tenantScope);
        ['channel' => $channel, 'recipients' => $recipients] = $this->validateChannelAndRecipients(
            channel: (string) $validated['channel'],
            allowedChannels: $scheduleConfig->getChannels(),
            capabilityMethod: 'supportsSchedules',
            rawRecipients: $validated['recipients'] ?? [],
            request: $request,
            policy: $policy,
        );

        $now = CarbonImmutable::now('UTC');
        $nextRunAt = $cadence->computeNextRunAt($now, $timezone);
        $queryState = $this->buildQueryStateForMeta($table, $config, $sanitizedState, $timezone, $request);
        $executionMeta = $this->buildExecutionMeta($table, $config, $queryState, $request, $this->actorResolver->resolve($request));
        [$ownerType, $ownerId] = $this->resolveAuthenticatedOwner($request);

        $record = new ScheduledExportRecord(
            id: '',
            tableName: $table->name(),
            tableClass: $table::class,
            ownerType: $ownerType,
            ownerId: $ownerId,
            tenantScope: $tenantScope,
            savedViewId: $viewMeta['id'],
            schemaVersion: $table->schemaVersion(),
            name: trim((string) $validated['name']),
            format: (string) $validated['format'],
            columns: $columns,
            state: $sanitizedState,
            executionMeta: $executionMeta,
            cadence: $cadence,
            cronExpression: $cadence->toCronExpression(),
            timezone: $timezone,
            channel: $channel,
            recipients: $recipients,
            isEnabled: true,
            status: AutomationStatus::Active,
            nextRunAt: $nextRunAt,
            savedViewName: $viewMeta['name'],
        );

        $maxPerUser = $scheduleConfig->getMaxPerUser();
        $rawTenantCap = ContainerConfig::get('tabula.scheduled_reports.max_per_tenant');
        $maxPerTenant = is_numeric($rawTenantCap) ? max(1, (int) $rawTenantCap) : null;

        if ($store instanceof DatabaseScheduledExportStore) {
            $created = $store->createWithQuotas($request, $record, $maxPerUser, $maxPerTenant);
        } else {
            if ($store->countOwned($request, $table->name()) >= $maxPerUser) {
                throw ValidationException::withMessages([
                    'name' => ["Maximum scheduled exports limit ({$maxPerUser}) reached for this table."],
                ]);
            }

            if ($maxPerTenant !== null && $store->countForTenant($tenantScope) >= $maxPerTenant) {
                throw ValidationException::withMessages([
                    'name' => ["Tenant scheduled exports quota ({$maxPerTenant}) reached."],
                ]);
            }

            $created = $store->create($request, $record);
        }

        $this->dispatchEvent(new ScheduledExportCreated(
            tableClass: $table::class,
            tableName: $table->name(),
            scheduleId: $created->id,
            ownerId: $created->ownerId,
            tenantScope: $created->tenantScope,
        ));

        return response()->json([
            'ok' => true,
            'schedule' => $created->toWireArray($viewMeta['name']),
        ], 201);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleUpdateSchedule(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        $ctx = $this->requireScheduleContext($table, $config, $request);

        if ($ctx === null) {
            return $this->unauthorizedResponse();
        }

        $this->assertSafeAutomationPayload($request);

        $exportConfig = $ctx['export_config'];
        $scheduleConfig = $ctx['schedule_config'];
        $manager = $ctx['manager'];
        $store = $ctx['store'];

        $validated = $this->validateRequestData($request->all(), [
            'schedule_id' => ['required', 'string', 'max:64'],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'saved_view_id' => ['nullable', 'string', 'max:64'],
            'detached_from_view' => ['sometimes', 'boolean'],
            'state' => ['sometimes', 'array'],
            'format' => ['sometimes', 'required', 'string', Rule::in($exportConfig->getFormatKeys())],
            'columns' => ['nullable', 'array'],
            'columns.*' => ['string', 'max:128'],
            'cadence' => ['sometimes', 'required', 'array'],
            'timezone' => ['sometimes', 'required', 'string', 'max:64'],
            'channel' => ['sometimes', 'required', 'string', Rule::in($scheduleConfig->getChannels())],
            'recipients' => ['nullable', 'array'],
            'recipients.*' => ['string', 'max:255'],
        ], attributes: [
            'schedule_id' => 'schedule',
            'name' => 'schedule name',
            'saved_view_id' => 'saved view',
            'state' => 'table state',
        ]);

        $this->validateViewStateNestedFields($request->all());

        $existing = $store->findForUser($request, $table->name(), (string) $validated['schedule_id']);

        if ($existing === null) {
            return $this->notFoundResponse();
        }

        if ((bool) ($validated['detached_from_view'] ?? false)) {
            $viewMeta = ['id' => null, 'name' => null];
        } elseif (array_key_exists('saved_view_id', $validated)) {
            $viewMeta = $this->resolveValidatedSavedView($validated['saved_view_id'], $table, $config, $builder, $request);
        } else {
            $viewMeta = $this->resolveValidatedSavedView($existing->savedViewId, $table, $config, $builder, $request);
        }

        $state = array_key_exists('state', $validated)
            ? $this->sanitizeAutomationState($validated['state'], $table, $config, $builder, $request)
            : $existing->state;

        $format = array_key_exists('format', $validated)
            ? (string) $validated['format']
            : $existing->format;

        $columns = array_key_exists('columns', $validated)
            ? $this->validateAutomationColumns($builder, $config, $request, $validated['columns'], $exportConfig, $scheduleConfig)
            : $existing->columns;

        ['cadence' => $cadence, 'timezone' => $timezone] = ScheduleCadence::validateInput(
            cadenceInput: array_key_exists('cadence', $validated) ? $validated['cadence'] : $existing->cadence->toArray(),
            timezoneInput: array_key_exists('timezone', $validated) ? $validated['timezone'] : $existing->timezone,
            allowedPresets: $scheduleConfig->getPresets(),
            minIntervalMinutes: $scheduleConfig->getEffectiveMinIntervalMinutes(),
            allowCustomTime: $scheduleConfig->allowsCustomTime(),
        );

        $tenantScope = $manager->resolveTenantScope($request);
        $policy = $scheduleConfig->toRecipientPolicy($tenantScope);
        ['channel' => $channel, 'recipients' => $recipients] = $this->validateChannelAndRecipients(
            channel: array_key_exists('channel', $validated) ? (string) $validated['channel'] : $existing->channel,
            allowedChannels: $scheduleConfig->getChannels(),
            capabilityMethod: 'supportsSchedules',
            rawRecipients: array_key_exists('recipients', $validated) ? ($validated['recipients'] ?? []) : $existing->recipients,
            request: $request,
            policy: $policy,
        );

        $nextRunAt = $cadence->computeNextRunAt(CarbonImmutable::now('UTC'), $timezone);
        $queryState = $this->buildQueryStateForMeta($table, $config, $state, $timezone, $request);
        $executionMeta = $this->buildExecutionMeta($table, $config, $queryState, $request, $this->actorResolver->resolve($request));

        $updatedRecord = new ScheduledExportRecord(
            id: $existing->id,
            tableName: $existing->tableName,
            tableClass: $table::class,
            ownerType: $existing->ownerType,
            ownerId: $existing->ownerId,
            tenantScope: $existing->tenantScope,
            savedViewId: $viewMeta['id'],
            schemaVersion: $table->schemaVersion(),
            name: array_key_exists('name', $validated) ? trim((string) $validated['name']) : $existing->name,
            format: $format,
            columns: $columns,
            state: $state,
            executionMeta: $executionMeta,
            cadence: $cadence,
            cronExpression: $cadence->toCronExpression(),
            timezone: $timezone,
            channel: $channel,
            recipients: $recipients,
            isEnabled: $existing->isEnabled,
            status: $existing->status,
            pausedReason: $existing->pausedReason,
            pausedAt: $existing->pausedAt,
            consecutiveFailures: $existing->consecutiveFailures,
            lastRunAt: $existing->lastRunAt,
            lastStatus: $existing->lastStatus,
            lastError: $existing->lastError,
            nextRunAt: $nextRunAt,
            createdAt: $existing->createdAt,
            updatedAt: $existing->updatedAt,
            savedViewName: $viewMeta['name'],
        );

        $saved = $store->update($request, $table->name(), $existing->id, $updatedRecord);

        $this->dispatchEvent(new ScheduledExportUpdated(
            tableClass: $table::class,
            tableName: $table->name(),
            scheduleId: $saved->id,
            ownerId: $saved->ownerId,
            tenantScope: $saved->tenantScope,
        ));

        return response()->json([
            'ok' => true,
            'schedule' => $saved->toWireArray($viewMeta['name']),
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleDeleteSchedule(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $ctx = $this->requireScheduleContext($table, $config, $request);

        if ($ctx === null) {
            return $this->unauthorizedResponse();
        }

        $validated = $this->validateRequestData($request->all(), [
            'schedule_id' => ['required', 'string', 'max:64'],
        ], attributes: [
            'schedule_id' => 'schedule',
        ]);

        $scheduleId = (string) $validated['schedule_id'];
        $existing = $ctx['store']->findForUser($request, $table->name(), $scheduleId);

        if ($existing === null) {
            return $this->notFoundResponse();
        }

        $ctx['store']->delete($request, $table->name(), $scheduleId);

        $this->dispatchEvent(new ScheduledExportDeleted(
            tableClass: $table::class,
            tableName: $table->name(),
            scheduleId: $scheduleId,
            ownerId: $existing->ownerId,
            tenantScope: $existing->tenantScope,
        ));

        return response()->json([
            'ok' => true,
            'deleted_id' => $scheduleId,
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleToggleSchedule(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        $ctx = $this->requireScheduleContext($table, $config, $request);

        if ($ctx === null) {
            return $this->unauthorizedResponse();
        }

        $validated = $this->validateRequestData($request->all(), [
            'schedule_id' => ['required', 'string', 'max:64'],
            'is_enabled' => ['required', 'boolean'],
        ], attributes: [
            'schedule_id' => 'schedule',
        ]);

        $store = $ctx['store'];
        $existing = $store->findForUser($request, $table->name(), (string) $validated['schedule_id']);

        if ($existing === null) {
            return $this->notFoundResponse();
        }

        $enable = (bool) $validated['is_enabled'];
        $exportConfig = $ctx['export_config'];
        $scheduleConfig = $ctx['schedule_config'];
        $now = CarbonImmutable::now('UTC');
        $viewNames = OwnerAuthorizationGuard::visibleSavedViewNames($table, $config, $request, $builder);
        $viewName = $existing->savedViewId !== null ? ($viewNames[$existing->savedViewId] ?? null) : null;

        if ($enable) {
            $viewMeta = $this->resolveValidatedSavedView($existing->savedViewId, $table, $config, $builder, $request);
            $viewName = $viewMeta['name'];

            if (! in_array($existing->format, $exportConfig->getFormatKeys(), true)) {
                throw ValidationException::withMessages([
                    'format' => ["Export format [{$existing->format}] is no longer allowed on this table."],
                ]);
            }

            $columns = $this->validateAutomationColumns(
                $builder,
                $config,
                $request,
                $existing->columns !== [] ? $existing->columns : null,
                $exportConfig,
                $scheduleConfig,
            );

            ['cadence' => $cadence, 'timezone' => $timezone] = ScheduleCadence::validateInput(
                cadenceInput: $existing->cadence->toArray(),
                timezoneInput: $existing->timezone,
                allowedPresets: $scheduleConfig->getPresets(),
                minIntervalMinutes: $scheduleConfig->getEffectiveMinIntervalMinutes(),
                allowCustomTime: $scheduleConfig->allowsCustomTime(),
            );

            $tenantScope = $ctx['manager']->resolveTenantScope($request);
            $policy = $scheduleConfig->toRecipientPolicy($tenantScope);
            ['channel' => $channel, 'recipients' => $recipients] = $this->validateChannelAndRecipients(
                channel: $existing->channel,
                allowedChannels: $scheduleConfig->getChannels(),
                capabilityMethod: 'supportsSchedules',
                rawRecipients: $existing->recipients,
                request: $request,
                policy: $policy,
            );

            $state = $this->sanitizeAutomationState($existing->state, $table, $config, $builder, $request);
            $nextRunAt = $cadence->computeNextRunAt($now, $timezone);

            $updatedRecord = new ScheduledExportRecord(
                id: $existing->id,
                tableName: $existing->tableName,
                tableClass: $table::class,
                ownerType: $existing->ownerType,
                ownerId: $existing->ownerId,
                tenantScope: $existing->tenantScope,
                savedViewId: $existing->savedViewId,
                schemaVersion: $table->schemaVersion(),
                name: $existing->name,
                format: $existing->format,
                columns: $columns,
                state: $state,
                executionMeta: $existing->executionMeta,
                cadence: $cadence,
                cronExpression: $cadence->toCronExpression(),
                timezone: $timezone,
                channel: $channel,
                recipients: $recipients,
                isEnabled: true,
                status: AutomationStatus::Active,
                pausedReason: null,
                pausedAt: null,
                consecutiveFailures: 0,
                lastRunAt: $existing->lastRunAt,
                lastStatus: $existing->lastStatus,
                lastError: $existing->lastError,
                nextRunAt: $nextRunAt,
                createdAt: $existing->createdAt,
                updatedAt: $existing->updatedAt,
                savedViewName: $viewName,
            );
        } else {
            $updatedRecord = new ScheduledExportRecord(
                id: $existing->id,
                tableName: $existing->tableName,
                tableClass: $existing->tableClass,
                ownerType: $existing->ownerType,
                ownerId: $existing->ownerId,
                tenantScope: $existing->tenantScope,
                savedViewId: $existing->savedViewId,
                schemaVersion: $existing->schemaVersion,
                name: $existing->name,
                format: $existing->format,
                columns: $existing->columns,
                state: $existing->state,
                executionMeta: $existing->executionMeta,
                cadence: $existing->cadence,
                cronExpression: $existing->cronExpression,
                timezone: $existing->timezone,
                channel: $existing->channel,
                recipients: $existing->recipients,
                isEnabled: false,
                status: AutomationStatus::PausedUser,
                pausedReason: null,
                pausedAt: $now,
                consecutiveFailures: $existing->consecutiveFailures,
                lastRunAt: $existing->lastRunAt,
                lastStatus: $existing->lastStatus,
                lastError: $existing->lastError,
                nextRunAt: $existing->nextRunAt,
                createdAt: $existing->createdAt,
                updatedAt: $existing->updatedAt,
                savedViewName: $viewName,
            );
        }

        $saved = $store->update($request, $table->name(), $existing->id, $updatedRecord);

        $this->dispatchEvent(new ScheduledExportUpdated(
            tableClass: $table::class,
            tableName: $table->name(),
            scheduleId: $saved->id,
            ownerId: $saved->ownerId,
            tenantScope: $saved->tenantScope,
        ));

        return response()->json([
            'ok' => true,
            'schedule' => $saved->toWireArray($viewName),
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleRunScheduleNow(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        $ctx = $this->requireScheduleContext($table, $config, $request);

        if ($ctx === null) {
            return $this->unauthorizedResponse();
        }

        $scheduleConfig = $ctx['schedule_config'];
        $exportConfig = $ctx['export_config'];

        if (! $scheduleConfig->allowsRunNow() || ! ContainerConfig::bool('tabula.scheduled_reports.allow_run_now', true)) {
            return $this->unauthorizedResponse();
        }

        $validated = $this->validateRequestData($request->all(), [
            'schedule_id' => ['required', 'string', 'max:64'],
        ], attributes: [
            'schedule_id' => 'schedule',
        ]);

        $record = $ctx['store']->findForUser($request, $table->name(), (string) $validated['schedule_id']);

        if ($record === null) {
            return $this->notFoundResponse();
        }

        $rateLimitResponse = $this->enforceAutomationRateLimit('run_schedule_now', $table, $request);

        if ($rateLimitResponse !== null) {
            return $rateLimitResponse;
        }

        if ($record->status === AutomationStatus::PausedUnauthorized) {
            throw ValidationException::withMessages([
                'schedule_id' => ['This schedule is paused due to changed permissions. Re-verify and enable it first.'],
            ]);
        }

        $sanitizedState = $this->sanitizeAutomationState($record->state, $table, $config, $builder, $request);
        $state = $this->buildQueryStateForMeta($table, $config, $sanitizedState, $record->timezone, $request);
        $resolvedColumns = ExportRunner::resolveColumns(
            $builder,
            $config,
            $request,
            $record->columns !== [] ? $record->columns : null,
            $exportConfig,
            strict: false,
        );
        $columnKeys = array_map(static fn (Column $c): string => $c->getKey(), $resolvedColumns);

        $executionContext = TableExecutionContext::capture(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            actorId: $this->actorResolver->resolve($request),
        );

        if ($executionContext->tenantScope === null && $record->tenantScope !== null) {
            $executionContext = new TableExecutionContext(
                tableClass: $executionContext->tableClass,
                userId: $executionContext->userId,
                userClass: $executionContext->userClass,
                guard: $executionContext->guard,
                routeParams: $executionContext->routeParams,
                parents: $executionContext->parents,
                locale: $executionContext->locale,
                timezone: $executionContext->timezone,
                queryState: $executionContext->queryState,
                urlParamPrefix: $executionContext->urlParamPrefix,
                routeNamePrefix: $executionContext->routeNamePrefix,
                scopeChain: $executionContext->scopeChain,
                actorId: $executionContext->actorId,
                ip: $executionContext->ip,
                scopeToken: $executionContext->scopeToken,
                rootTableClass: $executionContext->rootTableClass,
                rootRoutePrefix: $executionContext->rootRoutePrefix,
                tenantScope: $record->tenantScope,
            );
        }

        $exportId = (string) Str::ulid();
        $statusManager = Container::getInstance()->make(ExportStatusManager::class);
        $ttlMinutes = $statusManager->ttlMinutes();

        $statusManager->put($exportId, [
            'export_id' => $exportId,
            'table_name' => $table->name(),
            'owner_id' => $record->ownerId,
            'status' => 'pending',
            'format' => $record->format,
            'processed_rows' => 0,
            'total_rows' => null,
            'download_url' => null,
            'error' => null,
            'expires_at' => CarbonImmutable::now()->addMinutes($ttlMinutes)->toIso8601String(),
        ], $ttlMinutes);

        $filename = $exportConfig->resolveFilename($request, $table->name().'-'.Str::slug($record->name));

        $job = new GenerateTableExportJob(
            exportId: $exportId,
            executionContext: $executionContext,
            format: $record->format,
            scope: 'filtered',
            columnKeys: $columnKeys,
            rawIds: [],
            excludedIds: [],
            filename: $filename,
            metadataHeader: [],
            watermark: $exportConfig->resolveWatermark($request),
            password: $exportConfig->resolvePassword($request),
            sanitizeFormulas: $exportConfig->shouldSanitizeFormulas(),
            chunkSize: $exportConfig->getChunkSize(),
            disk: $scheduleConfig->getDisk(),
            path: $scheduleConfig->getPath(),
            isScheduled: true,
            enforceScheduleAuthorization: true,
            scheduleKey: $record->id,
            deliveryTarget: $record->channel,
            deliveryRecipients: $record->recipients,
            mailableClass: null,
            notificationClass: null,
            fallbackExportConfig: null,
            scheduleRecordId: $record->id,
            deliveryChannel: $record->channel,
        );

        if ($exportConfig->getQueueConnection() !== null) {
            $job->onConnection($exportConfig->getQueueConnection());
        }

        if ($exportConfig->getQueue() !== null) {
            $job->onQueue($exportConfig->getQueue());
        }

        dispatch($job);

        return response()->json([
            'ok' => true,
            'export_id' => $exportId,
            'queued' => true,
        ], 202);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleListAlerts(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        $ctx = $this->requireAlertContext($table, $config, $request);

        if ($ctx === null) {
            return $this->unauthorizedResponse();
        }

        $store = $ctx['store'];
        $alertConfig = $ctx['alert_config'];
        $records = $store->listForUser($request, $table->name());
        $viewNames = OwnerAuthorizationGuard::visibleSavedViewNames($table, $config, $request, $builder);

        return response()->json([
            'ok' => true,
            'alerts' => array_map(
                static fn (TableAlertRecord $record): array => $record->toWireArray(
                    savedViewName: $record->savedViewId !== null ? ($viewNames[$record->savedViewId] ?? null) : null,
                    recentRuns: $store->recentRuns($record->id, 5),
                ),
                $records,
            ),
            'quota' => [
                'used' => count($records),
                'max' => $alertConfig->getMaxPerUser(),
            ],
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleCreateAlert(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        $ctx = $this->requireAlertContext($table, $config, $request);

        if ($ctx === null) {
            return $this->unauthorizedResponse();
        }

        $this->assertSafeAutomationPayload($request);

        $alertConfig = $ctx['alert_config'];
        $manager = $ctx['manager'];
        $store = $ctx['store'];

        $validated = $this->validateRequestData($request->all(), [
            'name' => ['required', 'string', 'max:120'],
            'saved_view_id' => ['nullable', 'string', 'max:64'],
            'state' => ['present', 'array'],
            'condition' => ['required', 'array'],
            'cadence' => ['required', 'array'],
            'timezone' => ['required', 'string', 'max:64'],
            'channel' => ['required', 'string', Rule::in($alertConfig->getChannels())],
            'recipients' => ['nullable', 'array'],
            'recipients.*' => ['string', 'max:255'],
        ], attributes: [
            'name' => 'alert name',
            'saved_view_id' => 'saved view',
            'state' => 'table state',
        ]);

        $this->validateViewStateNestedFields($request->all());

        $viewMeta = $this->resolveValidatedSavedView($validated['saved_view_id'] ?? null, $table, $config, $builder, $request);
        $sanitizedState = $this->sanitizeAutomationState($validated['state'], $table, $config, $builder, $request);

        $metrics = $alertConfig->resolveMetrics($table, $config, $request);
        $metricKeys = array_map(static fn ($m): string => $m->key, $metrics);

        $condition = AlertCondition::validateInput(
            input: $validated['condition'],
            allowedMetrics: $metricKeys,
            allowedOperators: $alertConfig->allowedOperators(),
            allowRecoveryNotification: $alertConfig->allowsRecoveryNotification(),
            minCooldownMinutes: $alertConfig->getEffectiveMinCooldownMinutes(),
            defaultCooldownMinutes: $alertConfig->getEffectiveDefaultCooldownMinutes(),
        );

        ['cadence' => $cadence, 'timezone' => $timezone] = ScheduleCadence::validateInput(
            cadenceInput: $validated['cadence'],
            timezoneInput: $validated['timezone'],
            allowedPresets: $alertConfig->getPresets(),
            minIntervalMinutes: $alertConfig->getEffectiveMinIntervalMinutes(),
            allowCustomTime: $alertConfig->allowsCustomTime(),
        );

        $tenantScope = $manager->resolveTenantScope($request);
        $policy = $alertConfig->toRecipientPolicy($tenantScope);
        ['channel' => $channel, 'recipients' => $recipients] = $this->validateChannelAndRecipients(
            channel: (string) $validated['channel'],
            allowedChannels: $alertConfig->getChannels(),
            capabilityMethod: 'supportsAlerts',
            rawRecipients: $validated['recipients'] ?? [],
            request: $request,
            policy: $policy,
        );

        $now = CarbonImmutable::now('UTC');
        $nextRunAt = $cadence->computeNextRunAt($now, $timezone);
        $queryState = $this->buildQueryStateForMeta($table, $config, $sanitizedState, $timezone, $request);
        $executionMeta = $this->buildExecutionMeta($table, $config, $queryState, $request, $this->actorResolver->resolve($request));
        [$ownerType, $ownerId] = $this->resolveAuthenticatedOwner($request);

        $record = new TableAlertRecord(
            id: '',
            tableName: $table->name(),
            tableClass: $table::class,
            ownerType: $ownerType,
            ownerId: $ownerId,
            tenantScope: $tenantScope,
            savedViewId: $viewMeta['id'],
            schemaVersion: $table->schemaVersion(),
            name: trim((string) $validated['name']),
            state: $sanitizedState,
            executionMeta: $executionMeta,
            condition: $condition,
            cadence: $cadence,
            cronExpression: $cadence->toCronExpression(),
            timezone: $timezone,
            channel: $channel,
            recipients: $recipients,
            isEnabled: true,
            status: AutomationStatus::Active,
            nextRunAt: $nextRunAt,
            savedViewName: $viewMeta['name'],
        );

        $maxPerUser = $alertConfig->getMaxPerUser();
        $rawTenantCap = ContainerConfig::get('tabula.alerts.max_per_tenant');
        $maxPerTenant = is_numeric($rawTenantCap) ? max(1, (int) $rawTenantCap) : null;

        if ($store instanceof DatabaseAlertStore) {
            $created = $store->createWithQuotas($request, $record, $maxPerUser, $maxPerTenant);
        } else {
            if ($store->countOwned($request, $table->name()) >= $maxPerUser) {
                throw ValidationException::withMessages([
                    'name' => ["Maximum alerts limit ({$maxPerUser}) reached for this table."],
                ]);
            }

            if ($maxPerTenant !== null && $store->countForTenant($tenantScope) >= $maxPerTenant) {
                throw ValidationException::withMessages([
                    'name' => ["Tenant alerts quota ({$maxPerTenant}) reached."],
                ]);
            }

            $created = $store->create($request, $record);
        }

        $this->dispatchEvent(new TableAlertCreated(
            tableClass: $table::class,
            tableName: $table->name(),
            alertId: $created->id,
            ownerId: $created->ownerId,
            tenantScope: $created->tenantScope,
        ));

        return response()->json([
            'ok' => true,
            'alert' => $created->toWireArray($viewMeta['name'], []),
        ], 201);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleUpdateAlert(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        $ctx = $this->requireAlertContext($table, $config, $request);

        if ($ctx === null) {
            return $this->unauthorizedResponse();
        }

        $this->assertSafeAutomationPayload($request);

        $alertConfig = $ctx['alert_config'];
        $manager = $ctx['manager'];
        $store = $ctx['store'];

        $validated = $this->validateRequestData($request->all(), [
            'alert_id' => ['required', 'string', 'max:64'],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'saved_view_id' => ['nullable', 'string', 'max:64'],
            'detached_from_view' => ['sometimes', 'boolean'],
            'state' => ['sometimes', 'array'],
            'condition' => ['sometimes', 'required', 'array'],
            'cadence' => ['sometimes', 'required', 'array'],
            'timezone' => ['sometimes', 'required', 'string', 'max:64'],
            'channel' => ['sometimes', 'required', 'string', Rule::in($alertConfig->getChannels())],
            'recipients' => ['nullable', 'array'],
            'recipients.*' => ['string', 'max:255'],
        ], attributes: [
            'alert_id' => 'alert',
            'name' => 'alert name',
            'saved_view_id' => 'saved view',
            'state' => 'table state',
        ]);

        $this->validateViewStateNestedFields($request->all());

        $existing = $store->findForUser($request, $table->name(), (string) $validated['alert_id']);

        if ($existing === null) {
            return $this->notFoundResponse();
        }

        if ((bool) ($validated['detached_from_view'] ?? false)) {
            $viewMeta = ['id' => null, 'name' => null];
        } elseif (array_key_exists('saved_view_id', $validated)) {
            $viewMeta = $this->resolveValidatedSavedView($validated['saved_view_id'], $table, $config, $builder, $request);
        } else {
            $viewMeta = $this->resolveValidatedSavedView($existing->savedViewId, $table, $config, $builder, $request);
        }

        $state = array_key_exists('state', $validated)
            ? $this->sanitizeAutomationState($validated['state'], $table, $config, $builder, $request)
            : $existing->state;

        $metrics = $alertConfig->resolveMetrics($table, $config, $request);
        $metricKeys = array_map(static fn ($m): string => $m->key, $metrics);

        $conditionInput = array_key_exists('condition', $validated)
            ? array_merge($existing->condition->toArray(), $validated['condition'])
            : $existing->condition->toArray();

        $condition = AlertCondition::validateInput(
            input: $conditionInput,
            allowedMetrics: $metricKeys,
            allowedOperators: $alertConfig->allowedOperators(),
            allowRecoveryNotification: $alertConfig->allowsRecoveryNotification(),
            minCooldownMinutes: $alertConfig->getEffectiveMinCooldownMinutes(),
            defaultCooldownMinutes: $alertConfig->getEffectiveDefaultCooldownMinutes(),
        );

        ['cadence' => $cadence, 'timezone' => $timezone] = ScheduleCadence::validateInput(
            cadenceInput: array_key_exists('cadence', $validated) ? $validated['cadence'] : $existing->cadence->toArray(),
            timezoneInput: array_key_exists('timezone', $validated) ? $validated['timezone'] : $existing->timezone,
            allowedPresets: $alertConfig->getPresets(),
            minIntervalMinutes: $alertConfig->getEffectiveMinIntervalMinutes(),
            allowCustomTime: $alertConfig->allowsCustomTime(),
        );

        $tenantScope = $manager->resolveTenantScope($request);
        $policy = $alertConfig->toRecipientPolicy($tenantScope);
        ['channel' => $channel, 'recipients' => $recipients] = $this->validateChannelAndRecipients(
            channel: array_key_exists('channel', $validated) ? (string) $validated['channel'] : $existing->channel,
            allowedChannels: $alertConfig->getChannels(),
            capabilityMethod: 'supportsAlerts',
            rawRecipients: array_key_exists('recipients', $validated) ? ($validated['recipients'] ?? []) : $existing->recipients,
            request: $request,
            policy: $policy,
        );

        $nextRunAt = $cadence->computeNextRunAt(CarbonImmutable::now('UTC'), $timezone);
        $queryState = $this->buildQueryStateForMeta($table, $config, $state, $timezone, $request);
        $executionMeta = $this->buildExecutionMeta($table, $config, $queryState, $request, $this->actorResolver->resolve($request));

        $updatedRecord = new TableAlertRecord(
            id: $existing->id,
            tableName: $existing->tableName,
            tableClass: $table::class,
            ownerType: $existing->ownerType,
            ownerId: $existing->ownerId,
            tenantScope: $existing->tenantScope,
            savedViewId: $viewMeta['id'],
            schemaVersion: $table->schemaVersion(),
            name: array_key_exists('name', $validated) ? trim((string) $validated['name']) : $existing->name,
            state: $state,
            executionMeta: $executionMeta,
            condition: $condition,
            cadence: $cadence,
            cronExpression: $cadence->toCronExpression(),
            timezone: $timezone,
            channel: $channel,
            recipients: $recipients,
            isEnabled: $existing->isEnabled,
            status: $existing->status,
            pausedReason: $existing->pausedReason,
            pausedAt: $existing->pausedAt,
            isInAlertState: $existing->isInAlertState,
            lastValue: $existing->lastValue,
            consecutiveFailures: $existing->consecutiveFailures,
            lastEvaluatedAt: $existing->lastEvaluatedAt,
            lastTriggeredAt: $existing->lastTriggeredAt,
            nextRunAt: $nextRunAt,
            createdAt: $existing->createdAt,
            updatedAt: $existing->updatedAt,
            savedViewName: $viewMeta['name'],
        );

        $saved = $store->update($request, $table->name(), $existing->id, $updatedRecord);

        $this->dispatchEvent(new TableAlertUpdated(
            tableClass: $table::class,
            tableName: $table->name(),
            alertId: $saved->id,
            ownerId: $saved->ownerId,
            tenantScope: $saved->tenantScope,
        ));

        return response()->json([
            'ok' => true,
            'alert' => $saved->toWireArray($viewMeta['name'], $store->recentRuns($saved->id, 5)),
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleDeleteAlert(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $ctx = $this->requireAlertContext($table, $config, $request);

        if ($ctx === null) {
            return $this->unauthorizedResponse();
        }

        $validated = $this->validateRequestData($request->all(), [
            'alert_id' => ['required', 'string', 'max:64'],
        ], attributes: [
            'alert_id' => 'alert',
        ]);

        $alertId = (string) $validated['alert_id'];
        $existing = $ctx['store']->findForUser($request, $table->name(), $alertId);

        if ($existing === null) {
            return $this->notFoundResponse();
        }

        $ctx['store']->delete($request, $table->name(), $alertId);

        $this->dispatchEvent(new TableAlertDeleted(
            tableClass: $table::class,
            tableName: $table->name(),
            alertId: $alertId,
            ownerId: $existing->ownerId,
            tenantScope: $existing->tenantScope,
        ));

        return response()->json([
            'ok' => true,
            'deleted_id' => $alertId,
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleToggleAlert(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        $ctx = $this->requireAlertContext($table, $config, $request);

        if ($ctx === null) {
            return $this->unauthorizedResponse();
        }

        $validated = $this->validateRequestData($request->all(), [
            'alert_id' => ['required', 'string', 'max:64'],
            'is_enabled' => ['required', 'boolean'],
        ], attributes: [
            'alert_id' => 'alert',
        ]);

        $store = $ctx['store'];
        $existing = $store->findForUser($request, $table->name(), (string) $validated['alert_id']);

        if ($existing === null) {
            return $this->notFoundResponse();
        }

        $enable = (bool) $validated['is_enabled'];
        $alertConfig = $ctx['alert_config'];
        $now = CarbonImmutable::now('UTC');
        $viewNames = OwnerAuthorizationGuard::visibleSavedViewNames($table, $config, $request, $builder);
        $viewName = $existing->savedViewId !== null ? ($viewNames[$existing->savedViewId] ?? null) : null;

        if ($enable) {
            $viewMeta = $this->resolveValidatedSavedView($existing->savedViewId, $table, $config, $builder, $request);
            $viewName = $viewMeta['name'];

            $metrics = $alertConfig->resolveMetrics($table, $config, $request);
            $metricKeys = array_map(static fn ($m): string => $m->key, $metrics);

            $condition = AlertCondition::validateInput(
                input: $existing->condition->toArray(),
                allowedMetrics: $metricKeys,
                allowedOperators: $alertConfig->allowedOperators(),
                allowRecoveryNotification: $alertConfig->allowsRecoveryNotification(),
                minCooldownMinutes: $alertConfig->getEffectiveMinCooldownMinutes(),
                defaultCooldownMinutes: $alertConfig->getEffectiveDefaultCooldownMinutes(),
            );

            ['cadence' => $cadence, 'timezone' => $timezone] = ScheduleCadence::validateInput(
                cadenceInput: $existing->cadence->toArray(),
                timezoneInput: $existing->timezone,
                allowedPresets: $alertConfig->getPresets(),
                minIntervalMinutes: $alertConfig->getEffectiveMinIntervalMinutes(),
                allowCustomTime: $alertConfig->allowsCustomTime(),
            );

            $tenantScope = $ctx['manager']->resolveTenantScope($request);
            $policy = $alertConfig->toRecipientPolicy($tenantScope);
            ['channel' => $channel, 'recipients' => $recipients] = $this->validateChannelAndRecipients(
                channel: $existing->channel,
                allowedChannels: $alertConfig->getChannels(),
                capabilityMethod: 'supportsAlerts',
                rawRecipients: $existing->recipients,
                request: $request,
                policy: $policy,
            );

            $state = $this->sanitizeAutomationState($existing->state, $table, $config, $builder, $request);
            $nextRunAt = $cadence->computeNextRunAt($now, $timezone);

            $updatedRecord = new TableAlertRecord(
                id: $existing->id,
                tableName: $existing->tableName,
                tableClass: $table::class,
                ownerType: $existing->ownerType,
                ownerId: $existing->ownerId,
                tenantScope: $existing->tenantScope,
                savedViewId: $existing->savedViewId,
                schemaVersion: $table->schemaVersion(),
                name: $existing->name,
                state: $state,
                executionMeta: $existing->executionMeta,
                condition: $condition,
                cadence: $cadence,
                cronExpression: $cadence->toCronExpression(),
                timezone: $timezone,
                channel: $channel,
                recipients: $recipients,
                isEnabled: true,
                status: AutomationStatus::Active,
                pausedReason: null,
                pausedAt: null,
                isInAlertState: $existing->isInAlertState,
                lastValue: $existing->lastValue,
                consecutiveFailures: 0,
                lastEvaluatedAt: $existing->lastEvaluatedAt,
                lastTriggeredAt: $existing->lastTriggeredAt,
                nextRunAt: $nextRunAt,
                createdAt: $existing->createdAt,
                updatedAt: $existing->updatedAt,
                savedViewName: $viewName,
            );
        } else {
            $updatedRecord = new TableAlertRecord(
                id: $existing->id,
                tableName: $existing->tableName,
                tableClass: $existing->tableClass,
                ownerType: $existing->ownerType,
                ownerId: $existing->ownerId,
                tenantScope: $existing->tenantScope,
                savedViewId: $existing->savedViewId,
                schemaVersion: $existing->schemaVersion,
                name: $existing->name,
                state: $existing->state,
                executionMeta: $existing->executionMeta,
                condition: $existing->condition,
                cadence: $existing->cadence,
                cronExpression: $existing->cronExpression,
                timezone: $existing->timezone,
                channel: $existing->channel,
                recipients: $existing->recipients,
                isEnabled: false,
                status: AutomationStatus::PausedUser,
                pausedReason: null,
                pausedAt: $now,
                isInAlertState: $existing->isInAlertState,
                lastValue: $existing->lastValue,
                consecutiveFailures: $existing->consecutiveFailures,
                lastEvaluatedAt: $existing->lastEvaluatedAt,
                lastTriggeredAt: $existing->lastTriggeredAt,
                nextRunAt: $existing->nextRunAt,
                createdAt: $existing->createdAt,
                updatedAt: $existing->updatedAt,
                savedViewName: $viewName,
            );
        }

        $saved = $store->update($request, $table->name(), $existing->id, $updatedRecord);

        $this->dispatchEvent(new TableAlertUpdated(
            tableClass: $table::class,
            tableName: $table->name(),
            alertId: $saved->id,
            ownerId: $saved->ownerId,
            tenantScope: $saved->tenantScope,
        ));

        return response()->json([
            'ok' => true,
            'alert' => $saved->toWireArray($viewName, $store->recentRuns($saved->id, 5)),
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function handleTestAlert(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        $ctx = $this->requireAlertContext($table, $config, $request);

        if ($ctx === null) {
            return $this->unauthorizedResponse();
        }

        $rateLimitResponse = $this->enforceAutomationRateLimit('test_alert', $table, $request);

        if ($rateLimitResponse !== null) {
            return $rateLimitResponse;
        }

        $this->assertSafeAutomationPayload($request);

        $alertConfig = $ctx['alert_config'];

        $validated = $this->validateRequestData($request->all(), [
            'saved_view_id' => ['nullable', 'string', 'max:64'],
            'state' => ['present', 'array'],
            'condition' => ['required', 'array'],
        ], attributes: [
            'saved_view_id' => 'saved view',
            'state' => 'table state',
        ]);

        $this->validateViewStateNestedFields($request->all());

        $this->resolveValidatedSavedView($validated['saved_view_id'] ?? null, $table, $config, $builder, $request);
        $sanitizedState = $this->sanitizeAutomationState($validated['state'], $table, $config, $builder, $request);

        $metrics = $alertConfig->resolveMetrics($table, $config, $request);
        $metricKeys = array_map(static fn ($m): string => $m->key, $metrics);

        $condition = AlertCondition::validateInput(
            input: $validated['condition'],
            allowedMetrics: $metricKeys,
            allowedOperators: $alertConfig->allowedOperators(),
            allowRecoveryNotification: $alertConfig->allowsRecoveryNotification(),
            minCooldownMinutes: $alertConfig->getEffectiveMinCooldownMinutes(),
            defaultCooldownMinutes: $alertConfig->getEffectiveDefaultCooldownMinutes(),
        );

        $metric = $alertConfig->findMetric($condition->metric, $table, $config, $request);

        if ($metric === null) {
            throw ValidationException::withMessages([
                'condition.metric' => ['Please select a valid alert metric.'],
            ]);
        }

        $queryState = $this->buildQueryStateForMeta($table, $config, $sanitizedState, $config->resolveTimezone($request), $request);

        $result = $this->resolveAlertEvaluator()->testCondition(
            table: $table,
            config: $config,
            state: $queryState,
            request: $request,
            alertConfig: $alertConfig,
            metric: $metric,
            condition: $condition,
        );

        return response()->json($result);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     export_config: ExportConfig,
     *     schedule_config: ScheduledReportConfig,
     *     manager: ScheduledExportManager,
     *     store: ScheduledExportStore,
     * }|null
     */
    private function requireScheduleContext(AbstractTable $table, TableConfig $config, Request $request): ?array
    {
        if ($request->user() === null || $this->isScopedSubTable($table)) {
            return null;
        }

        $exportConfig = $table->export();
        $scheduleConfig = $exportConfig?->getScheduledReportConfig();

        if ($exportConfig === null || $scheduleConfig === null) {
            return null;
        }

        $manager = $this->resolveScheduledExportManager();
        $store = $manager->driver();

        if (! $store->isServerBacked()) {
            return null;
        }

        if (! PolicyResolver::authorizeExport($exportConfig, $table, $config, $request)
            || ! PolicyResolver::authorizeScheduledReports($scheduleConfig, $table, $config, $request)) {
            return null;
        }

        return [
            'export_config' => $exportConfig,
            'schedule_config' => $scheduleConfig,
            'manager' => $manager,
            'store' => $store,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     alert_config: AlertConfig,
     *     manager: AlertManager,
     *     store: AlertStore,
     * }|null
     */
    private function requireAlertContext(AbstractTable $table, TableConfig $config, Request $request): ?array
    {
        if ($request->user() === null || $this->isScopedSubTable($table)) {
            return null;
        }

        $alertConfig = $table->alerts();

        if ($alertConfig === null) {
            return null;
        }

        $manager = $this->resolveAlertManager();
        $store = $manager->driver();

        if (! $store->isServerBacked()) {
            return null;
        }

        if (! PolicyResolver::authorizeAlerts($alertConfig, $table, $config, $request)) {
            return null;
        }

        return [
            'alert_config' => $alertConfig,
            'manager' => $manager,
            'store' => $store,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function isScopedSubTable(AbstractTable $table): bool
    {
        $context = $table->context();

        return ($context->scopeToken() !== null && $context->scopeToken() !== '')
            || $context->scopeChain() !== [];
    }

    private function assertSafeAutomationPayload(Request $request): void
    {
        $all = $request->all();

        if (self::hasPrototypePollutionKeys($all)) {
            throw ValidationException::withMessages([
                'state' => ['Invalid prototype key in payload.'],
            ]);
        }

        if (array_key_exists('cron', $all)
            || array_key_exists('cron_expression', $all)
            || (is_array($all['cadence'] ?? null) && (array_key_exists('cron', $all['cadence']) || array_key_exists('cron_expression', $all['cadence'])))) {
            throw ValidationException::withMessages([
                'cadence' => ['Raw cron expressions are not permitted.'],
            ]);
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function enforceAutomationRateLimit(string $operation, AbstractTable $table, Request $request): ?Response
    {
        $limit = ContainerConfig::int('tabula.automations.test_throttle_per_minute', 5, 0);

        if ($limit <= 0) {
            return null;
        }

        $actorId = $this->actorResolver->resolve($request);
        $key = "tabula:automations:throttle:{$operation}:{$table->name()}:{$actorId}";

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return response()->json([
                'message' => 'Too many requests. Please wait before trying again.',
            ], 429);
        }

        RateLimiter::hit($key, 60);

        return null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{id: string|null, name: string|null}
     */
    private function resolveValidatedSavedView(
        mixed $savedViewId,
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): array {
        if ($savedViewId === null || ! is_string($savedViewId) || trim($savedViewId) === '') {
            return ['id' => null, 'name' => null];
        }

        $cleanId = trim($savedViewId);
        $view = OwnerAuthorizationGuard::resolveVisibleSavedView($cleanId, $table, $config, $request, $builder);

        if ($view === null) {
            throw ValidationException::withMessages([
                'saved_view_id' => ['Selected view was not found or is not accessible.'],
            ]);
        }

        return ['id' => $view->id, 'name' => $view->name];
    }

    /**
     * @param  array<string, mixed>  $rawState
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>
     */
    private function sanitizeAutomationState(
        array $rawState,
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): array {
        return SavedViewData::sanitizeState(
            $rawState,
            $config,
            $this->visibleColumns($builder, $request),
            $this->visibleFilters($builder, $request),
            $table,
            $request,
            $builder,
        );
    }

    /**
     * @param  list<string>|null  $rawColumns
     * @return list<string>
     */
    private function validateAutomationColumns(
        TableBuilder $builder,
        TableConfig $config,
        Request $request,
        ?array $rawColumns,
        ExportConfig $exportConfig,
        ScheduledReportConfig $scheduleConfig,
    ): array {
        $requested = $rawColumns ?? [];

        if ($requested !== [] && ! $scheduleConfig->allowsColumnSelection()) {
            $defaults = ExportRunner::resolveColumns($builder, $config, $request, null, $exportConfig, strict: false);
            $defaultKeys = array_map(static fn (Column $c): string => $c->getKey(), $defaults);

            if ($requested !== $defaultKeys) {
                throw ValidationException::withMessages([
                    'columns' => ['Column selection is disabled for scheduled exports.'],
                ]);
            }
        }

        $resolved = ExportRunner::resolveColumns(
            $builder,
            $config,
            $request,
            $rawColumns,
            $exportConfig,
            strict: true,
        );

        return array_map(static fn (Column $c): string => $c->getKey(), $resolved);
    }

    /**
     * @param  list<string>  $allowedChannels
     * @param  list<string>  $rawRecipients
     * @return array{channel: string, recipients: list<string>}
     */
    private function validateChannelAndRecipients(
        string $channel,
        array $allowedChannels,
        string $capabilityMethod,
        array $rawRecipients,
        Request $request,
        RecipientPolicy $policy,
    ): array {
        $channels = $this->resolveDeliveryChannelManager();

        if (! in_array($channel, $allowedChannels, true) || ! $channels->has($channel)) {
            throw ValidationException::withMessages([
                'channel' => ["Delivery channel [{$channel}] is not supported."],
            ]);
        }

        $driver = $channels->driver($channel);

        if (! $driver->{$capabilityMethod}()) {
            throw ValidationException::withMessages([
                'channel' => ["Delivery channel [{$channel}] is not enabled for this automation."],
            ]);
        }

        $validatedRecipients = $driver->validateRecipients(
            array_values(array_map('strval', $rawRecipients)),
            $request,
            $policy,
        );

        return [
            'channel' => $channel,
            'recipients' => $validatedRecipients,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $sanitizedState
     */
    private function buildQueryStateForMeta(
        AbstractTable $table,
        TableConfig $config,
        array $sanitizedState,
        string $timezone,
        Request $request,
    ): TableQueryState {
        $input = $sanitizedState;
        $input['timezone'] = $timezone;

        return $this->validator->validateQueryStateArray($table, $config, $input, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>
     */
    private function buildExecutionMeta(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        string $actorId,
    ): array {
        $context = TableExecutionContext::capture($table, $config, $state, $request, $actorId);

        return [
            'route_params' => $context->routeParams,
            'parents' => $context->parents,
            'scope_chain' => $context->scopeChain,
            'url_param_prefix' => $context->urlParamPrefix,
            'route_name_prefix' => $context->routeNamePrefix,
            'locale' => $context->locale,
            'scope_token' => $context->scopeToken,
            'root_table_class' => $context->rootTableClass,
            'root_route_prefix' => $context->rootRoutePrefix,
            'actor_id' => $context->actorId,
            'ip' => $context->ip,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveAuthenticatedOwner(Request $request): array
    {
        $user = $request->user();
        $ownerType = $user instanceof Model ? $user->getMorphClass() : $user::class;
        $ownerId = (string) $user->getAuthIdentifier();

        return [$ownerType, $ownerId];
    }

    private function resolveScheduledExportManager(): ScheduledExportManager
    {
        if ($this->scheduledExportManager !== null) {
            return $this->scheduledExportManager;
        }

        $container = Container::getInstance();

        return $container->bound(ScheduledExportManager::class)
            ? $container->make(ScheduledExportManager::class)
            : new ScheduledExportManager;
    }

    private function resolveAlertManager(): AlertManager
    {
        if ($this->alertManager !== null) {
            return $this->alertManager;
        }

        $container = Container::getInstance();

        return $container->bound(AlertManager::class)
            ? $container->make(AlertManager::class)
            : new AlertManager;
    }

    private function resolveDeliveryChannelManager(): DeliveryChannelManager
    {
        if ($this->deliveryChannelManager !== null) {
            return $this->deliveryChannelManager;
        }

        $container = Container::getInstance();

        return $container->bound(DeliveryChannelManager::class)
            ? $container->make(DeliveryChannelManager::class)
            : new DeliveryChannelManager;
    }

    private function resolveAlertEvaluator(): AlertEvaluator
    {
        if ($this->alertEvaluator !== null) {
            return $this->alertEvaluator;
        }

        $container = Container::getInstance();

        return $container->bound(AlertEvaluator::class)
            ? $container->make(AlertEvaluator::class)
            : new AlertEvaluator(
                $this->resolveAlertManager(),
                $this->resolveDeliveryChannelManager(),
                $this->engine,
                $this->validator,
            );
    }
}
