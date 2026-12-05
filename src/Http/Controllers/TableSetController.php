<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ActionField;
use Tabula\Actions\UndoTokenStore;
use Tabula\Columns\Column;
use Tabula\Columns\CountColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\SumColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Events\TableComponentInteracted;
use Tabula\Events\TableSensitiveValueRevealed;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\CustomSummary;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\Summaries\Summarizer;
use Tabula\TableConfig;

/**
 * Handles POST {uri}/set operations: component_interaction, batch_component_interaction, selection_summary, create_row.
 */
final class TableSetController
{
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
    ) {}

    public function __invoke(Request $request): Response
    {
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        // Step 1: Table authorization (403 on fail)
        [, $table] = $this->registry->resolveAuthorizedTable($request);
        $config = $table->resolveConfig();

        foreach ($table->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

        $operation = $request->input('operation');

        if (! is_string($operation) || $operation === '') {
            throw ValidationException::withMessages([
                'operation' => ['The operation field is required.'],
            ]);
        }

        if ($operation === 'selection_summary') {
            return $this->handleSelectionSummary($table, $config, $request);
        }

        if (! in_array($operation, ['component_interaction', 'batch_component_interaction', 'create_row'], true)) {
            throw ValidationException::withMessages([
                'operation' => ["Unsupported set operation [{$operation}]."],
            ]);
        }

        // Step 2: Idempotency check (atomic Cache::lock, skipped for Precognition)
        return $this->idempotency->execute($request, $table->name(), 'set', function () use ($operation, $table, $config, $request): Response {
            return match ($operation) {
                'component_interaction' => $this->handleComponentInteraction($table, $config, $request),
                'batch_component_interaction' => $this->handleBatchComponentInteraction($table, $config, $request),
                'create_row' => $this->handleCreateRow($table, $config, $request),
            };
        });
    }

    private function handleComponentInteraction(AbstractTable $table, TableConfig $config, Request $request): Response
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
                'column' => ['Column must be a string or null.'],
            ]);
        }

        // Step 3: Resolve visible column (or row component) & named ComponentInteraction -> 404
        $resolved = $this->resolveComponentInteraction($table, $columnKey, $interactionName, $request);

        if ($resolved === null) {
            return $this->notFoundResponse();
        }

        [$column, $interaction] = $resolved;

        // Step 4: Decode tb1_ key & load strictly via $table->query() -> 403/404
        try {
            $decodedId = $this->decodeRowKey($table, $config, $request, $rowKey);
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse();
        }

        $model = $this->loadScopedModel($table, $config, $decodedId, $request);

        if (! $model instanceof Model) {
            return $this->notFoundResponse();
        }

        // Step 5: Interaction authorization MUST precede _version check -> 403
        if (! $interaction->isAuthorized($request, $model)) {
            return $this->unauthorizedResponse();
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
            $this->precognitionValidateOnly($request),
        );

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        // Step 8: Execute handler inside DB::transaction() when transactional
        $execute = static fn (): ComponentInteractionResult => $interaction->execute($model, $validatedPayload, $request, $column);
        $result = $interaction->isTransactional() ? DB::transaction($execute) : $execute();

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
                $reloaded = $this->loadScopedModel($table, $config, $rowModel->getAttribute($config->getRowKey()), $request);
                $rowModel = $reloaded ?? $rowModel;
            }

            $serializedRow = $this->serializer->serializeRow($table, $config, $rowModel, $request);
        }

        return response()->json($result->toArray($serializedRow, $serializedUndo));
    }

    private function handleBatchComponentInteraction(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $changes = $request->input('changes');

        if (! is_array($changes) || $changes === []) {
            throw ValidationException::withMessages([
                'changes' => ['The changes list must not be empty.'],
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
                    "changes.{$index}.column" => ['Column must be a string or null.'],
                ]);
            }

            $resolved = $this->resolveComponentInteraction($table, $columnKey, $interactionName, $request);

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
        $modelsById = $this->loadScopedModelsById($table, $config, $uniqueIds, $request);

        foreach ($resolvedItems as $item) {
            $idKey = (string) $item['decoded_id'];

            if (! isset($modelsById[$idKey])) {
                return $this->notFoundResponse();
            }
        }

        // 3. Authorize ALL rows FIRST before checking ANY _version or validating ANY payload
        foreach ($resolvedItems as $item) {
            $model = $modelsById[(string) $item['decoded_id']];

            if (! $item['interaction']->isAuthorized($request, $model)) {
                return $this->unauthorizedResponse();
            }
        }

        // 4. Check ALL _version values -> 409
        $versionColumn = $config->getVersionColumn();

        if ($versionColumn !== null) {
            $conflicts = [];
            $firstConflictRow = null;

            foreach ($resolvedItems as $index => $item) {
                if (! $item['has_version']) {
                    continue;
                }

                $model = $modelsById[(string) $item['decoded_id']];
                $serverVersion = $this->serializer->resolveRowVersion($config, $model);

                if ($item['version'] !== $serverVersion) {
                    $freshRow = $this->serializer->serializeRow($table, $config, $model, $request);
                    $firstConflictRow ??= $freshRow;
                    $conflicts[] = [
                        'index' => $index,
                        'row_key' => $item['row_key'],
                        'column' => $item['column']?->getKey(),
                        'row' => $freshRow,
                    ];
                }
            }

            if ($conflicts !== []) {
                return response()->json([
                    'message' => trans('tabula::tabula.errors.version_conflict'),
                    'code' => 'version_conflict',
                    'row' => $firstConflictRow,
                    'conflicts' => $conflicts,
                ], 409);
            }
        }

        // 5. Validate ALL payloads -> 422 / Precognition 204
        $validationErrors = [];
        $validateOnly = $this->precognitionValidateOnly($request);

        foreach ($resolvedItems as $index => &$item) {
            $model = $modelsById[(string) $item['decoded_id']];

            try {
                $item['validated'] = $item['interaction']->validatePayload($item['payload'], $model, $request, $validateOnly);
            } catch (ValidationException $e) {
                foreach ($e->errors() as $field => $messages) {
                    $validationErrors["changes.{$index}.payload.{$field}"] = $messages;
                }
            }
        }
        unset($item);

        if ($validationErrors !== []) {
            throw ValidationException::withMessages($validationErrors);
        }

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        // 6. Execute atomically in a single DB transaction
        $touchedIds = [];

        DB::transaction(static function () use (&$resolvedItems, $modelsById, $request, &$touchedIds): void {
            foreach ($resolvedItems as $item) {
                $idKey = (string) $item['decoded_id'];
                $model = $modelsById[$idKey];
                $item['interaction']->execute($model, $item['validated'], $request, $item['column']);
                $touchedIds[$idKey] = $item['decoded_id'];
            }
        });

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

        $freshModels = $this->loadScopedModelsById($table, $config, array_values($touchedIds), $request);
        $updatedRows = [];

        foreach ($touchedIds as $idKey => $_) {
            if (isset($freshModels[$idKey])) {
                $updatedRows[] = $this->serializer->serializeRow($table, $config, $freshModels[$idKey], $request);
            }
        }

        return response()->json([
            'ok' => true,
            'updated_rows' => $updatedRows,
            'count' => count($updatedRows),
        ]);
    }

    private function handleSelectionSummary(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $selectAllMatching = $request->boolean('select_all_matching', false);
        $rawKeys = $request->input('keys', []);
        $excludedRaw = $request->input('excluded_keys', []);
        $cohort = $request->input('cohort');

        if ($cohort !== null && ! is_array($cohort)) {
            throw ValidationException::withMessages([
                'cohort' => ['The cohort must be an object.'],
            ]);
        }

        $selectionConfig = $config->getSelectionConfig();
        $this->actionExecutor->assertValidCohortKeys($selectionConfig, null, is_array($cohort) ? $cohort : null);

        $excludedIds = [];

        if (is_array($excludedRaw)) {
            foreach ($excludedRaw as $token) {
                try {
                    $excludedIds[] = $this->decodeRowKey($table, $config, $request, (string) $token);
                } catch (InvalidRowKeyException) {
                    return $this->unauthorizedResponse();
                }
            }
        }

        $rawIds = [];

        if (! $selectAllMatching && is_array($rawKeys)) {
            foreach ($rawKeys as $token) {
                try {
                    $rawIds[] = $this->decodeRowKey($table, $config, $request, (string) $token);
                } catch (InvalidRowKeyException) {
                    return $this->unauthorizedResponse();
                }
            }
        }

        $queryInput = $request->input('query', []);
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

        $needsRowFiltering = $selectionConfig !== null
            && ($selectionConfig->hasSelectablePredicate() || $selectionConfig->hasClosureCohort());

        $summaryDefinitions = $config->getSelectionSummaries();
        $rowKey = $config->getRowKey();
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);

        if ($needsRowFiltering) {
            /** @var EloquentCollection<int, Model> $matchedModels */
            $matchedModels = new EloquentCollection;

            (clone $query)->chunkById(200, function (EloquentCollection $chunk) use ($request, $selectionConfig, $cohort, &$matchedModels): void {
                $filtered = $this->actionExecutor->filterEligibleChunk($chunk, $request, $selectionConfig, null, is_array($cohort) ? $cohort : null);

                foreach ($filtered as $m) {
                    $matchedModels->push($m);
                }
            }, $qualifiedKey, $rowKey);

            $count = $matchedModels->count();
            $eligibleIds = $matchedModels->map(static fn (Model $m): mixed => $m->getAttribute($rowKey))->values()->all();
            $aggregateQuery = $eligibleIds === []
                ? (clone $query)->whereRaw('1 = 0')
                : $table->query()->whereIn($qualifiedKey, $eligibleIds);

            $summaries = $this->computeSummaries($aggregateQuery, $matchedModels, $summaryDefinitions);
        } else {
            $count = (! $selectAllMatching && $rawIds === [])
                ? 0
                : (int) (clone $query)->toBase()->getCountForPagination();

            $summaries = $this->computeSummaries($query, null, $summaryDefinitions, $count === 0);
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

        if (! $quickCreate->isAuthorized($request)) {
            return $this->unauthorizedResponse();
        }

        $values = $request->input('values', []);

        if (! is_array($values)) {
            throw ValidationException::withMessages([
                'values' => ['The values field must be an object.'],
            ]);
        }

        $validated = ActionField::validateFields(
            fields: $quickCreate->getFields(),
            rawInput: $values,
            request: $request,
            errorPrefix: '',
            validateOnly: $this->precognitionValidateOnly($request),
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
     * @param  Builder<Model>  $query
     * @param  EloquentCollection<int, Model>|null  $models
     * @param  array<string, list<Summarizer>>  $definitions
     * @return array<string, list<array{key: string, label: string, value: mixed, scope: string}>>
     */
    private function computeSummaries(
        Builder $query,
        ?EloquentCollection $models,
        array $definitions,
        bool $isEmpty = false,
    ): array {
        if ($definitions === []) {
            return [];
        }

        $output = [];

        if ($isEmpty) {
            foreach ($definitions as $columnKey => $summarizers) {
                $output[$columnKey] = [];

                foreach ($summarizers as $summarizer) {
                    $output[$columnKey][] = [
                        'key' => $summarizer->getKey(),
                        'label' => $summarizer->getLabel(),
                        'value' => $summarizer instanceof Count ? 0 : null,
                        'scope' => 'filtered',
                    ];
                }
            }

            return $output;
        }

        $base = (clone $query)
            ->toBase()
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order']);
        $grammar = $base->getGrammar();

        $sqlExpressions = [];
        $sqlMeta = [];
        $index = 0;

        foreach ($definitions as $columnKey => $summarizers) {
            $output[$columnKey] = [];

            foreach ($summarizers as $pos => $summarizer) {
                if ($summarizer instanceof CustomSummary) {
                    $val = ($summarizer->getResolver())(clone $query, $columnKey);
                    $output[$columnKey][$pos] = [
                        'key' => $summarizer->getKey(),
                        'label' => $summarizer->getLabel(),
                        'value' => $val,
                        'scope' => 'filtered',
                    ];

                    continue;
                }

                $sqlFn = match (true) {
                    $summarizer instanceof Sum => 'SUM',
                    $summarizer instanceof Average => 'AVG',
                    $summarizer instanceof Min => 'MIN',
                    $summarizer instanceof Max => 'MAX',
                    $summarizer instanceof Count => 'COUNT',
                    default => null,
                };

                if ($sqlFn === null) {
                    continue;
                }

                $alias = "tabula_sel_sum_{$index}";
                $targetCol = $summarizer instanceof Count ? '*' : $grammar->wrap($query->getModel()->qualifyColumn($columnKey));
                $sqlExpressions[] = "{$sqlFn}({$targetCol}) AS {$grammar->wrap($alias)}";
                $sqlMeta[$alias] = [$columnKey, $pos, $summarizer];
                $index++;
            }
        }

        if ($sqlExpressions !== []) {
            $row = $base->selectRaw(implode(', ', $sqlExpressions))->first();

            foreach ($sqlMeta as $alias => [$columnKey, $pos, $summarizer]) {
                $val = $row?->{$alias} ?? null;

                if (is_string($val) && is_numeric($val)) {
                    $val = str_contains($val, '.') ? (float) $val : (int) $val;
                }

                $output[$columnKey][$pos] = [
                    'key' => $summarizer->getKey(),
                    'label' => $summarizer->getLabel(),
                    'value' => $val,
                    'scope' => 'filtered',
                ];
            }
        }

        foreach ($output as $columnKey => $entries) {
            ksort($entries);
            $output[$columnKey] = array_values($entries);
        }

        return $output;
    }

    /**
     * @return array{0: Column<mixed>|null, 1: ComponentInteraction<mixed>}|null
     */
    private function resolveComponentInteraction(
        AbstractTable $table,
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

        foreach ($table->columns() as $column) {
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

    private function loadScopedModel(AbstractTable $table, TableConfig $config, mixed $decodedId, Request $request): ?Model
    {
        $query = $this->buildScopedLoadQuery($table, $request);
        $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());

        return $query->where($qualifiedKey, $decodedId)->first();
    }

    /**
     * @param  list<string|int>  $decodedIds
     * @return array<string, Model>
     */
    private function loadScopedModelsById(AbstractTable $table, TableConfig $config, array $decodedIds, Request $request): array
    {
        if ($decodedIds === []) {
            return [];
        }

        $query = $this->buildScopedLoadQuery($table, $request);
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
    private function buildScopedLoadQuery(AbstractTable $table, Request $request): Builder
    {
        $query = $table->query();
        $eagerLoads = [];

        foreach ($table->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            foreach ($column->getEagerLoads() as $rel) {
                $eagerLoads[] = $rel;
            }

            if ($column instanceof CountColumn || $column instanceof SumColumn || $column instanceof ExistsColumn) {
                $column->applyAggregate($query);
            }
        }

        if ($eagerLoads !== []) {
            $query->with(array_values(array_unique($eagerLoads)));
        }

        return $query;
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

    private function isPrecognition(Request $request): bool
    {
        return strtolower((string) $request->header('Precognition')) === 'true';
    }

    /**
     * @return list<string>|null
     */
    private function precognitionValidateOnly(Request $request): ?array
    {
        if (! $this->isPrecognition($request)) {
            return null;
        }

        $header = $request->header('Precognition-Validate-Only');

        if (! is_string($header) || trim($header) === '') {
            return null;
        }

        return array_values(array_filter(array_map(static function (string $item): string {
            $trimmed = trim($item);

            if (str_starts_with($trimmed, 'values.')) {
                return substr($trimmed, 7);
            }

            if (str_starts_with($trimmed, 'payload.')) {
                return substr($trimmed, 8);
            }

            return $trimmed;
        }, explode(',', $header))));
    }

    private function precognitionSuccessResponse(): Response
    {
        return response()->noContent(204, [
            'Precognition-Success' => 'true',
        ]);
    }

    private function dispatchEvent(object $event): void
    {
        $container = Container::getInstance();

        if ($container->bound('events')) {
            $container->make('events')->dispatch($event);
        }
    }

    private function notFoundResponse(): JsonResponse
    {
        return response()->json([
            'message' => trans('tabula::tabula.errors.not_found'),
        ], 404);
    }

    private function unauthorizedResponse(): JsonResponse
    {
        return response()->json([
            'message' => trans('tabula::tabula.errors.unauthorized'),
        ], 403);
    }
}
