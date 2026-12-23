<?php

declare(strict_types=1);

namespace Tabula\Query;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Drivers\State\StateManager;
use Tabula\Enums\ComparisonMode;
use Tabula\Enums\PaginationMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\CommentsFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\Filter;
use Tabula\Filters\FilterPreset;
use Tabula\Filters\SelectFilter;
use Tabula\Fx\FxRateKey;
use Tabula\Grouping\RowGroup;
use Tabula\Snapshots\SnapshotManager;
use Tabula\Sorting\SortClause;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Views\Modes\GridView;
use Tabula\Views\Modes\PivotView;
use Tabula\Views\Modes\TableViewMode;
use Tabula\Views\SavedViewData;

/**
 * Derives dynamic Laravel validation rules from an AbstractTable and normalizes inputs into TableQueryState.
 */
final class TableRequestValidator
{
    /** @var list<string> */
    private const array TABLE_QUERY_KEYS = [
        'page',
        'cursor',
        'per_page',
        'sort',
        'direction',
        'search',
        'filters',
        'tab',
        'filter_presets',
        'presets',
        'group_by',
        'mode',
        'view',
        'snapshot',
        'date_start',
        'calendar_start',
        'date_end',
        'calendar_end',
        'date_period',
        'view_options',
        'compare',
        'compare_start',
        'compare_end',
        'currency',
    ];

    public function __construct(
        private readonly ?PreferenceManager $preferenceManager = null,
        private readonly ?StateManager $stateManager = null,
        private readonly ?SnapshotManager $snapshotManager = null,
    ) {}

    public function validate(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        bool $isWebPageVisit = false,
    ): TableQueryState {
        $builder = TableBuilder::resolve($table, $config, $request);

        $visibleColumns = $this->resolveVisibleColumns($builder, $request);
        $visibleFilters = $this->resolveVisibleFilters($builder, $request);
        $authorizedTabs = $this->resolveAuthorizedTabs($builder, $request);
        $modeConfig = TableViewMode::resolveModeConfig($builder, $request);
        $groupConfig = $this->resolveGroupConfig($builder, $request);
        $allowedPresets = $this->resolveAllowedFilterPresetKeys($builder, $request);
        $explicitInput = $this->extractRawInput($config, $request, $isWebPageVisit);
        $rawInput = $this->applyReadStatePrecedence(
            table: $table,
            config: $config,
            builder: $builder,
            request: $request,
            explicitInput: $explicitInput,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            authorizedTabs: $authorizedTabs,
            modeConfig: $modeConfig,
            allowedGroups: $groupConfig['allowed'],
            allowedPresets: $allowedPresets,
        );
        $rawInput = $this->normalizeRawInput($rawInput, $visibleFilters, $config->isVirtualized(), preserveViewOptionEmptyStrings: true);

        $targetMode = $this->resolveTargetViewMode($rawInput, $authorizedTabs, $modeConfig);
        $perPageConfig = TableViewMode::resolvePerPageConfig($config, $targetMode);
        $modeOptionRules = $targetMode?->viewOptionValidationRules($builder, $request) ?? [];
        $this->coerceViewOptionArrays($rawInput, $modeOptionRules);

        if (
            ! array_key_exists('per_page', $explicitInput)
            && array_key_exists('per_page', $rawInput)
            && $rawInput['per_page'] !== null
        ) {
            $inheritedPerPage = is_int($rawInput['per_page']) || is_numeric($rawInput['per_page'])
                ? (int) $rawInput['per_page']
                : null;

            if ($inheritedPerPage === null || ! in_array($inheritedPerPage, $perPageConfig['options'], true)) {
                unset($rawInput['per_page']);
            }
        }

        if (! array_key_exists('view_options', $explicitInput) && array_key_exists('view_options', $rawInput)) {
            if ($modeOptionRules === []) {
                unset($rawInput['view_options']);
            } elseif (is_array($rawInput['view_options'])) {
                foreach (array_keys($rawInput['view_options']) as $inheritedOptKey) {
                    if (! array_key_exists((string) $inheritedOptKey, $modeOptionRules)) {
                        unset($rawInput['view_options'][$inheritedOptKey]);
                    }
                }
            }
        }

        $rules = $this->buildRules($table, $config, $request, $visibleColumns, $visibleFilters, $authorizedTabs, $rawInput, $modeConfig['allowed'], $groupConfig['allowed'], $allowedPresets, $perPageConfig['options'], $targetMode, $modeOptionRules);
        $visibleFilterKeys = array_map(
            static fn (Filter $filter): string => $filter->getKey(),
            $visibleFilters,
        );

        $unknownFilterKeys = $this->findUnknownFilterKeys($rawInput, $visibleFilterKeys);

        if (! $config->usesStrictApiValidation() && $unknownFilterKeys !== []) {
            $remainingUnknown = [];

            foreach ($unknownFilterKeys as $unknownKey) {
                if (self::isPrototypePollutionKey($unknownKey)) {
                    $remainingUnknown[] = $unknownKey;

                    continue;
                }

                unset($rawInput['filters'][$unknownKey]);
            }

            $unknownFilterKeys = $remainingUnknown;
        }

        $unknownViewOptionKeys = $this->normalizeViewOptionsForValidation($rawInput, $modeOptionRules, $config);

        $effectivePerPage = $this->resolveEffectivePerPage($rawInput, $perPageConfig['options'], $perPageConfig['default']);
        $comparisonConfig = $config->getPeriodComparisonConfig();
        $comparisonMaxDays = ($comparisonConfig !== null && $comparisonConfig->isAuthorized($request))
            ? $comparisonConfig->getMaxWindowDays()
            : null;
        $comparisonTimezone = $config->resolveTimezone($request);
        $validator = $this->makeValidator($rawInput, $rules, $unknownFilterKeys, $config, $effectivePerPage, $unknownViewOptionKeys, $comparisonMaxDays, $comparisonTimezone);

        if ($validator->fails()) {
            if (! $isWebPageVisit) {
                throw new ValidationException($validator);
            }

            $validated = $this->handleInvalidWebQuery(
                $validator,
                $rawInput,
                $rules,
                $unknownFilterKeys,
                $config,
                $request,
                $targetMode,
                $perPageConfig['options'],
                $perPageConfig['default'],
                $unknownViewOptionKeys,
            );
        } else {
            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
        }

        return $this->buildState($table, $config, $request, $visibleColumns, $visibleFilters, $authorizedTabs, $validated, $modeConfig, $groupConfig, $rawInput);
    }

    /**
     * Validate and normalize a non-paginated query state payload (e.g. selection_summary or select_all_matching).
     *
     * @param  array<string, mixed>  $queryInput
     */
    public function validateQueryStateArray(
        AbstractTable $table,
        TableConfig $config,
        array $queryInput,
        Request $request,
    ): TableQueryState {
        $builder = TableBuilder::resolve($table, $config, $request);

        $visibleColumns = $this->resolveVisibleColumns($builder, $request);
        $visibleFilters = $this->resolveVisibleFilters($builder, $request);
        $authorizedTabs = $this->resolveAuthorizedTabs($builder, $request);
        $modeConfig = TableViewMode::resolveModeConfig($builder, $request);
        $groupConfig = $this->resolveGroupConfig($builder, $request);
        $allowedPresets = $this->resolveAllowedFilterPresetKeys($builder, $request);
        $rawInput = $this->normalizeRawInput($queryInput, $visibleFilters, $config->isVirtualized(), preserveViewOptionEmptyStrings: true);

        $targetMode = $this->resolveTargetViewMode($rawInput, $authorizedTabs, $modeConfig);
        $perPageConfig = TableViewMode::resolvePerPageConfig($config, $targetMode);
        $modeOptionRules = $targetMode?->viewOptionValidationRules($builder, $request) ?? [];
        $this->coerceViewOptionArrays($rawInput, $modeOptionRules);

        $rules = $this->buildRules($table, $config, $request, $visibleColumns, $visibleFilters, $authorizedTabs, $rawInput, $modeConfig['allowed'], $groupConfig['allowed'], $allowedPresets, $perPageConfig['options'], $targetMode, $modeOptionRules);
        $rules['now'] = ['nullable', 'date'];
        $rules['timezone'] = ['nullable', 'string', 'max:64'];

        $visibleFilterKeys = array_map(
            static fn (Filter $filter): string => $filter->getKey(),
            $visibleFilters,
        );

        $unknownFilterKeys = $this->findUnknownFilterKeys($rawInput, $visibleFilterKeys);

        if (! $config->usesStrictApiValidation() && $unknownFilterKeys !== []) {
            $remainingUnknown = [];

            foreach ($unknownFilterKeys as $unknownKey) {
                if (self::isPrototypePollutionKey($unknownKey)) {
                    $remainingUnknown[] = $unknownKey;

                    continue;
                }

                unset($rawInput['filters'][$unknownKey]);
            }

            $unknownFilterKeys = $remainingUnknown;
        }

        $unknownViewOptionKeys = $this->normalizeViewOptionsForValidation($rawInput, $modeOptionRules, $config);

        $effectivePerPage = $this->resolveEffectivePerPage($rawInput, $perPageConfig['options'], $perPageConfig['default']);
        $comparisonConfig = $config->getPeriodComparisonConfig();
        $comparisonMaxDays = ($comparisonConfig !== null && $comparisonConfig->isAuthorized($request))
            ? $comparisonConfig->getMaxWindowDays()
            : null;
        $comparisonTimezone = $config->resolveTimezone($request);
        $validator = $this->makeValidator($rawInput, $rules, $unknownFilterKeys, $config, $effectivePerPage, $unknownViewOptionKeys, $comparisonMaxDays, $comparisonTimezone);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        /** @var array<string, mixed> $validated */
        $validated = $validator->validated();

        $state = $this->buildState($table, $config, $request, $visibleColumns, $visibleFilters, $authorizedTabs, $validated, $modeConfig, $groupConfig, $rawInput);

        $now = $state->now;

        if (isset($validated['now']) && is_string($validated['now']) && $validated['now'] !== '') {
            $now = CarbonImmutable::parse($validated['now'])->utc()->toIso8601ZuluString();
        }

        $timezone = $state->timezone;

        if (isset($validated['timezone']) && is_string($validated['timezone']) && $validated['timezone'] !== '') {
            try {
                new DateTimeZone($validated['timezone']);
                $timezone = $validated['timezone'];
            } catch (\Throwable) {
                // Keep resolved config timezone when invalid timezone string is passed.
            }
        }

        if ($now === $state->now && $timezone === $state->timezone) {
            return $state;
        }

        return new TableQueryState(
            page: $state->page,
            cursor: $state->cursor,
            perPage: $state->perPage,
            sort: $state->sort,
            search: $state->search,
            filters: $state->filters,
            tab: $state->tab,
            filterPresets: $state->filterPresets,
            groupBy: $state->groupBy,
            view: $state->view,
            mode: $state->mode,
            now: $now,
            timezone: $timezone,
            dateStart: $state->dateStart,
            dateEnd: $state->dateEnd,
            datePeriod: $state->datePeriod,
            rangeOffset: $state->rangeOffset,
            rangeLimit: $state->rangeLimit,
            viewOptions: $state->viewOptions,
            compare: $state->compare,
            compareStart: $state->compareStart,
            compareEnd: $state->compareEnd,
            currency: $state->currency,
        );
    }

    /**
     * @return list<Column<mixed>>
     */
    private function resolveVisibleColumns(TableBuilder $builder, Request $request): array
    {
        return array_values(array_filter(
            $builder->columns(),
            static fn (Column $column): bool => $column->isVisible($request),
        ));
    }

    /**
     * @return list<Filter<Model>>
     */
    private function resolveVisibleFilters(TableBuilder $builder, Request $request): array
    {
        return array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));
    }

    /**
     * @return list<TableTab>
     */
    private function resolveAuthorizedTabs(TableBuilder $builder, Request $request): array
    {
        return array_values(array_filter(
            $builder->tabs(),
            static fn (TableTab $tab): bool => $tab->isAuthorized($request),
        ));
    }

    /**
     * Apply the deterministic 7-tier read state precedence:
     * 1. Explicit URL params > 2. ?view= / ?snapshot= > 3. TablePrefill > 4. StateStore > 5. Personal default view > 6. defaultView() > 7. Table defaults.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $explicitInput
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @param  list<TableTab>  $authorizedTabs
     * @param  array{allowed: list<string>, default: string, date_paginated: array<string, bool>, modes: array<string, TableViewMode>}  $modeConfig
     * @param  list<string>  $allowedGroups
     * @param  list<string>  $allowedPresets
     * @return array<string, mixed>
     */
    private function applyReadStatePrecedence(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
        array $explicitInput,
        array $visibleColumns,
        array $visibleFilters,
        array $authorizedTabs = [],
        array $modeConfig = ['allowed' => ['table'], 'default' => 'table', 'date_paginated' => [], 'modes' => []],
        array $allowedGroups = [],
        array $allowedPresets = [],
    ): array {
        $snapshotParam = isset($explicitInput['snapshot']) && is_string($explicitInput['snapshot'])
            ? trim($explicitInput['snapshot'])
            : '';
        $viewParam = isset($explicitInput['view']) && is_string($explicitInput['view'])
            ? trim($explicitInput['view'])
            : '';

        unset($explicitInput['snapshot']);

        $hasOtherExplicitParams = false;

        foreach (self::TABLE_QUERY_KEYS as $key) {
            if ($key === 'view' || $key === 'snapshot') {
                continue;
            }

            if (array_key_exists($key, $explicitInput)) {
                $hasOtherExplicitParams = true;

                break;
            }
        }

        $prefill = $table->resolvePrefill($request);
        $prefillQueryInput = $prefill !== null ? $prefill->toQueryInput() : [];

        $baseState = [];

        if ($snapshotParam !== '') {
            if ($config->allowsShareableSnapshots()) {
                $snapshotState = $this->resolveSnapshotManager()->resolve($snapshotParam, $table, $request);

                if (is_array($snapshotState)) {
                    $baseState = $this->sanitizeInheritedState($snapshotState, $table, $config, $request, $visibleColumns, $visibleFilters, $builder);
                }
            }
        } elseif ($viewParam !== '') {
            $resolvedView = $this->resolveViewById($viewParam, $table, $config, $builder, $request, $visibleColumns, $visibleFilters);

            if ($resolvedView !== null) {
                $baseState = $this->sanitizeInheritedState($resolvedView->state, $table, $config, $request, $visibleColumns, $visibleFilters, $builder);
                $baseState['view'] = $resolvedView->id;
                $explicitInput['view'] = $resolvedView->id;
            } else {
                $store = $this->resolvePreferenceManager()->resolveForTable($config);
                $matchesUnauthorizedPreset = $this->matchesUnauthorizedPreset($viewParam, $builder, $request);

                if ($matchesUnauthorizedPreset || $store->isServerBacked()) {
                    $explicitInput['view'] = null;
                }
            }
        } elseif ($prefillQueryInput !== []) {
            if (isset($prefillQueryInput['view']) && is_string($prefillQueryInput['view']) && trim($prefillQueryInput['view']) !== '') {
                $resolvedPrefillView = $this->resolveViewById(trim($prefillQueryInput['view']), $table, $config, $builder, $request, $visibleColumns, $visibleFilters);

                if ($resolvedPrefillView !== null) {
                    $baseState = $this->sanitizeInheritedState($resolvedPrefillView->state, $table, $config, $request, $visibleColumns, $visibleFilters, $builder);
                    $baseState['view'] = $resolvedPrefillView->id;
                }
            }

            unset($prefillQueryInput['view']);

            $sanitizedPrefill = $this->sanitizePrefillState(
                input: $prefillQueryInput,
                table: $table,
                config: $config,
                request: $request,
                visibleColumns: $visibleColumns,
                visibleFilters: $visibleFilters,
                authorizedTabs: $authorizedTabs,
                modeConfig: $modeConfig,
                allowedGroups: $allowedGroups,
                allowedPresets: $allowedPresets,
                baseState: $baseState,
            );

            foreach ($sanitizedPrefill as $key => $value) {
                if ($key === 'filters' && is_array($value) && isset($baseState['filters']) && is_array($baseState['filters'])) {
                    $mergedFilters = array_merge($baseState['filters'], $value);
                    $baseState['filters'] = $this->enforceMaxFilterCount(
                        $mergedFilters,
                        $config->resolveGuardrails()->getMaxFilterCount(),
                    );

                    continue;
                }

                $baseState[$key] = $value;
            }
        } elseif (! $hasOtherExplicitParams) {
            $persisted = $this->resolveStateManager()->resolveForTable($config)->get($request, $table->name());

            if (is_array($persisted) && $persisted !== []) {
                $baseState = $this->sanitizeInheritedState($persisted, $table, $config, $request, $visibleColumns, $visibleFilters, $builder);

                if (isset($persisted['view']) && is_string($persisted['view']) && $persisted['view'] !== '') {
                    $resolvedView = $this->resolveViewById($persisted['view'], $table, $config, $builder, $request, $visibleColumns, $visibleFilters);
                    $baseState['view'] = $resolvedView?->id;
                }
            } else {
                $personalDefault = $this->findPersonalDefaultView($table, $config, $request, $visibleColumns, $visibleFilters, $builder);

                if ($personalDefault !== null) {
                    $baseState = $this->sanitizeInheritedState($personalDefault->state, $table, $config, $request, $visibleColumns, $visibleFilters, $builder);
                    $baseState['view'] = $personalDefault->id;
                } else {
                    $phpDefaultId = $table->defaultView($request);

                    if ($phpDefaultId === null || $phpDefaultId === '') {
                        foreach ($builder->presetViews() as $preset) {
                            if ($preset->isDefault() && $preset->isAuthorized($request)) {
                                $phpDefaultId = $preset->getId();

                                break;
                            }
                        }
                    }

                    if (is_string($phpDefaultId) && $phpDefaultId !== '') {
                        $resolvedDefault = $this->resolveViewById($phpDefaultId, $table, $config, $builder, $request, $visibleColumns, $visibleFilters);

                        if ($resolvedDefault !== null) {
                            $baseState = $this->sanitizeInheritedState($resolvedDefault->state, $table, $config, $request, $visibleColumns, $visibleFilters, $builder);
                            $baseState['view'] = $resolvedDefault->id;
                        }
                    }
                }
            }
        }

        if ($baseState === []) {
            return $explicitInput;
        }

        $merged = $baseState;

        foreach ($explicitInput as $key => $value) {
            if ($key === 'presets' && ! array_key_exists('filter_presets', $explicitInput)) {
                $merged['filter_presets'] = $value;

                continue;
            }

            if ($key === 'calendar_start' && ! array_key_exists('date_start', $explicitInput)) {
                $merged['date_start'] = $value;

                continue;
            }

            if ($key === 'calendar_end' && ! array_key_exists('date_end', $explicitInput)) {
                $merged['date_end'] = $value;

                continue;
            }

            if ($key === 'filters' && is_array($value) && isset($merged['filters']) && is_array($merged['filters'])) {
                $merged['filters'] = array_merge($merged['filters'], $value);

                continue;
            }

            $merged[$key] = $value;
        }

        return $merged;
    }

    /**
     * Sanitize TablePrefill query state strictly against visible columns, visible filters, authorized options, and guardrails.
     *
     * @param  array<string, mixed>  $input
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @param  list<TableTab>  $authorizedTabs
     * @param  array{allowed: list<string>, default: string, date_paginated: array<string, bool>, modes: array<string, TableViewMode>}  $modeConfig
     * @param  list<string>  $allowedGroups
     * @param  list<string>  $allowedPresets
     * @param  array<string, mixed>  $baseState
     * @return array<string, mixed>
     */
    private function sanitizePrefillState(
        array $input,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $visibleColumns,
        array $visibleFilters,
        array $authorizedTabs,
        array $modeConfig,
        array $allowedGroups,
        array $allowedPresets,
        array $baseState = [],
    ): array {
        $allowedModes = $modeConfig['allowed'];
        $normalized = $this->normalizeRawInput($input, $visibleFilters, $config->isVirtualized());
        $sanitized = [];

        $prefillTargetMode = $this->resolveTargetViewMode(
            array_merge($baseState, $normalized),
            $authorizedTabs,
            $modeConfig,
        );
        $perPageConfig = TableViewMode::resolvePerPageConfig($config, $prefillTargetMode);

        if (array_key_exists('per_page', $normalized) && $normalized['per_page'] !== null) {
            $rawPerPage = $normalized['per_page'];

            if ((is_int($rawPerPage) || is_string($rawPerPage)) && filter_var($rawPerPage, FILTER_VALIDATE_INT) !== false) {
                $perPage = (int) $rawPerPage;

                if (in_array($perPage, $perPageConfig['options'], true)) {
                    $sanitized['per_page'] = $perPage;
                }
            }
        }

        if (array_key_exists('page', $normalized) && $normalized['page'] !== null) {
            $rawPage = $normalized['page'];

            if ((is_int($rawPage) || is_string($rawPage)) && filter_var($rawPage, FILTER_VALIDATE_INT) !== false) {
                $page = (int) $rawPage;
                $effectivePerPage = max(1, (int) ($sanitized['per_page'] ?? $baseState['per_page'] ?? $perPageConfig['default']));
                $safeMaxPage = intdiv(PHP_INT_MAX, $effectivePerPage);
                $maxPage = $config->getMaxPage();

                if ($page >= 1 && $page <= $safeMaxPage && ($maxPage === null || $page <= $maxPage)) {
                    $sanitized['page'] = $page;
                }
            }
        }

        $searchConfig = $table->search();
        $guardrails = $config->resolveGuardrails();

        if ($searchConfig !== null && array_key_exists('search', $normalized)) {
            if ($normalized['search'] === null) {
                $sanitized['search'] = null;
            } elseif (is_string($normalized['search'])) {
                $trimmed = trim($normalized['search']);

                if ($trimmed !== '' && mb_strlen($trimmed) <= $searchConfig->getMaxLength()) {
                    $maxTerms = $guardrails->getMaxSearchTerms();
                    $withinTerms = true;

                    if ($maxTerms !== null) {
                        $parts = preg_split('/\s+/', $trimmed);
                        $terms = is_array($parts) ? array_filter($parts, static fn (string $t): bool => $t !== '') : [];
                        $withinTerms = count($terms) <= $maxTerms;
                    }

                    if ($withinTerms) {
                        $sanitized['search'] = $trimmed;
                    }
                }
            }
        }

        if (isset($normalized['sort']) && is_array($normalized['sort'])) {
            $sortableKeys = [];

            foreach ($visibleColumns as $column) {
                if ($column->isSortable()) {
                    $sortableKeys[$column->getKey()] = true;
                }
            }

            $maxSort = $config->allowsMultiSort() ? max(1, $config->getMaxSortColumns()) : 1;
            $sorts = [];
            $seen = [];

            foreach ($normalized['sort'] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                $col = $entry['column'] ?? null;

                if (! is_string($col) || ! isset($sortableKeys[$col]) || isset($seen[$col])) {
                    continue;
                }

                $dir = strtolower((string) ($entry['direction'] ?? 'asc'));
                $seen[$col] = true;
                $sorts[] = [
                    'column' => $col,
                    'direction' => $dir === 'desc' ? 'desc' : 'asc',
                ];

                if (count($sorts) >= $maxSort) {
                    break;
                }
            }

            if ($sorts !== []) {
                $sanitized['sort'] = $sorts;
            }
        }

        if (isset($normalized['tab']) && is_string($normalized['tab']) && $normalized['tab'] !== '') {
            $tabKeys = array_map(static fn (TableTab $tab): string => $tab->getKey(), $authorizedTabs);

            if (mb_strlen($normalized['tab']) <= 128 && in_array($normalized['tab'], $tabKeys, true)) {
                $sanitized['tab'] = $normalized['tab'];
            }
        }

        if (isset($normalized['mode']) && is_string($normalized['mode']) && mb_strlen($normalized['mode']) <= 64 && in_array($normalized['mode'], $allowedModes, true)) {
            $sanitized['mode'] = $normalized['mode'];
        }

        if (isset($normalized['group_by'])) {
            $prefillLevels = $this->filterAllowedGroupLevels($normalized['group_by'], $allowedGroups, $config->getMaxGroupLevels());

            if ($prefillLevels !== []) {
                $sanitized['group_by'] = implode(',', $prefillLevels);
            }
        }

        if (isset($normalized['filter_presets']) && is_array($normalized['filter_presets'])) {
            $validPresets = [];

            foreach ($normalized['filter_presets'] as $presetKey) {
                if (is_string($presetKey) && mb_strlen($presetKey) <= 128 && in_array($presetKey, $allowedPresets, true)) {
                    $validPresets[] = $presetKey;
                }
            }

            $validPresets = array_values(array_unique($validPresets));

            if ($validPresets !== []) {
                $sanitized['filter_presets'] = $validPresets;
            }
        }

        if (isset($normalized['filters']) && is_array($normalized['filters'])) {
            $filterByKey = [];

            foreach ($visibleFilters as $filter) {
                $filterByKey[$filter->getKey()] = $filter;
            }

            /** @var array<string, mixed> $candidateFilters */
            $candidateFilters = $normalized['filters'];
            $validFilters = $this->validateCandidateFilters($candidateFilters, $filterByKey, $table, $request);

            // Re-validate surviving filters when any entry dropped so dependent cascading filters also drop cleanly.
            if (count($validFilters) < count($candidateFilters) && $validFilters !== []) {
                $validFilters = $this->validateCandidateFilters($validFilters, $filterByKey, $table, $request);
            }

            $validFilters = $this->enforceMaxFilterCount($validFilters, $guardrails->getMaxFilterCount());

            if ($validFilters !== []) {
                $sanitized['filters'] = $validFilters;
            }
        }

        $comparisonConfig = $config->getPeriodComparisonConfig();

        if ($comparisonConfig !== null && $comparisonConfig->isAuthorized($request)) {
            if (isset($normalized['compare']) && is_string($normalized['compare'])) {
                $compareMode = $normalized['compare'];

                if ($compareMode === ComparisonMode::Off->value || $comparisonConfig->allowsMode($compareMode)) {
                    $sanitized['compare'] = $compareMode;
                }
            }

            if (($sanitized['compare'] ?? null) === ComparisonMode::Custom->value) {
                $tz = $config->resolveTimezone($request);
                $rawCStart = is_string($normalized['compare_start'] ?? null) ? $normalized['compare_start'] : null;
                $rawCEnd = is_string($normalized['compare_end'] ?? null) ? $normalized['compare_end'] : null;
                $parsedCStart = $rawCStart !== null ? DateWindowResolver::parseStrictIsoDate($rawCStart, $tz) : null;
                $parsedCEnd = $rawCEnd !== null ? DateWindowResolver::parseStrictIsoDate($rawCEnd, $tz) : null;

                if (
                    $parsedCStart !== null
                    && $parsedCEnd !== null
                    && ! $parsedCEnd->lt($parsedCStart)
                    && DateWindowResolver::countInclusiveCalendarDays($parsedCStart, $parsedCEnd) <= $comparisonConfig->getMaxWindowDays()
                ) {
                    $sanitized['compare_start'] = $parsedCStart->toDateString();
                    $sanitized['compare_end'] = $parsedCEnd->toDateString();
                }
            }
        }

        $fxConfig = $config->getFxConfig();

        if ($fxConfig !== null && $fxConfig->isAuthorized($request) && isset($normalized['currency']) && is_string($normalized['currency'])) {
            $allowedCurrency = $fxConfig->allowsUserToggle()
                ? $fxConfig->allowsCurrency($normalized['currency'])
                : ($normalized['currency'] === $fxConfig->getReportingCurrency());

            if ($allowedCurrency) {
                $sanitized['currency'] = $normalized['currency'];
            }
        }

        return $sanitized;
    }

    /**
     * @param  array<string, mixed>  $candidateFilters
     * @param  array<string, Filter<Model>>  $filterByKey
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>
     */
    private function validateCandidateFilters(
        array $candidateFilters,
        array $filterByKey,
        AbstractTable $table,
        Request $request,
    ): array {
        $validFilters = [];

        foreach ($candidateFilters as $key => $val) {
            $strKey = (string) $key;

            if (! isset($filterByKey[$strKey])) {
                continue;
            }

            $filterRules = [];

            foreach ($filterByKey[$strKey]->validationRulesForTable($table, $request, $candidateFilters) as $subKey => $subRules) {
                $path = $subKey === '' ? $strKey : "{$strKey}.{$subKey}";
                $filterRules[$path] = $subRules;
            }

            $check = Validator::make([$strKey => $val], $filterRules);

            if (! $check->fails()) {
                $validFilters[$strKey] = $val;
            }
        }

        return $validFilters;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function enforceMaxFilterCount(array $filters, ?int $maxFilters): array
    {
        if ($maxFilters === null) {
            return $filters;
        }

        $capped = [];
        $activeCount = 0;

        foreach ($filters as $key => $val) {
            $isActive = $val !== null && $val !== '' && $val !== [];

            if ($isActive) {
                if ($activeCount >= $maxFilters) {
                    continue;
                }

                $activeCount++;
            }

            $capped[$key] = $val;
        }

        return $capped;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     */
    private function resolveViewById(
        string $viewId,
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
        array $visibleColumns,
        array $visibleFilters,
    ): ?SavedViewData {
        foreach ($builder->presetViews() as $preset) {
            if (! $preset->isAuthorized($request)) {
                continue;
            }

            if ($preset->getId() === $viewId || $preset->getKey() === $viewId) {
                return $preset
                    ->toSavedViewData($table->schemaVersion())
                    ->migrateAndSanitize($table, $config, $visibleColumns, $visibleFilters, $request, $builder);
            }
        }

        if (! $config->allowsSavedViews()) {
            return null;
        }

        $store = $this->resolvePreferenceManager()->resolveForTable($config);

        foreach ($store->listViews($request, $table->name()) as $savedView) {
            if ($savedView->id === $viewId) {
                return $savedView->migrateAndSanitize($table, $config, $visibleColumns, $visibleFilters, $request, $builder);
            }
        }

        return null;
    }

    private function matchesUnauthorizedPreset(string $viewId, TableBuilder $builder, Request $request): bool
    {
        foreach ($builder->presetViews() as $preset) {
            if (($preset->getId() === $viewId || $preset->getKey() === $viewId) && ! $preset->isAuthorized($request)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     */
    private function findPersonalDefaultView(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $visibleColumns,
        array $visibleFilters,
        ?TableBuilder $builder = null,
    ): ?SavedViewData {
        if (! $config->allowsSavedViews()) {
            return null;
        }

        $store = $this->resolvePreferenceManager()->resolveForTable($config);

        foreach ($store->listViews($request, $table->name()) as $view) {
            if ($view->isDefault) {
                return $view->migrateAndSanitize($table, $config, $visibleColumns, $visibleFilters, $request, $builder);
            }
        }

        return null;
    }

    /**
     * Sanitize state resolved from a view, snapshot, or persisted StateStore against current schema and rules.
     *
     * @param  array<string, mixed>  $state
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @return array<string, mixed>
     */
    private function sanitizeInheritedState(
        array $state,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $visibleColumns,
        array $visibleFilters,
        ?TableBuilder $builder = null,
    ): array {
        $storedVersion = isset($state['schema_version']) && is_numeric($state['schema_version'])
            ? (int) $state['schema_version']
            : $table->schemaVersion();

        if ($storedVersion < $table->schemaVersion()) {
            $state = $table->migrateSavedState($state, $storedVersion);
        }

        $resolvedBuilder = $builder ?? TableBuilder::resolve($table, $config, $request);
        $sanitized = SavedViewData::sanitizeState($state, $config, $visibleColumns, $visibleFilters, $table, $request, $resolvedBuilder);
        $tabKeys = array_map(
            static fn (TableTab $tab): string => $tab->getKey(),
            $this->resolveAuthorizedTabs($resolvedBuilder, $request),
        );
        $modeKeys = TableViewMode::resolveModeConfig($resolvedBuilder, $request)['allowed'];
        $groupKeys = $this->resolveGroupConfig($resolvedBuilder, $request)['allowed'];
        $presetKeys = $this->resolveAllowedFilterPresetKeys($resolvedBuilder, $request);

        if (isset($sanitized['tab']) && (! is_string($sanitized['tab']) || ! in_array($sanitized['tab'], $tabKeys, true))) {
            unset($sanitized['tab']);
        }

        if (isset($sanitized['mode']) && ! in_array($sanitized['mode'], $modeKeys, true)) {
            unset($sanitized['mode']);
        }

        if (isset($sanitized['group_by'])) {
            $inheritedLevels = $this->filterAllowedGroupLevels($sanitized['group_by'], $groupKeys, $config->getMaxGroupLevels());

            if ($inheritedLevels === []) {
                unset($sanitized['group_by']);
            } else {
                $sanitized['group_by'] = implode(',', $inheritedLevels);
            }
        }

        $fxConfig = $config->getFxConfig();

        if (isset($sanitized['currency'])) {
            if ($fxConfig === null || ! $fxConfig->isAuthorized($request) || ! is_string($sanitized['currency'])) {
                unset($sanitized['currency']);
            } else {
                $normalizedCurrency = strtolower(trim($sanitized['currency'])) === 'native'
                    ? 'native'
                    : FxRateKey::normalizeCurrency($sanitized['currency']);
                $isAllowed = $fxConfig->allowsUserToggle()
                    ? $fxConfig->allowsCurrency($normalizedCurrency)
                    : ($normalizedCurrency === $fxConfig->getReportingCurrency());

                if (! $isAllowed) {
                    unset($sanitized['currency']);
                } else {
                    $sanitized['currency'] = $normalizedCurrency;
                }
            }
        }

        if (isset($sanitized['filter_presets']) && is_array($sanitized['filter_presets'])) {
            $sanitized['filter_presets'] = array_values(array_filter(
                $sanitized['filter_presets'],
                static fn (mixed $key): bool => is_string($key) && in_array($key, $presetKeys, true),
            ));
        }

        foreach (['page', 'cursor'] as $paginationKey) {
            if (array_key_exists($paginationKey, $state)) {
                $sanitized[$paginationKey] = $state[$paginationKey];
            }
        }

        $normalized = $this->normalizeRawInput($sanitized, $visibleFilters, $config->isVirtualized());

        if (isset($normalized['filters']) && is_array($normalized['filters'])) {
            $filterByKey = [];

            foreach ($visibleFilters as $filter) {
                $filterByKey[$filter->getKey()] = $filter;
            }

            $validFilters = [];
            /** @var array<string, mixed> $submittedFilters */
            $submittedFilters = $normalized['filters'];

            foreach ($normalized['filters'] as $key => $val) {
                $strKey = (string) $key;

                if (! isset($filterByKey[$strKey])) {
                    continue;
                }

                $filterRules = [];

                foreach ($filterByKey[$strKey]->validationRulesForTable($table, $request, $submittedFilters) as $subKey => $subRules) {
                    $path = $subKey === '' ? $strKey : "{$strKey}.{$subKey}";
                    $filterRules[$path] = $subRules;
                }

                $check = Validator::make([$strKey => $val], $filterRules);

                if (! $check->fails()) {
                    $validFilters[$strKey] = $val;
                }
            }

            $normalized['filters'] = $validFilters;
        }

        return $normalized;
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

    /**
     * @return array<string, mixed>
     */
    private function extractRawInput(TableConfig $config, Request $request, bool $isWebPageVisit = false): array
    {
        $prefix = $config->getUrlParamPrefix();

        if ($prefix === null || $prefix === '') {
            /** @var array<string, mixed> $query */
            $query = $request->query();

            return $this->restoreEmptyViewOptionStrings($query, $request, null);
        }

        $scoped = $request->query($prefix);

        if (is_array($scoped)) {
            return $this->restoreEmptyViewOptionStrings($scoped, $request, $prefix);
        }

        if (! $isWebPageVisit) {
            /** @var array<string, mixed> $query */
            $query = $request->query();

            return $this->restoreEmptyViewOptionStrings($query, $request, null);
        }

        return [];
    }

    /**
     * Restore explicit empty query-string entries under `view_options` that ConvertEmptyStringsToNull turned into null.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function restoreEmptyViewOptionStrings(array $query, Request $request, ?string $prefix): array
    {
        if (! isset($query['view_options']) || ! is_array($query['view_options'])) {
            return $query;
        }

        if (! $this->containsNullValue($query['view_options'])) {
            return $query;
        }

        $rawQueryString = $request->server->get('QUERY_STRING');

        if (! is_string($rawQueryString) || $rawQueryString === '') {
            return $query;
        }

        parse_str($rawQueryString, $rawParsed);
        $rawScope = ($prefix !== null && $prefix !== '')
            ? ($rawParsed[$prefix] ?? null)
            : $rawParsed;
        $rawViewOptions = is_array($rawScope) ? ($rawScope['view_options'] ?? null) : null;

        if (! is_array($rawViewOptions)) {
            return $query;
        }

        foreach ($query['view_options'] as $optKey => $optValue) {
            if (self::isPrototypePollutionKey($optKey) || ! array_key_exists($optKey, $rawViewOptions)) {
                continue;
            }

            $rawValue = $rawViewOptions[$optKey];

            if ($optValue === null && is_string($rawValue) && trim($rawValue) === '') {
                $query['view_options'][$optKey] = '';

                continue;
            }

            if (is_array($optValue) && is_array($rawValue) && ! self::hasPrototypePollutionKeys($optValue)) {
                foreach ($optValue as $idx => $item) {
                    if ($item === null && array_key_exists($idx, $rawValue) && is_string($rawValue[$idx]) && trim($rawValue[$idx]) === '') {
                        $query['view_options'][$optKey][$idx] = '';
                    }
                }
            }
        }

        return $query;
    }

    /**
     * @param  array<mixed>  $values
     */
    private function containsNullValue(array $values): bool
    {
        foreach ($values as $value) {
            if ($value === null) {
                return true;
            }

            if (is_array($value) && in_array(null, $value, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<Filter<Model>>  $visibleFilters
     * @return array<string, mixed>
     */
    private function normalizeRawInput(
        array $input,
        array $visibleFilters,
        bool $isVirtualized = false,
        bool $preserveViewOptionEmptyStrings = false,
    ): array {
        $scalarKeys = ['page', 'cursor', 'per_page', 'tab', 'group_by', 'view', 'mode', 'date_start', 'calendar_start', 'date_end', 'calendar_end', 'date_period', 'compare', 'compare_start', 'compare_end', 'currency'];

        if ($isVirtualized) {
            $scalarKeys[] = 'range_offset';
            $scalarKeys[] = 'range_limit';
        }

        foreach ($scalarKeys as $scalarKey) {
            if (array_key_exists($scalarKey, $input) && $input[$scalarKey] === '') {
                $input[$scalarKey] = null;
            }
        }

        if (array_key_exists('currency', $input) && is_string($input['currency'])) {
            $trimmedCurrency = trim($input['currency']);
            $input['currency'] = $trimmedCurrency === ''
                ? null
                : (strtolower($trimmedCurrency) === 'native' ? 'native' : FxRateKey::normalizeCurrency($trimmedCurrency));
        }

        if (array_key_exists('group_by', $input)) {
            $rawGroupBy = $input['group_by'];

            if ($rawGroupBy === null || $rawGroupBy === '' || $rawGroupBy === []) {
                $input['group_by'] = null;
            } elseif (is_string($rawGroupBy)) {
                $levels = array_values(array_filter(
                    array_map('trim', explode(',', $rawGroupBy)),
                    static fn (string $segment): bool => $segment !== '',
                ));
                $input['group_by'] = $levels === [] ? null : $levels;
            } elseif (is_array($rawGroupBy)) {
                $normalizedLevels = [];

                foreach ($rawGroupBy as $gKey => $gValue) {
                    if (self::isPrototypePollutionKey($gKey)) {
                        $normalizedLevels[$gKey] = $gValue;

                        continue;
                    }

                    if (is_string($gValue)) {
                        $trimmedLevel = trim($gValue);

                        if ($trimmedLevel !== '') {
                            $normalizedLevels[] = $trimmedLevel;
                        }

                        continue;
                    }

                    $normalizedLevels[] = $gValue;
                }

                $input['group_by'] = $normalizedLevels === [] ? null : $normalizedLevels;
            }
        }

        if (array_key_exists('compare', $input) && is_string($input['compare'])) {
            $trimmedCompare = strtolower(trim($input['compare']));
            $input['compare'] = $trimmedCompare === '' ? null : $trimmedCompare;
        }

        foreach (['compare_start', 'compare_end'] as $compareDateKey) {
            if (array_key_exists($compareDateKey, $input) && is_string($input[$compareDateKey])) {
                $trimmedCompareDate = trim($input[$compareDateKey]);
                $input[$compareDateKey] = $trimmedCompareDate === '' ? null : $trimmedCompareDate;
            }
        }

        if (array_key_exists('calendar_start', $input) && ($input['date_start'] ?? null) === null) {
            $input['date_start'] = $input['calendar_start'];
        }
        unset($input['calendar_start']);

        if (array_key_exists('calendar_end', $input) && ($input['date_end'] ?? null) === null) {
            $input['date_end'] = $input['calendar_end'];
        }
        unset($input['calendar_end']);

        if (array_key_exists('date_period', $input) && is_string($input['date_period'])) {
            $trimmedPeriod = strtolower(trim($input['date_period']));
            $input['date_period'] = $trimmedPeriod === '' ? null : $trimmedPeriod;
        }

        if (array_key_exists('presets', $input) && ! array_key_exists('filter_presets', $input)) {
            $input['filter_presets'] = $input['presets'];
        }
        unset($input['presets']);

        if (array_key_exists('filter_presets', $input) && is_string($input['filter_presets'])) {
            $input['filter_presets'] = array_values(array_filter(
                array_map('trim', explode(',', $input['filter_presets'])),
                static fn (string $v): bool => $v !== '',
            ));
        }

        if (array_key_exists('search', $input) && is_string($input['search'])) {
            $trimmed = trim($input['search']);
            $input['search'] = $trimmed === '' ? null : $trimmed;
        }

        if (array_key_exists('sort', $input)) {
            if (is_string($input['sort'])) {
                if (trim($input['sort']) === '') {
                    unset($input['sort'], $input['direction']);
                } else {
                    $direction = is_string($input['direction'] ?? null)
                        ? strtolower((string) $input['direction'])
                        : 'asc';
                    $input['sort'] = [[
                        'column' => trim($input['sort']),
                        'direction' => $direction,
                    ]];
                    unset($input['direction']);
                }
            } elseif (is_array($input['sort'])) {
                $normalizedSorts = [];

                foreach ($input['sort'] as $sortKey => $entry) {
                    if (self::isPrototypePollutionKey($sortKey) || (is_array($entry) && self::hasPrototypePollutionKeys($entry))) {
                        $normalizedSorts[$sortKey] = $entry;

                        continue;
                    }

                    if (! is_array($entry)) {
                        $normalizedSorts[] = $entry;

                        continue;
                    }

                    $col = $entry['column'] ?? null;
                    $dir = $entry['direction'] ?? 'asc';

                    if ($col === '' || $col === null) {
                        continue;
                    }

                    $normalizedSorts[] = [
                        'column' => $col,
                        'direction' => is_string($dir) ? strtolower($dir) : $dir,
                    ];
                }

                $input['sort'] = $normalizedSorts;
            }
        }

        if (array_key_exists('filters', $input) && is_array($input['filters'])) {
            $booleanKeys = [];

            foreach ($visibleFilters as $filter) {
                if ($filter instanceof BooleanFilter || ($filter instanceof CommentsFilter && $filter->isBooleanMode())) {
                    $booleanKeys[$filter->getKey()] = true;
                }
            }

            /** @var array<string, mixed> $normalizedFilters */
            $normalizedFilters = $this->coerceEmptyStringsToNull($input['filters']);

            foreach ($booleanKeys as $key => $_) {
                if (! array_key_exists($key, $normalizedFilters)) {
                    continue;
                }

                $rawBool = $normalizedFilters[$key];

                if (is_string($rawBool)) {
                    $lower = strtolower($rawBool);

                    if ($lower === 'true') {
                        $normalizedFilters[$key] = true;
                    } elseif ($lower === 'false') {
                        $normalizedFilters[$key] = false;
                    }
                }
            }

            $input['filters'] = $normalizedFilters;
        }

        if (array_key_exists('view_options', $input)) {
            if ($input['view_options'] === '') {
                $input['view_options'] = null;
            } elseif (is_array($input['view_options']) && ! $preserveViewOptionEmptyStrings) {
                $input['view_options'] = $this->coerceEmptyStringsToNull($input['view_options']);
            }
        }

        return $input;
    }

    private function coerceEmptyStringsToNull(mixed $value): mixed
    {
        if ($value === '') {
            return null;
        }

        if (! is_array($value)) {
            return $value;
        }

        $result = [];

        foreach ($value as $k => $v) {
            $result[$k] = $this->coerceEmptyStringsToNull($v);
        }

        return $result;
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @param  list<TableTab>  $authorizedTabs
     * @param  array<string, mixed>  $rawInput
     * @param  list<string>  $allowedModes
     * @param  list<string>  $allowedGroups
     * @param  list<string>  $allowedPresets
     * @param  list<int>|null  $perPageOptions
     * @param  array<string, list<mixed>>  $modeOptionRules
     * @return array<string, list<mixed>>
     */
    private function buildRules(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $visibleColumns,
        array $visibleFilters,
        array $authorizedTabs = [],
        array $rawInput = [],
        array $allowedModes = ['table'],
        array $allowedGroups = [],
        array $allowedPresets = [],
        ?array $perPageOptions = null,
        ?TableViewMode $targetMode = null,
        array $modeOptionRules = [],
    ): array {
        $sortableKeys = [];

        foreach ($visibleColumns as $column) {
            if ($column->isSortable()) {
                $sortableKeys[] = $column->getKey();
            }
        }

        $maxSort = $config->allowsMultiSort() ? max(1, $config->getMaxSortColumns()) : 1;
        $searchConfig = $table->search();

        $tabKeys = array_map(
            static fn (TableTab $tab): string => $tab->getKey(),
            $authorizedTabs,
        );

        $isUnpaginated = $config->getPaginationMode() === PaginationMode::None;
        $pageRules = ['nullable', 'integer', 'min:1'];
        $maxPage = $config->getMaxPage();

        if (! $isUnpaginated && $maxPage !== null) {
            $pageRules[] = 'max:'.$maxPage;
        }

        $rules = [
            'page' => $pageRules,
            'cursor' => ['nullable', 'string', 'max:512'],
            'per_page' => $isUnpaginated
                ? ['nullable', 'integer', 'min:1']
                : ['nullable', 'integer', Rule::in($perPageOptions ?? $config->getPerPageOptions())],
            'sort' => ['nullable', 'array', 'max:'.$maxSort],
            'sort.*.column' => ['required', 'string', Rule::in($sortableKeys)],
            'sort.*.direction' => ['required', 'string', Rule::in(['asc', 'desc'])],
            'filters' => ['nullable', 'array'],
            'tab' => $tabKeys !== []
                ? ['nullable', 'string', 'max:128', Rule::in($tabKeys)]
                : ['nullable', 'string', 'max:128'],
            'filter_presets' => ['nullable', 'array'],
            'filter_presets.*' => ['string', 'max:128', Rule::in($allowedPresets)],
            'group_by' => $allowedGroups !== []
                ? ['nullable', 'array', 'max:'.max(1, $config->getMaxGroupLevels())]
                : ['nullable', 'prohibited'],
            'group_by.*' => ['string', 'max:128', 'distinct', Rule::in($allowedGroups)],
            'view' => ['nullable', 'string', 'max:128'],
            'mode' => ['nullable', 'string', 'max:64', Rule::in($allowedModes)],
            'date_start' => ['nullable', 'date'],
            'date_end' => ['nullable', 'date', 'after_or_equal:date_start'],
            'date_period' => [
                'nullable',
                'string',
                Rule::in(
                    ($targetMode !== null && $targetMode->isDatePaginated())
                        ? ($targetMode->supportedDatePeriods() ?: DateWindowResolver::PERIODS)
                        : DateWindowResolver::PERIODS
                ),
            ],
            'range_offset' => $config->isVirtualized()
                ? ['nullable', 'integer', 'min:0']
                : ['prohibited'],
            'range_limit' => $config->isVirtualized()
                ? ['nullable', 'integer', 'min:1', 'max:'.($config->getVirtualChunkSize() * 5)]
                : ['prohibited'],
        ];

        if ($searchConfig !== null) {
            $rules['search'] = ['nullable', 'string', 'max:'.$searchConfig->getMaxLength()];
        } else {
            $rules['search'] = ['nullable', 'prohibited'];
        }

        /** @var array<string, mixed> $submittedFilters */
        $submittedFilters = isset($rawInput['filters']) && is_array($rawInput['filters'])
            ? $rawInput['filters']
            : [];

        foreach ($visibleFilters as $filter) {
            foreach ($filter->validationRulesForTable($table, $request, $submittedFilters) as $subKey => $subRules) {
                $path = $subKey === ''
                    ? "filters.{$filter->getKey()}"
                    : "filters.{$filter->getKey()}.{$subKey}";
                $rules[$path] = $subRules;
            }
        }

        if ($modeOptionRules === []) {
            $rules['view_options'] = $config->usesStrictApiValidation()
                ? ['nullable', 'array', 'max:0']
                : ['nullable', 'array'];
        } else {
            $rules['view_options'] = ['nullable', 'array'];

            foreach ($modeOptionRules as $optKey => $optRules) {
                $rules["view_options.{$optKey}"] = $optRules;
            }
        }

        $comparisonConfig = $config->getPeriodComparisonConfig();

        if ($comparisonConfig !== null && $comparisonConfig->isAuthorized($request)) {
            $rules['compare'] = ['nullable', 'string', Rule::in([ComparisonMode::Off->value, ...$comparisonConfig->getAllowedModeValues()])];
            $rules['compare_start'] = ['nullable', 'date_format:Y-m-d'];
            $compareEndRules = ['nullable', 'date_format:Y-m-d'];

            if (isset($rawInput['compare_start']) && is_string($rawInput['compare_start']) && $rawInput['compare_start'] !== '') {
                $compareEndRules[] = 'after_or_equal:compare_start';
            }

            $rules['compare_end'] = $compareEndRules;
        }

        $fxConfig = $config->getFxConfig();
        $fxAuthorized = $fxConfig !== null && $fxConfig->isAuthorized($request);

        if (! $fxAuthorized) {
            $rules['currency'] = $config->usesStrictApiValidation()
                ? ['nullable', 'prohibited']
                : ['nullable'];
        } elseif (! $fxConfig->allowsUserToggle()) {
            $lockedValues = $fxConfig->getReportingCurrency() !== null
                ? [$fxConfig->getReportingCurrency()]
                : ($fxConfig->allowsNative() ? ['native'] : []);
            $rules['currency'] = $lockedValues !== []
                ? ['nullable', 'string', Rule::in($lockedValues)]
                : ['nullable', 'prohibited'];
        } else {
            $allowedCurrencyValues = $fxConfig->getAllowedCurrencyValues();
            $rules['currency'] = $allowedCurrencyValues !== []
                ? ['nullable', 'string', Rule::in($allowedCurrencyValues)]
                : ['nullable', 'prohibited'];
        }

        return $rules;
    }

    /**
     * Coerce CSV strings and empty sentinels for array-typed view_options entries,
     * and normalize remaining empty strings to null once active mode rules are known.
     *
     * @param  array<string, mixed>  $rawInput
     * @param  array<string, list<mixed>>  $modeOptionRules
     */
    private function coerceViewOptionArrays(array &$rawInput, array $modeOptionRules): void
    {
        if (! isset($rawInput['view_options']) || ! is_array($rawInput['view_options'])) {
            return;
        }

        $arrayOptionKeys = [];

        foreach ($modeOptionRules as $optKey => $optRules) {
            if (str_ends_with($optKey, '.*')) {
                $baseKey = substr($optKey, 0, -2);

                if ($baseKey !== '' && ! str_contains($baseKey, '.')) {
                    $arrayOptionKeys[$baseKey] = true;
                }

                continue;
            }

            if (! str_contains($optKey, '.') && in_array('array', $optRules, true)) {
                $arrayOptionKeys[$optKey] = true;
            }
        }

        foreach ($rawInput['view_options'] as $optKey => $rawValue) {
            $strKey = (string) $optKey;

            if (isset($arrayOptionKeys[$strKey])) {
                if (is_string($rawValue)) {
                    $rawInput['view_options'][$optKey] = PivotView::extractRequestKeyList($rawValue);

                    continue;
                }

                if (
                    is_array($rawValue)
                    && ! self::hasPrototypePollutionKeys($rawValue)
                    && $this->isEmptyStringSentinelList($rawValue)
                ) {
                    $rawInput['view_options'][$optKey] = [];

                    continue;
                }
            }

            $rawInput['view_options'][$optKey] = $this->coerceEmptyStringsToNull($rawValue);
        }
    }

    /**
     * @param  array<mixed>  $values
     */
    private function isEmptyStringSentinelList(array $values): bool
    {
        if ($values === [] || ! array_is_list($values)) {
            return false;
        }

        foreach ($values as $item) {
            if (! is_string($item) || trim($item) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $allowedGroups
     * @return list<string>
     */
    private function filterAllowedGroupLevels(mixed $rawGroupBy, array $allowedGroups, int $maxLevels): array
    {
        $rawList = is_array($rawGroupBy)
            ? $rawGroupBy
            : (is_string($rawGroupBy) ? explode(',', $rawGroupBy) : []);
        $allowedSet = array_flip($allowedGroups);
        $clean = [];
        $seen = [];
        $limit = max(1, $maxLevels);

        foreach ($rawList as $item) {
            if (! is_string($item)) {
                continue;
            }

            $trimmed = trim($item);

            if ($trimmed === '' || mb_strlen($trimmed) > 128 || ! isset($allowedSet[$trimmed]) || isset($seen[$trimmed])) {
                continue;
            }

            $seen[$trimmed] = true;
            $clean[] = $trimmed;

            if (count($clean) >= $limit) {
                break;
            }
        }

        return $clean;
    }

    /**
     * Normalize `view_options` according to mode rules and strict API validation, returning unknown keys that must fail.
     *
     * @param  array<string, mixed>  $rawInput
     * @param  array<string, list<mixed>>  $modeOptionRules
     * @return list<string>
     */
    private function normalizeViewOptionsForValidation(array &$rawInput, array $modeOptionRules, TableConfig $config): array
    {
        if (! isset($rawInput['view_options']) || ! is_array($rawInput['view_options'])) {
            return [];
        }

        if ($modeOptionRules === []) {
            if ($config->usesStrictApiValidation()) {
                return [];
            }

            $prototypeKeys = [];

            foreach (array_keys($rawInput['view_options']) as $optKey) {
                $strKey = (string) $optKey;

                if (self::isPrototypePollutionKey($strKey)) {
                    $prototypeKeys[] = $strKey;
                }
            }

            if ($prototypeKeys === []) {
                $rawInput['view_options'] = [];
            }

            return $prototypeKeys;
        }

        $allowedKeys = array_flip(array_map('strval', array_keys($modeOptionRules)));
        $unknown = [];

        foreach ($rawInput['view_options'] as $optKey => $_) {
            $strKey = (string) $optKey;

            if (! isset($allowedKeys[$strKey])) {
                $unknown[] = $strKey;
            }
        }

        if ($config->usesStrictApiValidation() || $unknown === []) {
            return $unknown;
        }

        $remainingUnknown = [];

        foreach ($unknown as $unknownKey) {
            if (self::isPrototypePollutionKey($unknownKey)) {
                $remainingUnknown[] = $unknownKey;

                continue;
            }

            unset($rawInput['view_options'][$unknownKey]);
        }

        return $remainingUnknown;
    }

    /**
     * @param  array<string, mixed>  $rawInput
     * @param  list<string>  $visibleFilterKeys
     * @return list<string>
     */
    private function findUnknownFilterKeys(array $rawInput, array $visibleFilterKeys): array
    {
        if (! isset($rawInput['filters']) || ! is_array($rawInput['filters'])) {
            return [];
        }

        $visibleSet = array_flip($visibleFilterKeys);
        $unknown = [];

        foreach ($rawInput['filters'] as $key => $_) {
            $stringKey = (string) $key;

            if (! isset($visibleSet[$stringKey])) {
                $unknown[] = $stringKey;
            }
        }

        return $unknown;
    }

    /**
     * @param  array<string, mixed>  $rawInput
     * @param  array<string, list<mixed>>  $rules
     * @param  list<string>  $unknownFilterKeys
     * @param  list<string>  $unknownViewOptionKeys
     */
    private function makeValidator(
        array $rawInput,
        array $rules,
        array $unknownFilterKeys,
        ?TableConfig $config = null,
        int $effectivePerPage = 1,
        array $unknownViewOptionKeys = [],
        ?int $comparisonMaxWindowDays = null,
        string $comparisonTimezone = 'UTC',
    ): \Illuminate\Validation\Validator {
        $validator = Validator::make($rawInput, $rules);
        $guardrails = $config?->resolveGuardrails();
        $isUnpaginated = $config?->getPaginationMode() === PaginationMode::None;
        $isVirtualized = $config?->isVirtualized() ?? false;
        $defaultChunkSize = $config?->getVirtualChunkSize() ?? 200;
        $maxRangeLimit = $defaultChunkSize * 5;
        $rawRangeLimit = $rawInput['range_limit'] ?? null;
        $effectiveRangeLimit = $defaultChunkSize;

        if (
            (is_int($rawRangeLimit) || is_string($rawRangeLimit))
            && filter_var($rawRangeLimit, FILTER_VALIDATE_INT) !== false
        ) {
            $parsedRangeLimit = (int) $rawRangeLimit;

            if ($parsedRangeLimit >= 1 && $parsedRangeLimit <= $maxRangeLimit) {
                $effectiveRangeLimit = $parsedRangeLimit;
            }
        }

        $safeMaxOffset = PHP_INT_MAX - max(1, $effectiveRangeLimit);
        $safeMaxPage = intdiv(PHP_INT_MAX, max(1, $effectivePerPage));

        $validator->after(static function (\Illuminate\Validation\Validator $v) use ($rawInput, $unknownFilterKeys, $unknownViewOptionKeys, $guardrails, $isUnpaginated, $isVirtualized, $safeMaxOffset, $safeMaxPage, $comparisonMaxWindowDays, $comparisonTimezone): void {
            foreach ($unknownFilterKeys as $unknownKey) {
                $v->errors()->add("filters.{$unknownKey}", "Unknown filter [{$unknownKey}].");
            }

            foreach ($unknownViewOptionKeys as $unknownOptKey) {
                $v->errors()->add("view_options.{$unknownOptKey}", "Unknown view option [{$unknownOptKey}].");
            }

            $rawCursor = $rawInput['cursor'] ?? null;

            if (is_string($rawCursor) && $rawCursor !== '') {
                $decoded = Cursor::fromEncoded($rawCursor);
                $validCursor = $decoded !== null && is_bool($decoded->pointsToNextItems());

                if ($validCursor) {
                    $params = $decoded->toArray();
                    unset($params['_pointsToNextItems']);

                    if (self::hasPrototypePollutionKeys($params)) {
                        $validCursor = false;
                    } else {
                        foreach ($params as $paramVal) {
                            if (! is_scalar($paramVal) && $paramVal !== null) {
                                $validCursor = false;

                                break;
                            }
                        }
                    }
                }

                if (! $validCursor && ! $v->errors()->has('cursor')) {
                    $v->errors()->add('cursor', 'Invalid cursor token.');
                }
            }

            foreach (['filters', 'sort', 'filter_presets', 'view_options', 'group_by'] as $targetKey) {
                if (isset($rawInput[$targetKey]) && is_array($rawInput[$targetKey]) && self::hasPrototypePollutionKeys($rawInput[$targetKey])) {
                    $v->errors()->add($targetKey, 'Invalid prototype key in request payload.');
                }
            }

            $rawPage = $rawInput['page'] ?? null;

            if (
                ! $isUnpaginated
                && (is_int($rawPage) || is_string($rawPage))
                && filter_var($rawPage, FILTER_VALIDATE_INT) !== false
            ) {
                $page = (int) $rawPage;

                if ($page > $safeMaxPage && ! $v->errors()->has('page')) {
                    $v->errors()->add('page', "The page field must not be greater than {$safeMaxPage}.");
                }
            }

            $rawRangeOffset = $rawInput['range_offset'] ?? null;

            if (
                $isVirtualized
                && (is_int($rawRangeOffset) || is_string($rawRangeOffset))
                && filter_var($rawRangeOffset, FILTER_VALIDATE_INT) !== false
            ) {
                $rangeOffset = (int) $rawRangeOffset;

                if ($rangeOffset > $safeMaxOffset && ! $v->errors()->has('range_offset')) {
                    $v->errors()->add('range_offset', "The range offset field must not be greater than {$safeMaxOffset}.");
                }
            }

            if ($guardrails === null) {
                return;
            }

            $maxFilters = $guardrails->getMaxFilterCount();

            if ($maxFilters !== null && isset($rawInput['filters']) && is_array($rawInput['filters'])) {
                $activeCount = 0;

                foreach ($rawInput['filters'] as $val) {
                    if ($val !== null && $val !== '' && $val !== []) {
                        $activeCount++;
                    }
                }

                if ($activeCount > $maxFilters) {
                    $v->errors()->add('filters', "Too many filters applied (maximum {$maxFilters}).");
                }
            }

            $maxSearchTerms = $guardrails->getMaxSearchTerms();

            if ($maxSearchTerms !== null && isset($rawInput['search']) && is_string($rawInput['search'])) {
                $trimmed = trim($rawInput['search']);

                if ($trimmed !== '') {
                    $parts = preg_split('/\s+/', $trimmed);
                    $terms = is_array($parts) ? array_filter($parts, static fn (string $t): bool => $t !== '') : [];

                    if (count($terms) > $maxSearchTerms) {
                        $v->errors()->add('search', "Too many search terms (maximum {$maxSearchTerms}).");
                    }
                }
            }

            if ($comparisonMaxWindowDays !== null && ($rawInput['compare'] ?? null) === ComparisonMode::Custom->value) {
                $cStartRaw = $rawInput['compare_start'] ?? null;
                $cEndRaw = $rawInput['compare_end'] ?? null;

                if (is_string($cStartRaw) && is_string($cEndRaw) && ! $v->errors()->has('compare_start') && ! $v->errors()->has('compare_end')) {
                    $parsedStart = DateWindowResolver::parseStrictIsoDate($cStartRaw, $comparisonTimezone);
                    $parsedEnd = DateWindowResolver::parseStrictIsoDate($cEndRaw, $comparisonTimezone);

                    if ($parsedStart !== null && $parsedEnd !== null && ! $parsedEnd->lt($parsedStart)) {
                        $spanDays = DateWindowResolver::countInclusiveCalendarDays($parsedStart, $parsedEnd);

                        if ($spanDays > $comparisonMaxWindowDays) {
                            $v->errors()->add('compare_end', "The custom comparison window must not exceed {$comparisonMaxWindowDays} days.");
                        }
                    }
                }
            }
        });

        return $validator;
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

    /**
     * @param  array<string, mixed>  $rawInput
     * @param  array<string, list<mixed>>  $rules
     * @param  list<string>  $unknownFilterKeys
     * @param  list<int>  $allowedPerPageOptions
     * @param  list<string>  $unknownViewOptionKeys
     * @return array<string, mixed>
     */
    private function handleInvalidWebQuery(
        \Illuminate\Validation\Validator $validator,
        array $rawInput,
        array $rules,
        array $unknownFilterKeys,
        TableConfig $config,
        Request $request,
        ?TableViewMode $targetMode = null,
        array $allowedPerPageOptions = [],
        ?int $defaultPerPage = null,
        array $unknownViewOptionKeys = [],
    ): array {
        $behavior = $this->resolveInvalidWebQueryBehavior();

        if ($behavior === 'fail') {
            throw new ValidationException($validator);
        }

        $failedKeys = $validator->errors()->keys();

        if ($behavior === 'redirect') {
            $this->redirectWithoutInvalidParams($failedKeys, $config, $request);
        }

        $cleaned = $this->stripFailedKeys($rawInput, $failedKeys);

        if (
            $targetMode instanceof GridView
            && in_array('per_page', $failedKeys, true)
            && array_key_exists('per_page', $rawInput)
            && (is_int($rawInput['per_page']) || is_numeric($rawInput['per_page']))
            && $allowedPerPageOptions !== []
        ) {
            $cleaned['per_page'] = GridView::nearestSortedOption(
                (float) $rawInput['per_page'],
                $allowedPerPageOptions,
            );
        }

        foreach ($unknownFilterKeys as $unknownKey) {
            unset($cleaned['filters'][$unknownKey]);
        }

        foreach ($unknownViewOptionKeys as $unknownOptKey) {
            unset($cleaned['view_options'][$unknownOptKey]);
        }

        $comparisonConfig = $config->getPeriodComparisonConfig();
        $comparisonMaxDays = ($comparisonConfig !== null && $comparisonConfig->isAuthorized($request))
            ? $comparisonConfig->getMaxWindowDays()
            : null;
        $comparisonTimezone = $config->resolveTimezone($request);
        $resolvedDefaultPerPage = max(1, $defaultPerPage ?? TableViewMode::resolvePerPageConfig($config, $targetMode)['default']);
        $retry = $this->makeValidator(
            $cleaned,
            $rules,
            [],
            $config,
            $this->resolveEffectivePerPage($cleaned, $allowedPerPageOptions, $resolvedDefaultPerPage),
            [],
            $comparisonMaxDays,
            $comparisonTimezone,
        );

        if ($retry->fails()) {
            $cleaned = $this->stripFailedKeys($cleaned, $retry->errors()->keys(), collapseFilters: true);
            $retry = $this->makeValidator(
                $cleaned,
                $rules,
                [],
                $config,
                $this->resolveEffectivePerPage($cleaned, $allowedPerPageOptions, $resolvedDefaultPerPage),
                [],
                $comparisonMaxDays,
                $comparisonTimezone,
            );
        }

        if ($retry->fails()) {
            return [];
        }

        /** @var array<string, mixed> $validated */
        $validated = $retry->validated();

        return $validated;
    }

    /**
     * Resolve the effective per-page divisor used to compute the integer-overflow ceiling for `page`.
     *
     * @param  array<string, mixed>  $input
     * @param  list<int>  $perPageOptions
     */
    private function resolveEffectivePerPage(array $input, array $perPageOptions, int $defaultPerPage): int
    {
        $rawPerPage = $input['per_page'] ?? null;

        if ((is_int($rawPerPage) || is_string($rawPerPage)) && filter_var($rawPerPage, FILTER_VALIDATE_INT) !== false) {
            $perPage = (int) $rawPerPage;

            if (in_array($perPage, $perPageOptions, true)) {
                return max(1, $perPage);
            }
        }

        return max(1, $defaultPerPage);
    }

    /**
     * @param  list<string>  $failedKeys
     */
    private function redirectWithoutInvalidParams(array $failedKeys, TableConfig $config, Request $request): never
    {
        /** @var array<string, mixed> $queryParams */
        $queryParams = $request->query();
        $prefix = $config->getUrlParamPrefix();

        foreach ($failedKeys as $failedKey) {
            if (str_starts_with($failedKey, 'sort')) {
                $sortPath = $prefix !== null ? "{$prefix}.sort" : 'sort';
                $dirPath = $prefix !== null ? "{$prefix}.direction" : 'direction';
                Arr::forget($queryParams, $sortPath);
                Arr::forget($queryParams, $dirPath);

                continue;
            }

            if (str_starts_with($failedKey, 'group_by')) {
                Arr::forget($queryParams, $prefix !== null ? "{$prefix}.group_by" : 'group_by');

                continue;
            }

            if ($failedKey === 'date_start') {
                Arr::forget($queryParams, $prefix !== null ? "{$prefix}.date_start" : 'date_start');
                Arr::forget($queryParams, $prefix !== null ? "{$prefix}.calendar_start" : 'calendar_start');

                continue;
            }

            if ($failedKey === 'date_end') {
                Arr::forget($queryParams, $prefix !== null ? "{$prefix}.date_end" : 'date_end');
                Arr::forget($queryParams, $prefix !== null ? "{$prefix}.calendar_end" : 'calendar_end');

                continue;
            }

            $fullPath = $prefix !== null ? "{$prefix}.{$failedKey}" : $failedKey;
            Arr::forget($queryParams, $fullPath);
        }

        $queryString = Arr::query($queryParams);
        $cleanUrl = $request->url().($queryString !== '' ? '?'.$queryString : '');

        throw new HttpResponseException(redirect()->to($cleanUrl));
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $failedKeys
     * @return array<string, mixed>
     */
    private function stripFailedKeys(array $input, array $failedKeys, bool $collapseFilters = false): array
    {
        $sortIndexesToRemove = [];

        foreach ($failedKeys as $failedKey) {
            if ($failedKey === 'sort' || $failedKey === 'direction') {
                unset($input['sort'], $input['direction']);

                continue;
            }

            if (preg_match('/^sort\.(\d+)(?:\.|$)/', $failedKey, $sortMatch) === 1) {
                $sortIndexesToRemove[(int) $sortMatch[1]] = true;

                continue;
            }

            if ($collapseFilters && preg_match('/^filters\.([^.]+)/', $failedKey, $matches) === 1) {
                unset($input['filters'][$matches[1]]);

                continue;
            }

            if ($failedKey === 'group_by' || str_starts_with($failedKey, 'group_by.')) {
                unset($input['group_by']);

                continue;
            }

            if ($failedKey === 'compare') {
                unset($input['compare'], $input['compare_start'], $input['compare_end']);

                continue;
            }

            if ($failedKey === 'compare_start' || $failedKey === 'compare_end') {
                unset($input['compare_start'], $input['compare_end']);

                if (($input['compare'] ?? null) === ComparisonMode::Custom->value) {
                    unset($input['compare']);
                }

                continue;
            }

            Arr::forget($input, $failedKey);
        }

        if ($sortIndexesToRemove !== [] && isset($input['sort']) && is_array($input['sort'])) {
            foreach (array_keys($sortIndexesToRemove) as $index) {
                unset($input['sort'][$index]);
            }

            $input['sort'] = array_values($input['sort']);

            if ($input['sort'] === []) {
                unset($input['sort']);
            }
        }

        return $input;
    }

    private function resolveInvalidWebQueryBehavior(): string
    {
        $behavior = ContainerConfig::get('tabula.defaults.invalid_web_query_behavior', 'fallback');

        return is_string($behavior) && in_array($behavior, ['fallback', 'redirect', 'fail'], true)
            ? $behavior
            : 'fallback';
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @param  list<TableTab>  $authorizedTabs
     * @param  array<string, mixed>  $validated
     * @param  array{allowed: list<string>, default: string, date_paginated?: array<string, bool>, modes?: array<string, TableViewMode>}|null  $modeConfig
     * @param  array{allowed: list<string>, default: string|null}|null  $groupConfig
     * @param  array<string, mixed>  $rawInput
     */
    private function buildState(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $visibleColumns,
        array $visibleFilters,
        array $authorizedTabs,
        array $validated,
        ?array $modeConfig = null,
        ?array $groupConfig = null,
        array $rawInput = [],
    ): TableQueryState {
        $isUnpaginated = $config->getPaginationMode() === PaginationMode::None;
        $page = $isUnpaginated
            ? 1
            : (isset($validated['page']) ? max(1, (int) $validated['page']) : 1);
        $cursor = $isUnpaginated
            ? null
            : (isset($validated['cursor']) && is_string($validated['cursor']) && $validated['cursor'] !== ''
                ? $validated['cursor']
                : null);

        $tab = isset($validated['tab']) && is_string($validated['tab']) && $validated['tab'] !== ''
            ? $validated['tab']
            : null;

        $activeTab = null;

        if ($tab !== null) {
            foreach ($authorizedTabs as $candidate) {
                if ($candidate->getKey() === $tab) {
                    $activeTab = $candidate;

                    break;
                }
            }
        } elseif ($authorizedTabs !== []) {
            foreach ($authorizedTabs as $candidate) {
                if ($candidate->isDefault()) {
                    $activeTab = $candidate;
                    $tab = $candidate->getKey();

                    break;
                }
            }
        }

        $allowedModes = $modeConfig['allowed'] ?? ['table'];
        $defaultMode = $modeConfig['default'] ?? 'table';
        $tabMode = $activeTab?->getViewMode();
        $fallbackMode = ($tabMode !== null && in_array($tabMode, $allowedModes, true))
            ? $tabMode
            : $defaultMode;

        $mode = isset($validated['mode']) && is_string($validated['mode']) && $validated['mode'] !== ''
            ? $validated['mode']
            : $fallbackMode;

        $activeViewMode = $modeConfig['modes'][$mode] ?? null;
        $defaultPerPage = TableViewMode::resolvePerPageConfig($config, $activeViewMode)['default'];
        $perPage = $isUnpaginated
            ? $defaultPerPage
            : (isset($validated['per_page']) ? (int) $validated['per_page'] : $defaultPerPage);

        $isDatePaginated = (bool) ($modeConfig['date_paginated'][$mode] ?? false);
        $sorts = $this->resolveSortClauses($config, $visibleColumns, $validated, $activeTab, skipDefaultSort: $isDatePaginated);
        $search = $table->search() !== null && isset($validated['search']) && is_string($validated['search'])
            ? $validated['search']
            : '';

        $filters = $this->resolveFiltersState($visibleFilters, $validated);

        /** @var list<string> $filterPresets */
        $filterPresets = isset($validated['filter_presets']) && is_array($validated['filter_presets'])
            ? array_values(array_map('strval', $validated['filter_presets']))
            : [];

        if (array_key_exists('group_by', $rawInput)) {
            $groupByLevels = $this->extractValidatedGroupLevels($validated['group_by'] ?? null);
            $groupBy = $groupByLevels !== [] ? implode(',', $groupByLevels) : null;
        } else {
            $groupByLevels = $this->extractValidatedGroupLevels($validated['group_by'] ?? null);
            $groupBy = $groupByLevels !== []
                ? implode(',', $groupByLevels)
                : ($groupConfig['default'] ?? null);
        }
        $view = isset($validated['view']) && is_string($validated['view']) && $validated['view'] !== ''
            ? $validated['view']
            : null;

        $timezone = $config->resolveTimezone($request);
        $dateStart = isset($validated['date_start']) && is_string($validated['date_start']) && trim($validated['date_start']) !== ''
            ? CarbonImmutable::parse(trim($validated['date_start']), $timezone)->setTimezone($timezone)->toDateString()
            : null;
        $dateEnd = isset($validated['date_end']) && is_string($validated['date_end']) && trim($validated['date_end']) !== ''
            ? CarbonImmutable::parse(trim($validated['date_end']), $timezone)->setTimezone($timezone)->toDateString()
            : null;
        $datePeriod = isset($validated['date_period']) && is_string($validated['date_period']) && $validated['date_period'] !== ''
            ? strtolower(trim($validated['date_period']))
            : null;
        $isVirtualized = $config->isVirtualized();
        $rangeOffset = $isVirtualized && isset($validated['range_offset'])
            ? (int) $validated['range_offset']
            : null;
        $rangeLimit = $isVirtualized && isset($validated['range_limit'])
            ? (int) $validated['range_limit']
            : null;
        $viewOptions = [];

        if (isset($validated['view_options']) && is_array($validated['view_options'])) {
            foreach ($validated['view_options'] as $optKey => $optVal) {
                $strKey = (string) $optKey;

                if ($strKey === '' || self::isPrototypePollutionKey($strKey) || $optVal === null || $optVal === '') {
                    continue;
                }

                $viewOptions[$strKey] = $optVal;
            }
        }

        $comparisonConfig = $config->getPeriodComparisonConfig();
        $compare = null;
        $compareStart = null;
        $compareEnd = null;

        if ($comparisonConfig !== null && $comparisonConfig->isAuthorized($request)) {
            $defaultComparisonMode = $comparisonConfig->getDefaultMode();

            if (array_key_exists('compare', $validated) && is_string($validated['compare']) && $validated['compare'] !== '') {
                $submittedCompare = $validated['compare'];

                if ($submittedCompare === ComparisonMode::Off->value) {
                    $compare = $defaultComparisonMode !== ComparisonMode::Off
                        ? ComparisonMode::Off->value
                        : null;
                } else {
                    $compare = $submittedCompare;
                }
            } elseif ($defaultComparisonMode !== ComparisonMode::Off) {
                $compare = $defaultComparisonMode->value;
            }

            if ($compare === ComparisonMode::Custom->value) {
                $cStart = isset($validated['compare_start']) && is_string($validated['compare_start']) && $validated['compare_start'] !== ''
                    ? $validated['compare_start']
                    : null;
                $cEnd = isset($validated['compare_end']) && is_string($validated['compare_end']) && $validated['compare_end'] !== ''
                    ? $validated['compare_end']
                    : null;

                if ($cStart !== null && $cEnd !== null) {
                    $compareStart = $cStart;
                    $compareEnd = $cEnd;
                }
            }

            if (
                $compare !== null
                && $compare !== ComparisonMode::Off->value
                && $comparisonConfig->getDefaultWindow() !== null
                && ! $isDatePaginated
            ) {
                $linkedDateFilter = $this->resolveLinkedDateRangeFilter($visibleFilters, $comparisonConfig->getDateFilterKey());

                if ($linkedDateFilter !== null) {
                    $linkedKey = $linkedDateFilter->getKey();
                    $currentFilterVal = $filters[$linkedKey] ?? null;
                    $isEmptyFilter = $currentFilterVal === null
                        || $currentFilterVal === ''
                        || $currentFilterVal === []
                        || (
                            is_array($currentFilterVal)
                            && empty($currentFilterVal['from'])
                            && empty($currentFilterVal['to'])
                            && empty($currentFilterVal['preset'])
                        );

                    if ($isEmptyFilter) {
                        $filters[$linkedKey] = ['preset' => $comparisonConfig->getDefaultWindow()->value];
                    }
                }
            }
        }

        $fxConfig = $config->getFxConfig();
        $currency = null;

        if ($fxConfig !== null && $fxConfig->isAuthorized($request)) {
            if (isset($validated['currency']) && is_string($validated['currency']) && $validated['currency'] !== '') {
                $currency = $validated['currency'];
            } else {
                $currency = $fxConfig->getReportingCurrency();
            }
        }

        return new TableQueryState(
            page: $page,
            cursor: $cursor,
            perPage: $perPage,
            sort: $sorts,
            search: $search,
            filters: $filters,
            tab: $tab,
            filterPresets: $filterPresets,
            groupBy: $groupBy,
            view: $view,
            mode: $mode,
            now: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            timezone: $timezone,
            dateStart: $dateStart,
            dateEnd: $dateEnd,
            datePeriod: $datePeriod,
            rangeOffset: $rangeOffset,
            rangeLimit: $rangeLimit,
            viewOptions: $viewOptions,
            compare: $compare,
            compareStart: $compareStart,
            compareEnd: $compareEnd,
            currency: $currency,
        );
    }

    /**
     * @return list<string>
     */
    private function extractValidatedGroupLevels(mixed $raw): array
    {
        if (is_string($raw) && $raw !== '') {
            return array_values(array_filter(
                array_map('trim', explode(',', $raw)),
                static fn (string $k): bool => $k !== '',
            ));
        }

        if (! is_array($raw)) {
            return [];
        }

        $levels = [];

        foreach ($raw as $item) {
            if (is_string($item) && trim($item) !== '') {
                $levels[] = trim($item);
            }
        }

        return $levels;
    }

    /**
     * Resolve the DateRangeFilter linked to PeriodComparisonConfig by explicit key or unique visible DateRangeFilter.
     *
     * @param  list<Filter<Model>>  $visibleFilters
     */
    private function resolveLinkedDateRangeFilter(array $visibleFilters, ?string $preferredKey): ?DateRangeFilter
    {
        $dateFilters = [];

        foreach ($visibleFilters as $filter) {
            if (! $filter instanceof DateRangeFilter) {
                continue;
            }

            if ($preferredKey !== null && $filter->getKey() === $preferredKey) {
                return $filter;
            }

            $dateFilters[] = $filter;
        }

        if ($preferredKey !== null) {
            return null;
        }

        return count($dateFilters) === 1 ? $dateFilters[0] : null;
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  array<string, mixed>  $validated
     * @return list<SortClause>
     */
    private function resolveSortClauses(
        TableConfig $config,
        array $visibleColumns,
        array $validated,
        ?TableTab $activeTab = null,
        bool $skipDefaultSort = false,
    ): array {
        if (isset($validated['sort']) && is_array($validated['sort']) && $validated['sort'] !== []) {
            $seen = [];
            $clauses = [];

            foreach ($validated['sort'] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                $col = $entry['column'] ?? null;
                $dir = $entry['direction'] ?? 'asc';

                if (! is_string($col) || $col === '' || isset($seen[$col])) {
                    continue;
                }

                $seen[$col] = true;
                $clauses[] = new SortClause($col, is_string($dir) ? $dir : 'asc');
            }

            if ($clauses !== []) {
                return $clauses;
            }
        }

        if ($skipDefaultSort) {
            return [];
        }

        if ($activeTab !== null && $activeTab->getSort() !== null) {
            $sortableSet = [];

            foreach ($visibleColumns as $col) {
                if ($col->isSortable()) {
                    $sortableSet[$col->getKey()] = true;
                }
            }

            $tabClauses = [];

            foreach ($activeTab->getSort() as $entry) {
                if (isset($sortableSet[$entry['column']])) {
                    $tabClauses[] = new SortClause($entry['column'], $entry['direction']);
                }
            }

            if ($tabClauses !== []) {
                return $tabClauses;
            }
        }

        return $this->resolveDefaultSorts($config, $visibleColumns);
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @return list<SortClause>
     */
    private function resolveDefaultSorts(TableConfig $config, array $visibleColumns): array
    {
        $defaults = [];

        foreach ($visibleColumns as $index => $column) {
            if ($column->isSortable() && $column->hasDefaultSort()) {
                $defaults[] = [
                    'column' => $column->getKey(),
                    'direction' => $column->getDefaultSortDirection(),
                    'priority' => $column->getDefaultSortPriority(),
                    'order' => $index,
                ];
            }
        }

        if ($defaults === []) {
            return [];
        }

        usort($defaults, static function (array $a, array $b): int {
            $cmp = $a['priority'] <=> $b['priority'];

            return $cmp !== 0 ? $cmp : ($a['order'] <=> $b['order']);
        });

        $clauses = array_map(
            static fn (array $item): SortClause => new SortClause($item['column'], $item['direction']),
            $defaults,
        );

        if (! $config->allowsMultiSort() && count($clauses) > 1) {
            return [$clauses[0]];
        }

        return $clauses;
    }

    /**
     * @param  list<Filter<Model>>  $visibleFilters
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function resolveFiltersState(array $visibleFilters, array $validated): array
    {
        $submitted = isset($validated['filters']) && is_array($validated['filters'])
            ? $validated['filters']
            : [];

        $state = [];

        foreach ($visibleFilters as $filter) {
            $key = $filter->getKey();

            if (! array_key_exists($key, $submitted)) {
                $default = $filter->getDefault();
                $state[$key] = ($filter instanceof SelectFilter && $filter->isMultiple()) && $default === null ? [] : $default;

                continue;
            }

            $value = $submitted[$key];

            if ($filter instanceof SelectFilter && $filter->isMultiple()) {
                $state[$key] = is_array($value)
                    ? array_values(array_filter($value, static fn (mixed $v): bool => $v !== null && $v !== ''))
                    : [];

                continue;
            }

            if ($filter instanceof BooleanFilter || ($filter instanceof CommentsFilter && $filter->isBooleanMode())) {
                $state[$key] = $value === null
                    ? null
                    : (bool) filter_var($value, FILTER_VALIDATE_BOOL);

                continue;
            }

            if (is_array($value)) {
                $filtered = array_filter($value, static fn (mixed $v): bool => $v !== null && $v !== '');
                $state[$key] = $filtered === [] ? null : $filtered;

                continue;
            }

            $state[$key] = $value;
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<TableTab>  $authorizedTabs
     * @param  array{allowed: list<string>, default: string, date_paginated: array<string, bool>, modes: array<string, TableViewMode>}  $modeConfig
     */
    private function resolveTargetViewMode(
        array $input,
        array $authorizedTabs,
        array $modeConfig,
    ): ?TableViewMode {
        return TableViewMode::resolveActiveFromInput(
            $modeConfig['modes'],
            $authorizedTabs,
            $input['mode'] ?? null,
            $input['tab'] ?? null,
            $modeConfig['default'],
        );
    }

    /**
     * @return array{allowed: list<string>, default: string|null}
     */
    private function resolveGroupConfig(TableBuilder $builder, Request $request): array
    {
        $allowed = [];
        $default = null;

        foreach ($builder->groupByOptions() as $group) {
            if (! $group instanceof RowGroup || ! $group->isAuthorized($request)) {
                continue;
            }

            $key = $group->getKey();
            $allowed[] = $key;

            if ($group->isDefault() && $default === null) {
                $default = $key;
            }
        }

        return ['allowed' => array_values(array_unique($allowed)), 'default' => $default];
    }

    /**
     * @return list<string>
     */
    private function resolveAllowedFilterPresetKeys(TableBuilder $builder, Request $request): array
    {
        $allowed = [];

        foreach ($builder->filterPresets() as $preset) {
            if ($preset instanceof FilterPreset && $preset->isAuthorized($request)) {
                $allowed[] = $preset->getKey();
            }
        }

        return array_values(array_unique($allowed));
    }
}
