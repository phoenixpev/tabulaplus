<?php

declare(strict_types=1);

namespace Tabula\Query;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\Filter;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Sorting\SortClause;
use Tabula\TableConfig;

/**
 * Derives dynamic Laravel validation rules from an AbstractTable and normalizes inputs into TableQueryState.
 */
final class TableRequestValidator
{
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        bool $isWebPageVisit = false,
    ): TableQueryState {
        foreach ($table->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

        $visibleColumns = $this->resolveVisibleColumns($table, $request);
        $visibleFilters = $this->resolveVisibleFilters($table, $request);
        $rawInput = $this->extractRawInput($config, $request);
        $rawInput = $this->normalizeRawInput($rawInput, $visibleFilters);

        $rules = $this->buildRules($table, $config, $request, $visibleColumns, $visibleFilters);
        $visibleFilterKeys = array_map(
            static fn (Filter $filter): string => $filter->getKey(),
            $visibleFilters,
        );

        $unknownFilterKeys = $this->findUnknownFilterKeys($rawInput, $visibleFilterKeys);

        if (! $config->usesStrictApiValidation() && $unknownFilterKeys !== []) {
            foreach ($unknownFilterKeys as $unknownKey) {
                unset($rawInput['filters'][$unknownKey]);
            }

            $unknownFilterKeys = [];
        }

        $validator = $this->makeValidator($rawInput, $rules, $unknownFilterKeys);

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
            );
        } else {
            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
        }

        return $this->buildState($table, $config, $request, $visibleColumns, $visibleFilters, $validated);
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
        foreach ($table->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

        $visibleColumns = $this->resolveVisibleColumns($table, $request);
        $visibleFilters = $this->resolveVisibleFilters($table, $request);
        $rawInput = $this->normalizeRawInput($queryInput, $visibleFilters);

        $rules = $this->buildRules($table, $config, $request, $visibleColumns, $visibleFilters);
        $rules['now'] = ['nullable', 'date'];
        $rules['timezone'] = ['nullable', 'string', 'max:64'];

        $visibleFilterKeys = array_map(
            static fn (Filter $filter): string => $filter->getKey(),
            $visibleFilters,
        );

        $unknownFilterKeys = $this->findUnknownFilterKeys($rawInput, $visibleFilterKeys);

        if (! $config->usesStrictApiValidation() && $unknownFilterKeys !== []) {
            foreach ($unknownFilterKeys as $unknownKey) {
                unset($rawInput['filters'][$unknownKey]);
            }

            $unknownFilterKeys = [];
        }

        $validator = $this->makeValidator($rawInput, $rules, $unknownFilterKeys);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        /** @var array<string, mixed> $validated */
        $validated = $validator->validated();

        $state = $this->buildState($table, $config, $request, $visibleColumns, $visibleFilters, $validated);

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
        );
    }

    /**
     * @return list<Column<mixed>>
     */
    private function resolveVisibleColumns(AbstractTable $table, Request $request): array
    {
        return array_values(array_filter(
            $table->columns(),
            static fn (Column $column): bool => $column->isVisible($request),
        ));
    }

    /**
     * @return list<Filter<Model>>
     */
    private function resolveVisibleFilters(AbstractTable $table, Request $request): array
    {
        return array_values(array_filter(
            $table->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function extractRawInput(TableConfig $config, Request $request): array
    {
        $prefix = $config->getUrlParamPrefix();

        if ($prefix === null || $prefix === '') {
            /** @var array<string, mixed> $query */
            $query = $request->query();

            return $query;
        }

        $scoped = $request->query($prefix);

        return is_array($scoped) ? $scoped : [];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<Filter<Model>>  $visibleFilters
     * @return array<string, mixed>
     */
    private function normalizeRawInput(array $input, array $visibleFilters): array
    {
        foreach (['page', 'cursor', 'per_page', 'tab', 'group_by', 'view', 'mode'] as $scalarKey) {
            if (array_key_exists($scalarKey, $input) && $input[$scalarKey] === '') {
                $input[$scalarKey] = null;
            }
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

                foreach ($input['sort'] as $entry) {
                    if (! is_array($entry)) {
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
                if ($filter instanceof BooleanFilter) {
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
     * @return array<string, list<mixed>>
     */
    private function buildRules(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $visibleColumns,
        array $visibleFilters,
    ): array {
        $sortableKeys = [];

        foreach ($visibleColumns as $column) {
            if ($column->isSortable()) {
                $sortableKeys[] = $column->getKey();
            }
        }

        $maxSort = $config->allowsMultiSort() ? max(1, $config->getMaxSortColumns()) : 1;
        $searchConfig = $table->search();

        $rules = [
            'page' => ['nullable', 'integer', 'min:1', 'max:'.$config->getMaxPage()],
            'cursor' => ['nullable', 'string', 'max:512'],
            'per_page' => ['nullable', 'integer', Rule::in($config->getPerPageOptions())],
            'sort' => ['nullable', 'array', 'max:'.$maxSort],
            'sort.*.column' => ['required', 'string', Rule::in($sortableKeys)],
            'sort.*.direction' => ['required', 'string', Rule::in(['asc', 'desc'])],
            'filters' => ['nullable', 'array'],
            'tab' => ['nullable', 'string', 'max:128'],
            'filter_presets' => ['nullable', 'array'],
            'filter_presets.*' => ['string', 'max:128'],
            'group_by' => ['nullable', 'string', 'max:128'],
            'view' => ['nullable', 'string', 'max:128'],
            'mode' => ['nullable', 'string', 'max:64'],
        ];

        if ($searchConfig !== null) {
            $rules['search'] = ['nullable', 'string', 'max:'.$searchConfig->getMaxLength()];
        } else {
            $rules['search'] = ['nullable', 'prohibited'];
        }

        foreach ($visibleFilters as $filter) {
            foreach ($filter->validationRules($request) as $subKey => $subRules) {
                $path = $subKey === ''
                    ? "filters.{$filter->getKey()}"
                    : "filters.{$filter->getKey()}.{$subKey}";
                $rules[$path] = $subRules;
            }
        }

        return $rules;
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

        $unknown = [];

        foreach (array_keys($rawInput['filters']) as $key) {
            $stringKey = (string) $key;

            if (! in_array($stringKey, $visibleFilterKeys, true)) {
                $unknown[] = $stringKey;
            }
        }

        return $unknown;
    }

    /**
     * @param  array<string, mixed>  $rawInput
     * @param  array<string, list<mixed>>  $rules
     * @param  list<string>  $unknownFilterKeys
     */
    private function makeValidator(array $rawInput, array $rules, array $unknownFilterKeys): \Illuminate\Validation\Validator
    {
        $validator = Validator::make($rawInput, $rules);

        if ($unknownFilterKeys !== []) {
            $validator->after(static function (\Illuminate\Validation\Validator $v) use ($unknownFilterKeys): void {
                foreach ($unknownFilterKeys as $unknownKey) {
                    $v->errors()->add("filters.{$unknownKey}", "Unknown filter [{$unknownKey}].");
                }
            });
        }

        return $validator;
    }

    /**
     * @param  array<string, mixed>  $rawInput
     * @param  array<string, list<mixed>>  $rules
     * @param  list<string>  $unknownFilterKeys
     * @return array<string, mixed>
     */
    private function handleInvalidWebQuery(
        \Illuminate\Validation\Validator $validator,
        array $rawInput,
        array $rules,
        array $unknownFilterKeys,
        TableConfig $config,
        Request $request,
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

        foreach ($unknownFilterKeys as $unknownKey) {
            unset($cleaned['filters'][$unknownKey]);
        }

        $retry = Validator::make($cleaned, $rules);

        if ($retry->fails()) {
            $cleaned = $this->stripFailedKeys($cleaned, $retry->errors()->keys(), collapseFilters: true);
            $retry = Validator::make($cleaned, $rules);
        }

        if ($retry->fails()) {
            return [];
        }

        /** @var array<string, mixed> $validated */
        $validated = $retry->validated();

        return $validated;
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
        foreach ($failedKeys as $failedKey) {
            if (str_starts_with($failedKey, 'sort')) {
                unset($input['sort'], $input['direction']);

                continue;
            }

            if ($collapseFilters && preg_match('/^filters\.([^.]+)/', $failedKey, $matches) === 1) {
                unset($input['filters'][$matches[1]]);

                continue;
            }

            Arr::forget($input, $failedKey);
        }

        return $input;
    }

    private function resolveInvalidWebQueryBehavior(): string
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return 'fallback';
        }

        /** @var ConfigRepository $repo */
        $repo = $container->make('config');
        $behavior = $repo->get('tabula.defaults.invalid_web_query_behavior', 'fallback');

        return is_string($behavior) && in_array($behavior, ['fallback', 'redirect', 'fail'], true)
            ? $behavior
            : 'fallback';
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @param  array<string, mixed>  $validated
     */
    private function buildState(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $visibleColumns,
        array $visibleFilters,
        array $validated,
    ): TableQueryState {
        $page = isset($validated['page']) ? max(1, (int) $validated['page']) : 1;
        $cursor = isset($validated['cursor']) && is_string($validated['cursor']) && $validated['cursor'] !== ''
            ? $validated['cursor']
            : null;
        $perPage = isset($validated['per_page']) ? (int) $validated['per_page'] : $config->getDefaultPerPage();

        $sorts = $this->resolveSortClauses($config, $visibleColumns, $validated);
        $search = $table->search() !== null && isset($validated['search']) && is_string($validated['search'])
            ? $validated['search']
            : '';

        $filters = $this->resolveFiltersState($visibleFilters, $validated);

        $tab = isset($validated['tab']) && is_string($validated['tab']) && $validated['tab'] !== ''
            ? $validated['tab']
            : null;

        /** @var list<string> $filterPresets */
        $filterPresets = isset($validated['filter_presets']) && is_array($validated['filter_presets'])
            ? array_values(array_map('strval', $validated['filter_presets']))
            : [];

        $groupBy = isset($validated['group_by']) && is_string($validated['group_by']) && $validated['group_by'] !== ''
            ? $validated['group_by']
            : null;
        $view = isset($validated['view']) && is_string($validated['view']) && $validated['view'] !== ''
            ? $validated['view']
            : null;
        $mode = isset($validated['mode']) && is_string($validated['mode']) && $validated['mode'] !== ''
            ? $validated['mode']
            : 'table';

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
            timezone: $config->resolveTimezone($request),
        );
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  array<string, mixed>  $validated
     * @return list<SortClause>
     */
    private function resolveSortClauses(TableConfig $config, array $visibleColumns, array $validated): array
    {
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
                $state[$key] = $filter instanceof MultiSelectFilter && $default === null ? [] : $default;

                continue;
            }

            $value = $submitted[$key];

            if ($filter instanceof MultiSelectFilter) {
                $state[$key] = is_array($value)
                    ? array_values(array_filter($value, static fn (mixed $v): bool => $v !== null && $v !== ''))
                    : [];

                continue;
            }

            if ($filter instanceof BooleanFilter) {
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
}
