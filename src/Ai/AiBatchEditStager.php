<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use NumberFormatter;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiBatchEditDriverResponse;
use Tabula\Ai\DTO\AiBatchEditStagingResult;
use Tabula\Ai\DTO\AiEditableColumnDescriptor;
use Tabula\Ai\DTO\AiStagedCellDraft;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Components\CellComponent;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\Iso4217;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Resolves candidate rows strictly through $table->query() / DataSource, enforces per-row authorization,
 * soft locks, Laravel validation rules, no-op filtering, and batch caps without writing to the database.
 */
final class AiBatchEditStager
{
    private const int MAX_VALIDATION_SKIPPED_ITEMS = 20;

    /** @var list<string> */
    private const array TARGET_STATE_KEYS = [
        'search',
        'filters',
        'sort',
        'tab',
        'filter_presets',
        'date_start',
        'date_end',
        'date_period',
    ];

    public function __construct(
        private readonly AiQueryProposalValidator $proposalValidator,
        private readonly TableRequestValidator $requestValidator,
        private readonly TableQueryEngine $engine,
        private readonly TablePayloadSerializer $serializer,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly RowLockManager $rowLocks,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<AiEditableColumnDescriptor>  $editableColumns
     * @param  array<string, mixed>  $rawCurrentState
     * @param  list<string>  $selectedRowKeys
     * @param  list<string|int>  $decodedSelectedIds
     */
    public function stage(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        array $editableColumns,
        AiBatchEditDriverResponse $driverResponse,
        array $rawCurrentState,
        array $selectedRowKeys,
        array $decodedSelectedIds,
        Request $request,
    ): AiBatchEditStagingResult {
        $ambiguities = $this->sanitizeAmbiguities($driverResponse->ambiguities);
        $explanation = $this->sanitizeText($driverResponse->explanation, 500);

        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn ($filter): bool => $filter->isVisible($request),
        ));

        $descriptorsByKey = [];
        foreach ($editableColumns as $descriptor) {
            $descriptorsByKey[$descriptor->key] = $descriptor;
        }

        $targetsByKey = [];
        foreach ($visibleColumns as $column) {
            $colKey = $column->getKey();

            if (! isset($descriptorsByKey[$colKey])) {
                continue;
            }

            $expectedInteraction = $descriptorsByKey[$colKey]->interaction;

            foreach ($column->getComponent()->interactions() as $interaction) {
                if ($interaction->getName() === $expectedInteraction) {
                    $targetsByKey[$colKey] = [
                        'column' => $column,
                        'interaction' => $interaction,
                    ];

                    break;
                }
            }
        }

        [$validEdits, $droppedEdits, $droppedFields] = $this->validateDriverEdits(
            rawEdits: $driverResponse->edits,
            descriptorsByKey: $descriptorsByKey,
            targetsByKey: $targetsByKey,
            ambiguities: $ambiguities,
        );

        $effectiveMaxChanges = max(
            1,
            min(
                $config->getMaxChangesPerBatch(),
                $aiConfig->getMaxBatchEditChanges() ?? $config->getMaxChangesPerBatch(),
            ),
        );
        $maxScanRows = min(max($effectiveMaxChanges * 3, 100), 1000);

        $rawScope = strtolower(trim($driverResponse->targetScope));
        $targetQueryPatch = null;
        $targetChips = [];

        if ($rawScope === 'selected' && $selectedRowKeys !== []) {
            $targetScope = 'selected';

            if ($decodedSelectedIds === []) {
                $decodedSelectedIds = $this->decodeSelectedRowKeys($table, $config, $selectedRowKeys, $request);
            }

            $modelsCollection = $this->loadSelectedRows(
                table: $table,
                config: $config,
                visibleColumns: $visibleColumns,
                decodedIds: $decodedSelectedIds,
                maxScanRows: $maxScanRows,
                request: $request,
            );
            $totalMatchingRows = $modelsCollection->count();
        } else {
            if ($rawScope === 'current_view' || ($rawScope === 'selected' && $driverResponse->targetQuery === [])) {
                $targetScope = 'current_view';
                $state = $this->validateCurrentViewState($table, $config, $rawCurrentState, $request);
            } else {
                $targetScope = 'query';
                $validatedTarget = $this->proposalValidator->validateTargetQuery(
                    table: $table,
                    config: $config,
                    schema: $schema,
                    targetQuery: $driverResponse->targetQuery,
                    request: $request,
                    mergeMode: 'replace',
                );
                $state = $validatedTarget['state'];
                $targetQueryPatch = $validatedTarget['patch'] !== [] ? $validatedTarget['patch'] : null;
                $targetChips = $validatedTarget['chips'];
                $droppedFields = array_values(array_unique(array_merge($droppedFields, $validatedTarget['dropped_fields'])));
            }

            if ($aiConfig->requiresBatchEditTarget() && ! $this->hasActiveTargetConstraint($state)) {
                throw AiProposalException::batchEditTargetRequired();
            }

            $context = new TableQueryContext(
                table: $table,
                config: $config,
                state: $state,
                request: $request,
                visibleColumns: $visibleColumns,
                visibleFilters: $visibleFilters,
                endpoint: 'ai_batch_edits',
            );

            [$modelsCollection, $totalMatchingRows] = $this->loadQueryRows($table, $context, $visibleColumns, $maxScanRows);
        }

        if ($modelsCollection->isNotEmpty()) {
            $table->authorizeMany($modelsCollection, $request);
        }

        $interactionAuthMaps = [];
        foreach ($validEdits as $colKey => $editSpec) {
            $interaction = $editSpec['interaction'];

            if ($modelsCollection->isNotEmpty() && $interaction->hasAuthorizeMany()) {
                $interactionAuthMaps[$colKey] = $interaction->evaluateAuthorizeMany($request, $modelsCollection);
            }
        }

        $rowKeyColumn = $config->getRowKey();
        $encoder = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder());
        $tableScope = $this->rowKeyEncoders->tableScope($table);
        $routeScope = $this->rowKeyEncoders->routeScope($table);
        $actorScope = $this->rowKeyEncoders->actorScope($request);

        $locks = [];
        if ($modelsCollection->isNotEmpty() && $config->usesLockOnEdit() && $config->shouldBlockOtherEditors() && $request->user() !== null) {
            $rowIds = [];

            foreach ($modelsCollection as $model) {
                $rawId = data_get($model, $rowKeyColumn);

                if (is_int($rawId) || (is_string($rawId) && $rawId !== '')) {
                    $rowIds[] = $rawId;
                }
            }

            if ($rowIds !== []) {
                $locks = $this->rowLocks->locksForRows($table->name(), $rowIds, $request);
            }
        }

        $sensitiveTargets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());
        $labelColumns = $this->resolveSafeLabelColumns($visibleColumns, $sensitiveTargets, $excludedColumns);
        $timezone = $config->resolveTimezone($request);

        $drafts = [];
        $affectedRowIds = [];
        $validationSkipped = [];
        $skippedSummary = [
            'unauthorized_count' => 0,
            'locked_count' => 0,
            'validation_failed_count' => 0,
            'unchanged_count' => 0,
        ];
        $truncated = false;

        foreach ($modelsCollection as $model) {
            $rawId = data_get($model, $rowKeyColumn);

            if ((! is_int($rawId) && ! is_string($rawId)) || $rawId === '') {
                continue;
            }

            if (($locks[(string) $rawId] ?? null) !== null) {
                $skippedSummary['locked_count'] += count($validEdits);

                continue;
            }

            $encodedKey = null;
            $rowLabel = null;
            $rowVersion = null;
            $versionResolved = false;

            foreach ($validEdits as $colKey => $editSpec) {
                if (count($drafts) >= $effectiveMaxChanges) {
                    $truncated = true;

                    break 2;
                }

                /** @var Column<mixed> $column */
                $column = $editSpec['column'];
                /** @var ComponentInteraction<mixed> $interaction */
                $interaction = $editSpec['interaction'];
                /** @var AiEditableColumnDescriptor $descriptor */
                $descriptor = $editSpec['descriptor'];
                $component = $column->getComponent();

                $encodedKey ??= $encoder->encode($rawId, $tableScope, $routeScope, $actorScope);

                if (! $this->isCellAuthorized(
                    interaction: $interaction,
                    batchMap: $interactionAuthMaps[$colKey] ?? null,
                    rawId: $rawId,
                    encodedKey: $encodedKey,
                    table: $table,
                    config: $config,
                    request: $request,
                    model: $model,
                    column: $column,
                )) {
                    $skippedSummary['unauthorized_count']++;

                    continue;
                }

                $candidateValue = $this->normalizeIncomingValue($editSpec['value'], $descriptor);

                try {
                    $validatedPayload = $interaction->validatePayload(
                        payload: ['value' => $candidateValue],
                        row: $model,
                        request: $request,
                        defaultAttributeLabel: $column->getLabel(),
                    );
                } catch (ValidationException $e) {
                    $skippedSummary['validation_failed_count']++;

                    if (count($validationSkipped) < self::MAX_VALIDATION_SKIPPED_ITEMS) {
                        $rowLabel ??= $this->resolveRowLabel($model, $labelColumns);
                        $validationSkipped[] = [
                            'row_key' => $encodedKey,
                            'row_label' => $rowLabel,
                            'column' => $colKey,
                            'column_label' => $column->getLabel(),
                            'messages' => $this->flattenValidationMessages($e),
                        ];
                    }

                    continue;
                }

                $proposedValue = $this->normalizeValidatedValue(
                    $validatedPayload['value'] ?? $candidateValue,
                    $component,
                    $descriptor,
                );

                $rawCurrent = $column->extractValue($model);
                $currentValue = $component->serializeValue($rawCurrent, $model);

                if ($this->isNoOp($component, $currentValue, $proposedValue, $timezone, $request)) {
                    $skippedSummary['unchanged_count']++;

                    continue;
                }

                $rowLabel ??= $this->resolveRowLabel($model, $labelColumns);

                if (! $versionResolved) {
                    $rowVersion = $this->serializer->resolveRowVersion($config, $model);
                    $versionResolved = true;
                }

                [$currentDisplay, $proposedDisplay] = $this->formatDisplayValues(
                    component: $component,
                    model: $model,
                    rawCurrent: $rawCurrent,
                    currentValue: $currentValue,
                    proposedValue: $proposedValue,
                    timezone: $timezone,
                    request: $request,
                );

                $drafts[] = new AiStagedCellDraft(
                    rowKey: $encodedKey,
                    rowLabel: $rowLabel,
                    column: $colKey,
                    columnLabel: $column->getLabel(),
                    interaction: $descriptor->interaction,
                    currentValue: $currentValue,
                    proposedValue: $proposedValue,
                    currentDisplay: $currentDisplay,
                    proposedDisplay: $proposedDisplay,
                    version: $rowVersion,
                    requiresConfirm: $descriptor->requiresConfirm,
                );

                $affectedRowIds[(string) $rawId] = true;
            }
        }

        if (! $truncated && $totalMatchingRows > $modelsCollection->count()) {
            $truncated = true;
        }

        return new AiBatchEditStagingResult(
            proposalId: (string) Str::ulid(),
            schemaHash: $schema->schemaHash,
            targetScope: $targetScope,
            targetQueryPatch: $targetQueryPatch,
            targetChips: $targetChips,
            drafts: $drafts,
            explanation: $explanation,
            confidence: max(0.0, min(1.0, $driverResponse->confidence)),
            ambiguities: $ambiguities,
            droppedEdits: $droppedEdits,
            droppedFields: array_values(array_unique($droppedFields)),
            skippedSummary: $skippedSummary,
            validationSkipped: $validationSkipped,
            totalMatchingRows: $totalMatchingRows,
            affectedRowCount: count($affectedRowIds),
            truncated: $truncated,
            cappedAt: $effectiveMaxChanges,
            usage: $driverResponse->usage,
        );
    }

    /**
     * @param  list<mixed>  $rawEdits
     * @param  array<string, AiEditableColumnDescriptor>  $descriptorsByKey
     * @param  array<string, array{column: Column<mixed>, interaction: ComponentInteraction<mixed>}>  $targetsByKey
     * @param  list<string>  $ambiguities
     * @return array{
     *     0: array<string, array{column_key: string, descriptor: AiEditableColumnDescriptor, column: Column<mixed>, interaction: ComponentInteraction<mixed>, value: mixed}>,
     *     1: list<array{column_key: string, reason: string}>,
     *     2: list<string>,
     * }
     */
    private function validateDriverEdits(
        array $rawEdits,
        array $descriptorsByKey,
        array $targetsByKey,
        array $ambiguities,
    ): array {
        $deduped = [];
        $droppedEdits = [];
        $droppedFields = [];

        foreach ($rawEdits as $rawEdit) {
            if (! is_array($rawEdit) || self::hasPrototypePollutionKeys($rawEdit)) {
                $droppedFields[] = 'edits';

                continue;
            }

            $colKey = $rawEdit['column_key'] ?? null;

            if (! is_string($colKey) || $colKey === '' || ! isset($descriptorsByKey[$colKey], $targetsByKey[$colKey])) {
                if (is_string($colKey) && $colKey !== '' && ! self::isPrototypePollutionKey($colKey)) {
                    $droppedEdits[] = [
                        'column_key' => $colKey,
                        'reason' => 'column_not_editable',
                    ];
                    $droppedFields[] = "edits.{$colKey}";
                } else {
                    $droppedFields[] = 'edits';
                }

                continue;
            }

            $descriptor = $descriptorsByKey[$colKey];
            $interactionName = $rawEdit['interaction'] ?? null;

            if (! is_string($interactionName) || $interactionName !== $descriptor->interaction || ! array_key_exists('value', $rawEdit)) {
                $droppedEdits[] = [
                    'column_key' => $colKey,
                    'reason' => 'invalid_interaction',
                ];
                $droppedFields[] = "edits.{$colKey}";

                continue;
            }

            $value = $rawEdit['value'];

            if (is_array($value) && self::hasPrototypePollutionKeys($value)) {
                $droppedEdits[] = [
                    'column_key' => $colKey,
                    'reason' => 'invalid_interaction',
                ];
                $droppedFields[] = "edits.{$colKey}";

                continue;
            }

            if (isset($deduped[$colKey])) {
                $droppedEdits[] = [
                    'column_key' => $colKey,
                    'reason' => 'duplicate',
                ];
                unset($deduped[$colKey]);
            }

            $deduped[$colKey] = [
                'column_key' => $colKey,
                'descriptor' => $descriptor,
                'column' => $targetsByKey[$colKey]['column'],
                'interaction' => $targetsByKey[$colKey]['interaction'],
                'value' => $value,
            ];
        }

        if ($deduped === []) {
            throw AiProposalException::emptyProposal($ambiguities, array_values(array_unique($droppedFields)));
        }

        return [$deduped, $droppedEdits, array_values(array_unique($droppedFields))];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $selectedRowKeys
     * @return list<string|int>
     */
    private function decodeSelectedRowKeys(
        AbstractTable $table,
        TableConfig $config,
        array $selectedRowKeys,
        Request $request,
    ): array {
        $encoder = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder());
        $tableScope = $this->rowKeyEncoders->tableScope($table);
        $routeScope = $this->rowKeyEncoders->routeScope($table);
        $actorScope = $this->rowKeyEncoders->actorScope($request);

        $decodedIds = [];

        foreach ($selectedRowKeys as $rowKey) {
            try {
                $decodedIds[] = $encoder->decode($rowKey, $tableScope, $routeScope, $actorScope);
            } catch (InvalidRowKeyException $e) {
                throw UnauthorizedMessageResolver::exception($request, 'access this row', $e);
            }
        }

        return $decodedIds;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<string|int>  $decodedIds
     * @return Collection<int, mixed>
     */
    private function loadSelectedRows(
        AbstractTable $table,
        TableConfig $config,
        array $visibleColumns,
        array $decodedIds,
        int $maxScanRows,
        Request $request,
    ): Collection {
        $uniqueIds = [];
        $seen = [];

        foreach ($decodedIds as $id) {
            $idStr = (string) $id;

            if ($idStr === '' || isset($seen[$idStr])) {
                continue;
            }

            $seen[$idStr] = true;
            $uniqueIds[] = $id;

            if (count($uniqueIds) >= $maxScanRows) {
                break;
            }
        }

        if ($uniqueIds === []) {
            return new Collection;
        }

        $dataSource = $table->dataSource();

        if ($dataSource !== null) {
            $state = $this->requestValidator->validateQueryStateArray(
                $table,
                (clone $config)->strictApiValidation(false),
                [],
                $request,
            );
            $context = new TableQueryContext(
                table: $table,
                config: $config,
                state: $state,
                request: $request,
                visibleColumns: $visibleColumns,
                visibleFilters: [],
                endpoint: 'ai_batch_edits',
            );

            $rows = [];

            foreach ($uniqueIds as $id) {
                $row = $dataSource->findRow((string) $id, $context);

                if ($row !== null) {
                    $rows[] = $row;
                }
            }

            return new Collection($rows);
        }

        /** @var Builder<Model> $query */
        $query = $table->query();
        TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);

        foreach ($visibleColumns as $column) {
            if ($column->isRelationAggregate()) {
                $column->applyAggregate($query);
            }
        }

        ExportValueExtractor::applyColumnEagerLoads($query, $visibleColumns, autoLoadDotRelations: true);

        $rowKeyCol = $config->getRowKey();
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKeyCol);
        $models = $query->whereIn($qualifiedKey, $uniqueIds)->get();

        $byId = [];
        foreach ($models as $model) {
            $byId[(string) $model->getAttribute($rowKeyCol)] = $model;
        }

        $ordered = [];
        foreach ($uniqueIds as $id) {
            if (isset($byId[(string) $id])) {
                $ordered[] = $byId[(string) $id];
            }
        }

        return new Collection($ordered);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $visibleColumns
     * @return array{0: Collection<int, mixed>, 1: int}
     */
    private function loadQueryRows(
        AbstractTable $table,
        TableQueryContext $context,
        array $visibleColumns,
        int $maxScanRows,
    ): array {
        $dataSource = $table->dataSource();

        if ($dataSource !== null) {
            $rows = [];
            $total = 0;

            foreach ($dataSource->cursor($context) as $row) {
                $total++;

                if (count($rows) < $maxScanRows) {
                    $rows[] = $row;
                }
            }

            return [new Collection($rows), $total];
        }

        $query = $this->engine->buildScopedQuery($context, forListing: true, applyTab: true);
        ExportValueExtractor::applyColumnEagerLoads($query, $visibleColumns, autoLoadDotRelations: true);

        $totalMatchingRows = (int) (clone $query)->toBase()->getCountForPagination();
        $models = $query->limit($maxScanRows)->get();

        return [$models, $totalMatchingRows];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawCurrentState
     */
    private function validateCurrentViewState(
        AbstractTable $table,
        TableConfig $config,
        array $rawCurrentState,
        Request $request,
    ): TableQueryState {
        $filtered = [];

        foreach (self::TARGET_STATE_KEYS as $key) {
            if (array_key_exists($key, $rawCurrentState) && ! self::isPrototypePollutionKey($key)) {
                $filtered[$key] = $rawCurrentState[$key];
            }
        }

        $lenientConfig = (clone $config)->strictApiValidation(false);

        try {
            return $this->requestValidator->validateQueryStateArray($table, $lenientConfig, $filtered, $request);
        } catch (ValidationException) {
            return $this->requestValidator->validateQueryStateArray($table, $lenientConfig, [], $request);
        }
    }

    private function hasActiveTargetConstraint(TableQueryState $state): bool
    {
        if (trim($state->search) !== '') {
            return true;
        }

        if ($state->tab !== null && $state->tab !== '') {
            return true;
        }

        if ($state->filterPresets !== []) {
            return true;
        }

        if (($state->dateStart !== null && $state->dateStart !== '')
            || ($state->dateEnd !== null && $state->dateEnd !== '')
            || ($state->datePeriod !== null && $state->datePeriod !== '')
        ) {
            return true;
        }

        foreach ($state->filters as $val) {
            if ($val !== null && $val !== '' && $val !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  ComponentInteraction<mixed>  $interaction
     * @param  array<string|int, bool>|null  $batchMap
     * @param  AbstractTable<mixed>  $table
     * @param  Column<mixed>  $column
     */
    private function isCellAuthorized(
        ComponentInteraction $interaction,
        ?array $batchMap,
        string|int $rawId,
        string $encodedKey,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $model,
        Column $column,
    ): bool {
        if ($batchMap !== null) {
            $batchDecision = null;

            if (array_key_exists($encodedKey, $batchMap)) {
                $batchDecision = (bool) $batchMap[$encodedKey];
            } elseif (array_key_exists($rawId, $batchMap)) {
                $batchDecision = (bool) $batchMap[$rawId];
            }

            if ($batchDecision === false) {
                return false;
            }

            if ($batchDecision === true && ($interaction->hasExplicitAuthorize() || ! $config->usesPolicy())) {
                return true;
            }
        }

        return PolicyResolver::authorizeInteraction($interaction, $table, $config, $request, $model, $column);
    }

    private function normalizeIncomingValue(mixed $value, AiEditableColumnDescriptor $descriptor): mixed
    {
        if ($descriptor->nullable && $value === '') {
            return null;
        }

        return $value;
    }

    /**
     * @param  CellComponent<mixed>  $component
     */
    private function normalizeValidatedValue(
        mixed $value,
        CellComponent $component,
        AiEditableColumnDescriptor $descriptor,
    ): mixed {
        if ($component instanceof ToggleCell || $component instanceof CheckboxCell) {
            return (bool) filter_var($value, FILTER_VALIDATE_BOOL);
        }

        if ($value === null || ($descriptor->nullable && $value === '')) {
            return null;
        }

        if ($component instanceof EditableMoneyCell) {
            return $component->isInCents() ? (int) $value : (float) $value;
        }

        if ($component instanceof EditableNumberCell) {
            if (is_int($value) || is_float($value)) {
                return $value;
            }

            $str = (string) $value;

            return str_contains($str, '.') ? (float) $str : (int) $str;
        }

        if ($component instanceof SelectCell) {
            if ($component->isMultiple()) {
                $items = [];

                foreach (is_array($value) ? $value : [] as $item) {
                    if (is_scalar($item) && (string) $item !== '') {
                        $str = (string) $item;

                        if (! in_array($str, $items, true)) {
                            $items[] = $str;
                        }
                    }
                }

                return $items;
            }

            return is_int($value) ? $value : (string) $value;
        }

        if ($component instanceof EditableDateCell || $component instanceof EditableTextCell) {
            return (string) $value;
        }

        return $value;
    }

    /**
     * @param  CellComponent<mixed>  $component
     */
    private function isNoOp(
        CellComponent $component,
        mixed $currentValue,
        mixed $proposedValue,
        string $defaultTimezone,
        Request $request,
    ): bool {
        if ($currentValue === null && $proposedValue === null) {
            return true;
        }

        if ($component instanceof ToggleCell || $component instanceof CheckboxCell) {
            if ($currentValue === null) {
                return false;
            }

            return (bool) filter_var($currentValue, FILTER_VALIDATE_BOOL) === (bool) $proposedValue;
        }

        if ($component instanceof EditableNumberCell || $component instanceof EditableMoneyCell) {
            if (! is_numeric($currentValue) || ! is_numeric($proposedValue)) {
                return $currentValue === $proposedValue;
            }

            return (float) $currentValue === (float) $proposedValue;
        }

        if ($component instanceof EditableDateCell) {
            if ($currentValue === null || $proposedValue === null) {
                return false;
            }

            return $this->normalizeComparableDate((string) $currentValue, $component, $defaultTimezone, $request)
                === $this->normalizeComparableDate((string) $proposedValue, $component, $defaultTimezone, $request);
        }

        if ($component instanceof SelectCell) {
            if ($component->isMultiple()) {
                $cur = array_values(array_unique(array_map('strval', is_array($currentValue) ? $currentValue : [])));
                $prop = array_values(array_unique(array_map('strval', is_array($proposedValue) ? $proposedValue : [])));
                sort($cur);
                sort($prop);

                return $cur === $prop;
            }

            if ($currentValue === null || $proposedValue === null) {
                return false;
            }

            return (string) $currentValue === (string) $proposedValue;
        }

        return $currentValue === $proposedValue;
    }

    private function normalizeComparableDate(
        string $value,
        EditableDateCell $component,
        string $defaultTimezone,
        Request $request,
    ): string {
        $props = $component->schemaProps($request);
        $withTime = (bool) ($props['with_time'] ?? false);
        $tz = is_string($props['timezone'] ?? null) && $props['timezone'] !== ''
            ? $props['timezone']
            : $defaultTimezone;

        try {
            $parsed = CarbonImmutable::parse($value, $tz);

            return $withTime
                ? $parsed->utc()->format('Y-m-d\TH:i')
                : $parsed->setTimezone($tz)->toDateString();
        } catch (Throwable) {
            return $value;
        }
    }

    /**
     * @param  CellComponent<mixed>  $component
     * @return array{0: string, 1: string}
     */
    private function formatDisplayValues(
        CellComponent $component,
        mixed $model,
        mixed $rawCurrent,
        mixed $currentValue,
        mixed $proposedValue,
        string $timezone,
        Request $request,
    ): array {
        $schemaProps = $component->schemaProps($request);
        $rowProps = $component->rowProps($model, $rawCurrent, $request);

        return [
            $this->formatSingleDisplayValue($component, $currentValue, $schemaProps, $rowProps, $timezone),
            $this->formatSingleDisplayValue($component, $proposedValue, $schemaProps, $rowProps, $timezone),
        ];
    }

    /**
     * @param  CellComponent<mixed>  $component
     * @param  array<string, mixed>  $schemaProps
     * @param  array<string, mixed>  $rowProps
     */
    private function formatSingleDisplayValue(
        CellComponent $component,
        mixed $value,
        array $schemaProps,
        array $rowProps,
        string $timezone,
    ): string {
        if ($value === null || $value === '') {
            return '—';
        }

        if ($component instanceof ToggleCell) {
            return (bool) filter_var($value, FILTER_VALIDATE_BOOL)
                ? (string) ($schemaProps['on_label'] ?? 'On')
                : (string) ($schemaProps['off_label'] ?? 'Off');
        }

        if ($component instanceof CheckboxCell) {
            return (bool) filter_var($value, FILTER_VALIDATE_BOOL)
                ? (string) ($schemaProps['true_label'] ?? 'Yes')
                : (string) ($schemaProps['false_label'] ?? 'No');
        }

        if ($component instanceof SelectCell) {
            $labelMap = [];

            foreach (is_array($schemaProps['labels'] ?? null) ? $schemaProps['labels'] : [] as $k => $v) {
                $labelMap[(string) $k] = (string) $v;
            }

            $options = is_array($rowProps['options'] ?? null)
                ? $rowProps['options']
                : (is_array($schemaProps['options'] ?? null) ? $schemaProps['options'] : []);

            foreach ($options as $opt) {
                if (is_array($opt) && array_key_exists('value', $opt) && array_key_exists('label', $opt)) {
                    $labelMap[(string) $opt['value']] = (string) $opt['label'];
                }
            }

            if ($component->isMultiple()) {
                $items = array_map(
                    static fn (mixed $v): string => $labelMap[(string) $v] ?? (string) $v,
                    is_array($value) ? $value : [],
                );

                return $items === [] ? '—' : $this->sanitizeText(implode(', ', $items), 160);
            }

            $str = (string) $value;

            return $this->sanitizeText($labelMap[$str] ?? $str, 160);
        }

        if ($component instanceof EditableMoneyCell) {
            $currency = (string) ($rowProps['currency'] ?? $schemaProps['currency'] ?? 'USD');
            $exponent = (int) ($rowProps['currency_exponent'] ?? $schemaProps['currency_exponent'] ?? Iso4217::exponent($currency));
            $inCents = (bool) ($schemaProps['in_cents'] ?? true);
            $major = $inCents ? ((int) $value) / (10 ** $exponent) : (float) $value;
            $locale = is_string($schemaProps['locale'] ?? null) && $schemaProps['locale'] !== ''
                ? $schemaProps['locale']
                : str_replace('-', '_', app()->getLocale());

            if (extension_loaded('intl') && class_exists(NumberFormatter::class)) {
                $formatter = new NumberFormatter($locale, NumberFormatter::CURRENCY);
                $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, $exponent);
                $formatted = $formatter->formatCurrency($major, $currency);

                if (is_string($formatted) && $formatted !== '') {
                    return $this->sanitizeText($formatted, 120);
                }
            }

            $sign = $major < 0 ? '-' : '';
            $formattedNumber = number_format(abs($major), $exponent, '.', ',');

            return $currency === 'USD'
                ? "{$sign}\${$formattedNumber}"
                : "{$sign}{$currency} {$formattedNumber}";
        }

        if ($component instanceof EditableNumberCell) {
            $decimals = max(0, (int) ($schemaProps['decimals'] ?? 0));
            $prefix = is_string($schemaProps['prefix'] ?? null) ? $schemaProps['prefix'] : '';
            $suffix = is_string($schemaProps['suffix'] ?? null) ? $schemaProps['suffix'] : '';

            if ($decimals > 0) {
                $formatted = number_format((float) $value, $decimals, '.', ',');
            } elseif (is_int($value) || (float) $value === (float) (int) $value) {
                $formatted = number_format((int) $value, 0, '.', ',');
            } else {
                $formatted = rtrim(rtrim(number_format((float) $value, 4, '.', ','), '0'), '.');
            }

            return $this->sanitizeText($prefix.$formatted.$suffix, 120);
        }

        if ($component instanceof EditableDateCell) {
            $withTime = (bool) ($schemaProps['with_time'] ?? false);
            $cellTz = is_string($schemaProps['timezone'] ?? null) && $schemaProps['timezone'] !== ''
                ? $schemaProps['timezone']
                : $timezone;

            try {
                $parsed = CarbonImmutable::parse((string) $value, $cellTz)->setTimezone($cellTz);

                return $parsed->format($withTime ? 'Y-m-d H:i' : 'Y-m-d');
            } catch (Throwable) {
                return $this->sanitizeText((string) $value, 120);
            }
        }

        $clean = $this->sanitizeText((string) $value, 120);

        return $clean !== '' ? $clean : '—';
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  array{keys: array<string, true>, attributes: array<string, true>}  $sensitiveTargets
     * @param  array<string, int>  $excludedColumns
     * @return list<Column<mixed>>
     */
    private function resolveSafeLabelColumns(
        array $visibleColumns,
        array $sensitiveTargets,
        array $excludedColumns,
    ): array {
        $labelColumns = [];
        $sensitiveKeys = $sensitiveTargets['keys'];
        $sensitiveAttributes = $sensitiveTargets['attributes'];

        foreach ($visibleColumns as $column) {
            $component = $column->getComponent();

            if ($component instanceof MaskedTextCell
                || $component instanceof AttachmentCell
                || $column instanceof BooleanColumn
                || $component instanceof ToggleCell
                || $component instanceof CheckboxCell
            ) {
                continue;
            }

            $key = $column->getKey();

            if (isset($sensitiveKeys[$key])
                || isset($excludedColumns[$key])
                || TableQueryEngine::matchesSensitiveTarget($key, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getAttribute(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getJsonPath(), $sensitiveAttributes)
            ) {
                continue;
            }

            $labelColumns[] = $column;
        }

        return $labelColumns;
    }

    /**
     * @param  list<Column<mixed>>  $labelColumns
     */
    private function resolveRowLabel(mixed $model, array $labelColumns): string
    {
        foreach ($labelColumns as $column) {
            $raw = $column->extractValue($model);
            $serialized = $column->getComponent()->serializeValue($raw, $model);
            $str = ScalarNormalizer::toNullableString($serialized, allowBool: false);

            if ($str === null) {
                continue;
            }

            $clean = $this->sanitizeText($str, 80);

            if ($clean !== '') {
                return $clean;
            }
        }

        return 'Row';
    }

    /**
     * @return list<string>
     */
    private function flattenValidationMessages(ValidationException $e): array
    {
        $messages = [];

        foreach ($e->errors() as $fieldMessages) {
            foreach ($fieldMessages as $msg) {
                if (is_string($msg) && trim($msg) !== '') {
                    $messages[] = $this->sanitizeText($msg, 240);
                }
            }
        }

        return array_values(array_unique($messages));
    }

    /**
     * @param  list<string>  $ambiguities
     * @return list<string>
     */
    private function sanitizeAmbiguities(array $ambiguities): array
    {
        $cleaned = [];

        foreach ($ambiguities as $item) {
            if (! is_scalar($item)) {
                continue;
            }

            $text = $this->sanitizeText((string) $item, 240);

            if ($text !== '') {
                $cleaned[] = $text;
            }

            if (count($cleaned) >= 10) {
                break;
            }
        }

        return $cleaned;
    }

    private function sanitizeText(string $text, int $maxLength): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
        }

        return mb_substr(trim((string) $cleaned), 0, $maxLength);
    }

    private static function isPrototypePollutionKey(mixed $key): bool
    {
        return is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true);
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function hasPrototypePollutionKeys(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (self::isPrototypePollutionKey($key)) {
                return true;
            }

            if (is_array($value) && self::hasPrototypePollutionKeys($value)) {
                return true;
            }
        }

        return false;
    }
}
