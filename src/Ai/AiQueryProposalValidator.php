<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiCompareRowsSettings;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Columns\Column;
use Tabula\Enums\TableDensity;
use Tabula\Enums\WrapMode;
use Tabula\Exceptions\AiProposalException;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Views\ColumnPreferences;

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
    private const array VISIBILITY_UI_PATCH_KEYS = [
        'column_set',
        'visible_columns',
        'show_columns',
        'hide_columns',
    ];

    /** @var list<string> */
    private const array ALLOWED_UI_PATCH_KEYS = [
        'column_set',
        'visible_columns',
        'show_columns',
        'hide_columns',
        'reset_layout',
        'column_order',
        'move_columns_first',
        'move_columns_last',
        'pin_left',
        'pin_right',
        'unpin_columns',
        'density',
        'wrap',
        'column_wrap',
    ];

    /** @var list<string> */
    private const array TARGET_QUERY_ALLOWED_KEYS = [
        'search',
        'filters',
        'sort',
        'tab',
        'filter_presets',
        'date_start',
        'date_end',
        'date_period',
    ];

    private readonly AiRowPinProposalValidator $rowPinValidator;

    private readonly AiCompareRowsProposalValidator $compareValidator;

    public function __construct(
        private readonly TableRequestValidator $requestValidator,
        ?AiRowPinProposalValidator $rowPinValidator = null,
        ?AiCompareRowsProposalValidator $compareValidator = null,
    ) {
        $this->rowPinValidator = $rowPinValidator ?? new AiRowPinProposalValidator($this->requestValidator);
        $this->compareValidator = $compareValidator ?? new AiCompareRowsProposalValidator($this->requestValidator);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>  $currentUiState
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
        ?AiCompareRowsSettings $compareSettings = null,
        array $currentUiState = [],
    ): AiQueryProposal {
        $ambiguities = $this->sanitizeAmbiguities($response->ambiguities);
        $droppedFields = [];

        $lookups = self::buildSchemaLookups($schema);
        $colLabels = $lookups['colLabels'];
        $patch = [];

        if (! $schema->queryEnabled) {
            $hasNonEmptyProposedState = false;

            foreach ($response->proposedState as $rawKey => $value) {
                if ($value !== null && $value !== '' && $value !== []) {
                    $droppedFields[] = (string) $rawKey;
                    $hasNonEmptyProposedState = true;
                }
            }

            if ($hasNonEmptyProposedState) {
                $droppedFields[] = 'proposed_state';
            }
        } else {
            $patch = $this->sanitizeQueryPatch($schema, $response->proposedState, $currentState, $mergeMode, $lookups, $droppedFields);
        }

        $rowPinRule = null;

        if ($response->proposedRowPinning !== null) {
            $rowPinRule = $this->rowPinValidator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                rawRowPinning: $response->proposedRowPinning,
                request: $request,
                droppedFields: $droppedFields,
                ambiguities: $ambiguities,
            );
        }

        $effectiveCompareSettings = $schema->compareRowsEnabled
            ? ($compareSettings ?? (new AiCompareRowsSettingsResolver)->resolve($table, $config, $request))
            : null;

        $compareRowsRule = $this->compareValidator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            settings: $effectiveCompareSettings,
            rawCompareRows: $response->proposedCompareRows,
            request: $request,
            droppedFields: $droppedFields,
            ambiguities: $ambiguities,
        );

        $columnSetLabels = [];
        $uiPatch = [];

        if ($schema->queryEnabled) {
            $uiPatch = $this->sanitizeUiPatch(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                rawUiPatch: $response->uiPatch,
                currentUiState: $currentUiState,
                request: $request,
                colLabels: $colLabels,
                columnSetLabels: $columnSetLabels,
                droppedFields: $droppedFields,
                ambiguities: $ambiguities,
            );
        } elseif ($response->uiPatch !== []) {
            $hasNonEmptyUiPatch = false;

            foreach ($response->uiPatch as $rawKey => $value) {
                if ($value !== null && $value !== '' && $value !== [] && $value !== false) {
                    $droppedFields[] = 'ui_patch.'.(string) $rawKey;
                    $hasNonEmptyUiPatch = true;
                }
            }

            if ($hasNonEmptyUiPatch) {
                $droppedFields[] = 'ui_patch';
            }
        }

        $droppedFields = array_values(array_unique($droppedFields));

        if ($patch === [] && $uiPatch === [] && $rowPinRule === null && $compareRowsRule === null) {
            throw AiProposalException::emptyProposal($ambiguities, $droppedFields);
        }

        $baseState = ($mergeMode === 'merge' || $patch === [])
            ? $this->sanitizeBaseState($table, $config, $currentState, $request)
            : [];

        $allowEmptyFallback = $uiPatch !== [] || $rowPinRule !== null || $compareRowsRule !== null;

        if ($patch === []) {
            $validatedState = $this->validateBaseState($table, $config, $baseState, $request);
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
                allowEmptyFallback: $allowEmptyFallback,
            );

            if ($patch === [] && $allowEmptyFallback) {
                $validatedState = $this->validateBaseState(
                    $table,
                    $config,
                    $this->sanitizeBaseState($table, $config, $currentState, $request),
                    $request,
                );
            }
        }

        $appliedChips = $patch !== [] ? self::buildChipsForPatch($patch, $lookups) : [];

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
            explanation: self::sanitizeText($response->explanation, 500),
            confidence: max(0.0, min(1.0, $response->confidence)),
            ambiguities: array_values(array_unique($ambiguities)),
            droppedFields: array_values(array_unique($droppedFields)),
            cached: $cached,
            schemaHash: $schema->schemaHash,
            usage: $response->usage,
            uiPatch: $uiPatch,
            rowPinRule: $rowPinRule,
            compareRowsRule: $compareRowsRule,
        );
    }

    /**
     * Sanitize and validate an AI batch-edit target_query payload without throwing emptyProposal()
     * when the target query is empty or resolves to an unfiltered state.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $targetQuery
     * @param  array<string, mixed>  $currentState
     * @return array{
     *     state: TableQueryState,
     *     patch: array<string, mixed>,
     *     chips: list<array{type: string, key: string, label: string, value_label: string}>,
     *     dropped_fields: list<string>,
     * }
     */
    public function validateTargetQuery(
        AbstractTable $table,
        TableConfig $config,
        AiTableSchema $schema,
        array $targetQuery,
        Request $request,
        string $mergeMode = 'replace',
        array $currentState = [],
    ): array {
        $lookups = self::buildSchemaLookups($schema);
        $droppedFields = [];

        $patch = $this->sanitizeQueryPatch(
            schema: $schema,
            proposedState: $targetQuery,
            currentState: $currentState,
            mergeMode: $mergeMode,
            lookups: $lookups,
            droppedFields: $droppedFields,
            allowedKeys: self::TARGET_QUERY_ALLOWED_KEYS,
        );

        $baseState = $mergeMode === 'merge'
            ? $this->sanitizeBaseState($table, $config, $currentState, $request)
            : [];

        $strictConfig = (clone $config)->strictApiValidation(true);

        if ($patch === []) {
            $validatedState = $this->validateFallbackBaseState($table, $strictConfig, $baseState, $mergeMode, $request);

            return [
                'state' => $validatedState,
                'patch' => [],
                'chips' => [],
                'dropped_fields' => array_values(array_unique($droppedFields)),
            ];
        }

        $validatedState = $this->validateIteratively(
            table: $table,
            strictConfig: $strictConfig,
            baseState: $baseState,
            patch: $patch,
            mergeMode: $mergeMode,
            request: $request,
            droppedFields: $droppedFields,
            ambiguities: [],
            allowEmptyFallback: false,
            throwOnEmpty: false,
        );

        $appliedChips = $patch !== [] ? self::buildChipsForPatch($patch, $lookups) : [];

        return [
            'state' => $validatedState,
            'patch' => $patch,
            'chips' => $appliedChips,
            'dropped_fields' => array_values(array_unique($droppedFields)),
        ];
    }

    /**
     * @return array{
     *     filtersByKey: array<string, array<string, mixed>>,
     *     qbAllowedFields: array<string, array<string, true>>,
     *     sortableSet: array<string, int>,
     *     tabLabels: array<string, string>,
     *     presetLabels: array<string, string>,
     *     groupLabels: array<string, string>,
     *     modeLabels: array<string, string>,
     *     colLabels: array<string, string>,
     * }
     */
    public static function buildSchemaLookups(AiTableSchema $schema): array
    {
        $filterMaps = self::buildFilterSchemaMaps($schema);

        return [
            'filtersByKey' => $filterMaps['filtersByKey'],
            'qbAllowedFields' => $filterMaps['qbAllowedFields'],
            'sortableSet' => array_flip($schema->sortableColumns),
            'tabLabels' => self::mapLabels($schema->tabs),
            'presetLabels' => self::mapLabels($schema->filterPresets),
            'groupLabels' => self::mapLabels($schema->groupByOptions),
            'modeLabels' => self::mapLabels($schema->viewModes),
            'colLabels' => self::mapLabels($schema->columns),
        ];
    }

    /**
     * @param  array<string, mixed>  $proposedState
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>  $lookups
     * @param  list<string>  $droppedFields
     * @param  list<string>  $allowedKeys
     * @return array<string, mixed>
     */
    private function sanitizeQueryPatch(
        AiTableSchema $schema,
        array $proposedState,
        array $currentState,
        string $mergeMode,
        array $lookups,
        array &$droppedFields,
        array $allowedKeys = self::ALLOWED_KEYS,
    ): array {
        $patch = [];
        $filtersByKey = $lookups['filtersByKey'];
        $qbAllowedFields = $lookups['qbAllowedFields'];
        $sortableSet = $lookups['sortableSet'];
        $tabLabels = $lookups['tabLabels'];
        $presetLabels = $lookups['presetLabels'];
        $groupLabels = $lookups['groupLabels'];
        $modeLabels = $lookups['modeLabels'];

        foreach ($proposedState as $rawKey => $value) {
            $key = (string) $rawKey;

            if (self::isPrototypePollutionKey($key) || ! in_array($key, $allowedKeys, true)) {
                $droppedFields[] = $key;

                continue;
            }

            if ($key === 'search') {
                $res = self::sanitizeSearchValue($value, $schema, $currentState, $mergeMode, $droppedFields);

                if ($res['present']) {
                    $patch['search'] = $res['value'];
                }

                continue;
            }

            if ($key === 'filters') {
                $sanitizedFilters = self::sanitizeFiltersMap(
                    $value,
                    $filtersByKey,
                    $qbAllowedFields,
                    $currentState,
                    $mergeMode,
                    $droppedFields,
                );

                if ($sanitizedFilters !== null && $sanitizedFilters !== []) {
                    $patch['filters'] = $sanitizedFilters;
                }

                continue;
            }

            if ($key === 'sort') {
                $validSorts = self::sanitizeSortList($value, $sortableSet, $schema->maxSortColumns, $droppedFields);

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
                $validPresets = self::sanitizePresetList($value, $presetLabels, $droppedFields);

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
                $dateVal = self::sanitizeDateField($key, $value, $currentState, $mergeMode, $droppedFields);

                if ($dateVal['present']) {
                    $patch[$key] = $dateVal['value'];
                }
            }
        }

        return $patch;
    }

    /**
     * @param  array<string, mixed>  $currentState
     * @param  list<string>  $droppedFields
     * @return array{present: bool, value: ?string}
     */
    public static function sanitizeSearchValue(
        mixed $value,
        AiTableSchema $schema,
        array $currentState,
        string $mergeMode,
        array &$droppedFields,
        string $dropPrefix = '',
    ): array {
        if (! $schema->searchEnabled) {
            if ($value !== null && $value !== '') {
                $droppedFields[] = "{$dropPrefix}search";
            }

            return ['present' => false, 'value' => null];
        }

        if ($value === null || $value === '') {
            if ($mergeMode === 'merge' && is_string($currentState['search'] ?? null) && $currentState['search'] !== '') {
                return ['present' => true, 'value' => null];
            }

            return ['present' => false, 'value' => null];
        }

        if (! is_string($value)) {
            $droppedFields[] = "{$dropPrefix}search";

            return ['present' => false, 'value' => null];
        }

        $cleaned = trim(self::stripControlBytes($value));

        if ($cleaned !== '') {
            return ['present' => true, 'value' => $cleaned];
        }

        if ($mergeMode === 'merge' && is_string($currentState['search'] ?? null) && $currentState['search'] !== '') {
            return ['present' => true, 'value' => null];
        }

        return ['present' => false, 'value' => null];
    }

    /**
     * @param  array<string, array<string, mixed>>  $filtersByKey
     * @param  array<string, array<string, true>>  $qbAllowedFields
     * @param  array<string, mixed>  $currentState
     * @param  list<string>  $droppedFields
     * @return array<string, mixed>|null
     */
    public static function sanitizeFiltersMap(
        mixed $value,
        array $filtersByKey,
        array $qbAllowedFields,
        array $currentState,
        string $mergeMode,
        array &$droppedFields,
        string $dropKey = 'filters',
    ): ?array {
        if (! is_array($value)) {
            $droppedFields[] = $dropKey;

            return null;
        }

        $currentFilters = is_array($currentState['filters'] ?? null) ? $currentState['filters'] : [];

        return self::sanitizeFilterPatch(
            value: $value,
            filtersByKey: $filtersByKey,
            qbAllowedFields: $qbAllowedFields,
            currentFilters: $currentFilters,
            mergeMode: $mergeMode,
            droppedFields: $droppedFields,
            dropPrefix: $dropKey,
        );
    }

    /**
     * @param  array<string, int>  $sortableSet
     * @param  list<string>  $droppedFields
     * @return list<array{column: string, direction: 'asc'|'desc'}>
     */
    public static function sanitizeSortList(
        mixed $value,
        array $sortableSet,
        int $maxSortColumns,
        array &$droppedFields,
        string $dropKey = 'sort',
    ): array {
        if (! is_array($value) || self::hasPrototypePollutionKeys($value)) {
            $droppedFields[] = $dropKey;

            return [];
        }

        return self::sanitizeSortClauses($value, $sortableSet, $maxSortColumns, $droppedFields, $dropKey);
    }

    /**
     * @param  array<string, string>  $presetLabels
     * @param  list<string>  $droppedFields
     * @return list<string>
     */
    public static function sanitizePresetList(
        mixed $value,
        array $presetLabels,
        array &$droppedFields,
        string $dropKey = 'filter_presets',
    ): array {
        if (! is_array($value) || self::hasPrototypePollutionKeys($value)) {
            $droppedFields[] = $dropKey;

            return [];
        }

        return self::sanitizeFilterPresets($value, $presetLabels, $droppedFields, $dropKey);
    }

    /**
     * @param  array<string, mixed>  $currentState
     * @param  list<string>  $droppedFields
     * @return array{present: bool, value: ?string}
     */
    public static function sanitizeDateField(
        string $key,
        mixed $value,
        array $currentState,
        string $mergeMode,
        array &$droppedFields,
        string $dropPrefix = '',
    ): array {
        if ($value === null || $value === '') {
            if ($mergeMode === 'merge' && is_string($currentState[$key] ?? null) && $currentState[$key] !== '') {
                return ['present' => true, 'value' => null];
            }

            return ['present' => false, 'value' => null];
        }

        if (! is_string($value)) {
            $droppedFields[] = "{$dropPrefix}{$key}";

            return ['present' => false, 'value' => null];
        }

        $trimmedDate = trim(self::stripControlBytes($value));

        if ($trimmedDate === '') {
            return ['present' => false, 'value' => null];
        }

        if ($key === 'date_period' && ! in_array(strtolower($trimmedDate), DateWindowResolver::PERIODS, true)) {
            $droppedFields[] = "{$dropPrefix}date_period";

            return ['present' => false, 'value' => null];
        }

        return [
            'present' => true,
            'value' => $key === 'date_period' ? strtolower($trimmedDate) : $trimmedDate,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $baseState
     */
    private function validateFallbackBaseState(
        AbstractTable $table,
        TableConfig $strictConfig,
        array $baseState,
        string $mergeMode,
        Request $request,
    ): TableQueryState {
        try {
            $candidate = $mergeMode === 'merge' ? $baseState : [];

            return $this->requestValidator->validateQueryStateArray($table, $strictConfig, $candidate, $request);
        } catch (ValidationException) {
            return $this->requestValidator->validateQueryStateArray($table, $strictConfig, [], $request);
        }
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
        bool $allowEmptyFallback = false,
        bool $throwOnEmpty = true,
    ): TableQueryState {
        $maxAttempts = 40;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            if ($patch === []) {
                return $this->resolveEmptyPatchState($table, $strictConfig, $baseState, $mergeMode, $request, $ambiguities, $droppedFields, $allowEmptyFallback, $throwOnEmpty);
            }

            $candidate = $this->mergePatchOntoBase($baseState, $patch, $mergeMode);

            try {
                return $this->requestValidator->validateQueryStateArray($table, $strictConfig, $candidate, $request);
            } catch (ValidationException $e) {
                $changed = self::stripFailingFields($patch, $baseState, $e->errors(), $droppedFields);

                if (! $changed) {
                    foreach (array_keys($patch) as $remainingKey) {
                        $droppedFields[] = $remainingKey;
                    }
                    $patch = [];

                    return $this->resolveEmptyPatchState($table, $strictConfig, $baseState, $mergeMode, $request, $ambiguities, $droppedFields, $allowEmptyFallback, $throwOnEmpty);
                }
            }
        }

        foreach (array_keys($patch) as $remainingKey) {
            $droppedFields[] = $remainingKey;
        }
        $patch = [];

        return $this->resolveEmptyPatchState($table, $strictConfig, $baseState, $mergeMode, $request, $ambiguities, $droppedFields, $allowEmptyFallback, $throwOnEmpty);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $baseState
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     */
    private function resolveEmptyPatchState(
        AbstractTable $table,
        TableConfig $strictConfig,
        array $baseState,
        string $mergeMode,
        Request $request,
        array $ambiguities,
        array $droppedFields,
        bool $allowEmptyFallback,
        bool $throwOnEmpty,
    ): TableQueryState {
        if ($allowEmptyFallback) {
            return $this->validateBaseState($table, $strictConfig, $baseState, $request);
        }

        if (! $throwOnEmpty) {
            return $this->validateFallbackBaseState($table, $strictConfig, $baseState, $mergeMode, $request);
        }

        throw AiProposalException::emptyProposal($ambiguities, array_values(array_unique($droppedFields)));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $baseState
     */
    private function validateBaseState(
        AbstractTable $table,
        TableConfig $config,
        array $baseState,
        Request $request,
    ): TableQueryState {
        try {
            return $this->requestValidator->validateQueryStateArray(
                $table,
                (clone $config)->strictApiValidation(false),
                $baseState,
                $request,
            );
        } catch (ValidationException) {
            return $this->requestValidator->validateQueryStateArray(
                $table,
                (clone $config)->strictApiValidation(false),
                [],
                $request,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $patch
     * @param  array<string, mixed>  $baseState
     * @param  array<string, list<string>>  $errors
     * @param  list<string>  $droppedFields
     *
     * @internal
     */
    public static function stripFailingFieldsFromPatch(
        array &$patch,
        array &$baseState,
        array $errors,
        array &$droppedFields,
        string $dropPrefix = '',
        string $filtersDropKey = 'filters',
    ): bool {
        return self::stripFailingFields($patch, $baseState, $errors, $droppedFields, $dropPrefix, $filtersDropKey);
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
     *
     * @internal
     */
    public static function stripFailingFields(
        array &$patch,
        array &$baseState,
        array $errors,
        array &$droppedFields,
        string $dropPrefix = '',
        string $filtersDropKey = 'filters',
    ): bool {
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
                    $droppedFields[] = "{$dropPrefix}{$filtersDropKey}.{$fKey}";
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
                    $droppedFields[] = is_string($col) && $col !== '' ? "{$dropPrefix}sort.{$col}" : "{$dropPrefix}sort";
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
                    $droppedFields[] = is_string($preset) && $preset !== '' ? "{$dropPrefix}filter_presets.{$preset}" : "{$dropPrefix}filter_presets";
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
                $dropKey = $rootKey === 'filters' ? $filtersDropKey : $rootKey;
                $droppedFields[] = "{$dropPrefix}{$dropKey}";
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
                    $droppedFields[] = "{$dropPrefix}{$filtersDropKey}.{$lastKey}";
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
                        $droppedFields[] = is_string($col) && $col !== '' ? "{$dropPrefix}sort.{$col}" : "{$dropPrefix}sort";
                    } else {
                        unset($patch['sort']);
                        $droppedFields[] = "{$dropPrefix}sort";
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
                    $droppedFields[] = is_string($removed) && $removed !== '' ? "{$dropPrefix}filter_presets.{$removed}" : "{$dropPrefix}filter_presets";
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
     * @param  array<string, mixed>  $lookups
     * @return list<array{type: string, key: string, label: string, value_label: string}>
     */
    public static function buildChipsForPatch(array $patch, array $lookups): array
    {
        $filtersByKey = $lookups['filtersByKey'] ?? [];
        $colLabels = $lookups['colLabels'] ?? [];
        $tabLabels = $lookups['tabLabels'] ?? [];
        $presetLabels = $lookups['presetLabels'] ?? [];
        $groupLabels = $lookups['groupLabels'] ?? [];
        $modeLabels = $lookups['modeLabels'] ?? [];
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
                    'value_label' => self::formatFilterChipValue($schema, $filterValue),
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
     * Sanitize untrusted driver ui_patch against live capability gates, exposed columns, and ColumnPreferences::reconcile().
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawUiPatch
     * @param  array<string, mixed>  $currentUiState
     * @param  array<string, string>  $colLabels
     * @param  array<string, string>  $columnSetLabels
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     * @return array<string, mixed>
     */
    private function sanitizeUiPatch(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        array $rawUiPatch,
        array $currentUiState,
        Request $request,
        array &$colLabels,
        array &$columnSetLabels,
        array &$droppedFields,
        array &$ambiguities,
    ): array {
        if ($rawUiPatch === []) {
            return [];
        }

        $columnVisibilityEnabled = $schema->columnVisibilityEnabled
            && $aiConfig->allowsColumnVisibility()
            && $config->allowsColumnVisibility();

        $baseLayout = $aiConfig->allowsQuery() && $aiConfig->allowsColumnLayout();
        $layoutCapabilities = [
            'ordering' => $baseLayout && ($schema->columnLayoutCapabilities['ordering'] ?? false) && $config->allowsColumnOrdering(),
            'pinning' => $baseLayout && ($schema->columnLayoutCapabilities['pinning'] ?? false) && $config->allowsColumnPinning(),
            'density' => $baseLayout && ($schema->columnLayoutCapabilities['density'] ?? false) && $config->allowsDensityToggle(),
            'wrap' => $baseLayout && ($schema->columnLayoutCapabilities['wrap'] ?? false) && $config->allowsWrapToggle(),
        ];
        $anyLayoutCapability = $layoutCapabilities['ordering']
            || $layoutCapabilities['pinning']
            || $layoutCapabilities['density']
            || $layoutCapabilities['wrap'];

        $hasOnlyVisibilityKeys = true;
        foreach (array_keys($rawUiPatch) as $rawKey) {
            $key = (string) $rawKey;

            if (self::isPrototypePollutionKey($key) || ! in_array($key, self::VISIBILITY_UI_PATCH_KEYS, true)) {
                $hasOnlyVisibilityKeys = false;

                break;
            }
        }

        if (! $columnVisibilityEnabled && $hasOnlyVisibilityKeys) {
            $droppedFields[] = 'ui_patch';

            return [];
        }

        $exposedColumnsByKey = [];
        foreach ($schema->columns as $col) {
            $colKey = is_string($col['key'] ?? null) ? $col['key'] : '';
            if ($colKey !== '' && ! self::isPrototypePollutionKey($colKey)) {
                $exposedColumnsByKey[$colKey] = true;
            }
        }

        $toggleableColumnsByKey = [];
        if ($columnVisibilityEnabled) {
            foreach ($schema->toggleableColumns as $col) {
                $colKey = is_string($col['key'] ?? null) ? $col['key'] : '';
                if ($colKey !== '') {
                    $toggleableColumnsByKey[$colKey] = true;
                    if (! isset($colLabels[$colKey]) && is_string($col['label'] ?? null)) {
                        $colLabels[$colKey] = $col['label'];
                    }
                }
            }
        }

        $columnSetsByKey = [];
        if ($columnVisibilityEnabled) {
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
        }

        $tableVisibleColumns = [];
        $visibleByKey = [];
        $orderableColumnsByKey = [];
        $pinnableColumnsByKey = [];

        if ($anyLayoutCapability) {
            $builder = TableBuilder::resolve($table, $config, $request);
            $tableVisibleColumns = array_values(array_filter(
                $builder->columns(),
                static fn (Column $column): bool => $column->isVisible($request),
            ));

            foreach ($tableVisibleColumns as $column) {
                $visibleByKey[$column->getKey()] = $column;
            }

            foreach ($schema->orderableColumns as $colKey) {
                if (! is_string($colKey) || ! isset($exposedColumnsByKey[$colKey])) {
                    continue;
                }
                if (isset($visibleByKey[$colKey]) && ($visibleByKey[$colKey]->getMeta()['locked'] ?? false) === true) {
                    continue;
                }
                $orderableColumnsByKey[$colKey] = true;
            }

            foreach ($schema->pinnableColumns as $colKey) {
                if (! is_string($colKey) || ! isset($exposedColumnsByKey[$colKey])) {
                    continue;
                }
                if (isset($visibleByKey[$colKey]) && ! $visibleByKey[$colKey]->isPinnable()) {
                    continue;
                }
                $pinnableColumnsByKey[$colKey] = true;
            }
        }

        $maxCols = count($schema->columns);

        $resetLayout = false;
        $columnOrder = null;
        $moveFirst = null;
        $moveLast = null;
        $pinLeft = null;
        $pinRight = null;
        $unpinColumns = null;
        $density = null;
        $wrap = null;
        $columnWrap = null;

        foreach ($rawUiPatch as $rawKey => $value) {
            $key = (string) $rawKey;

            if (self::isPrototypePollutionKey($key) || ! in_array($key, self::ALLOWED_UI_PATCH_KEYS, true)) {
                $droppedFields[] = "ui_patch.{$key}";

                continue;
            }

            if (in_array($key, self::VISIBILITY_UI_PATCH_KEYS, true)) {
                if (! $columnVisibilityEnabled && $value !== null && $value !== [] && $value !== '') {
                    $droppedFields[] = "ui_patch.{$key}";
                }

                continue;
            }

            if ($key === 'reset_layout') {
                if (! $anyLayoutCapability) {
                    if ($value !== false && $value !== null) {
                        $droppedFields[] = 'ui_patch.reset_layout';
                    }

                    continue;
                }

                if ($value === false || $value === null) {
                    continue;
                }

                if (! is_bool($value)) {
                    $droppedFields[] = 'ui_patch.reset_layout';

                    continue;
                }

                $resetLayout = true;

                continue;
            }

            if (in_array($key, ['column_order', 'move_columns_first', 'move_columns_last'], true)) {
                if (! $layoutCapabilities['ordering']) {
                    if ($value !== null && $value !== []) {
                        $droppedFields[] = "ui_patch.{$key}";
                    }

                    continue;
                }

                $sanitizedList = $this->sanitizeUiColumnList($key, $value, $orderableColumnsByKey, $maxCols, $droppedFields);

                if ($key === 'column_order') {
                    $columnOrder = $sanitizedList;
                } elseif ($key === 'move_columns_first') {
                    $moveFirst = $sanitizedList;
                } else {
                    $moveLast = $sanitizedList;
                }

                continue;
            }

            if (in_array($key, ['pin_left', 'pin_right', 'unpin_columns'], true)) {
                if (! $layoutCapabilities['pinning']) {
                    if ($value !== null && $value !== []) {
                        $droppedFields[] = "ui_patch.{$key}";
                    }

                    continue;
                }

                $sanitizedList = $this->sanitizeUiColumnList($key, $value, $pinnableColumnsByKey, $maxCols, $droppedFields);

                if ($key === 'pin_left') {
                    $pinLeft = $sanitizedList;
                } elseif ($key === 'pin_right') {
                    $pinRight = $sanitizedList;
                } else {
                    $unpinColumns = $sanitizedList;
                }

                continue;
            }

            if ($key === 'density') {
                if (! $layoutCapabilities['density']) {
                    if ($value !== null && $value !== '') {
                        $droppedFields[] = 'ui_patch.density';
                    }

                    continue;
                }

                if ($value === null || $value === '') {
                    continue;
                }

                if (! is_string($value)) {
                    $droppedFields[] = 'ui_patch.density';

                    continue;
                }

                $enum = TableDensity::tryFrom(strtolower(trim($value)));

                if ($enum === null) {
                    $droppedFields[] = 'ui_patch.density';

                    continue;
                }

                $density = $enum->value;

                continue;
            }

            if ($key === 'wrap') {
                if (! $layoutCapabilities['wrap']) {
                    if ($value !== null && $value !== '') {
                        $droppedFields[] = 'ui_patch.wrap';
                    }

                    continue;
                }

                if ($value === null || $value === '') {
                    continue;
                }

                if (! is_string($value)) {
                    $droppedFields[] = 'ui_patch.wrap';

                    continue;
                }

                $enum = WrapMode::tryFrom(strtolower(trim($value)));

                if ($enum === null) {
                    $droppedFields[] = 'ui_patch.wrap';

                    continue;
                }

                $wrap = $enum->value;

                continue;
            }

            if ($key === 'column_wrap') {
                if (! $layoutCapabilities['wrap']) {
                    if ($value !== null && $value !== []) {
                        $droppedFields[] = 'ui_patch.column_wrap';
                    }

                    continue;
                }

                if ($value === null || $value === []) {
                    continue;
                }

                if (! is_array($value) || array_is_list($value)) {
                    $droppedFields[] = 'ui_patch.column_wrap';

                    continue;
                }

                $sanitizedWrapMap = [];

                foreach ($value as $rawColKey => $rawMode) {
                    $colKey = (string) $rawColKey;

                    if (! is_string($rawColKey) || self::isPrototypePollutionKey($rawColKey) || ! isset($exposedColumnsByKey[$colKey])) {
                        $droppedFields[] = "ui_patch.column_wrap.{$colKey}";

                        continue;
                    }

                    if (! is_string($rawMode)) {
                        $droppedFields[] = "ui_patch.column_wrap.{$colKey}";

                        continue;
                    }

                    $modeEnum = WrapMode::tryFrom(strtolower(trim($rawMode)));

                    if ($modeEnum === null) {
                        $droppedFields[] = "ui_patch.column_wrap.{$colKey}";

                        continue;
                    }

                    if ($maxCols > 0 && count($sanitizedWrapMap) >= $maxCols) {
                        $droppedFields[] = "ui_patch.column_wrap.{$colKey}";

                        continue;
                    }

                    $sanitizedWrapMap[$colKey] = $modeEnum->value;
                }

                if ($sanitizedWrapMap !== []) {
                    $columnWrap = $sanitizedWrapMap;
                }
            }
        }

        // Visibility sanitization: column_set -> visible_columns -> show_columns -> hide_columns.
        $columnSet = null;
        $visibleColumnsPatch = null;
        $showColumns = null;
        $hideColumns = null;

        if ($columnVisibilityEnabled) {
            if (array_key_exists('column_set', $rawUiPatch)) {
                $setVal = $rawUiPatch['column_set'];

                if ($setVal !== null && $setVal !== '') {
                    if (is_array($setVal) && self::hasPrototypePollutionKeys($setVal)) {
                        $droppedFields[] = 'ui_patch.column_set';
                    } elseif (! is_string($setVal) || self::isPrototypePollutionKey($setVal) || ! isset($columnSetsByKey[$setVal])) {
                        $droppedFields[] = 'ui_patch.column_set';
                    } else {
                        $columnSet = $setVal;
                    }
                }
            }

            if (array_key_exists('visible_columns', $rawUiPatch) && $rawUiPatch['visible_columns'] !== null) {
                if ($columnSet !== null) {
                    $droppedFields[] = 'ui_patch.visible_columns';
                } else {
                    $visibleColumnsPatch = $this->sanitizeUiColumnList(
                        field: 'visible_columns',
                        rawValue: $rawUiPatch['visible_columns'],
                        allowedKeys: $exposedColumnsByKey,
                        maxCount: $maxCols,
                        droppedFields: $droppedFields,
                        dropEmptyArray: true,
                        requireList: false,
                    );
                }
            }

            if (array_key_exists('show_columns', $rawUiPatch) && $rawUiPatch['show_columns'] !== null) {
                $showColumns = $this->sanitizeUiColumnList(
                    field: 'show_columns',
                    rawValue: $rawUiPatch['show_columns'],
                    allowedKeys: $toggleableColumnsByKey,
                    maxCount: $maxCols,
                    droppedFields: $droppedFields,
                    dropEmptyArray: false,
                    requireList: false,
                );
            }

            if (array_key_exists('hide_columns', $rawUiPatch) && $rawUiPatch['hide_columns'] !== null) {
                $hideColumns = $this->sanitizeUiColumnList(
                    field: 'hide_columns',
                    rawValue: $rawUiPatch['hide_columns'],
                    allowedKeys: $toggleableColumnsByKey,
                    maxCount: $maxCols,
                    droppedFields: $droppedFields,
                    dropEmptyArray: false,
                    requireList: false,
                );
            }

            // Visibility conflict resolution: show_columns takes precedence over hide_columns.
            if ($showColumns !== null && $hideColumns !== null) {
                $showLookup = array_flip($showColumns);
                $filteredHide = [];

                foreach ($hideColumns as $colKey) {
                    if (isset($showLookup[$colKey])) {
                        $droppedFields[] = "ui_patch.hide_columns.{$colKey}";

                        continue;
                    }

                    $filteredHide[] = $colKey;
                }

                $hideColumns = $filteredHide !== [] ? $filteredHide : null;
            }

            $visibilityPatch = [];
            if ($columnSet !== null) {
                $visibilityPatch['column_set'] = $columnSet;
            }
            if ($visibleColumnsPatch !== null) {
                $visibilityPatch['visible_columns'] = $visibleColumnsPatch;
            }
            if ($showColumns !== null) {
                $visibilityPatch['show_columns'] = $showColumns;
            }
            if ($hideColumns !== null) {
                $visibilityPatch['hide_columns'] = $hideColumns;
            }

            // Minimum-1-visible-column guard.
            if ($visibilityPatch !== []
                && $schema->columns !== []
                && $this->simulateVisibleColumnCount($schema, $visibilityPatch, $currentUiState, $toggleableColumnsByKey, $columnSetsByKey) === 0
            ) {
                if ($hideColumns !== null) {
                    $hideColumns = null;
                    $droppedFields[] = 'ui_patch.hide_columns';
                } elseif ($visibleColumnsPatch !== null) {
                    $visibleColumnsPatch = null;
                    $droppedFields[] = 'ui_patch.visible_columns';
                }

                $ambiguities[] = (string) trans('tabula::tabula.ai.min_visible_column_ambiguity');
            }
        }

        // Ordering conflict resolution: column_order beats move_columns_first/last; move_columns_first beats move_columns_last.
        if ($columnOrder !== null) {
            if ($moveFirst !== null) {
                $droppedFields[] = 'ui_patch.move_columns_first';
                $moveFirst = null;
            }

            if ($moveLast !== null) {
                $droppedFields[] = 'ui_patch.move_columns_last';
                $moveLast = null;
            }
        } elseif ($moveFirst !== null && $moveLast !== null) {
            $firstSet = array_flip($moveFirst);
            $filteredLast = [];

            foreach ($moveLast as $colKey) {
                if (isset($firstSet[$colKey])) {
                    $droppedFields[] = "ui_patch.move_columns_last.{$colKey}";

                    continue;
                }

                $filteredLast[] = $colKey;
            }

            $moveLast = $filteredLast !== [] ? $filteredLast : null;
        }

        // Pinning conflict resolution: pin_left beats pin_right; pin_left/pin_right beat unpin_columns.
        if ($pinLeft !== null && $pinRight !== null) {
            $leftSet = array_flip($pinLeft);
            $filteredRight = [];

            foreach ($pinRight as $colKey) {
                if (isset($leftSet[$colKey])) {
                    $droppedFields[] = "ui_patch.pin_right.{$colKey}";

                    continue;
                }

                $filteredRight[] = $colKey;
            }

            $pinRight = $filteredRight !== [] ? $filteredRight : null;
        }

        if ($unpinColumns !== null && ($pinLeft !== null || $pinRight !== null)) {
            $pinnedSet = array_flip(array_merge($pinLeft ?? [], $pinRight ?? []));
            $filteredUnpin = [];

            foreach ($unpinColumns as $colKey) {
                if (isset($pinnedSet[$colKey])) {
                    $droppedFields[] = "ui_patch.unpin_columns.{$colKey}";

                    continue;
                }

                $filteredUnpin[] = $colKey;
            }

            $unpinColumns = $filteredUnpin !== [] ? $filteredUnpin : null;
        }

        $uiPatch = [];

        if ($columnSet !== null) {
            $uiPatch['column_set'] = $columnSet;
        }
        if ($visibleColumnsPatch !== null) {
            $uiPatch['visible_columns'] = $visibleColumnsPatch;
        }
        if ($showColumns !== null) {
            $uiPatch['show_columns'] = $showColumns;
        }
        if ($hideColumns !== null) {
            $uiPatch['hide_columns'] = $hideColumns;
        }
        if ($resetLayout) {
            $uiPatch['reset_layout'] = true;
        }
        if ($columnOrder !== null) {
            $uiPatch['column_order'] = $columnOrder;
        }
        if ($moveFirst !== null) {
            $uiPatch['move_columns_first'] = $moveFirst;
        }
        if ($moveLast !== null) {
            $uiPatch['move_columns_last'] = $moveLast;
        }
        if ($pinLeft !== null) {
            $uiPatch['pin_left'] = $pinLeft;
        }
        if ($pinRight !== null) {
            $uiPatch['pin_right'] = $pinRight;
        }
        if ($unpinColumns !== null) {
            $uiPatch['unpin_columns'] = $unpinColumns;
        }
        if ($density !== null) {
            $uiPatch['density'] = $density;
        }
        if ($wrap !== null) {
            $uiPatch['wrap'] = $wrap;
        }
        if ($columnWrap !== null) {
            $uiPatch['column_wrap'] = $columnWrap;
        }

        $hasPrefsBackedField = $resetLayout
            || $columnOrder !== null
            || $moveFirst !== null
            || $moveLast !== null
            || $pinLeft !== null
            || $pinRight !== null
            || $unpinColumns !== null
            || $density !== null;

        if ($hasPrefsBackedField && $anyLayoutCapability) {
            $this->verifyReconciledPreferences(
                table: $table,
                config: $config,
                visibleColumns: $tableVisibleColumns,
                visibleByKey: $visibleByKey,
                layoutCapabilities: $layoutCapabilities,
                columnSetsByKey: $columnSetsByKey,
                uiPatch: $uiPatch,
                currentUiState: $currentUiState,
            );
        }

        return $uiPatch;
    }

    /**
     * @param  array<string, true>  $allowedKeys
     * @param  list<string>  $droppedFields
     * @return list<string>|null
     */
    private function sanitizeUiColumnList(
        string $field,
        mixed $rawValue,
        array $allowedKeys,
        int $maxCount,
        array &$droppedFields,
        bool $dropEmptyArray = false,
        bool $requireList = true,
    ): ?array {
        if ($rawValue === null) {
            return null;
        }

        if (! is_array($rawValue) || ($requireList && (! array_is_list($rawValue) || self::hasPrototypePollutionKeys($rawValue)))) {
            $droppedFields[] = "ui_patch.{$field}";

            return null;
        }

        if ($rawValue === []) {
            if ($dropEmptyArray) {
                $droppedFields[] = "ui_patch.{$field}";
            }

            return null;
        }

        $valid = [];
        $seen = [];

        foreach ($rawValue as $itemKey => $item) {
            if (self::isPrototypePollutionKey($itemKey)) {
                $droppedFields[] = "ui_patch.{$field}.{$itemKey}";

                continue;
            }

            if (is_array($item) && self::hasPrototypePollutionKeys($item)) {
                $droppedFields[] = "ui_patch.{$field}";

                continue;
            }

            if (! is_string($item) || $item === '' || self::isPrototypePollutionKey($item) || ! isset($allowedKeys[$item])) {
                $suffix = is_scalar($item) && (string) $item !== '' ? '.'.(string) $item : '';
                $droppedFields[] = "ui_patch.{$field}{$suffix}";

                continue;
            }

            if (isset($seen[$item])) {
                continue;
            }

            if ($maxCount > 0 && count($valid) >= $maxCount) {
                $droppedFields[] = "ui_patch.{$field}.{$item}";

                continue;
            }

            $seen[$item] = true;
            $valid[] = $item;
        }

        return $valid !== [] ? $valid : null;
    }

    /**
     * @param  array<string, mixed>  $uiPatch
     * @param  array<string, mixed>  $currentUiState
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
     * Authoritative ColumnPreferences::reconcile() verification ensuring 0 lost columns, preserved locked positions, and valid pins.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  array<string, Column<mixed>>  $visibleByKey
     * @param  array{ordering: bool, pinning: bool, density: bool, wrap: bool}  $layoutCapabilities
     * @param  array<string, list<string>>  $columnSetsByKey
     * @param  array<string, mixed>  $uiPatch
     * @param  array<string, mixed>  $currentUiState
     */
    private function verifyReconciledPreferences(
        AbstractTable $table,
        TableConfig $config,
        array $visibleColumns,
        array $visibleByKey,
        array $layoutCapabilities,
        array $columnSetsByKey,
        array &$uiPatch,
        array $currentUiState,
    ): void {
        $prefsInput = [
            'density' => $currentUiState['density'] ?? null,
            'columns' => [
                'order' => is_array($currentUiState['column_order'] ?? null) ? $currentUiState['column_order'] : [],
                'pinned' => is_array($currentUiState['column_pinning'] ?? null)
                    ? $currentUiState['column_pinning']
                    : ['left' => [], 'right' => []],
            ],
        ];

        $basePrefs = ColumnPreferences::fromArray($prefsInput, $table->schemaVersion())
            ->reconcile($visibleColumns, $table, $config);

        if (($uiPatch['reset_layout'] ?? false) === true) {
            $defaults = ColumnPreferences::defaults($visibleColumns, $config, $table->schemaVersion());
            $order = $layoutCapabilities['ordering'] ? $defaults->order : $basePrefs->order;
            $pinned = $layoutCapabilities['pinning'] ? $defaults->pinned : $basePrefs->pinned;
            $density = $layoutCapabilities['density'] ? $defaults->density : $basePrefs->density;
        } else {
            $order = $basePrefs->order;
            $pinned = $basePrefs->pinned;
            $density = $basePrefs->density;
        }

        if (isset($uiPatch['column_set']) && is_string($uiPatch['column_set']) && isset($columnSetsByKey[$uiPatch['column_set']])) {
            $order = $this->mergeColumnOrder($columnSetsByKey[$uiPatch['column_set']], $order);
        }

        $lockedAt = [];
        $unlockedBaseOrder = [];

        foreach ($order as $idx => $colKey) {
            if (isset($visibleByKey[$colKey]) && ($visibleByKey[$colKey]->getMeta()['locked'] ?? false) === true) {
                $lockedAt[$idx] = $colKey;
            } else {
                $unlockedBaseOrder[] = $colKey;
            }
        }

        if (isset($uiPatch['column_order']) && is_array($uiPatch['column_order'])) {
            $reorderedUnlocked = $this->mergeColumnOrder($uiPatch['column_order'], $unlockedBaseOrder);
            $order = $this->reinsertLockedColumns($reorderedUnlocked, $lockedAt, count($order));
        } elseif (isset($uiPatch['move_columns_first']) || isset($uiPatch['move_columns_last'])) {
            /** @var list<string> $first */
            $first = is_array($uiPatch['move_columns_first'] ?? null) ? $uiPatch['move_columns_first'] : [];
            /** @var list<string> $last */
            $last = is_array($uiPatch['move_columns_last'] ?? null) ? $uiPatch['move_columns_last'] : [];
            $firstSet = array_flip($first);
            $lastSet = array_flip($last);
            $middle = array_values(array_filter(
                $unlockedBaseOrder,
                static fn (string $k): bool => ! isset($firstSet[$k]) && ! isset($lastSet[$k]),
            ));
            $reorderedUnlocked = array_values([...$first, ...$middle, ...$last]);
            $order = $this->reinsertLockedColumns($reorderedUnlocked, $lockedAt, count($order));
        }

        $removePinSet = array_flip(array_merge(
            is_array($uiPatch['unpin_columns'] ?? null) ? $uiPatch['unpin_columns'] : [],
            is_array($uiPatch['pin_left'] ?? null) ? $uiPatch['pin_left'] : [],
            is_array($uiPatch['pin_right'] ?? null) ? $uiPatch['pin_right'] : [],
        ));

        $left = array_values(array_filter(
            $pinned['left'],
            static fn (string $k): bool => ! isset($removePinSet[$k]),
        ));
        $right = array_values(array_filter(
            $pinned['right'],
            static fn (string $k): bool => ! isset($removePinSet[$k]),
        ));

        foreach (is_array($uiPatch['pin_left'] ?? null) ? $uiPatch['pin_left'] : [] as $colKey) {
            if (! in_array($colKey, $left, true)) {
                $left[] = $colKey;
            }
        }

        foreach (is_array($uiPatch['pin_right'] ?? null) ? $uiPatch['pin_right'] : [] as $colKey) {
            if (! in_array($colKey, $left, true) && ! in_array($colKey, $right, true)) {
                $right[] = $colKey;
            }
        }

        if (is_string($uiPatch['density'] ?? null)) {
            $density = $uiPatch['density'];
        }

        $candidate = new ColumnPreferences(
            schemaVersion: $table->schemaVersion(),
            density: $density,
            perPage: $basePrefs->perPage,
            visible: $basePrefs->visible,
            order: $order,
            pinned: ['left' => $left, 'right' => $right],
            widths: $basePrefs->widths,
        );

        $reconciled = $candidate->reconcile($visibleColumns, $table, $config);

        $visibleCount = count($visibleColumns);
        if (count($reconciled->order) !== $visibleCount || count(array_unique($reconciled->order)) !== $visibleCount) {
            unset($uiPatch['column_order'], $uiPatch['move_columns_first'], $uiPatch['move_columns_last']);
        }

        $leftSet = array_flip($reconciled->pinned['left']);
        foreach ($reconciled->pinned['left'] as $colKey) {
            if (! isset($visibleByKey[$colKey]) || ! $visibleByKey[$colKey]->isPinnable()) {
                unset($uiPatch['pin_left']);

                break;
            }
        }

        foreach ($reconciled->pinned['right'] as $colKey) {
            if (! isset($visibleByKey[$colKey]) || ! $visibleByKey[$colKey]->isPinnable() || isset($leftSet[$colKey])) {
                unset($uiPatch['pin_right']);

                break;
            }
        }
    }

    /**
     * @param  list<string>  $preferredOrder
     * @param  list<string>  $baseKeys
     * @return list<string>
     */
    private function mergeColumnOrder(array $preferredOrder, array $baseKeys): array
    {
        $allowedSet = array_flip($baseKeys);
        $ordered = [];
        $seen = [];

        foreach ($preferredOrder as $colKey) {
            if (isset($allowedSet[$colKey]) && ! isset($seen[$colKey])) {
                $seen[$colKey] = true;
                $ordered[] = $colKey;
            }
        }

        foreach ($baseKeys as $colKey) {
            if (! isset($seen[$colKey])) {
                $seen[$colKey] = true;
                $ordered[] = $colKey;
            }
        }

        return $ordered;
    }

    /**
     * @param  list<string>  $unlockedOrder
     * @param  array<int, string>  $lockedAt
     * @return list<string>
     */
    private function reinsertLockedColumns(array $unlockedOrder, array $lockedAt, int $totalCount): array
    {
        if ($lockedAt === []) {
            return $unlockedOrder;
        }

        $result = [];
        $unlockedIdx = 0;
        $unlockedCount = count($unlockedOrder);

        for ($i = 0; $i < $totalCount; $i++) {
            if (isset($lockedAt[$i])) {
                $result[] = $lockedAt[$i];
            } elseif ($unlockedIdx < $unlockedCount) {
                $result[] = $unlockedOrder[$unlockedIdx++];
            }
        }

        while ($unlockedIdx < $unlockedCount) {
            $result[] = $unlockedOrder[$unlockedIdx++];
        }

        return $result;
    }

    /**
     * Build deterministic preview chips for sanitized ui_patch fields.
     *
     * @param  array<string, mixed>  $uiPatch
     * @param  array<string, string>  $colLabels
     * @param  array<string, string>  $columnSetLabels
     * @return list<array{type: string, key: string, label: string, value_label: string}>
     */
    private function buildUiAppliedChips(
        array $uiPatch,
        array $colLabels,
        array $columnSetLabels = [],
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
            $chips[] = [
                'type' => 'visible_columns',
                'key' => 'visible_columns',
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_visible_columns'), 120),
                'value_label' => $this->sanitizeText($this->formatColumnListChipValue($uiPatch['visible_columns'], $colLabels), 200),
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

        if (($uiPatch['reset_layout'] ?? false) === true) {
            $chips[] = [
                'type' => 'reset_layout',
                'key' => 'reset_layout',
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_layout'), 120),
                'value_label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_reset_layout_value'), 200),
            ];
        }

        if (isset($uiPatch['column_order']) && is_array($uiPatch['column_order'])) {
            $chips[] = [
                'type' => 'column_order',
                'key' => 'column_order',
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_order'), 120),
                'value_label' => $this->sanitizeText($this->formatColumnListChipValue($uiPatch['column_order'], $colLabels), 200),
            ];
        } elseif (isset($uiPatch['move_columns_first']) || isset($uiPatch['move_columns_last'])) {
            if (isset($uiPatch['move_columns_first']) && is_array($uiPatch['move_columns_first'])) {
                $chips[] = [
                    'type' => 'move_columns_first',
                    'key' => 'move_columns_first',
                    'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_move_first'), 120),
                    'value_label' => $this->sanitizeText($this->formatColumnListChipValue($uiPatch['move_columns_first'], $colLabels), 200),
                ];
            }

            if (isset($uiPatch['move_columns_last']) && is_array($uiPatch['move_columns_last'])) {
                $chips[] = [
                    'type' => 'move_columns_last',
                    'key' => 'move_columns_last',
                    'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_move_last'), 120),
                    'value_label' => $this->sanitizeText($this->formatColumnListChipValue($uiPatch['move_columns_last'], $colLabels), 200),
                ];
            }
        }

        if (isset($uiPatch['pin_left']) && is_array($uiPatch['pin_left'])) {
            foreach ($uiPatch['pin_left'] as $colKey) {
                $chips[] = [
                    'type' => 'pin_left',
                    'key' => (string) $colKey,
                    'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_pin_left'), 120),
                    'value_label' => $this->sanitizeText($colLabels[$colKey] ?? Str::headline((string) $colKey), 200),
                ];
            }
        }

        if (isset($uiPatch['pin_right']) && is_array($uiPatch['pin_right'])) {
            foreach ($uiPatch['pin_right'] as $colKey) {
                $chips[] = [
                    'type' => 'pin_right',
                    'key' => (string) $colKey,
                    'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_pin_right'), 120),
                    'value_label' => $this->sanitizeText($colLabels[$colKey] ?? Str::headline((string) $colKey), 200),
                ];
            }
        }

        if (isset($uiPatch['unpin_columns']) && is_array($uiPatch['unpin_columns'])) {
            foreach ($uiPatch['unpin_columns'] as $colKey) {
                $chips[] = [
                    'type' => 'unpin_column',
                    'key' => (string) $colKey,
                    'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_unpin'), 120),
                    'value_label' => $this->sanitizeText($colLabels[$colKey] ?? Str::headline((string) $colKey), 200),
                ];
            }
        }

        if (isset($uiPatch['density']) && is_string($uiPatch['density'])) {
            $densityValue = $uiPatch['density'];
            $chips[] = [
                'type' => 'density',
                'key' => $densityValue,
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_density'), 120),
                'value_label' => $this->sanitizeText((string) trans("tabula::tabula.columns.densities.{$densityValue}"), 200),
            ];
        }

        if (isset($uiPatch['wrap']) && is_string($uiPatch['wrap'])) {
            $wrapValue = $uiPatch['wrap'];
            $chips[] = [
                'type' => 'wrap',
                'key' => $wrapValue,
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_wrap'), 120),
                'value_label' => $this->sanitizeText((string) trans("tabula::tabula.ai.wrap_modes.{$wrapValue}"), 200),
            ];
        }

        if (isset($uiPatch['column_wrap']) && is_array($uiPatch['column_wrap'])) {
            foreach ($uiPatch['column_wrap'] as $colKey => $modeValue) {
                $strKey = (string) $colKey;
                $strMode = (string) $modeValue;
                $chips[] = [
                    'type' => 'column_wrap',
                    'key' => $strKey,
                    'label' => $this->sanitizeText((string) trans("tabula::tabula.ai.wrap_modes.{$strMode}"), 120),
                    'value_label' => $this->sanitizeText($colLabels[$strKey] ?? Str::headline($strKey), 200),
                ];
            }
        }

        return $chips;
    }

    /**
     * @param  array<mixed>  $columnKeys
     * @param  array<string, string>  $colLabels
     */
    private function formatColumnListChipValue(array $columnKeys, array $colLabels): string
    {
        $labels = [];

        foreach ($columnKeys as $colKey) {
            $strKey = (string) $colKey;
            $labels[] = $this->sanitizeText($colLabels[$strKey] ?? Str::headline($strKey), 80);
        }

        if (count($labels) <= 4) {
            return implode(', ', $labels);
        }

        $head = array_slice($labels, 0, 4);
        $remaining = count($labels) - 4;

        return implode(', ', $head)." +{$remaining}";
    }

    /**
     * @param  array<string, mixed>  $schema
     *
     * @internal
     */
    public static function formatFilterChipValue(array $schema, mixed $value): string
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
            $count = self::countQueryBuilderLeaves($value);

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
    private static function countQueryBuilderLeaves(array $node): int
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
                $count += self::countQueryBuilderLeaves($child);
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
    private static function queryBuilderNodeHasDisallowedField(array $node, array $allowedFieldKeys): bool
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
                if (self::queryBuilderNodeHasDisallowedField($child, $allowedFieldKeys)) {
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
     * @return array{
     *     filtersByKey: array<string, array<string, mixed>>,
     *     qbAllowedFields: array<string, array<string, true>>,
     * }
     *
     * @internal
     */
    public static function buildFilterSchemaMaps(AiTableSchema $schema): array
    {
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

        return [
            'filtersByKey' => $filtersByKey,
            'qbAllowedFields' => $qbAllowedFields,
        ];
    }

    /**
     * @param  array<mixed>  $value
     * @param  array<string, array<string, mixed>>  $filtersByKey
     * @param  array<string, array<string, true>>  $qbAllowedFields
     * @param  array<string, mixed>  $currentFilters
     * @param  list<string>  $droppedFields
     * @return array<string, mixed>
     *
     * @internal
     */
    public static function sanitizeFilterPatch(
        array $value,
        array $filtersByKey,
        array $qbAllowedFields,
        array $currentFilters,
        string $mergeMode,
        array &$droppedFields,
        string $dropPrefix = 'filters',
    ): array {
        $sanitizedFilters = [];

        foreach ($value as $rawFilterKey => $filterValue) {
            $filterKey = (string) $rawFilterKey;

            if (self::isPrototypePollutionKey($filterKey) || (is_array($filterValue) && self::hasPrototypePollutionKeys($filterValue))) {
                $droppedFields[] = "{$dropPrefix}.{$filterKey}";

                continue;
            }

            if (! isset($filtersByKey[$filterKey])) {
                $droppedFields[] = "{$dropPrefix}.{$filterKey}";

                continue;
            }

            if (($filtersByKey[$filterKey]['type'] ?? null) === 'query_builder' && is_array($filterValue)) {
                if (self::queryBuilderNodeHasDisallowedField($filterValue, $qbAllowedFields[$filterKey] ?? [])) {
                    $droppedFields[] = "{$dropPrefix}.{$filterKey}";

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

        return $sanitizedFilters;
    }

    /**
     * @param  array<mixed>  $value
     * @param  array<string, int>  $sortableSet
     * @param  list<string>  $droppedFields
     * @return list<array{column: string, direction: 'asc'|'desc'}>
     *
     * @internal
     */
    public static function sanitizeSortClauses(
        array $value,
        array $sortableSet,
        int $maxSortColumns,
        array &$droppedFields,
        string $dropPrefix = 'sort',
    ): array {
        $validSorts = [];
        $seenCols = [];

        foreach ($value as $entry) {
            if (! is_array($entry)) {
                $droppedFields[] = $dropPrefix;

                continue;
            }

            $col = $entry['column'] ?? null;
            $dir = $entry['direction'] ?? 'asc';

            if (! is_string($col) || $col === '' || ! isset($sortableSet[$col])) {
                $suffix = is_scalar($col) && (string) $col !== '' ? '.'.(string) $col : '';
                $droppedFields[] = "{$dropPrefix}{$suffix}";

                continue;
            }

            if (! is_string($dir) || ! in_array(strtolower($dir), ['asc', 'desc'], true)) {
                $droppedFields[] = "{$dropPrefix}.{$col}";

                continue;
            }

            if (isset($seenCols[$col])) {
                continue;
            }

            if (count($validSorts) >= $maxSortColumns) {
                $droppedFields[] = "{$dropPrefix}.{$col}";

                continue;
            }

            $seenCols[$col] = true;
            $validSorts[] = [
                'column' => $col,
                'direction' => strtolower($dir) === 'desc' ? 'desc' : 'asc',
            ];
        }

        return $validSorts;
    }

    /**
     * @param  array<mixed>  $value
     * @param  array<string, string>  $presetLabels
     * @param  list<string>  $droppedFields
     * @return list<string>
     *
     * @internal
     */
    public static function sanitizeFilterPresets(
        array $value,
        array $presetLabels,
        array &$droppedFields,
        string $dropPrefix = 'filter_presets',
    ): array {
        $validPresets = [];

        foreach ($value as $presetKey) {
            if (! is_string($presetKey) || ! isset($presetLabels[$presetKey])) {
                $suffix = is_scalar($presetKey) && (string) $presetKey !== '' ? '.'.(string) $presetKey : '';
                $droppedFields[] = "{$dropPrefix}{$suffix}";

                continue;
            }

            $validPresets[] = $presetKey;
        }

        return array_values(array_unique($validPresets));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, string>
     *
     * @internal
     */
    public static function mapLabels(array $items): array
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

            $text = self::sanitizeText((string) $item, 240);

            if ($text !== '') {
                $cleaned[] = $text;
            }

            if (count($cleaned) >= 10) {
                break;
            }
        }

        return $cleaned;
    }

    public static function sanitizeText(string $text, int $maxLength): string
    {
        $clean = trim(self::stripControlBytes($text));

        return mb_substr($clean, 0, $maxLength);
    }

    public static function sanitizePlainText(string $text, int $maxLength): string
    {
        return self::sanitizeText($text, $maxLength);
    }

    /**
     * @internal
     */
    public static function stripControlBytes(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        return (string) $cleaned;
    }

    public static function stripControlChars(string $value): string
    {
        return self::stripControlBytes($value);
    }

    /**
     * @internal
     */
    public static function isPrototypePollutionKey(mixed $key): bool
    {
        return is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true);
    }

    /**
     * @param  array<mixed>  $data
     *
     * @internal
     */
    public static function hasPrototypePollutionKeys(array $data): bool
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
