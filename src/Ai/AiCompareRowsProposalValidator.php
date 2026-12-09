<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiCompareRowsRule;
use Tabula\Ai\DTO\AiCompareRowsSettings;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\TableRequestValidator;
use Tabula\Sorting\SortClause;
use Tabula\TableConfig;

/**
 * Sanitizes and validates untrusted LLM row-comparison rules strictly against AiTableSchema and TableRequestValidator.
 */
final class AiCompareRowsProposalValidator
{
    /** @var list<string> */
    private const array ALLOWED_KEYS = [
        'filter_state',
        'search',
        'search_terms',
        'sort',
        'tab',
        'filter_presets',
        'date_start',
        'date_end',
        'date_period',
        'limit',
        'highlight_differences_only',
        'focus_columns',
    ];

    public function __construct(
        private readonly TableRequestValidator $requestValidator,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>|null  $rawCompareRows
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiTableSchema $schema,
        ?AiCompareRowsSettings $settings,
        ?array $rawCompareRows,
        Request $request,
        array &$droppedFields,
        array &$ambiguities,
    ): ?AiCompareRowsRule {
        if ($rawCompareRows === null) {
            return null;
        }

        if (! $schema->compareRowsEnabled || $settings === null) {
            $droppedFields[] = 'compare_rows';

            return null;
        }

        $filterMaps = AiQueryProposalValidator::buildFilterSchemaMaps($schema);
        $filtersByKey = $filterMaps['filtersByKey'];
        $qbAllowedFields = $filterMaps['qbAllowedFields'];

        $sortableSet = array_flip($schema->sortableColumns);
        $tabLabels = AiQueryProposalValidator::mapLabels($schema->tabs);
        $presetLabels = AiQueryProposalValidator::mapLabels($schema->filterPresets);
        $colLabels = AiQueryProposalValidator::mapLabels($schema->columns);

        $allowedFocusKeys = array_flip(array_map(
            static fn (array $col): string => (string) $col['key'],
            $schema->columns,
        ));

        if ($settings->compareColumns !== null) {
            $compareSet = array_flip($settings->compareColumns);
            $allowedFocusKeys = array_intersect_key($allowedFocusKeys, $compareSet);
        }

        $submittedCriteria = false;
        $sanitized = [];
        $searchTerms = [];
        $rawTermCount = 0;
        $clamped = false;
        $highlightDifferencesOnly = $settings->defaultHighlightDifferencesOnly;
        $focusColumns = [];

        foreach ($rawCompareRows as $rawKey => $value) {
            $key = (string) $rawKey;

            if (AiQueryProposalValidator::isPrototypePollutionKey($key) || ! in_array($key, self::ALLOWED_KEYS, true)) {
                $droppedFields[] = "compare_rows.{$key}";

                continue;
            }

            if ($key === 'filter_state') {
                if ($value === null || $value === []) {
                    continue;
                }

                if (! is_array($value)) {
                    $submittedCriteria = true;
                    $droppedFields[] = 'compare_rows.filter_state';

                    continue;
                }

                foreach ($value as $filterVal) {
                    if ($filterVal !== null && $filterVal !== '' && $filterVal !== []) {
                        $submittedCriteria = true;

                        break;
                    }
                }

                $cleanFilters = AiQueryProposalValidator::sanitizeFilterPatch(
                    value: $value,
                    filtersByKey: $filtersByKey,
                    qbAllowedFields: $qbAllowedFields,
                    currentFilters: [],
                    mergeMode: 'replace',
                    droppedFields: $droppedFields,
                    dropPrefix: 'compare_rows.filter_state',
                );

                if ($cleanFilters !== []) {
                    $sanitized['filters'] = $cleanFilters;
                }

                continue;
            }

            if ($key === 'search') {
                if ($value === null || $value === '') {
                    continue;
                }

                $submittedCriteria = true;

                if (! $schema->searchEnabled || ! is_string($value)) {
                    $droppedFields[] = 'compare_rows.search';

                    continue;
                }

                $clean = trim(AiQueryProposalValidator::stripControlBytes($value));

                if ($clean !== '') {
                    $sanitized['search'] = $clean;
                }

                continue;
            }

            if ($key === 'search_terms') {
                if ($value === null || $value === []) {
                    continue;
                }

                $submittedCriteria = true;

                if (! $schema->searchEnabled || ! is_array($value) || AiQueryProposalValidator::hasPrototypePollutionKeys($value)) {
                    $droppedFields[] = 'compare_rows.search_terms';

                    continue;
                }

                $seenLower = [];
                $maxLen = max(1, $schema->searchMaxLength);

                foreach ($value as $item) {
                    if (! is_scalar($item)) {
                        $droppedFields[] = 'compare_rows.search_terms';

                        continue;
                    }

                    $clean = mb_substr(trim(AiQueryProposalValidator::stripControlBytes((string) $item)), 0, $maxLen);

                    if ($clean === '') {
                        continue;
                    }

                    $lower = mb_strtolower($clean, 'UTF-8');

                    if (isset($seenLower[$lower])) {
                        continue;
                    }

                    $seenLower[$lower] = true;
                    $searchTerms[] = $clean;
                }

                $rawTermCount = count($searchTerms);

                if ($rawTermCount > $settings->maxRows) {
                    $searchTerms = array_slice($searchTerms, 0, $settings->maxRows);
                    $clamped = true;
                    $droppedFields[] = 'compare_rows.search_terms';
                    $ambiguities[] = "Comparison search terms truncated to {$settings->maxRows} (maximum allowed: {$settings->maxRows}).";
                }

                continue;
            }

            if ($key === 'sort') {
                if ($value === null || $value === []) {
                    continue;
                }

                $submittedCriteria = true;

                if (! is_array($value) || AiQueryProposalValidator::hasPrototypePollutionKeys($value)) {
                    $droppedFields[] = 'compare_rows.sort';

                    continue;
                }

                $validSorts = AiQueryProposalValidator::sanitizeSortClauses(
                    value: $value,
                    sortableSet: $sortableSet,
                    maxSortColumns: $schema->maxSortColumns,
                    droppedFields: $droppedFields,
                    dropPrefix: 'compare_rows.sort',
                );

                if ($validSorts !== []) {
                    $sanitized['sort'] = $validSorts;
                }

                continue;
            }

            if ($key === 'tab') {
                if ($value === null || $value === '') {
                    continue;
                }

                $submittedCriteria = true;

                if (! is_string($value) || $tabLabels === [] || ! isset($tabLabels[$value])) {
                    $droppedFields[] = 'compare_rows.tab';

                    continue;
                }

                $sanitized['tab'] = $value;

                continue;
            }

            if ($key === 'filter_presets') {
                if ($value === null || $value === []) {
                    continue;
                }

                $submittedCriteria = true;

                if (! is_array($value) || AiQueryProposalValidator::hasPrototypePollutionKeys($value)) {
                    $droppedFields[] = 'compare_rows.filter_presets';

                    continue;
                }

                $validPresets = AiQueryProposalValidator::sanitizeFilterPresets(
                    value: $value,
                    presetLabels: $presetLabels,
                    droppedFields: $droppedFields,
                    dropPrefix: 'compare_rows.filter_presets',
                );

                if ($validPresets !== []) {
                    $sanitized['filter_presets'] = $validPresets;
                }

                continue;
            }

            if (in_array($key, ['date_start', 'date_end', 'date_period'], true)) {
                if ($value === null || $value === '') {
                    continue;
                }

                $submittedCriteria = true;

                if (! is_string($value)) {
                    $droppedFields[] = "compare_rows.{$key}";

                    continue;
                }

                $trimmedDate = trim(AiQueryProposalValidator::stripControlBytes($value));

                if ($trimmedDate === '') {
                    continue;
                }

                if ($key === 'date_period') {
                    $lowerPeriod = strtolower($trimmedDate);

                    if (! in_array($lowerPeriod, DateWindowResolver::PERIODS, true)) {
                        $droppedFields[] = 'compare_rows.date_period';

                        continue;
                    }

                    $sanitized['date_period'] = $lowerPeriod;
                } else {
                    $sanitized[$key] = $trimmedDate;
                }

                continue;
            }

            if ($key === 'highlight_differences_only') {
                if (is_bool($value)) {
                    $highlightDifferencesOnly = $value;
                } elseif ($value !== null) {
                    $droppedFields[] = 'compare_rows.highlight_differences_only';
                }

                continue;
            }

            if ($key === 'focus_columns') {
                if ($value === null || $value === []) {
                    continue;
                }

                if (! is_array($value) || AiQueryProposalValidator::hasPrototypePollutionKeys($value)) {
                    $droppedFields[] = 'compare_rows.focus_columns';

                    continue;
                }

                foreach ($value as $colKey) {
                    if (! is_string($colKey) || $colKey === '') {
                        $droppedFields[] = 'compare_rows.focus_columns';

                        continue;
                    }

                    if (! isset($allowedFocusKeys[$colKey])) {
                        $droppedFields[] = "compare_rows.focus_columns.{$colKey}";

                        continue;
                    }

                    if (in_array($colKey, $focusColumns, true)) {
                        continue;
                    }

                    if (count($focusColumns) >= 12) {
                        $droppedFields[] = "compare_rows.focus_columns.{$colKey}";

                        continue;
                    }

                    $focusColumns[] = $colKey;
                }
            }
        }

        $strictConfig = (clone $config)->strictApiValidation(true);

        if ($searchTerms !== []) {
            $validatedTerms = [];

            foreach ($searchTerms as $term) {
                try {
                    $this->requestValidator->validateQueryStateArray($table, $strictConfig, ['search' => $term], $request);
                    $validatedTerms[] = $term;
                } catch (ValidationException) {
                    $droppedFields[] = 'compare_rows.search_terms';
                }
            }

            $searchTerms = $validatedTerms;
        }

        if (count($searchTerms) === 1) {
            if (! isset($sanitized['search'])) {
                $sanitized['search'] = $searchTerms[0];
            }

            $searchTerms = [];
        }

        $validatedFilterState = [];
        $validatedSearch = null;
        $validatedSort = [];
        $validatedTab = null;
        $validatedFilterPresets = [];
        $validatedDateStart = null;
        $validatedDateEnd = null;
        $validatedDatePeriod = null;

        if ($sanitized !== []) {
            $dummyBase = [];

            for ($attempt = 0; $attempt < 40 && $sanitized !== []; $attempt++) {
                try {
                    $validatedState = $this->requestValidator->validateQueryStateArray($table, $strictConfig, $sanitized, $request);

                    if (isset($sanitized['filters']) && is_array($sanitized['filters'])) {
                        foreach (array_keys($sanitized['filters']) as $fKey) {
                            $fVal = $validatedState->filters[$fKey] ?? null;

                            if ($fVal !== null && $fVal !== '' && $fVal !== []) {
                                $validatedFilterState[(string) $fKey] = $fVal;
                            }
                        }
                    }

                    if (isset($sanitized['search']) && $validatedState->search !== '') {
                        $validatedSearch = $validatedState->search;
                    }

                    if (isset($sanitized['sort']) && $validatedState->sort !== []) {
                        $validatedSort = array_map(
                            static fn (SortClause $clause): array => [
                                'column' => $clause->column,
                                'direction' => strtolower($clause->direction) === 'desc' ? 'desc' : 'asc',
                            ],
                            $validatedState->sort,
                        );
                    }

                    if (isset($sanitized['tab']) && $validatedState->tab !== null && $validatedState->tab !== '') {
                        $validatedTab = $validatedState->tab;
                    }

                    if (isset($sanitized['filter_presets']) && $validatedState->filterPresets !== []) {
                        $validatedFilterPresets = $validatedState->filterPresets;
                    }

                    if (isset($sanitized['date_start'])) {
                        $validatedDateStart = $validatedState->dateStart;
                    }

                    if (isset($sanitized['date_end'])) {
                        $validatedDateEnd = $validatedState->dateEnd;
                    }

                    if (isset($sanitized['date_period'])) {
                        $validatedDatePeriod = $validatedState->datePeriod;
                    }

                    break;
                } catch (ValidationException $e) {
                    $changed = AiQueryProposalValidator::stripFailingFields(
                        patch: $sanitized,
                        baseState: $dummyBase,
                        errors: $e->errors(),
                        droppedFields: $droppedFields,
                        dropPrefix: 'compare_rows.',
                        filtersDropKey: 'filter_state',
                    );

                    if (! $changed) {
                        foreach (array_keys($sanitized) as $remainingKey) {
                            $dropKey = $remainingKey === 'filters' ? 'filter_state' : $remainingKey;
                            $droppedFields[] = "compare_rows.{$dropKey}";
                        }
                        $sanitized = [];
                    }
                }
            }
        }

        $hasSurvivingCriteria = $validatedFilterState !== []
            || $validatedSearch !== null
            || $searchTerms !== []
            || $validatedSort !== []
            || $validatedTab !== null
            || $validatedFilterPresets !== []
            || $validatedDateStart !== null
            || $validatedDateEnd !== null
            || $validatedDatePeriod !== null;

        if ($submittedCriteria && ! $hasSurvivingCriteria) {
            return null;
        }

        $rawLimitInput = $rawCompareRows['limit'] ?? null;
        $hasNumericLimit = is_int($rawLimitInput)
            || is_float($rawLimitInput)
            || (is_string($rawLimitInput) && is_numeric($rawLimitInput));
        $requestedLimit = $hasNumericLimit
            ? (int) $rawLimitInput
            : max($rawTermCount, $settings->minRows);

        $limit = max($settings->minRows, min($settings->maxRows, $requestedLimit));
        $limitWasClamped = $requestedLimit !== $limit;
        $clamped = $clamped || $limitWasClamped;

        if ($limitWasClamped) {
            $ambiguities[] = "Comparison limit adjusted to {$limit} (allowed range: {$settings->minRows}–{$settings->maxRows}).";
        }

        $ruleChips = $this->buildRuleChips(
            filterState: $validatedFilterState,
            search: $validatedSearch,
            searchTerms: $searchTerms,
            sort: $validatedSort,
            tab: $validatedTab,
            filterPresets: $validatedFilterPresets,
            dateStart: $validatedDateStart,
            dateEnd: $validatedDateEnd,
            datePeriod: $validatedDatePeriod,
            limit: $limit,
            filtersByKey: $filtersByKey,
            colLabels: $colLabels,
            tabLabels: $tabLabels,
            presetLabels: $presetLabels,
        );

        return new AiCompareRowsRule(
            filterState: $validatedFilterState,
            search: $validatedSearch,
            searchTerms: $searchTerms,
            sort: $validatedSort,
            tab: $validatedTab,
            filterPresets: $validatedFilterPresets,
            dateStart: $validatedDateStart,
            dateEnd: $validatedDateEnd,
            datePeriod: $validatedDatePeriod,
            limit: $limit,
            requestedLimit: $requestedLimit,
            minRows: $settings->minRows,
            maxRows: $settings->maxRows,
            clamped: $clamped,
            highlightDifferencesOnly: $highlightDifferencesOnly,
            focusColumns: $focusColumns,
            ruleChips: $ruleChips,
        );
    }

    /**
     * @param  array<string, mixed>  $filterState
     * @param  list<string>  $searchTerms
     * @param  list<array{column: string, direction: 'asc'|'desc'}>  $sort
     * @param  list<string>  $filterPresets
     * @param  array<string, array<string, mixed>>  $filtersByKey
     * @param  array<string, string>  $colLabels
     * @param  array<string, string>  $tabLabels
     * @param  array<string, string>  $presetLabels
     * @return list<array{type: string, key: string, label: string, value_label: string}>
     */
    private function buildRuleChips(
        array $filterState,
        ?string $search,
        array $searchTerms,
        array $sort,
        ?string $tab,
        array $filterPresets,
        ?string $dateStart,
        ?string $dateEnd,
        ?string $datePeriod,
        int $limit,
        array $filtersByKey,
        array $colLabels,
        array $tabLabels,
        array $presetLabels,
    ): array {
        $chips = [];

        foreach ($filterState as $filterKey => $filterValue) {
            $filterSchema = $filtersByKey[$filterKey] ?? [];
            $label = is_string($filterSchema['label'] ?? null) ? $filterSchema['label'] : Str::headline((string) $filterKey);
            $chips[] = [
                'type' => 'filter',
                'key' => (string) $filterKey,
                'label' => $label,
                'value_label' => AiQueryProposalValidator::formatFilterChipValue($filterSchema, $filterValue),
            ];
        }

        if ($search !== null && $search !== '') {
            $chips[] = [
                'type' => 'search',
                'key' => 'search',
                'label' => 'Search',
                'value_label' => $search,
            ];
        }

        if ($searchTerms !== []) {
            $chips[] = [
                'type' => 'search_terms',
                'key' => 'search_terms',
                'label' => 'Records',
                'value_label' => implode(', ', $searchTerms),
            ];
        }

        foreach ($sort as $clause) {
            $col = $clause['column'];
            $chips[] = [
                'type' => 'sort',
                'key' => $col,
                'label' => $colLabels[$col] ?? Str::headline($col),
                'value_label' => $clause['direction'] === 'desc' ? 'Descending' : 'Ascending',
            ];
        }

        if ($tab !== null && $tab !== '') {
            $chips[] = [
                'type' => 'tab',
                'key' => $tab,
                'label' => 'Tab',
                'value_label' => $tabLabels[$tab] ?? Str::headline($tab),
            ];
        }

        foreach ($filterPresets as $presetKey) {
            $chips[] = [
                'type' => 'preset',
                'key' => $presetKey,
                'label' => 'Preset',
                'value_label' => $presetLabels[$presetKey] ?? Str::headline($presetKey),
            ];
        }

        if ($dateStart !== null || $dateEnd !== null || $datePeriod !== null) {
            $parts = [];

            if ($datePeriod !== null && $datePeriod !== '') {
                $parts[] = ucfirst($datePeriod);
            }

            if ($dateStart !== null || $dateEnd !== null) {
                $parts[] = sprintf('%s to %s', $dateStart ?? '...', $dateEnd ?? '...');
            }

            $chips[] = [
                'type' => 'date_window',
                'key' => 'date_window',
                'label' => 'Date window',
                'value_label' => $parts !== [] ? implode(' · ', $parts) : 'Active',
            ];
        }

        if ($chips === []) {
            $chips[] = [
                'type' => 'limit',
                'key' => 'limit',
                'label' => 'Limit',
                'value_label' => (string) $limit,
            ];
        }

        return $chips;
    }
}
