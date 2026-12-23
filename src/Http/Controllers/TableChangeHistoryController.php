<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\History\ChangeHistoryConfig;
use Tabula\History\ChangeHistoryManager;
use Tabula\History\ChangeHistoryRevertService;
use Tabula\History\ChangeHistorySerializer;
use Tabula\History\Drivers\ArrayChangeHistoryDriver;
use Tabula\History\Drivers\DatabaseChangeHistoryDriver;
use Tabula\History\Drivers\OwenItAuditingHistoryDriver;
use Tabula\History\Drivers\SpatieActivityLogHistoryDriver;
use Tabula\History\DTO\ChangeHistoryFilter;
use Tabula\History\PointInTimeSnapshotReconstructor;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Handles opt-in row change history timeline, point-in-time snapshot diff, and revert/restore endpoints.
 */
final class TableChangeHistoryController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly TablePayloadSerializer $tableSerializer,
        private readonly ChangeHistoryManager $manager,
        private readonly ChangeHistorySerializer $historySerializer,
        private readonly PointInTimeSnapshotReconstructor $reconstructor,
        private readonly ChangeHistoryRevertService $revertService,
        private readonly IdempotencyStore $idempotency,
    ) {}

    public function index(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleIndexForTable($table, $request),
        );
    }

    public function snapshot(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleSnapshotForTable($table, $request),
        );
    }

    public function revert(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handleRevertForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleIndexForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $history = $config->getChangeHistoryConfig();

        if (! $history instanceof ChangeHistoryConfig) {
            return $this->notFoundResponse();
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $encodedRowKey = (string) $request->route('rowKey', '');

        try {
            $decodedId = $this->decodeRowKey($table, $config, $request, $encodedRowKey);
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse($request, 'access this row');
        }

        $dataSource = $table->dataSource();

        if ($dataSource !== null && ! $dataSource instanceof EloquentDataSource) {
            $row = $this->findAuthorizedTableRow($table, $config, $request, $decodedId, 'row.history');

            if ($row === null) {
                return $this->notFoundResponse();
            }

            if (! $row instanceof Model) {
                return $this->unsupportedDataSourceResponse();
            }

            $model = $row;
        } else {
            $model = $this->loadScopedRowModel($table, $config, $builder, $decodedId, $request);

            if (! $model instanceof Model) {
                return $this->notFoundResponse();
            }
        }

        if (! PolicyResolver::authorizeChangeHistoryView($history, $table, $config, $request, $model)) {
            return $this->unauthorizedResponse($request, 'view change history');
        }

        $validated = Validator::make($request->query(), [
            'column' => ['nullable', 'string', 'max:120'],
            'actor' => ['nullable', 'string', 'max:64'],
            'actor_q' => ['nullable', 'string', 'max:120'],
            'event' => ['nullable', 'string', 'max:48'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'cursor' => ['nullable', 'string', 'max:512'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ])->validate();

        $visibleColumns = $this->historySerializer->resolveVisibleTrackedColumns($builder, $history, $request);
        $columnFilter = isset($validated['column']) && is_string($validated['column']) && trim($validated['column']) !== ''
            ? trim($validated['column'])
            : null;

        if ($columnFilter !== null && ! array_key_exists($columnFilter, $visibleColumns)) {
            throw ValidationException::withMessages([
                'column' => ['The selected history column filter is invalid or unavailable.'],
            ]);
        }

        $perPage = isset($validated['per_page'])
            ? max(1, min($history->getPerPage(), (int) $validated['per_page']))
            : $history->getPerPage();

        $fromDate = $this->parseDateFilter($validated['from'] ?? null, isEnd: false);
        $toDate = $this->parseDateFilter($validated['to'] ?? null, isEnd: true);

        $filter = new ChangeHistoryFilter(
            column: $columnFilter,
            actorId: isset($validated['actor']) && is_string($validated['actor']) && trim($validated['actor']) !== '' ? trim($validated['actor']) : null,
            actorQuery: isset($validated['actor_q']) && is_string($validated['actor_q']) && trim($validated['actor_q']) !== '' ? trim($validated['actor_q']) : null,
            event: isset($validated['event']) && is_string($validated['event']) && trim($validated['event']) !== '' ? trim($validated['event']) : null,
            from: $fromDate,
            to: $toDate,
            cursor: isset($validated['cursor']) && is_string($validated['cursor']) && trim($validated['cursor']) !== '' ? trim($validated['cursor']) : null,
            perPage: $perPage,
            allowedFields: $history->shouldHideEmptyEntriesAfterFiltering() ? array_keys($visibleColumns) : null,
        );

        $driver = $this->manager->driver($history->getDriver());
        $isBuiltInCursorDriver = $driver instanceof DatabaseChangeHistoryDriver
            || $driver instanceof ArrayChangeHistoryDriver
            || $driver instanceof SpatieActivityLogHistoryDriver
            || $driver instanceof OwenItAuditingHistoryDriver;

        if ($filter->cursor !== null && $isBuiltInCursorDriver && ArrayChangeHistoryDriver::decodeCursor($filter->cursor) === null) {
            throw ValidationException::withMessages([
                'cursor' => ['The pagination cursor is invalid.'],
            ]);
        }

        $tenantScope = $this->manager->resolveTenantScope($request, $history);
        $page = $driver->listForRow($model->getMorphClass(), (string) $model->getKey(), $tenantScope, $filter);

        $serializedEntries = [];

        foreach ($page->entries as $entry) {
            $serialized = $this->historySerializer->serializeEntry(
                entry: $entry,
                table: $table,
                config: $config,
                history: $history,
                builder: $builder,
                row: $model,
                encodedRowKey: $encodedRowKey,
                request: $request,
            );

            if ($serialized !== null) {
                $serializedEntries[] = $serialized;
            }
        }

        $canRevert = PolicyResolver::authorizeChangeHistoryRevert($history, $table, $config, $request, $model);

        return response()->json([
            'row_key' => $encodedRowKey,
            'version' => $this->tableSerializer->resolveRowVersion($config, $model),
            'heading' => $this->historySerializer->resolveHeading($history, $model, $request),
            'entries' => $serializedEntries,
            'next_cursor' => $page->nextCursor,
            'has_more' => $page->hasMore,
            'available_actors' => $page->availableActors,
            'available_events' => $page->availableEvents,
            'permissions' => [
                'can_revert_field' => $canRevert && $history->allowsFieldRevert(),
                'can_restore_version' => $canRevert && $history->allowsVersionRestore(),
            ],
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleSnapshotForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $history = $config->getChangeHistoryConfig();

        if (! $history instanceof ChangeHistoryConfig || ! $history->allowsPointInTimeDiff()) {
            return $this->notFoundResponse();
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $encodedRowKey = (string) $request->route('rowKey', '');

        try {
            $decodedId = $this->decodeRowKey($table, $config, $request, $encodedRowKey);
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse($request, 'access this row');
        }

        $dataSource = $table->dataSource();

        if ($dataSource !== null && ! $dataSource instanceof EloquentDataSource) {
            $row = $this->findAuthorizedTableRow($table, $config, $request, $decodedId, 'row.history');

            if ($row === null) {
                return $this->notFoundResponse();
            }

            if (! $row instanceof Model) {
                return $this->unsupportedDataSourceResponse();
            }

            $model = $row;
        } else {
            $model = $this->loadScopedRowModel($table, $config, $builder, $decodedId, $request);

            if (! $model instanceof Model) {
                return $this->notFoundResponse();
            }
        }

        if (! PolicyResolver::authorizeChangeHistoryView($history, $table, $config, $request, $model)) {
            return $this->unauthorizedResponse($request, 'view change history');
        }

        $validated = Validator::make($request->query(), [
            'entry_id' => ['required', 'string', 'max:64'],
            'compare_entry_id' => ['nullable', 'string', 'max:64'],
        ])->validate();

        $compareId = isset($validated['compare_entry_id']) && is_string($validated['compare_entry_id']) && trim($validated['compare_entry_id']) !== ''
            ? trim($validated['compare_entry_id'])
            : null;

        $diff = $this->reconstructor->reconstruct(
            table: $table,
            config: $config,
            builder: $builder,
            row: $model,
            targetEntryId: trim((string) $validated['entry_id']),
            compareEntryId: $compareId,
            request: $request,
        );

        if ($diff === null) {
            return $this->notFoundResponse();
        }

        $canRevert = PolicyResolver::authorizeChangeHistoryRevert($history, $table, $config, $request, $model);

        return response()->json([
            'row_key' => $encodedRowKey,
            'version' => $this->tableSerializer->resolveRowVersion($config, $model),
            'target_entry_id' => $diff->targetEntryId,
            'target_occurred_at' => $diff->targetOccurredAt->utc()->toIso8601ZuluString(),
            'compare_entry_id' => $diff->compareEntryId,
            'compare_occurred_at' => $diff->compareOccurredAt->utc()->toIso8601ZuluString(),
            'truncated' => $diff->truncated,
            'walked_entries' => $diff->walkedEntries,
            'can_restore_snapshot' => $canRevert && $history->allowsVersionRestore() && ! $diff->truncated,
            'fields' => $diff->fields,
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleRevertForTable(AbstractTable $table, Request $request): Response
    {
        $config = $table->resolveConfig();

        if ($config->getChangeHistoryConfig() === null) {
            return $this->notFoundResponse();
        }

        $dataSource = $table->dataSource();

        if ($dataSource !== null && ! $dataSource instanceof EloquentDataSource) {
            return $this->unsupportedDataSourceResponse();
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $encodedRowKey = (string) $request->route('rowKey', '');

        return $this->idempotency->execute(
            $request,
            $table->name(),
            'history.revert',
            fn (): Response => $this->revertService->handleRevert($table, $config, $builder, $request, $encodedRowKey),
        );
    }

    private function loadScopedRowModel(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        string|int $decodedId,
        Request $request,
    ): ?Model {
        $query = $table->query();
        TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);

        foreach ($builder->columns() as $column) {
            if ($column->isVisible($request) && $column->isRelationAggregate()) {
                $column->applyAggregate($query);
            }
        }

        $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());

        return $query->where($qualifiedKey, $decodedId)->first();
    }

    private function parseDateFilter(mixed $raw, bool $isEnd): ?CarbonImmutable
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $trimmed = trim($raw);
        $parsed = CarbonImmutable::parse($trimmed, 'UTC');

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
            return $isEnd ? $parsed->endOfDay()->utc() : $parsed->startOfDay()->utc();
        }

        return $parsed->utc();
    }

    private function unsupportedDataSourceResponse(): JsonResponse
    {
        return response()->json([
            'message' => trans('tabula::tabula.errors.unsupported_datasource_operation'),
            'code' => 'unsupported_datasource_operation',
        ], 422);
    }
}
