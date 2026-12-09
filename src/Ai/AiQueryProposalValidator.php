<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Exceptions\AiProposalException;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\PolicyResolver;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Views\Modes\GridView;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\TableViewMode;
use Throwable;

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
    private const array SAVED_VIEW_ALLOWED_KEYS = [
        'search',
        'filters',
        'sort',
        'tab',
        'filter_presets',
        'group_by',
        'mode',
        'per_page',
    ];

    /** @var list<string> */
    private const array DATE_WINDOW_KEYS = [
        'date_start',
        'date_end',
        'date_period',
    ];

    /** @var array<string, string> */
    private const array VIEW_OPTION_LABELS = [
        'group_by' => 'Board grouping',
        'swimlane_by' => 'Swimlane',
        'orientation' => 'Timeline layout',
        'resource_filter' => 'Resource',
        'collapsed_resources' => 'Collapsed resources',
    ];

    public function __construct(
        private readonly TableRequestValidator $requestValidator,
        private readonly ?AiPrefillProposalValidator $prefillValidator = null,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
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
        string $intent = 'auto',
        ?CarbonImmutable $anchorNow = null,
    ): AiQueryProposal {
        $ambiguities = $this->sanitizeAmbiguities($response->ambiguities);
        $droppedFields = [];

        $lookups = $this->extractSchemaLookups($schema);
        $queryAuthorized = PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request);
        $patch = [];
        $deferred = [];

        if (! $queryAuthorized) {
            foreach ($response->proposedState as $rawKey => $value) {
                $key = (string) $rawKey;

                if ($key === 'filters' && is_array($value)) {
                    foreach (array_keys($value) as $filterKey) {
                        $droppedFields[] = 'filters.'.(string) $filterKey;
                    }

                    continue;
                }

                if ($value !== null && $value !== '' && $value !== []) {
                    $droppedFields[] = $key;
                }
            }
        } else {
            $patch = $this->sanitizeRawPatch(
                rawPatch: $response->proposedState,
                schema: $schema,
                currentState: $currentState,
                mergeMode: $mergeMode,
                lookups: $lookups,
                droppedFields: $droppedFields,
                allowDateWindow: true,
                deferred: $deferred,
            );
        }

        $prefill = null;

        if ($response->proposedPrefill !== null) {
            $prefillValidator = $this->prefillValidator ?? new AiPrefillProposalValidator;
            [$prefill, $prefillDropped, $prefillAmbiguities] = $prefillValidator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                proposedPrefill: $response->proposedPrefill,
                request: $request,
                intent: $intent,
            );

            foreach ($prefillDropped as $field) {
                $droppedFields[] = $field;
            }

            foreach ($prefillAmbiguities as $amb) {
                $ambiguities[] = $amb;
            }
        }

        $baseState = $mergeMode === 'merge'
            ? $this->sanitizeBaseState($table, $config, $currentState, $request, $schema->viewNavigationEnabled)
            : [];

        $datesAutoClearedByModeSwitch = false;
        $effectiveModeKey = is_string($patch['mode'] ?? null) ? $patch['mode'] : ($baseState['mode'] ?? 'table');

        if ($queryAuthorized && $schema->viewNavigationEnabled) {
            $hasDeferredPerPage = (bool) ($deferred['has_deferred_per_page'] ?? false);
            $deferredPerPage = $deferred['deferred_per_page'] ?? null;
            $hasRawDateWindowExpression = (bool) ($deferred['has_raw_date_window_expression'] ?? false);
            $rawDateWindowExpression = is_string($deferred['raw_date_window_expression'] ?? null)
                ? $deferred['raw_date_window_expression']
                : null;
            $hasRawViewOptions = (bool) ($deferred['has_raw_view_options'] ?? false);
            $rawViewOptions = $deferred['raw_view_options'] ?? null;
            $deferredGroupBy = is_string($deferred['deferred_group_by'] ?? null)
                ? $deferred['deferred_group_by']
                : null;

            $builder = TableBuilder::resolve($table, $config, $request);
            $effectiveTab = array_key_exists('tab', $patch)
                ? $patch['tab']
                : ($baseState['tab'] ?? ($currentState['tab'] ?? null));
            $previousModeObject = TableViewMode::resolveActiveForBuilder(
                $builder,
                $request,
                $currentState['mode'] ?? null,
                $currentState['tab'] ?? null,
            );
            $effectiveModeObject = TableViewMode::resolveActiveForBuilder(
                $builder,
                $request,
                $patch['mode'] ?? ($currentState['mode'] ?? null),
                $effectiveTab,
            );
            $effectiveModeKey = $effectiveModeObject?->key()
                ?? (is_string($patch['mode'] ?? null) ? $patch['mode'] : ($previousModeObject?->key() ?? 'table'));
            $previousModeKey = $previousModeObject?->key()
                ?? (is_string($currentState['mode'] ?? null) ? $currentState['mode'] : 'table');
            $modeIsSwitching = isset($patch['mode']) && $patch['mode'] !== $previousModeKey;

            // Step 1b: Reconcile deferred per_page and stale inherited baseState['per_page'] across mode transitions.
            $targetPerPageOptions = $effectiveModeObject instanceof GridView
                ? TableViewMode::resolvePerPageConfig($config, $effectiveModeObject)['options']
                : $schema->perPageOptions;

            if ($hasDeferredPerPage) {
                $intVal = is_int($deferredPerPage)
                    ? $deferredPerPage
                    : (is_string($deferredPerPage) && ctype_digit($deferredPerPage) ? (int) $deferredPerPage : null);

                if ($intVal === null || $intVal < 1 || ($targetPerPageOptions !== [] && ! in_array($intVal, $targetPerPageOptions, true))) {
                    $droppedFields[] = 'per_page';
                } else {
                    $patch['per_page'] = $intVal;
                }
            }

            if ($modeIsSwitching && ! array_key_exists('per_page', $patch) && array_key_exists('per_page', $baseState)) {
                $inheritedPerPage = (int) $baseState['per_page'];

                if ($targetPerPageOptions !== [] && ! in_array($inheritedPerPage, $targetPerPageOptions, true)) {
                    unset($baseState['per_page']);
                }
            }

            if ($modeIsSwitching) {
                unset($baseState['view_options']);
            }

            $resolvedAnchor = $this->resolveAnchorTimestamp($anchorNow, $currentState, $schema->timezone);

            // Step 2 & Step 3: PHP-authoritative DateWindowResolver + bounds validation + mode-switch cleanup.
            $datesAutoClearedByModeSwitch = $this->resolveAndValidateDateWindow(
                table: $table,
                config: $config,
                schema: $schema,
                request: $request,
                patch: $patch,
                baseState: $baseState,
                currentState: $currentState,
                mergeMode: $mergeMode,
                effectiveModeObject: $effectiveModeObject,
                effectiveModeKey: $effectiveModeKey,
                modeLabels: $lookups['mode_labels'],
                modeIsSwitching: $modeIsSwitching,
                hasRawDateWindowExpression: $hasRawDateWindowExpression,
                rawDateWindowExpression: $rawDateWindowExpression,
                resolvedAnchor: $resolvedAnchor,
                droppedFields: $droppedFields,
                ambiguities: $ambiguities,
            );

            // Step 4: Sanitize view_options and apply Kanban group_by ergonomics.
            $this->resolveAndSanitizeViewOptions(
                schema: $schema,
                patch: $patch,
                currentState: $currentState,
                mergeMode: $mergeMode,
                effectiveModeObject: $effectiveModeObject,
                effectiveModeKey: $effectiveModeKey,
                deferredGroupBy: $deferredGroupBy,
                hasRawViewOptions: $hasRawViewOptions,
                rawViewOptions: $rawViewOptions,
                droppedFields: $droppedFields,
            );
        }

        $droppedFields = array_values(array_unique($droppedFields));
        $ambiguities = array_values(array_slice(array_unique($ambiguities), 0, 10));

        if ($patch === [] && $prefill === null) {
            throw AiProposalException::emptyProposal($ambiguities, $droppedFields);
        }

        $strictConfig = (clone $config)->strictApiValidation(true);

        if ($patch === []) {
            $validatedState = $this->validateBaseStateOnly($table, $strictConfig, $baseState, $request);
        } else {
            $validatedState = $this->validateIteratively(
                table: $table,
                strictConfig: $strictConfig,
                baseState: $baseState,
                patch: $patch,
                mergeMode: $mergeMode,
                request: $request,
                droppedFields: $droppedFields,
                ambiguities: $ambiguities,
                allowEmptyPatch: $prefill !== null,
                relaxedFallbackOnEmpty: false,
            );
        }

        $appliedChips = $patch === []
            ? []
            : $this->buildAppliedChips(
                patch: $patch,
                filtersByKey: $lookups['filters_by_key'],
                colLabels: $lookups['col_labels'],
                tabLabels: $lookups['tab_labels'],
                presetLabels: $lookups['preset_labels'],
                groupLabels: $lookups['group_labels'],
                modeLabels: $lookups['mode_labels'],
                includePerPageChip: false,
                schema: $schema,
                modeMap: $lookups['mode_map'],
                effectiveModeKey: $effectiveModeKey,
                validatedState: $validatedState,
                datesAutoClearedByModeSwitch: $datesAutoClearedByModeSwitch,
            );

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
            prefill: $prefill,
        );
    }

    /**
     * Validate a Saved View state_patch iteratively against baseState without failing when empty.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawStatePatch
     * @param  array<string, mixed>  $baseState
     * @param  list<string>  $ambiguities
     * @return array{
     *     patch: array<string, mixed>,
     *     validated_state: TableQueryState,
     *     applied_chips: list<array{type: string, key: string, label: string, value_label: string}>,
     *     dropped_fields: list<string>,
     * }
     */
    public function validatePatchForSavedView(
        AbstractTable $table,
        TableConfig $config,
        AiTableSchema $schema,
        array $rawStatePatch,
        array $baseState,
        Request $request,
        array $ambiguities = [],
    ): array {
        $lookups = $this->extractSchemaLookups($schema);
        $droppedFields = [];

        $sanitizedBase = $this->sanitizeBaseState($table, $config, $baseState, $request);
        $patch = $this->sanitizeRawPatch(
            rawPatch: $rawStatePatch,
            schema: $schema,
            currentState: $sanitizedBase,
            mergeMode: 'merge',
            lookups: $lookups,
            droppedFields: $droppedFields,
            allowDateWindow: false,
        );

        $strictConfig = (clone $config)->strictApiValidation(true);

        if ($patch !== []) {
            $validatedState = $this->validateIteratively(
                table: $table,
                strictConfig: $strictConfig,
                baseState: $sanitizedBase,
                patch: $patch,
                mergeMode: 'merge',
                request: $request,
                droppedFields: $droppedFields,
                ambiguities: $ambiguities,
                allowEmptyPatch: true,
                relaxedFallbackOnEmpty: true,
            );
        } else {
            $validatedState = $this->validateBaseStateOnly($table, $strictConfig, $sanitizedBase, $request, relaxed: true);
        }

        $appliedChips = $this->buildAppliedChips(
            patch: $patch,
            filtersByKey: $lookups['filters_by_key'],
            colLabels: $lookups['col_labels'],
            tabLabels: $lookups['tab_labels'],
            presetLabels: $lookups['preset_labels'],
            groupLabels: $lookups['group_labels'],
            modeLabels: $lookups['mode_labels'],
            includePerPageChip: true,
        );

        return [
            'patch' => $patch,
            'validated_state' => $validatedState,
            'applied_chips' => $appliedChips,
            'dropped_fields' => array_values(array_unique($droppedFields)),
        ];
    }

    /**
     * @return array{
     *     filters_by_key: array<string, array<string, mixed>>,
     *     qb_allowed_fields: array<string, array<string, true>>,
     *     sortable_set: array<string, int>,
     *     tab_labels: array<string, string>,
     *     preset_labels: array<string, string>,
     *     group_labels: array<string, string>,
     *     mode_labels: array<string, string>,
     *     col_labels: array<string, string>,
     *     mode_map: array<string, array<string, mixed>>,
     * }
     */
    private function extractSchemaLookups(AiTableSchema $schema): array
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

        $modeMap = [];

        foreach ($schema->viewModes as $modeDescriptor) {
            if (is_string($modeDescriptor['key'] ?? null)) {
                $modeMap[$modeDescriptor['key']] = $modeDescriptor;
            }
        }

        return [
            'filters_by_key' => $filtersByKey,
            'qb_allowed_fields' => $qbAllowedFields,
            'sortable_set' => array_flip($schema->sortableColumns),
            'tab_labels' => $this->mapLabels($schema->tabs),
            'preset_labels' => $this->mapLabels($schema->filterPresets),
            'group_labels' => $this->mapLabels($schema->groupByOptions),
            'mode_labels' => $this->mapLabels($schema->viewModes),
            'col_labels' => $this->mapLabels($schema->columns),
            'mode_map' => $modeMap,
        ];
    }

    /**
     * @param  array<string, mixed>  $rawPatch
     * @param  array<string, mixed>  $currentState
     * @param  array{
     *     filters_by_key: array<string, array<string, mixed>>,
     *     qb_allowed_fields: array<string, array<string, true>>,
     *     sortable_set: array<string, int>,
     *     tab_labels: array<string, string>,
     *     preset_labels: array<string, string>,
     *     group_labels: array<string, string>,
     *     mode_labels: array<string, string>,
     *     col_labels: array<string, string>,
     *     mode_map: array<string, array<string, mixed>>,
     * }  $lookups
     * @param  list<string>  $droppedFields
     * @param  array<string, mixed>  $deferred
     * @return array<string, mixed>
     */
    private function sanitizeRawPatch(
        array $rawPatch,
        AiTableSchema $schema,
        array $currentState,
        string $mergeMode,
        array $lookups,
        array &$droppedFields,
        bool $allowDateWindow,
        array &$deferred = [],
    ): array {
        $filtersByKey = $lookups['filters_by_key'];
        $qbAllowedFields = $lookups['qb_allowed_fields'];
        $sortableSet = $lookups['sortable_set'];
        $tabLabels = $lookups['tab_labels'];
        $presetLabels = $lookups['preset_labels'];
        $groupLabels = $lookups['group_labels'];
        $modeLabels = $lookups['mode_labels'];

        $useViewNavigation = $allowDateWindow && $schema->viewNavigationEnabled;
        $allowedKeys = match (true) {
            ! $allowDateWindow => self::SAVED_VIEW_ALLOWED_KEYS,
            $useViewNavigation => [...self::ALLOWED_KEYS, 'date_window_expression', 'view_options'],
            default => self::ALLOWED_KEYS,
        };

        $patch = [];
        $deferred = [
            'raw_date_window_expression' => null,
            'has_raw_date_window_expression' => false,
            'raw_view_options' => null,
            'has_raw_view_options' => false,
            'deferred_group_by' => null,
            'deferred_per_page' => null,
            'has_deferred_per_page' => false,
        ];

        foreach ($rawPatch as $rawKey => $value) {
            $key = (string) $rawKey;

            if (! $allowDateWindow && in_array($key, self::DATE_WINDOW_KEYS, true)) {
                if ($value !== null && $value !== '') {
                    $droppedFields[] = $key;
                }

                continue;
            }

            if (self::isPrototypePollutionKey($key) || ! in_array($key, $allowedKeys, true)) {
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
                    if ($useViewNavigation && is_string($value)) {
                        $deferred['deferred_group_by'] = $value;
                    } else {
                        $droppedFields[] = 'group_by';
                    }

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

                if ($useViewNavigation) {
                    $deferred['deferred_per_page'] = $value;
                    $deferred['has_deferred_per_page'] = true;

                    continue;
                }

                $intVal = is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);
                $hasCustomMode = ! $allowDateWindow && (isset($rawPatch['mode']) || isset($currentState['mode']));

                if ($intVal === null || $intVal < 1 || (! $hasCustomMode && $schema->perPageOptions !== [] && ! in_array($intVal, $schema->perPageOptions, true))) {
                    $droppedFields[] = 'per_page';

                    continue;
                }

                $patch['per_page'] = $intVal;

                continue;
            }

            if ($useViewNavigation && $key === 'date_window_expression') {
                if ($value === null || $value === '') {
                    continue;
                }

                if (! is_string($value)) {
                    $droppedFields[] = 'date_window_expression';

                    continue;
                }

                $cleanExpr = trim($this->stripControlBytes($value));

                if ($cleanExpr === '') {
                    $droppedFields[] = 'date_window_expression';

                    continue;
                }

                $deferred['raw_date_window_expression'] = $cleanExpr;
                $deferred['has_raw_date_window_expression'] = true;

                continue;
            }

            if ($useViewNavigation && $key === 'view_options') {
                $deferred['raw_view_options'] = $value;
                $deferred['has_raw_view_options'] = true;

                continue;
            }

            if ($allowDateWindow && in_array($key, self::DATE_WINDOW_KEYS, true)) {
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

        return $patch;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $baseState
     */
    private function validateBaseStateOnly(
        AbstractTable $table,
        TableConfig $strictConfig,
        array $baseState,
        Request $request,
        bool $relaxed = false,
    ): TableQueryState {
        $effectiveConfig = $relaxed ? (clone $strictConfig)->strictApiValidation(false) : $strictConfig;

        try {
            return $this->requestValidator->validateQueryStateArray($table, $effectiveConfig, $baseState, $request);
        } catch (ValidationException) {
            return $this->requestValidator->validateQueryStateArray($table, $effectiveConfig, [], $request);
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
        bool $allowEmptyPatch = false,
        bool $relaxedFallbackOnEmpty = false,
    ): TableQueryState {
        $maxAttempts = 40;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            if ($patch === []) {
                if ($allowEmptyPatch) {
                    return $this->validateBaseStateOnly($table, $strictConfig, $baseState, $request, $relaxedFallbackOnEmpty);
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

                    if ($allowEmptyPatch) {
                        return $this->validateBaseStateOnly($table, $strictConfig, $baseState, $request, $relaxedFallbackOnEmpty);
                    }

                    throw AiProposalException::emptyProposal($ambiguities, array_values(array_unique($droppedFields)));
                }
            }
        }

        if ($allowEmptyPatch) {
            $patch = [];

            return $this->validateBaseStateOnly($table, $strictConfig, $baseState, $request, $relaxedFallbackOnEmpty);
        }

        throw AiProposalException::emptyProposal($ambiguities, array_values(array_unique($droppedFields)));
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
            if (in_array($errorKey, ['filters', 'sort', 'filter_presets', 'view_options'], true)) {
                $aggregateErrors[] = $errorKey;

                continue;
            }

            if (preg_match('/^view_options\.([^.]+)/', $errorKey, $matches) === 1) {
                $optKey = $matches[1];

                if (isset($patch['view_options']) && is_array($patch['view_options']) && array_key_exists($optKey, $patch['view_options'])) {
                    unset($patch['view_options'][$optKey]);
                    $droppedFields[] = "view_options.{$optKey}";
                    $changed = true;

                    if ($patch['view_options'] === []) {
                        unset($patch['view_options']);
                    }

                    continue;
                }

                if (isset($baseState['view_options']) && is_array($baseState['view_options']) && array_key_exists($optKey, $baseState['view_options'])) {
                    unset($baseState['view_options'][$optKey]);
                    $changed = true;
                }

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

            if ($errorKey === 'date_end'
                && array_key_exists('date_end', $patch)
                && array_key_exists('date_start', $patch)
                && $this->errorMentionsAfterOrEqual($errors['date_end'])) {
                unset($patch['date_start'], $patch['date_end']);
                $droppedFields[] = 'date_start';
                $droppedFields[] = 'date_end';
                $changed = true;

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

                continue;
            }

            if ($errorKey === 'view_options') {
                if (isset($patch['view_options']) && is_array($patch['view_options']) && $patch['view_options'] !== []) {
                    foreach (array_keys($patch['view_options']) as $optKey) {
                        $droppedFields[] = 'view_options.'.(string) $optKey;
                    }

                    unset($patch['view_options']);
                    $changed = true;
                } elseif (isset($baseState['view_options'])) {
                    unset($baseState['view_options']);
                    $changed = true;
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
        bool $includeViewOptions = false,
    ): array {
        $filtered = [];
        $baseKeys = $includeViewOptions ? [...self::ALLOWED_KEYS, 'view_options'] : self::ALLOWED_KEYS;

        foreach ($baseKeys as $key) {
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

            $base = [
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

            if ($includeViewOptions && isset($arr['view_options']) && is_array($arr['view_options']) && $arr['view_options'] !== []) {
                $base['view_options'] = $arr['view_options'];
            }

            return $base;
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

            if ($key === 'view_options' && is_array($value)) {
                $baseOptions = is_array($candidate['view_options'] ?? null) ? $candidate['view_options'] : [];
                $mergedOptions = array_merge($baseOptions, $value);

                foreach ($mergedOptions as $optKey => $optVal) {
                    if ($optVal === null || $optVal === '') {
                        unset($mergedOptions[$optKey]);
                    }
                }

                $candidate['view_options'] = $mergedOptions;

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
     * @param  array<string, array<string, mixed>>  $modeMap
     * @return list<array{type: string, key: string, label: string, value_label: string, meta?: array<string, mixed>}>
     */
    private function buildAppliedChips(
        array $patch,
        array $filtersByKey,
        array $colLabels,
        array $tabLabels,
        array $presetLabels,
        array $groupLabels,
        array $modeLabels,
        bool $includePerPageChip = false,
        ?AiTableSchema $schema = null,
        array $modeMap = [],
        string $effectiveModeKey = 'table',
        ?TableQueryState $validatedState = null,
        bool $datesAutoClearedByModeSwitch = false,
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
                $filterSchema = $filtersByKey[$filterKey] ?? [];
                $label = is_string($filterSchema['label'] ?? null) ? $filterSchema['label'] : Str::headline((string) $filterKey);
                $chips[] = [
                    'type' => 'filter',
                    'key' => (string) $filterKey,
                    'label' => $label,
                    'value_label' => $this->formatFilterChipValue($filterSchema, $filterValue),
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
            $modeChip = [
                'type' => 'mode',
                'key' => $modeKey,
                'label' => 'View',
                'value_label' => $this->sanitizeText($modeLabels[$modeKey] ?? Str::headline($modeKey), 200),
            ];

            if ($schema?->viewNavigationEnabled === true) {
                $modeChip['meta'] = [
                    'view_type' => (string) ($modeMap[$modeKey]['type'] ?? 'custom'),
                    'date_paginated' => (bool) ($modeMap[$modeKey]['date_paginated'] ?? false),
                ];
            }

            $chips[] = $modeChip;
        }

        if ($schema?->viewNavigationEnabled === true && isset($patch['view_options']) && is_array($patch['view_options'])) {
            foreach ($patch['view_options'] as $optKey => $optVal) {
                $strOptKey = (string) $optKey;
                $chipLabel = self::VIEW_OPTION_LABELS[$strOptKey] ?? Str::headline($strOptKey);
                $chips[] = [
                    'type' => 'view_option',
                    'key' => $strOptKey,
                    'label' => $this->sanitizeText($chipLabel, 120),
                    'value_label' => $this->formatViewOptionChipValue($strOptKey, $optVal, $colLabels, $groupLabels),
                    'meta' => [
                        'mode' => $effectiveModeKey,
                    ],
                ];
            }
        }

        if (! $datesAutoClearedByModeSwitch
            && (array_key_exists('date_start', $patch) || array_key_exists('date_end', $patch) || array_key_exists('date_period', $patch))) {
            if ($schema?->viewNavigationEnabled === true) {
                $resolvedStart = is_string($patch['date_start'] ?? null) ? $patch['date_start'] : $validatedState?->dateStart;
                $resolvedEnd = is_string($patch['date_end'] ?? null) ? $patch['date_end'] : $validatedState?->dateEnd;
                $resolvedPeriod = is_string($patch['date_period'] ?? null) ? $patch['date_period'] : $validatedState?->datePeriod;

                if ($resolvedStart === null && $resolvedEnd === null && $resolvedPeriod === null) {
                    $chips[] = [
                        'type' => 'date_window',
                        'key' => 'date_window',
                        'label' => 'Date window',
                        'value_label' => 'Cleared',
                    ];
                } else {
                    $valueLabel = $resolvedStart !== null && $resolvedEnd !== null
                        ? DateWindowResolver::formatChipLabel($resolvedStart, $resolvedEnd, $resolvedPeriod, $schema->timezone)
                        : ($resolvedPeriod !== null ? ucfirst($resolvedPeriod) : 'Date range');

                    $dateChip = [
                        'type' => 'date_window',
                        'key' => 'date_window',
                        'label' => 'Date window',
                        'value_label' => $this->sanitizeText($valueLabel, 200),
                    ];

                    if ($resolvedStart !== null && $resolvedEnd !== null) {
                        $dateChip['meta'] = [
                            'start' => $resolvedStart,
                            'end' => $resolvedEnd,
                            'period' => $resolvedPeriod,
                            'timezone' => $schema->timezone,
                            'mode' => $effectiveModeKey,
                        ];
                    }

                    $chips[] = $dateChip;
                }
            } else {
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
        }

        if ($includePerPageChip && isset($patch['per_page']) && is_int($patch['per_page'])) {
            $chips[] = [
                'type' => 'per_page',
                'key' => 'per_page',
                'label' => 'Per page',
                'value_label' => (string) $patch['per_page'],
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
     * @param  array<string, mixed>  $currentState
     */
    private function resolveAnchorTimestamp(
        ?CarbonImmutable $anchorNow,
        array $currentState,
        string $timezone,
    ): CarbonImmutable {
        if ($anchorNow !== null) {
            return $anchorNow;
        }

        if (is_string($currentState['now'] ?? null) && trim($currentState['now']) !== '') {
            try {
                return CarbonImmutable::parse(trim($currentState['now']), $timezone);
            } catch (Throwable) {
                // Fall back to live UTC clock below.
            }
        }

        return CarbonImmutable::now('UTC');
    }

    /**
     * Execute Steps 2 & 3 of the FEAT-22 pipeline: resolve natural expressions via DateWindowResolver,
     * validate raw date_start/date_end/date_period bounds, and clear stale dates on mode switch.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $patch
     * @param  array<string, mixed>  $baseState
     * @param  array<string, mixed>  $currentState
     * @param  array<string, string>  $modeLabels
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     */
    private function resolveAndValidateDateWindow(
        AbstractTable $table,
        TableConfig $config,
        AiTableSchema $schema,
        Request $request,
        array &$patch,
        array &$baseState,
        array $currentState,
        string $mergeMode,
        ?TableViewMode $effectiveModeObject,
        string $effectiveModeKey,
        array $modeLabels,
        bool $modeIsSwitching,
        bool $hasRawDateWindowExpression,
        ?string $rawDateWindowExpression,
        CarbonImmutable $resolvedAnchor,
        array &$droppedFields,
        array &$ambiguities,
    ): bool {
        $isDatePaginated = $effectiveModeObject !== null && $effectiveModeObject->isDatePaginated();

        if ($hasRawDateWindowExpression && $rawDateWindowExpression !== null) {
            if (! $isDatePaginated) {
                $droppedFields[] = 'date_window';
                $ambiguities[] = 'The active view mode does not support date-window navigation.';
                unset($patch['date_start'], $patch['date_end'], $patch['date_period']);

                return $this->clearInheritedDatesOnNonDateMode($patch, $baseState, $currentState, $modeIsSwitching, $isDatePaginated);
            }

            $resolved = DateWindowResolver::resolveNaturalExpression(
                expression: $rawDateWindowExpression,
                timezone: $schema->timezone,
                anchorNow: $resolvedAnchor,
                viewMode: $effectiveModeObject,
            );

            if ($resolved === null) {
                $droppedFields[] = 'date_window_expression';
                $ambiguities[] = $this->sanitizeText(
                    "Could not resolve date window \"{$rawDateWindowExpression}\" within the supported 366-day calendar range (1970–2100).",
                    240,
                );
                unset($patch['date_start'], $patch['date_end'], $patch['date_period']);

                return false;
            }

            $patch['date_start'] = $resolved['start'];
            $patch['date_end'] = $resolved['end'];
            $patch['date_period'] = $resolved['period'];

            if ($resolved['clamped_period']) {
                $modeLabel = $modeLabels[$effectiveModeKey] ?? Str::headline($effectiveModeKey);
                $supportedLabels = array_map('ucfirst', $effectiveModeObject->supportedDatePeriods());
                $supportedText = count($supportedLabels) > 1
                    ? implode(', ', array_slice($supportedLabels, 0, -1)).', and '.end($supportedLabels)
                    : ($supportedLabels[0] ?? 'Month');
                $periodDisplay = ucfirst($resolved['period']);
                $ambiguities[] = $this->sanitizeText(
                    "{$modeLabel} view supports {$supportedText} granularities; displaying {$resolved['label']} ({$resolved['start']} – {$resolved['end']}) in {$periodDisplay} view.",
                    240,
                );
            }

            return false;
        }

        $hasAnyRawDateKey = array_key_exists('date_start', $patch)
            || array_key_exists('date_end', $patch)
            || array_key_exists('date_period', $patch);

        if ($hasAnyRawDateKey) {
            $nonNullKeys = [];

            foreach (['date_start', 'date_end', 'date_period'] as $dateKey) {
                if (isset($patch[$dateKey]) && $patch[$dateKey] !== '') {
                    $nonNullKeys[] = $dateKey;
                }
            }

            if ($nonNullKeys === []) {
                return false;
            }

            if (! $isDatePaginated) {
                foreach ($nonNullKeys as $dateKey) {
                    $droppedFields[] = $dateKey;
                    unset($patch[$dateKey]);
                }

                $ambiguities[] = 'The active view mode does not support date-window navigation.';

                return $this->clearInheritedDatesOnNonDateMode($patch, $baseState, $currentState, $modeIsSwitching, $isDatePaginated);
            }

            $startDt = isset($patch['date_start'])
                ? DateWindowResolver::parseStrictIsoDate((string) $patch['date_start'], $schema->timezone)
                : null;
            $endDt = isset($patch['date_end'])
                ? DateWindowResolver::parseStrictIsoDate((string) $patch['date_end'], $schema->timezone)
                : null;

            $invalidStart = isset($patch['date_start']) && $startDt === null;
            $invalidEnd = isset($patch['date_end']) && $endDt === null;

            if ($invalidStart || $invalidEnd) {
                unset($patch['date_start'], $patch['date_end'], $patch['date_period']);
                $droppedFields[] = 'date_window';
                $ambiguities[] = 'Date window bounds must be valid YYYY-MM-DD dates between 1970 and 2100.';

                return false;
            }

            if ($startDt !== null && $endDt !== null) {
                if ($endDt->lt($startDt)) {
                    unset($patch['date_start'], $patch['date_end'], $patch['date_period']);
                    $droppedFields[] = 'date_window';
                    $ambiguities[] = 'Date window end date cannot precede start date.';

                    return false;
                }

                $days = DateWindowResolver::countInclusiveCalendarDays($startDt, $endDt);

                if ($days < 1 || $days > DateWindowResolver::MAX_NATURAL_WINDOW_DAYS) {
                    unset($patch['date_start'], $patch['date_end'], $patch['date_period']);
                    $droppedFields[] = 'date_window';
                    $ambiguities[] = 'Date window span must not exceed '.DateWindowResolver::MAX_NATURAL_WINDOW_DAYS.' days.';

                    return false;
                }
            }

            $supportedPeriods = $effectiveModeObject->supportedDatePeriods();

            if (isset($patch['date_period']) && $supportedPeriods !== [] && ! in_array($patch['date_period'], $supportedPeriods, true)) {
                /** @var 'day'|'week'|'month'|'quarter' $origPeriod */
                $origPeriod = $patch['date_period'];
                $clamped = DateWindowResolver::clampPeriodToAllowed($origPeriod, $supportedPeriods);
                $patch['date_period'] = $clamped;
                $modeLabel = $modeLabels[$effectiveModeKey] ?? Str::headline($effectiveModeKey);
                $ambiguities[] = $this->sanitizeText(
                    "{$modeLabel} view does not support ".ucfirst($origPeriod).' granularity; using '.ucfirst($clamped).' view.',
                    240,
                );
            }

            $seedStart = isset($patch['date_start'])
                ? (string) $patch['date_start']
                : ($mergeMode === 'merge' && is_string($baseState['date_start'] ?? null) ? $baseState['date_start'] : null);
            $seedEnd = isset($patch['date_end'])
                ? (string) $patch['date_end']
                : ($mergeMode === 'merge' && is_string($baseState['date_end'] ?? null) ? $baseState['date_end'] : null);
            $seedPeriod = isset($patch['date_period'])
                ? (string) $patch['date_period']
                : ($mergeMode === 'merge' && is_string($baseState['date_period'] ?? null) ? $baseState['date_period'] : null);

            $tempContext = new TableQueryContext(
                table: $table,
                config: $config,
                state: new TableQueryState(
                    mode: $effectiveModeKey,
                    now: $resolvedAnchor->utc()->toIso8601ZuluString(),
                    timezone: $schema->timezone,
                    dateStart: $seedStart,
                    dateEnd: $seedEnd,
                    datePeriod: $seedPeriod,
                ),
                request: $request,
                visibleColumns: [],
                visibleFilters: [],
                endpoint: 'ai_query',
            );

            $resolved = DateWindowResolver::resolve($tempContext, $effectiveModeObject);
            $resolvedStartDt = DateWindowResolver::parseStrictIsoDate($resolved['start'], $schema->timezone);
            $resolvedEndDt = DateWindowResolver::parseStrictIsoDate($resolved['end'], $schema->timezone);

            if ($resolvedStartDt === null
                || $resolvedEndDt === null
                || DateWindowResolver::countInclusiveCalendarDays($resolvedStartDt, $resolvedEndDt) > DateWindowResolver::MAX_NATURAL_WINDOW_DAYS) {
                unset($patch['date_start'], $patch['date_end'], $patch['date_period']);
                $droppedFields[] = 'date_window';
                $ambiguities[] = 'Date window span must not exceed '.DateWindowResolver::MAX_NATURAL_WINDOW_DAYS.' days.';

                return false;
            }

            $patch['date_start'] = $resolved['start'];
            $patch['date_end'] = $resolved['end'];
            $patch['date_period'] = in_array($resolved['period'], $supportedPeriods, true) || $supportedPeriods === []
                ? $resolved['period']
                : DateWindowResolver::clampPeriodToAllowed(
                    /** @var 'day'|'week'|'month'|'quarter' */ $resolved['period'],
                    $supportedPeriods,
                );

            return false;
        }

        return $this->clearInheritedDatesOnNonDateMode($patch, $baseState, $currentState, $modeIsSwitching, $isDatePaginated);
    }

    /**
     * @param  array<string, mixed>  $patch
     * @param  array<string, mixed>  $baseState
     * @param  array<string, mixed>  $currentState
     */
    private function clearInheritedDatesOnNonDateMode(
        array &$patch,
        array &$baseState,
        array $currentState,
        bool $modeIsSwitching,
        bool $isDatePaginated,
    ): bool {
        if (! $modeIsSwitching || $isDatePaginated) {
            return false;
        }

        $hadDates = false;

        foreach (['date_start', 'date_end', 'date_period'] as $dateKey) {
            if ((is_string($baseState[$dateKey] ?? null) && $baseState[$dateKey] !== '')
                || (is_string($currentState[$dateKey] ?? null) && $currentState[$dateKey] !== '')) {
                $hadDates = true;
            }

            unset($baseState[$dateKey]);
        }

        if ($hadDates) {
            $patch['date_start'] = null;
            $patch['date_end'] = null;
            $patch['date_period'] = null;

            return true;
        }

        return false;
    }

    /**
     * Execute Step 4: sanitize view_options against mode schema and handle Kanban group_by ergonomics.
     *
     * @param  array<string, mixed>  $patch
     * @param  array<string, mixed>  $currentState
     * @param  list<string>  $droppedFields
     */
    private function resolveAndSanitizeViewOptions(
        AiTableSchema $schema,
        array &$patch,
        array $currentState,
        string $mergeMode,
        ?TableViewMode $effectiveModeObject,
        string $effectiveModeKey,
        ?string $deferredGroupBy,
        bool $hasRawViewOptions,
        mixed $rawViewOptions,
        array &$droppedFields,
    ): void {
        $allowedModeOptSchemas = $schema->viewOptionSchemas[$effectiveModeKey] ?? [];

        if ($deferredGroupBy !== null) {
            if ($effectiveModeObject instanceof KanbanView) {
                $allowedDynamicGroupBy = is_array($allowedModeOptSchemas['group_by']['enum'] ?? null)
                    ? $allowedModeOptSchemas['group_by']['enum']
                    : [];

                if ($allowedDynamicGroupBy !== [] && in_array($deferredGroupBy, $allowedDynamicGroupBy, true)) {
                    $rawViewOptions = is_array($rawViewOptions) ? $rawViewOptions : [];

                    if (! array_key_exists('group_by', $rawViewOptions)) {
                        $rawViewOptions['group_by'] = $deferredGroupBy;
                    }

                    $hasRawViewOptions = true;
                } elseif ($deferredGroupBy !== $effectiveModeObject->getGroupByColumn()) {
                    $droppedFields[] = 'group_by';
                }
            } else {
                $droppedFields[] = 'group_by';
            }
        }

        if (! $hasRawViewOptions || $rawViewOptions === null) {
            return;
        }

        if (! is_array($rawViewOptions)) {
            $droppedFields[] = 'view_options';

            return;
        }

        $currentOptions = is_array($currentState['view_options'] ?? null) ? $currentState['view_options'] : [];
        $sanitized = [];

        foreach ($rawViewOptions as $rawOptKey => $optValue) {
            $optKey = (string) $rawOptKey;

            if (self::isPrototypePollutionKey($optKey) || (is_array($optValue) && self::hasPrototypePollutionKeys($optValue))) {
                $droppedFields[] = "view_options.{$optKey}";

                continue;
            }

            if (! isset($allowedModeOptSchemas[$optKey])) {
                $droppedFields[] = "view_options.{$optKey}";

                continue;
            }

            if ($optValue === null || $optValue === '') {
                if ($mergeMode === 'merge' && array_key_exists($optKey, $currentOptions)) {
                    $sanitized[$optKey] = null;
                }

                continue;
            }

            $optSchema = $allowedModeOptSchemas[$optKey];

            if (isset($optSchema['enum']) && is_array($optSchema['enum']) && ! in_array($optValue, $optSchema['enum'], true)) {
                $droppedFields[] = "view_options.{$optKey}";

                continue;
            }

            if (is_string($optValue)) {
                $clean = trim($this->stripControlBytes($optValue));

                if ($clean === '') {
                    continue;
                }

                $sanitized[$optKey] = $clean;
            } elseif (is_bool($optValue) || is_int($optValue) || is_float($optValue)) {
                $sanitized[$optKey] = $optValue;
            } else {
                $droppedFields[] = "view_options.{$optKey}";
            }
        }

        if ($sanitized !== []) {
            $patch['view_options'] = $sanitized;
        }
    }

    /**
     * @param  array<string, string>  $colLabels
     * @param  array<string, string>  $groupLabels
     */
    private function formatViewOptionChipValue(string $optKey, mixed $optVal, array $colLabels, array $groupLabels): string
    {
        if ($optVal === null || $optVal === '') {
            return 'Cleared';
        }

        if (is_bool($optVal)) {
            return $optVal ? 'Yes' : 'No';
        }

        $strVal = (string) $optVal;

        if ($optKey === 'group_by' || $optKey === 'swimlane_by') {
            return $this->sanitizeText($colLabels[$strVal] ?? $groupLabels[$strVal] ?? Str::headline($strVal), 200);
        }

        return $this->sanitizeText(Str::headline($strVal), 200);
    }

    /**
     * @param  list<string>  $messages
     */
    private function errorMentionsAfterOrEqual(array $messages): bool
    {
        foreach ($messages as $message) {
            if (str_contains(strtolower($message), 'after') || str_contains(strtolower($message), 'date')) {
                return true;
            }
        }

        return false;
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

    public static function isPrototypePollutionKey(mixed $key): bool
    {
        return is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true);
    }

    /**
     * @param  array<mixed>  $data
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
