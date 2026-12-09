<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Exceptions\AiProposalException;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\TableConfig;

/**
 * Sanitizes untrusted AI driver query proposals, validates strictly through TableRequestValidator,
 * records dropped/hallucinated fields, and builds preview chips for human confirmation.
 */
final class AiQueryProposalValidator
{
    /** @var list<string> */
    private const array ALLOWED_KEYS = [
        'search',
        'filters',
        'sort',
        'tab',
        'filter_presets',
        'group_by',
        'mode',
        'date_start',
        'date_end',
        'date_period',
        'per_page',
    ];

    /** @var list<string> */
    private const array ALLOWED_UI_PATCH_KEYS = [
        'show_columns',
        'hide_columns',
        'visible_columns',
        'column_set',
    ];

    public function __construct(
        private readonly TableRequestValidator $requestValidator,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     * @param  array{column_visibility?: array<string, bool>}  $currentUiState
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        AiQueryDriverResponse $response,
        array $currentState,
        string $mergeMode,
        Request $request,
        bool $cached = false,
        array $currentUiState = [],
    ): AiQueryProposal {
        $ambiguities = $this->sanitizeAmbiguities($response->ambiguities);
        $droppedFields = [];

        $filtersByKey = [];
        $qbAllowedFields = [];

        foreach ($schema->filters as $filterSchema) {
            $fKey = is_string($filterSchema['key'] ?? null) ? $filterSchema['key'] : '';

            if ($fKey === '') {
                continue;
            }

            $filtersByKey[$fKey] = $filterSchema;

            if (($filterSchema['type'] ?? null) === 'query_builder' && is_array($filterSchema['fields'] ?? null)) {
                $allowed = [];

                foreach ($filterSchema['fields'] as $fieldSchema) {
                    if (is_array($fieldSchema) && is_string($fieldSchema['key'] ?? null)) {
                        $allowed[$fieldSchema['key']] = true;
                    }
                }

                $qbAllowedFields[$fKey] = $allowed;
            }
        }

        $sortableSet = array_flip($schema->sortableColumns);
        $tabLabels = $this->mapLabels($schema->tabs);
        $presetLabels = $this->mapLabels($schema->filterPresets);
        $groupLabels = $this->mapLabels($schema->groupByOptions);
        $modeLabels = $this->mapLabels($schema->viewModes);
        $colLabels = $this->mapLabels($schema->columns);

        $patch = [];

        foreach ($response->proposedState as $rawKey => $value) {
            $key = (string) $rawKey;

            if (self::isPrototypePollutionKey($key) || ! in_array($key, self::ALLOWED_KEYS, true)) {
                $droppedFields[] = $key;

                continue;
            }

            if ($key === 'search') {
                if (! $schema->searchEnabled) {
                    if ($value !== null && $value !== '') {
                        $droppedFields[] = 'search';
                    }

                    continue;
                }

                if ($value === null || $value === '') {
                    if ($mergeMode === 'merge' && is_string($currentState['search'] ?? null) && $currentState['search'] !== '') {
                        $patch['search'] = null;
                    }

                    continue;
                }

                if (! is_string($value)) {
                    $droppedFields[] = 'search';

                    continue;
                }

                $cleaned = trim($this->stripControlBytes($value));

                if ($cleaned !== '') {
                    $patch['search'] = $cleaned;
                } elseif ($mergeMode === 'merge' && is_string($currentState['search'] ?? null) && $currentState['search'] !== '') {
                    $patch['search'] = null;
                }

                continue;
            }

            if ($key === 'filters') {
                if (! is_array($value)) {
                    $droppedFields[] = 'filters';

                    continue;
                }

                $currentFilters = is_array($currentState['filters'] ?? null) ? $currentState['filters'] : [];
                $sanitizedFilters = [];

                foreach ($value as $rawFilterKey => $filterValue) {
                    $filterKey = (string) $rawFilterKey;

                    if (self::isPrototypePollutionKey($filterKey) || (is_array($filterValue) && self::hasPrototypePollutionKeys($filterValue))) {
                        $droppedFields[] = "filters.{$filterKey}";

                        continue;
                    }

                    if (! isset($filtersByKey[$filterKey])) {
                        $droppedFields[] = "filters.{$filterKey}";

                        continue;
                    }

                    if (($filtersByKey[$filterKey]['type'] ?? null) === 'query_builder' && is_array($filterValue)) {
                        if ($this->queryBuilderNodeHasDisallowedField($filterValue, $qbAllowedFields[$filterKey] ?? [])) {
                            $droppedFields[] = "filters.{$filterKey}";

                            continue;
                        }
                    }

                    if ($filterValue === null || $filterValue === '' || $filterValue === []) {
                        $existingVal = $currentFilters[$filterKey] ?? null;

                        if ($mergeMode === 'merge' && $existingVal !== null && $existingVal !== '' && $existingVal !== []) {
                            $sanitizedFilters[$filterKey] = null;
                        }

                        continue;
                    }

                    $sanitizedFilters[$filterKey] = $filterValue;
                }

                if ($sanitizedFilters !== []) {
                    $patch['filters'] = $sanitizedFilters;
                }

                continue;
            }

            if ($key === 'sort') {
                if (! is_array($value)) {
                    $droppedFields[] = 'sort';

                    continue;
                }

                if (self::hasPrototypePollutionKeys($value)) {
                    $droppedFields[] = 'sort';

                    continue;
                }

                $validSorts = [];
                $seenCols = [];

                foreach ($value as $entry) {
                    if (! is_array($entry)) {
                        $droppedFields[] = 'sort';

                        continue;
                    }

                    $col = $entry['column'] ?? null;
                    $dir = $entry['direction'] ?? 'asc';

                    if (! is_string($col) || $col === '' || ! isset($sortableSet[$col])) {
                        $suffix = is_scalar($col) && (string) $col !== '' ? '.'.(string) $col : '';
                        $droppedFields[] = "sort{$suffix}";

                        continue;
                    }

                    if (! is_string($dir) || ! in_array(strtolower($dir), ['asc', 'desc'], true)) {
                        $droppedFields[] = "sort.{$col}";

                        continue;
                    }

                    if (isset($seenCols[$col])) {
                        continue;
                    }

                    if (count($validSorts) >= $schema->maxSortColumns) {
                        $droppedFields[] = "sort.{$col}";

                        continue;
                    }

                    $seenCols[$col] = true;
                    $validSorts[] = [
                        'column' => $col,
                        'direction' => strtolower($dir),
                    ];
                }

                if ($validSorts !== []) {
                    $patch['sort'] = $validSorts;
                }

                continue;
            }

            if ($key === 'tab') {
                if ($value === null || $value === '') {
                    if ($mergeMode === 'merge' && is_string($currentState['tab'] ?? null) && $currentState['tab'] !== '') {
                        $patch['tab'] = null;
                    }

                    continue;
                }

                if (! is_string($value) || $tabLabels === [] || ! isset($tabLabels[$value])) {
                    $droppedFields[] = 'tab';

                    continue;
                }

                $patch['tab'] = $value;

                continue;
            }

            if ($key === 'filter_presets') {
                if (! is_array($value) || self::hasPrototypePollutionKeys($value)) {
                    $droppedFields[] = 'filter_presets';

                    continue;
                }

                $validPresets = [];

                foreach ($value as $presetKey) {
                    if (! is_string($presetKey) || ! isset($presetLabels[$presetKey])) {
                        $suffix = is_scalar($presetKey) && (string) $presetKey !== '' ? '.'.(string) $presetKey : '';
                        $droppedFields[] = "filter_presets{$suffix}";

                        continue;
                    }

                    $validPresets[] = $presetKey;
                }

                $validPresets = array_values(array_unique($validPresets));

                if ($validPresets !== []) {
                    $patch['filter_presets'] = $validPresets;
                }

                continue;
            }

            if ($key === 'group_by') {
                if ($value === null || $value === '') {
                    if ($mergeMode === 'merge' && is_string($currentState['group_by'] ?? null) && $currentState['group_by'] !== '') {
                        $patch['group_by'] = null;
                    }

                    continue;
                }

                if (! is_string($value) || ! isset($groupLabels[$value])) {
                    $droppedFields[] = 'group_by';

                    continue;
                }

                $patch['group_by'] = $value;

                continue;
            }

            if ($key === 'mode') {
                if ($value === null || $value === '') {
                    continue;
                }

                if (! is_string($value) || ! isset($modeLabels[$value])) {
                    $droppedFields[] = 'mode';

                    continue;
                }

                $patch['mode'] = $value;

                continue;
            }

            if ($key === 'per_page') {
                if ($value === null || $value === '') {
                    continue;
                }

                $intVal = is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);

                if ($intVal === null || ($schema->perPageOptions !== [] && ! in_array($intVal, $schema->perPageOptions, true))) {
                    $droppedFields[] = 'per_page';

                    continue;
                }

                $patch['per_page'] = $intVal;

                continue;
            }

            if (in_array($key, ['date_start', 'date_end', 'date_period'], true)) {
                if ($value === null || $value === '') {
                    if ($mergeMode === 'merge' && is_string($currentState[$key] ?? null) && $currentState[$key] !== '') {
                        $patch[$key] = null;
                    }

                    continue;
                }

                if (! is_string($value)) {
                    $droppedFields[] = $key;

                    continue;
                }

                $trimmedDate = trim($this->stripControlBytes($value));

                if ($key === 'date_period' && ! in_array(strtolower($trimmedDate), DateWindowResolver::PERIODS, true)) {
                    $droppedFields[] = 'date_period';

                    continue;
                }

                $patch[$key] = $key === 'date_period' ? strtolower($trimmedDate) : $trimmedDate;
            }
        }

        $columnSetLabels = [];
        $uiPatch = $this->sanitizeUiPatch(
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            rawUiPatch: $response->uiPatch,
            currentUiState: $currentUiState,
            colLabels: $colLabels,
            columnSetLabels: $columnSetLabels,
            droppedFields: $droppedFields,
            ambiguities: $ambiguities,
        );

        $droppedFields = array_values(array_unique($droppedFields));

        if ($patch === [] && $uiPatch === []) {
            throw AiProposalException::emptyProposal($ambiguities, $droppedFields);
        }

        $baseState = $mergeMode === 'merge'
            ? $this->sanitizeBaseState($table, $config, $currentState, $request)
            : [];

        if ($patch === []) {
            $validatedState = $this->buildStateForPureUiProposal($table, $config, $baseState, $request);
        } else {
            $strictConfig = (clone $config)->strictApiValidation(true);
            $validatedState = $this->validateIteratively(
                table: $table,
                strictConfig: $strictConfig,
                baseState: $baseState,
                patch: $patch,
                mergeMode: $mergeMode,
                request: $request,
                droppedFields: $droppedFields,
                ambiguities: $ambiguities,
                hasUiPatch: $uiPatch !== [],
            );
        }

        $appliedChips = $this->buildAppliedChips(
            patch: $patch,
            filtersByKey: $filtersByKey,
            colLabels: $colLabels,
            tabLabels: $tabLabels,
            presetLabels: $presetLabels,
            groupLabels: $groupLabels,
            modeLabels: $modeLabels,
        );

        if ($uiPatch !== []) {
            $appliedChips = [
                ...$appliedChips,
                ...$this->buildUiAppliedChips($uiPatch, $colLabels, $columnSetLabels),
            ];
        }

        return new AiQueryProposal(
            proposalId: (string) Str::ulid(),
            validatedState: $validatedState,
            patch: $patch,
            appliedChips: $appliedChips,
            explanation: $this->sanitizeText($response->explanation, 500),
            confidence: max(0.0, min(1.0, $response->confidence)),
            ambiguities: $ambiguities,
            droppedFields: array_values(array_unique($droppedFields)),
            cached: $cached,
            schemaHash: $schema->schemaHash,
            usage: $response->usage,
            uiPatch: $uiPatch,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $baseState
     * @param  array<string, mixed>  $patch
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     */
    private function validateIteratively(
        AbstractTable $table,
        TableConfig $strictConfig,
        array $baseState,
        array &$patch,
        string $mergeMode,
        Request $request,
        array &$droppedFields,
        array $ambiguities,
        bool $hasUiPatch = false,
    ): TableQueryState {
        $maxAttempts = 40;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            if ($patch === []) {
                if ($hasUiPatch) {
                    return $this->buildStateForPureUiProposal($table, $strictConfig, $baseState, $request);
                }

                throw AiProposalException::emptyProposal($ambiguities, array_values(array_unique($droppedFields)));
            }

            $candidate = $this->mergePatchOntoBase($baseState, $patch, $mergeMode);

            try {
                return $this->requestValidator->validateQueryStateArray($table, $strictConfig, $candidate, $request);
            } catch (ValidationException $e) {
                $changed = $this->stripFailingFields($patch, $baseState, $e->errors(), $droppedFields);

                if (! $changed) {
                    // Fallback: drop remaining patch fields if an unattributable error persisted.
                    foreach (array_keys($patch) as $remainingKey) {
                        $droppedFields[] = $remainingKey;
                    }
                    $patch = [];

                    if ($hasUiPatch) {
                        return $this->buildStateForPureUiProposal($table, $strictConfig, $baseState, $request);
                    }

                    throw AiProposalException::emptyProposal($ambiguities, array_values(array_unique($droppedFields)));
                }
            }
        }

        if ($hasUiPatch) {
            foreach (array_keys($patch) as $remainingKey) {
                $droppedFields[] = $remainingKey;
            }
            $patch = [];

            return $this->buildStateForPureUiProposal($table, $strictConfig, $baseState, $request);
        }

        throw AiProposalException::emptyProposal($ambiguities, array_values(array_unique($droppedFields)));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $baseState
     */
    private function buildStateForPureUiProposal(
        AbstractTable $table,
        TableConfig $config,
        array $baseState,
        Request $request,
    ): TableQueryState {
        $lenientConfig = (clone $config)->strictApiValidation(false);

        try {
            return $this->requestValidator->validateQueryStateArray($table, $lenientConfig, $baseState, $request);
        } catch (ValidationException) {
            return $this->requestValidator->validateQueryStateArray($table, $lenientConfig, [], $request);
        }
    }

    /**
     * @param  array<string, mixed>  $rawUiPatch
     * @param  array{column_visibility?: array<string, bool>}  $currentUiState
     * @param  array<string, string>  $colLabels
     * @param  array<string, string>  $columnSetLabels
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     * @return array<string, mixed>
     */
    private function sanitizeUiPatch(
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        array $rawUiPatch,
        array $currentUiState,
        array &$colLabels,
        array &$columnSetLabels,
        array &$droppedFields,
        array &$ambiguities,
    ): array {
        $columnVisibilityEnabled = $schema->columnVisibilityEnabled
            && $aiConfig->allowsColumnVisibility()
            && $config->allowsColumnVisibility();

        if (! $columnVisibilityEnabled) {
            if ($rawUiPatch !== []) {
                $droppedFields[] = 'ui_patch';
            }

            return [];
        }

        if ($rawUiPatch === []) {
            return [];
        }

        foreach ($rawUiPatch as $rawKey => $_value) {
            $key = (string) $rawKey;

            if (self::isPrototypePollutionKey($key) || ! in_array($key, self::ALLOWED_UI_PATCH_KEYS, true)) {
                $droppedFields[] = "ui_patch.{$key}";
            }
        }

        $exposedColumnsByKey = [];
        foreach ($schema->columns as $col) {
            $colKey = is_string($col['key'] ?? null) ? $col['key'] : '';
            if ($colKey !== '') {
                $exposedColumnsByKey[$colKey] = true;
            }
        }

        $toggleableColumnsByKey = [];
        foreach ($schema->toggleableColumns as $col) {
            $colKey = is_string($col['key'] ?? null) ? $col['key'] : '';
            if ($colKey !== '') {
                $toggleableColumnsByKey[$colKey] = true;
                if (! isset($colLabels[$colKey]) && is_string($col['label'] ?? null)) {
                    $colLabels[$colKey] = $col['label'];
                }
            }
        }

        $columnSetsByKey = [];
        foreach ($schema->columnSets as $set) {
            $setKey = is_string($set['key'] ?? null) ? $set['key'] : '';
            if ($setKey === '') {
                continue;
            }

            $setCols = is_array($set['columns'] ?? null)
                ? array_values(array_filter(
                    $set['columns'],
                    static fn (mixed $k): bool => is_string($k) && isset($exposedColumnsByKey[$k]),
                ))
                : [];

            if ($setCols === []) {
                continue;
            }

            $columnSetsByKey[$setKey] = $setCols;
            $columnSetLabels[$setKey] = is_string($set['label'] ?? null) && $set['label'] !== ''
                ? $set['label']
                : Str::headline($setKey);
        }

        $sanitized = [];
        $maxColumns = count($schema->columns);

        if (array_key_exists('column_set', $rawUiPatch)) {
            $setVal = $rawUiPatch['column_set'];

            if ($setVal !== null && $setVal !== '') {
                if (is_array($setVal) && self::hasPrototypePollutionKeys($setVal)) {
                    $droppedFields[] = 'ui_patch.column_set';
                } elseif (! is_string($setVal) || self::isPrototypePollutionKey($setVal) || ! isset($columnSetsByKey[$setVal])) {
                    $droppedFields[] = 'ui_patch.column_set';
                } else {
                    $sanitized['column_set'] = $setVal;
                }
            }
        }

        if (array_key_exists('visible_columns', $rawUiPatch) && $rawUiPatch['visible_columns'] !== null) {
            if (isset($sanitized['column_set'])) {
                $droppedFields[] = 'ui_patch.visible_columns';
            } else {
                $validVisible = $this->sanitizeUiPatchColumnList(
                    rawList: $rawUiPatch['visible_columns'],
                    field: 'visible_columns',
                    allowedByKey: $exposedColumnsByKey,
                    maxCount: $maxColumns,
                    droppedFields: $droppedFields,
                    dropEmptyArray: true,
                );

                if ($validVisible !== []) {
                    $sanitized['visible_columns'] = $validVisible;
                }
            }
        }

        if (array_key_exists('show_columns', $rawUiPatch) && $rawUiPatch['show_columns'] !== null) {
            $validShow = $this->sanitizeUiPatchColumnList(
                rawList: $rawUiPatch['show_columns'],
                field: 'show_columns',
                allowedByKey: $toggleableColumnsByKey,
                maxCount: $maxColumns,
                droppedFields: $droppedFields,
                dropEmptyArray: false,
            );

            if ($validShow !== []) {
                $sanitized['show_columns'] = $validShow;
            }
        }

        if (array_key_exists('hide_columns', $rawUiPatch) && $rawUiPatch['hide_columns'] !== null) {
            $validHide = $this->sanitizeUiPatchColumnList(
                rawList: $rawUiPatch['hide_columns'],
                field: 'hide_columns',
                allowedByKey: $toggleableColumnsByKey,
                maxCount: $maxColumns,
                droppedFields: $droppedFields,
                dropEmptyArray: false,
            );

            if ($validHide !== []) {
                $sanitized['hide_columns'] = $validHide;
            }
        }

        // Conflict resolution: show_columns takes precedence over hide_columns.
        if (isset($sanitized['show_columns'], $sanitized['hide_columns'])) {
            $showLookup = array_flip($sanitized['show_columns']);
            $filteredHide = [];

            foreach ($sanitized['hide_columns'] as $colKey) {
                if (isset($showLookup[$colKey])) {
                    $droppedFields[] = "ui_patch.hide_columns.{$colKey}";

                    continue;
                }

                $filteredHide[] = $colKey;
            }

            if ($filteredHide !== []) {
                $sanitized['hide_columns'] = $filteredHide;
            } else {
                unset($sanitized['hide_columns']);
            }
        }

        if ($sanitized === []) {
            return [];
        }

        // Minimum-1-visible-column guard.
        if ($schema->columns !== [] && $this->simulateVisibleColumnCount($schema, $sanitized, $currentUiState, $toggleableColumnsByKey, $columnSetsByKey) === 0) {
            if (isset($sanitized['hide_columns'])) {
                unset($sanitized['hide_columns']);
                $droppedFields[] = 'ui_patch.hide_columns';
            } elseif (isset($sanitized['visible_columns'])) {
                unset($sanitized['visible_columns']);
                $droppedFields[] = 'ui_patch.visible_columns';
            }

            $ambiguities[] = (string) trans('tabula::tabula.ai.min_visible_column_ambiguity');
        }

        return $sanitized;
    }

    /**
     * @param  array<string, true>  $allowedByKey
     * @param  list<string>  $droppedFields
     * @return list<string>
     */
    private function sanitizeUiPatchColumnList(
        mixed $rawList,
        string $field,
        array $allowedByKey,
        int $maxCount,
        array &$droppedFields,
        bool $dropEmptyArray,
    ): array {
        if (! is_array($rawList)) {
            $droppedFields[] = "ui_patch.{$field}";

            return [];
        }

        if ($rawList === []) {
            if ($dropEmptyArray) {
                $droppedFields[] = "ui_patch.{$field}";
            }

            return [];
        }

        $valid = [];

        foreach ($rawList as $itemKey => $item) {
            if (self::isPrototypePollutionKey($itemKey)) {
                $droppedFields[] = "ui_patch.{$field}.{$itemKey}";

                continue;
            }

            if (is_array($item) && self::hasPrototypePollutionKeys($item)) {
                $droppedFields[] = "ui_patch.{$field}";

                continue;
            }

            if (! is_string($item) || $item === '' || self::isPrototypePollutionKey($item) || ! isset($allowedByKey[$item])) {
                $suffix = is_scalar($item) && (string) $item !== '' ? '.'.(string) $item : '';
                $droppedFields[] = "ui_patch.{$field}{$suffix}";

                continue;
            }

            if (in_array($item, $valid, true)) {
                continue;
            }

            if (count($valid) >= $maxCount) {
                $droppedFields[] = "ui_patch.{$field}.{$item}";

                continue;
            }

            $valid[] = $item;
        }

        return $valid;
    }

    /**
     * @param  array<string, mixed>  $uiPatch
     * @param  array{column_visibility?: array<string, bool>}  $currentUiState
     * @param  array<string, true>  $toggleableColumnsByKey
     * @param  array<string, list<string>>  $columnSetsByKey
     */
    private function simulateVisibleColumnCount(
        AiTableSchema $schema,
        array $uiPatch,
        array $currentUiState,
        array $toggleableColumnsByKey,
        array $columnSetsByKey,
    ): int {
        $rawVis = is_array($currentUiState['column_visibility'] ?? null)
            ? $currentUiState['column_visibility']
            : [];

        $simulated = [];
        $lockedVisible = [];

        foreach ($schema->columns as $col) {
            $colKey = is_string($col['key'] ?? null) ? $col['key'] : '';

            if ($colKey === '') {
                continue;
            }

            $isToggleable = (bool) ($col['toggleable'] ?? isset($toggleableColumnsByKey[$colKey]));
            $hiddenByDefault = (bool) ($col['hidden_by_default'] ?? false);

            if (! $isToggleable && ! $hiddenByDefault) {
                $lockedVisible[$colKey] = true;
                $simulated[$colKey] = true;
            } else {
                $simulated[$colKey] = array_key_exists($colKey, $rawVis)
                    ? (bool) $rawVis[$colKey]
                    : ! $hiddenByDefault;
            }
        }

        if (isset($uiPatch['column_set']) && is_string($uiPatch['column_set'])) {
            $targetSet = array_flip($columnSetsByKey[$uiPatch['column_set']] ?? []);

            foreach (array_keys($simulated) as $colKey) {
                $simulated[$colKey] = isset($targetSet[$colKey]);
            }
        } elseif (isset($uiPatch['visible_columns']) && is_array($uiPatch['visible_columns'])) {
            $visibleSet = array_flip($uiPatch['visible_columns']);

            foreach (array_keys($simulated) as $colKey) {
                $simulated[$colKey] = isset($visibleSet[$colKey]);
            }
        }

        foreach (is_array($uiPatch['show_columns'] ?? null) ? $uiPatch['show_columns'] : [] as $colKey) {
            if (is_string($colKey)) {
                $simulated[$colKey] = true;
            }
        }

        foreach (is_array($uiPatch['hide_columns'] ?? null) ? $uiPatch['hide_columns'] : [] as $colKey) {
            if (is_string($colKey)) {
                $simulated[$colKey] = false;
            }
        }

        foreach (array_keys($lockedVisible) as $colKey) {
            $simulated[$colKey] = true;
        }

        $visibleCount = 0;

        foreach ($simulated as $isVisible) {
            if ($isVisible) {
                $visibleCount++;
            }
        }

        return $visibleCount;
    }

    /**
     * @param  array<string, mixed>  $uiPatch
     * @param  array<string, string>  $colLabels
     * @param  array<string, string>  $columnSetLabels
     * @return list<array{type: string, key: string, label: string, value_label: string}>
     */
    private function buildUiAppliedChips(
        array $uiPatch,
        array $colLabels,
        array $columnSetLabels,
    ): array {
        $chips = [];

        if (isset($uiPatch['column_set']) && is_string($uiPatch['column_set'])) {
            $setKey = $uiPatch['column_set'];
            $chips[] = [
                'type' => 'column_set',
                'key' => $setKey,
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_column_set'), 120),
                'value_label' => $this->sanitizeText($columnSetLabels[$setKey] ?? Str::headline($setKey), 200),
            ];
        }

        if (isset($uiPatch['visible_columns']) && is_array($uiPatch['visible_columns']) && $uiPatch['visible_columns'] !== []) {
            $labels = array_map(
                fn (string $colKey): string => $this->sanitizeText($colLabels[$colKey] ?? Str::headline($colKey), 80),
                $uiPatch['visible_columns'],
            );
            $shown = array_slice($labels, 0, 4);
            $overflow = count($labels) - count($shown);
            $formatted = implode(', ', $shown);

            if ($overflow > 0) {
                $formatted .= " +{$overflow}";
            }

            $chips[] = [
                'type' => 'visible_columns',
                'key' => 'visible_columns',
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_visible_columns'), 120),
                'value_label' => $this->sanitizeText($formatted, 200),
            ];
        }

        foreach (is_array($uiPatch['show_columns'] ?? null) ? $uiPatch['show_columns'] : [] as $colKey) {
            if (! is_string($colKey)) {
                continue;
            }

            $chips[] = [
                'type' => 'show_column',
                'key' => $colKey,
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_show'), 120),
                'value_label' => $this->sanitizeText($colLabels[$colKey] ?? Str::headline($colKey), 200),
            ];
        }

        foreach (is_array($uiPatch['hide_columns'] ?? null) ? $uiPatch['hide_columns'] : [] as $colKey) {
            if (! is_string($colKey)) {
                continue;
            }

            $chips[] = [
                'type' => 'hide_column',
                'key' => $colKey,
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_hide'), 120),
                'value_label' => $this->sanitizeText($colLabels[$colKey] ?? Str::headline($colKey), 200),
            ];
        }

        return $chips;
    }

    /**
     * Strip failing fields from the AI patch (or base state) so valid sibling fields survive.
     *
     * Specific field errors (e.g. filters.currency, sort.1, search) run first; aggregate collection
     * errors (e.g. maxFilterCount on "filters" or maxItems on "sort") only run when no specific
     * error was stripped in that round so an invalid sibling never evicts a valid filter or sort.
     *
     * @param  array<string, mixed>  $patch
     * @param  array<string, mixed>  $baseState
     * @param  array<string, list<string>>  $errors
     * @param  list<string>  $droppedFields
     */
    private function stripFailingFields(array &$patch, array &$baseState, array $errors, array &$droppedFields): bool
    {
        $changed = false;
        $aggregateErrors = [];

        foreach (array_keys($errors) as $errorKey) {
            if (in_array($errorKey, ['filters', 'sort', 'filter_presets'], true)) {
                $aggregateErrors[] = $errorKey;

                continue;
            }

            if (preg_match('/^filters\.([^.]+)/', $errorKey, $matches) === 1) {
                $fKey = $matches[1];

                if (isset($patch['filters']) && is_array($patch['filters']) && array_key_exists($fKey, $patch['filters'])) {
                    unset($patch['filters'][$fKey]);
                    $droppedFields[] = "filters.{$fKey}";
                    $changed = true;

                    if ($patch['filters'] === []) {
                        unset($patch['filters']);
                    }

                    continue;
                }

                if (isset($baseState['filters']) && is_array($baseState['filters']) && array_key_exists($fKey, $baseState['filters'])) {
                    unset($baseState['filters'][$fKey]);
                    $changed = true;
                }

                continue;
            }

            if (preg_match('/^sort\.(\d+)/', $errorKey, $matches) === 1) {
                $idx = (int) $matches[1];

                if (isset($patch['sort']) && is_array($patch['sort']) && isset($patch['sort'][$idx])) {
                    $col = is_array($patch['sort'][$idx]) ? ($patch['sort'][$idx]['column'] ?? null) : null;
                    unset($patch['sort'][$idx]);
                    $patch['sort'] = array_values($patch['sort']);
                    $droppedFields[] = is_string($col) && $col !== '' ? "sort.{$col}" : 'sort';
                    $changed = true;

                    if ($patch['sort'] === []) {
                        unset($patch['sort']);
                    }

                    continue;
                }

                if (isset($baseState['sort']) && is_array($baseState['sort']) && isset($baseState['sort'][$idx])) {
                    unset($baseState['sort'][$idx]);
                    $baseState['sort'] = array_values($baseState['sort']);
                    $changed = true;

                    if ($baseState['sort'] === []) {
                        unset($baseState['sort']);
                    }
                }

                continue;
            }

            if (preg_match('/^filter_presets\.(\d+)/', $errorKey, $matches) === 1) {
                $idx = (int) $matches[1];

                if (isset($patch['filter_presets']) && is_array($patch['filter_presets']) && isset($patch['filter_presets'][$idx])) {
                    $preset = $patch['filter_presets'][$idx];
                    unset($patch['filter_presets'][$idx]);
                    $patch['filter_presets'] = array_values($patch['filter_presets']);
                    $droppedFields[] = is_string($preset) && $preset !== '' ? "filter_presets.{$preset}" : 'filter_presets';
                    $changed = true;

                    if ($patch['filter_presets'] === []) {
                        unset($patch['filter_presets']);
                    }

                    continue;
                }

                if (isset($baseState['filter_presets']) && is_array($baseState['filter_presets']) && isset($baseState['filter_presets'][$idx])) {
                    unset($baseState['filter_presets'][$idx]);
                    $baseState['filter_presets'] = array_values($baseState['filter_presets']);
                    $changed = true;

                    if ($baseState['filter_presets'] === []) {
                        unset($baseState['filter_presets']);
                    }
                }

                continue;
            }

            $rootKey = explode('.', $errorKey)[0];

            if (array_key_exists($rootKey, $patch)) {
                unset($patch[$rootKey]);
                $droppedFields[] = $rootKey;
                $changed = true;

                continue;
            }

            if (array_key_exists($rootKey, $baseState)) {
                unset($baseState[$rootKey]);
                $changed = true;
            }
        }

        if ($changed) {
            return true;
        }

        foreach ($aggregateErrors as $errorKey) {
            if ($errorKey === 'filters') {
                if (isset($patch['filters']) && is_array($patch['filters']) && $patch['filters'] !== []) {
                    $lastKey = (string) array_key_last($patch['filters']);
                    unset($patch['filters'][$lastKey]);
                    $droppedFields[] = "filters.{$lastKey}";
                    $changed = true;

                    if ($patch['filters'] === []) {
                        unset($patch['filters']);
                    }

                    continue;
                }

                if (isset($baseState['filters']) && is_array($baseState['filters']) && $baseState['filters'] !== []) {
                    $baseLastKey = (string) array_key_last($baseState['filters']);
                    unset($baseState['filters'][$baseLastKey]);
                    $changed = true;

                    continue;
                }
            }

            if ($errorKey === 'sort') {
                if (isset($patch['sort']) && is_array($patch['sort']) && $patch['sort'] !== []) {
                    if (count($patch['sort']) > 1) {
                        $removed = array_pop($patch['sort']);
                        $col = is_array($removed) ? ($removed['column'] ?? null) : null;
                        $droppedFields[] = is_string($col) && $col !== '' ? "sort.{$col}" : 'sort';
                    } else {
                        unset($patch['sort']);
                        $droppedFields[] = 'sort';
                    }
                    $changed = true;

                    continue;
                }

                if (isset($baseState['sort']) && is_array($baseState['sort']) && $baseState['sort'] !== []) {
                    array_pop($baseState['sort']);
                    $changed = true;

                    if ($baseState['sort'] === []) {
                        unset($baseState['sort']);
                    }

                    continue;
                }
            }

            if ($errorKey === 'filter_presets') {
                if (isset($patch['filter_presets']) && is_array($patch['filter_presets']) && $patch['filter_presets'] !== []) {
                    $removed = array_pop($patch['filter_presets']);
                    $droppedFields[] = is_string($removed) && $removed !== '' ? "filter_presets.{$removed}" : 'filter_presets';
                    $changed = true;

                    if ($patch['filter_presets'] === []) {
                        unset($patch['filter_presets']);
                    }
                } elseif (isset($baseState['filter_presets']) && is_array($baseState['filter_presets']) && $baseState['filter_presets'] !== []) {
                    array_pop($baseState['filter_presets']);
                    $changed = true;

                    if ($baseState['filter_presets'] === []) {
                        unset($baseState['filter_presets']);
                    }
                }
            }
        }

        return $changed;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     * @return array<string, mixed>
     */
    private function sanitizeBaseState(
        AbstractTable $table,
        TableConfig $config,
        array $currentState,
        Request $request,
    ): array {
        $filtered = [];

        foreach (self::ALLOWED_KEYS as $key) {
            if (array_key_exists($key, $currentState)) {
                $filtered[$key] = $currentState[$key];
            }
        }

        if ($filtered === []) {
            return [];
        }

        try {
            $validated = $this->requestValidator->validateQueryStateArray(
                $table,
                (clone $config)->strictApiValidation(false),
                $filtered,
                $request,
            );

            $arr = $validated->toArray();

            return [
                'search' => $arr['search'],
                'filters' => $arr['filters'],
                'sort' => $arr['sort'],
                'tab' => $arr['tab'],
                'filter_presets' => $arr['filter_presets'],
                'group_by' => $arr['group_by'],
                'mode' => $arr['mode'],
                'per_page' => $arr['per_page'],
                'date_start' => $arr['date_start'],
                'date_end' => $arr['date_end'],
                'date_period' => $arr['date_period'],
            ];
        } catch (ValidationException) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $baseState
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    private function mergePatchOntoBase(array $baseState, array $patch, string $mergeMode): array
    {
        if ($mergeMode === 'replace') {
            $candidate = $patch;
            $candidate['page'] = 1;
            $candidate['cursor'] = null;

            return $candidate;
        }

        $candidate = $baseState;

        foreach ($patch as $key => $value) {
            if ($key === 'filters' && is_array($value)) {
                $baseFilters = is_array($candidate['filters'] ?? null) ? $candidate['filters'] : [];
                $mergedFilters = array_merge($baseFilters, $value);

                foreach ($mergedFilters as $fKey => $fVal) {
                    if ($fVal === null || $fVal === '' || $fVal === []) {
                        unset($mergedFilters[$fKey]);
                    }
                }

                $candidate['filters'] = $mergedFilters;

                continue;
            }

            if ($key === 'filter_presets' && is_array($value)) {
                $basePresets = is_array($candidate['filter_presets'] ?? null) ? $candidate['filter_presets'] : [];
                $candidate['filter_presets'] = array_values(array_unique(array_merge($basePresets, $value)));

                continue;
            }

            $candidate[$key] = $value;
        }

        $candidate['page'] = 1;
        $candidate['cursor'] = null;

        return $candidate;
    }

    /**
     * @param  array<string, mixed>  $patch
     * @param  array<string, array<string, mixed>>  $filtersByKey
     * @param  array<string, string>  $colLabels
     * @param  array<string, string>  $tabLabels
     * @param  array<string, string>  $presetLabels
     * @param  array<string, string>  $groupLabels
     * @param  array<string, string>  $modeLabels
     * @return list<array{type: string, key: string, label: string, value_label: string}>
     */
    private function buildAppliedChips(
        array $patch,
        array $filtersByKey,
        array $colLabels,
        array $tabLabels,
        array $presetLabels,
        array $groupLabels,
        array $modeLabels,
    ): array {
        $chips = [];

        if (array_key_exists('search', $patch)) {
            $chips[] = [
                'type' => 'search',
                'key' => 'search',
                'label' => 'Search',
                'value_label' => is_string($patch['search']) && $patch['search'] !== '' ? $patch['search'] : 'Cleared',
            ];
        }

        if (isset($patch['filters']) && is_array($patch['filters'])) {
            foreach ($patch['filters'] as $filterKey => $filterValue) {
                $schema = $filtersByKey[$filterKey] ?? [];
                $label = is_string($schema['label'] ?? null) ? $schema['label'] : Str::headline((string) $filterKey);
                $chips[] = [
                    'type' => 'filter',
                    'key' => (string) $filterKey,
                    'label' => $label,
                    'value_label' => $this->formatFilterChipValue($schema, $filterValue),
                ];
            }
        }

        if (isset($patch['sort']) && is_array($patch['sort'])) {
            foreach ($patch['sort'] as $clause) {
                if (! is_array($clause) || ! is_string($clause['column'] ?? null)) {
                    continue;
                }

                $col = $clause['column'];
                $dir = strtolower((string) ($clause['direction'] ?? 'asc')) === 'desc' ? 'Desc' : 'Asc';
                $chips[] = [
                    'type' => 'sort',
                    'key' => $col,
                    'label' => $colLabels[$col] ?? Str::headline($col),
                    'value_label' => $dir,
                ];
            }
        }

        if (array_key_exists('tab', $patch)) {
            $tabKey = is_string($patch['tab']) ? $patch['tab'] : '';
            $chips[] = [
                'type' => 'tab',
                'key' => $tabKey !== '' ? $tabKey : 'default',
                'label' => 'Tab',
                'value_label' => $tabKey !== '' ? ($tabLabels[$tabKey] ?? Str::headline($tabKey)) : 'Cleared',
            ];
        }

        if (isset($patch['filter_presets']) && is_array($patch['filter_presets'])) {
            foreach ($patch['filter_presets'] as $presetKey) {
                if (! is_string($presetKey)) {
                    continue;
                }

                $chips[] = [
                    'type' => 'preset',
                    'key' => $presetKey,
                    'label' => 'Preset',
                    'value_label' => $presetLabels[$presetKey] ?? Str::headline($presetKey),
                ];
            }
        }

        if (array_key_exists('group_by', $patch)) {
            $groupKey = is_string($patch['group_by']) ? $patch['group_by'] : '';
            $chips[] = [
                'type' => 'group_by',
                'key' => $groupKey !== '' ? $groupKey : 'none',
                'label' => 'Group by',
                'value_label' => $groupKey !== '' ? ($groupLabels[$groupKey] ?? Str::headline($groupKey)) : 'Cleared',
            ];
        }

        if (isset($patch['mode']) && is_string($patch['mode'])) {
            $modeKey = $patch['mode'];
            $chips[] = [
                'type' => 'mode',
                'key' => $modeKey,
                'label' => 'View',
                'value_label' => $modeLabels[$modeKey] ?? Str::headline($modeKey),
            ];
        }

        if (array_key_exists('date_start', $patch) || array_key_exists('date_end', $patch) || array_key_exists('date_period', $patch)) {
            $parts = [];

            if (is_string($patch['date_period'] ?? null) && $patch['date_period'] !== '') {
                $parts[] = ucfirst($patch['date_period']);
            }

            if (is_string($patch['date_start'] ?? null) || is_string($patch['date_end'] ?? null)) {
                $parts[] = sprintf('%s to %s', (string) ($patch['date_start'] ?? '...'), (string) ($patch['date_end'] ?? '...'));
            }

            $chips[] = [
                'type' => 'date_window',
                'key' => 'date_window',
                'label' => 'Date window',
                'value_label' => $parts !== [] ? implode(' · ', $parts) : 'Cleared',
            ];
        }

        return $chips;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function formatFilterChipValue(array $schema, mixed $value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return 'Cleared';
        }

        $type = (string) ($schema['type'] ?? '');

        if ($type === 'boolean') {
            return (bool) $value ? 'Yes' : 'No';
        }

        if (in_array($type, ['select', 'multi_select', 'trashed'], true)) {
            $optionMap = [];

            foreach (is_array($schema['options'] ?? null) ? $schema['options'] : [] as $opt) {
                if (is_array($opt) && isset($opt['value'])) {
                    $optionMap[(string) $opt['value']] = (string) ($opt['label'] ?? $opt['value']);
                }
            }

            if (is_array($value)) {
                $labels = array_map(
                    static fn (mixed $v): string => $optionMap[(string) $v] ?? (string) $v,
                    $value,
                );

                return implode(', ', $labels);
            }

            $scalar = (string) $value;

            return $optionMap[$scalar] ?? $scalar;
        }

        if ($type === 'number_range' && is_array($value)) {
            $min = $value['min'] ?? null;
            $max = $value['max'] ?? null;

            if ($min !== null && $max !== null) {
                return "{$min} – {$max}";
            }

            if ($min !== null) {
                return ">= {$min}";
            }

            if ($max !== null) {
                return "<= {$max}";
            }
        }

        if ($type === 'date_range' && is_array($value)) {
            if (is_string($value['preset'] ?? null) && $value['preset'] !== '') {
                return Str::headline($value['preset']);
            }

            $from = is_string($value['from'] ?? null) ? $value['from'] : '...';
            $to = is_string($value['to'] ?? null) ? $value['to'] : '...';

            return "{$from} – {$to}";
        }

        if ($type === 'has_relation' && is_array($value)) {
            return sprintf('%s %s', (string) ($value['op'] ?? ''), (string) ($value['count'] ?? ''));
        }

        if ($type === 'query_builder' && is_array($value)) {
            $count = $this->countQueryBuilderLeaves($value);

            return $count === 1 ? '1 rule' : "{$count} rules";
        }

        if (is_scalar($value)) {
            return mb_substr((string) $value, 0, 80);
        }

        $encoded = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return is_string($encoded) ? mb_substr($encoded, 0, 80) : '';
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function countQueryBuilderLeaves(array $node): int
    {
        $rules = $node['rules'] ?? null;

        if (! is_array($rules)) {
            return 0;
        }

        $count = 0;

        foreach ($rules as $child) {
            if (! is_array($child)) {
                continue;
            }

            if (array_key_exists('rules', $child)) {
                $count += $this->countQueryBuilderLeaves($child);
            } else {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, true>  $allowedFieldKeys
     */
    private function queryBuilderNodeHasDisallowedField(array $node, array $allowedFieldKeys): bool
    {
        $rules = $node['rules'] ?? null;

        if (! is_array($rules)) {
            return false;
        }

        foreach ($rules as $child) {
            if (! is_array($child)) {
                continue;
            }

            if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                if ($this->queryBuilderNodeHasDisallowedField($child, $allowedFieldKeys)) {
                    return true;
                }

                continue;
            }

            $fieldKey = $child['field'] ?? null;

            if (! is_string($fieldKey) || ! isset($allowedFieldKeys[$fieldKey])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, string>
     */
    private function mapLabels(array $items): array
    {
        $map = [];

        foreach ($items as $item) {
            if (is_string($item['key'] ?? null)) {
                $map[$item['key']] = is_string($item['label'] ?? null) ? $item['label'] : $item['key'];
            }
        }

        return $map;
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
        $clean = trim($this->stripControlBytes($text));

        return mb_substr($clean, 0, $maxLength);
    }

    private function stripControlBytes(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        return (string) $cleaned;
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
