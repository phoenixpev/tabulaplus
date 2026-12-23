<?php

declare(strict_types=1);

namespace Tabula\Views;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Enums\ComparisonMode;
use Tabula\Filters\Filter;
use Tabula\Formatting\ConditionalFormattingSanitizer;
use Tabula\Fx\FxRateKey;
use Tabula\Grouping\RowGroup;
use Tabula\Query\DateWindowResolver;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Views\Modes\PivotView;
use Tabula\Views\Modes\TableViewMode;
use Throwable;

/**
 * Immutable saved/preset/shared view representation with schema migration and pruning helpers.
 */
final readonly class SavedViewData
{
    /**
     * @param  array<string, mixed>  $state
     * @param  list<string>|null  $visibleToRoles
     * @param  list<string|int>|null  $sharedWithUsers
     * @param  list<string|int>|null  $sharedWithTeams
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $group = null,
        public bool $isPreset = false,
        public bool $isShared = false,
        public bool $isLocked = false,
        public bool $isPinned = false,
        public bool $isDefault = false,
        public bool $canEdit = true,
        public array $state = [],
        public int $schemaVersion = 1,
        public ?string $ownerType = null,
        public ?string $ownerId = null,
        public ?string $tenantScope = null,
        public ?array $visibleToRoles = null,
        public ?array $sharedWithUsers = null,
        public ?array $sharedWithTeams = null,
    ) {}

    public function withCanEdit(bool $canEdit): self
    {
        return new self(
            id: $this->id,
            name: $this->name,
            group: $this->group,
            isPreset: $this->isPreset,
            isShared: $this->isShared,
            isLocked: $this->isLocked,
            isPinned: $this->isPinned,
            isDefault: $this->isDefault,
            canEdit: $canEdit,
            state: $this->state,
            schemaVersion: $this->schemaVersion,
            ownerType: $this->ownerType,
            ownerId: $this->ownerId,
            tenantScope: $this->tenantScope,
            visibleToRoles: $this->visibleToRoles,
            sharedWithUsers: $this->sharedWithUsers,
            sharedWithTeams: $this->sharedWithTeams,
        );
    }

    /**
     * Migrate stale schema versions and strip deleted/unauthorized columns, sorts, and filters.
     *
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     */
    public function migrateAndSanitize(
        AbstractTable $table,
        TableConfig $config,
        array $visibleColumns,
        array $visibleFilters,
        ?Request $request = null,
        ?TableBuilder $builder = null,
    ): self {
        $targetVersion = $table->schemaVersion();
        $state = $this->state;

        if ($this->schemaVersion < $targetVersion) {
            $state = $table->migrateSavedState($state, $this->schemaVersion);
        }

        $sanitized = self::sanitizeState($state, $config, $visibleColumns, $visibleFilters, $table, $request, $builder);

        return new self(
            id: $this->id,
            name: $this->name,
            group: $this->group,
            isPreset: $this->isPreset,
            isShared: $this->isShared,
            isLocked: $this->isLocked,
            isPinned: $this->isPinned,
            isDefault: $this->isDefault,
            canEdit: $this->canEdit,
            state: $sanitized,
            schemaVersion: $targetVersion,
            ownerType: $this->ownerType,
            ownerId: $this->ownerId,
            tenantScope: $this->tenantScope,
            visibleToRoles: $this->visibleToRoles,
            sharedWithUsers: $this->sharedWithUsers,
            sharedWithTeams: $this->sharedWithTeams,
        );
    }

    /**
     * Sanitize view/snapshot state against visible columns, sortable columns, visible filters, and per-page options.
     *
     * @param  array<string, mixed>  $state
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @param  AbstractTable<mixed>|null  $table
     * @return array<string, mixed>
     */
    public static function sanitizeState(
        array $state,
        TableConfig $config,
        array $visibleColumns,
        array $visibleFilters,
        ?AbstractTable $table = null,
        ?Request $request = null,
        ?TableBuilder $builder = null,
    ): array {
        $allowedColumnKeys = [];
        $sortableKeys = [];
        $pinnableKeys = [];

        foreach ($visibleColumns as $column) {
            $key = $column->getKey();
            $allowedColumnKeys[] = $key;

            if ($column->isSortable()) {
                $sortableKeys[] = $key;
            }

            if ($column->isPinnable()) {
                $pinnableKeys[] = $key;
            }
        }

        $allowedFilterKeys = array_map(
            static fn (Filter $filter): string => $filter->getKey(),
            $visibleFilters,
        );

        $sanitized = [];

        if (isset($state['filters']) && is_array($state['filters'])) {
            $filters = [];

            foreach ($state['filters'] as $key => $value) {
                $strKey = (string) $key;

                if (in_array($strKey, $allowedFilterKeys, true)) {
                    $filters[$strKey] = $value;
                }
            }

            $sanitized['filters'] = $filters;
        }

        if (array_key_exists('search', $state) && is_string($state['search'])) {
            $sanitized['search'] = $state['search'];
        }

        if (isset($state['sort']) && is_array($state['sort'])) {
            $sorts = [];
            $seen = [];
            $maxSort = $config->allowsMultiSort() ? max(1, $config->getMaxSortColumns()) : 1;

            foreach ($state['sort'] as $clause) {
                if (! is_array($clause)) {
                    continue;
                }

                $col = $clause['column'] ?? null;
                $rawDir = $clause['direction'] ?? 'asc';
                $dir = is_string($rawDir) ? strtolower($rawDir) : 'asc';

                if (! is_string($col) || ! in_array($col, $sortableKeys, true) || isset($seen[$col])) {
                    continue;
                }

                $seen[$col] = true;
                $sorts[] = [
                    'column' => $col,
                    'direction' => $dir === 'desc' ? 'desc' : 'asc',
                ];

                if (count($sorts) >= $maxSort) {
                    break;
                }
            }

            $sanitized['sort'] = $sorts;
        }

        if (isset($state['per_page']) && (is_int($state['per_page']) || is_numeric($state['per_page']))) {
            $perPage = (int) $state['per_page'];
            $allowedPerPage = self::resolveAllowedPerPageOptions($state, $config, $table, $request, $builder);

            if (in_array($perPage, $allowedPerPage, true)) {
                $sanitized['per_page'] = $perPage;
            }
        }

        if (array_key_exists('tab', $state) && (is_string($state['tab']) || $state['tab'] === null)) {
            $sanitized['tab'] = $state['tab'];
        }

        if (isset($state['filter_presets']) && is_array($state['filter_presets'])) {
            $sanitized['filter_presets'] = self::stringList($state['filter_presets']);
        }

        if (array_key_exists('group_by', $state)) {
            $sanitizedGroupBy = self::sanitizeGroupBy($state['group_by'], $config, $table, $request, $builder);

            if ($sanitizedGroupBy['present']) {
                $sanitized['group_by'] = $sanitizedGroupBy['value'];
            }
        }

        if (array_key_exists('mode', $state) && is_string($state['mode']) && $state['mode'] !== '') {
            $sanitized['mode'] = $state['mode'];
        }

        if (array_key_exists('view_options', $state) && is_array($state['view_options'])) {
            $sanitizedViewOptions = self::sanitizeViewOptions($state['view_options'], $sanitized['mode'] ?? ($state['mode'] ?? null), $sanitized['tab'] ?? ($state['tab'] ?? null), $config, $table, $request, $builder);

            if ($sanitizedViewOptions !== []) {
                $sanitized['view_options'] = $sanitizedViewOptions;
            }
        }

        foreach (self::sanitizeDateWindow($state, $config, $request ?? $builder?->request()) as $dateKey => $dateValue) {
            $sanitized[$dateKey] = $dateValue;
        }

        if (isset($state['columns']) && is_array($state['columns'])) {
            $cols = [];

            if (isset($state['columns']['visible']) && is_array($state['columns']['visible'])) {
                $cols['visible'] = array_values(array_filter(
                    array_unique(self::stringList($state['columns']['visible'])),
                    static fn (string $k): bool => in_array($k, $allowedColumnKeys, true),
                ));
            }

            if (isset($state['columns']['order']) && is_array($state['columns']['order'])) {
                $cols['order'] = array_values(array_filter(
                    array_unique(self::stringList($state['columns']['order'])),
                    static fn (string $k): bool => in_array($k, $allowedColumnKeys, true),
                ));
            }

            if (isset($state['columns']['pinned']) && is_array($state['columns']['pinned'])) {
                $left = isset($state['columns']['pinned']['left']) && is_array($state['columns']['pinned']['left'])
                    ? array_values(array_filter(
                        array_unique(self::stringList($state['columns']['pinned']['left'])),
                        static fn (string $k): bool => in_array($k, $pinnableKeys, true),
                    ))
                    : [];
                $right = isset($state['columns']['pinned']['right']) && is_array($state['columns']['pinned']['right'])
                    ? array_values(array_filter(
                        array_unique(self::stringList($state['columns']['pinned']['right'])),
                        static fn (string $k): bool => in_array($k, $pinnableKeys, true) && ! in_array($k, $left, true),
                    ))
                    : [];

                $cols['pinned'] = [
                    'left' => $left,
                    'right' => $right,
                ];
            }

            if (isset($state['columns']['widths']) && is_array($state['columns']['widths'])) {
                $widths = [];

                foreach ($state['columns']['widths'] as $colKey => $width) {
                    if (in_array((string) $colKey, $allowedColumnKeys, true) && (is_int($width) || is_float($width)) && $width > 0) {
                        $widths[(string) $colKey] = is_float($width) && floor($width) === $width ? (int) $width : $width;
                    }
                }

                $cols['widths'] = $widths;
            }

            if ($cols !== []) {
                $sanitized['columns'] = $cols;
            }
        }

        if ($config->allowsConditionalFormatting() && array_key_exists('formatting_rules', $state)) {
            $resolvedRequest = $request ?? $builder?->request() ?? Request::create('/');
            $resolvedBuilder = $builder ?? ($table !== null ? TableBuilder::resolve($table, $config, $resolvedRequest) : null);
            $sanitized['formatting_rules'] = ConditionalFormattingSanitizer::sanitizeForRead(
                rawRules: $state['formatting_rules'],
                config: $config,
                visibleColumns: $visibleColumns,
                builder: $resolvedBuilder,
                request: $resolvedRequest,
            );
        }

        $comparisonConfig = $config->getPeriodComparisonConfig();
        $resolvedComparisonRequest = $request ?? $builder?->request() ?? Request::create('/');

        if ($comparisonConfig !== null && $comparisonConfig->isAuthorized($resolvedComparisonRequest)) {
            if (isset($state['compare']) && is_string($state['compare'])) {
                $compareMode = strtolower(trim($state['compare']));

                if ($compareMode !== '' && ($compareMode === ComparisonMode::Off->value || $comparisonConfig->allowsMode($compareMode))) {
                    $sanitized['compare'] = $compareMode;
                }
            }

            if (($sanitized['compare'] ?? null) === ComparisonMode::Custom->value) {
                $tz = self::resolveTimezone($config, $resolvedComparisonRequest);
                $rawCompareStart = is_string($state['compare_start'] ?? null) ? trim($state['compare_start']) : null;
                $rawCompareEnd = is_string($state['compare_end'] ?? null) ? trim($state['compare_end']) : null;
                $parsedStart = $rawCompareStart !== null ? DateWindowResolver::parseStrictIsoDate($rawCompareStart, $tz) : null;
                $parsedEnd = $rawCompareEnd !== null ? DateWindowResolver::parseStrictIsoDate($rawCompareEnd, $tz) : null;

                if (
                    $parsedStart !== null
                    && $parsedEnd !== null
                    && ! $parsedEnd->lt($parsedStart)
                    && DateWindowResolver::countInclusiveCalendarDays($parsedStart, $parsedEnd) <= $comparisonConfig->getMaxWindowDays()
                ) {
                    $sanitized['compare_start'] = $parsedStart->toDateString();
                    $sanitized['compare_end'] = $parsedEnd->toDateString();
                }
            }
        }

        $fxConfig = $config->getFxConfig();

        if ($fxConfig !== null && $fxConfig->isAuthorized($resolvedComparisonRequest) && array_key_exists('currency', $state) && is_string($state['currency'])) {
            $rawCurrency = trim($state['currency']);

            if ($rawCurrency !== '') {
                $normalizedCurrency = strtolower($rawCurrency) === 'native'
                    ? 'native'
                    : FxRateKey::normalizeCurrency($rawCurrency);

                $allowedCurrency = $fxConfig->allowsUserToggle()
                    ? $fxConfig->allowsCurrency($normalizedCurrency)
                    : (
                        $normalizedCurrency === $fxConfig->getReportingCurrency()
                        || ($fxConfig->getReportingCurrency() === null && $normalizedCurrency === 'native' && $fxConfig->allowsNative())
                    );

                if ($allowedCurrency) {
                    $sanitized['currency'] = $normalizedCurrency;
                }
            }
        }

        return $sanitized;
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return array{present: bool, value: string|null}
     */
    private static function sanitizeGroupBy(
        mixed $rawGroupBy,
        TableConfig $config,
        ?AbstractTable $table,
        ?Request $request,
        ?TableBuilder $builder,
    ): array {
        if ($rawGroupBy === null || $rawGroupBy === '') {
            return ['present' => true, 'value' => $rawGroupBy];
        }

        $rawLevels = [];

        if (is_string($rawGroupBy)) {
            $rawLevels = explode(',', $rawGroupBy);
        } elseif (is_array($rawGroupBy)) {
            foreach ($rawGroupBy as $key => $item) {
                if (is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true)) {
                    continue;
                }

                if (! is_string($item) || str_contains($item, ',')) {
                    continue;
                }

                $rawLevels[] = $item;
            }
        } else {
            return ['present' => false, 'value' => null];
        }

        $allowedGroups = null;

        if ($builder !== null || $table !== null) {
            $resolvedRequest = $request ?? $builder?->request() ?? Request::create('/');
            $resolvedBuilder = $builder ?? TableBuilder::resolve($table, $config, $resolvedRequest);
            $allowedGroups = [];

            foreach ($resolvedBuilder->groupByOptions() as $group) {
                if ($group instanceof RowGroup && $group->isAuthorized($resolvedRequest)) {
                    $allowedGroups[$group->getKey()] = true;
                }
            }
        }

        $maxLevels = max(1, $config->getMaxGroupLevels());
        $clean = [];
        $seen = [];

        foreach ($rawLevels as $segment) {
            $trimmed = trim($segment);

            if ($trimmed === '' || isset($seen[$trimmed]) || in_array($trimmed, ['__proto__', 'constructor', 'prototype'], true)) {
                continue;
            }

            if ($allowedGroups !== null && ! isset($allowedGroups[$trimmed])) {
                continue;
            }

            $seen[$trimmed] = true;
            $clean[] = $trimmed;

            if (count($clean) >= $maxLevels) {
                break;
            }
        }

        if ($clean === []) {
            return ['present' => false, 'value' => null];
        }

        return ['present' => true, 'value' => implode(',', $clean)];
    }

    /**
     * @param  array<mixed>  $rawOptions
     * @param  AbstractTable<mixed>|null  $table
     * @return array<string, string|int|float|bool|list<string>|null>
     */
    private static function sanitizeViewOptions(
        array $rawOptions,
        mixed $mode,
        mixed $tab,
        TableConfig $config,
        ?AbstractTable $table,
        ?Request $request,
        ?TableBuilder $builder,
    ): array {
        $cleaned = [];

        foreach ($rawOptions as $optKey => $optValue) {
            $strKey = (string) $optKey;

            if ($strKey === '' || in_array($strKey, ['__proto__', 'constructor', 'prototype'], true)) {
                continue;
            }

            if (is_string($optValue) || is_int($optValue) || is_float($optValue) || is_bool($optValue) || $optValue === null) {
                $cleaned[$strKey] = $optValue;

                continue;
            }

            if (is_array($optValue)) {
                $list = [];

                foreach ($optValue as $k => $item) {
                    if (is_string($k) && in_array($k, ['__proto__', 'constructor', 'prototype'], true)) {
                        continue;
                    }

                    if (is_string($item) || is_int($item) || is_float($item)) {
                        $strItem = trim((string) $item);

                        if ($strItem !== '') {
                            $list[] = $strItem;
                        }
                    }
                }

                $cleaned[$strKey] = array_values($list);
            }
        }

        if ($cleaned === [] || ($builder === null && $table === null)) {
            return $cleaned;
        }

        $resolvedRequest = $request ?? $builder?->request() ?? Request::create('/');
        $resolvedBuilder = $builder ?? TableBuilder::resolve($table, $config, $resolvedRequest);
        $modeConfig = TableViewMode::resolveModeConfig($resolvedBuilder, $resolvedRequest);
        $authorizedTabs = array_values(array_filter(
            $resolvedBuilder->tabs(),
            static fn ($candidate): bool => $candidate->isAuthorized($resolvedRequest),
        ));
        $targetMode = TableViewMode::resolveActiveFromInput(
            $modeConfig['modes'],
            $authorizedTabs,
            is_string($mode) ? $mode : null,
            is_string($tab) ? $tab : null,
            $modeConfig['default'],
        );

        $modeRules = $targetMode?->viewOptionValidationRules($resolvedBuilder, $resolvedRequest) ?? [];

        if ($modeRules === []) {
            return [];
        }

        // Coerce CSV strings into arrays when the active mode declares an array rule (e.g. PivotView).
        foreach ($modeRules as $ruleKey => $ruleList) {
            if (str_contains($ruleKey, '.') || ! array_key_exists($ruleKey, $cleaned)) {
                continue;
            }

            if (is_array($ruleList) && in_array('array', $ruleList, true) && is_string($cleaned[$ruleKey])) {
                $cleaned[$ruleKey] = PivotView::extractRequestKeyList($cleaned[$ruleKey]);
            }
        }

        $prefixedRules = [];

        foreach ($modeRules as $ruleKey => $ruleList) {
            $prefixedRules["view_options.{$ruleKey}"] = $ruleList;
        }

        $allowedTopKeys = [];

        foreach (array_keys($modeRules) as $ruleKey) {
            if (! str_contains($ruleKey, '.')) {
                $allowedTopKeys[$ruleKey] = true;
            }
        }

        $candidate = [];

        foreach ($cleaned as $k => $v) {
            if (isset($allowedTopKeys[$k])) {
                $candidate[$k] = $v;
            }
        }

        if ($candidate === []) {
            return [];
        }

        $validator = Validator::make(['view_options' => $candidate], $prefixedRules);

        if ($validator->fails()) {
            foreach ($validator->errors()->keys() as $failedKey) {
                if (preg_match('/^view_options\.([^.]+)/', $failedKey, $matches) === 1) {
                    unset($candidate[$matches[1]]);
                }
            }
        }

        if ($candidate === []) {
            return [];
        }

        $finalValidator = Validator::make(['view_options' => $candidate], $prefixedRules);

        if ($finalValidator->fails()) {
            return [];
        }

        /** @var array<string, mixed> $validated */
        $validated = $finalValidator->validated();

        return is_array($validated['view_options'] ?? null) ? $validated['view_options'] : [];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  AbstractTable<mixed>|null  $table
     * @return list<int>
     */
    private static function resolveAllowedPerPageOptions(
        array $state,
        TableConfig $config,
        ?AbstractTable $table,
        ?Request $request,
        ?TableBuilder $builder = null,
    ): array {
        if ($builder === null && $table === null) {
            return $config->getPerPageOptions();
        }

        $resolvedRequest = $request ?? $builder?->request() ?? Request::create('/');
        $resolvedBuilder = $builder ?? TableBuilder::resolve($table, $config, $resolvedRequest);

        return TableViewMode::resolveAllowedPerPageOptions(
            $resolvedBuilder,
            $config,
            $resolvedRequest,
            $state['mode'] ?? null,
            $state['tab'] ?? null,
        );
    }

    /**
     * @return array{
     *     id: string,
     *     name: string,
     *     group: string|null,
     *     is_preset: bool,
     *     is_shared: bool,
     *     is_locked: bool,
     *     is_pinned: bool,
     *     is_default: bool,
     *     can_edit: bool,
     *     state: array<string, mixed>,
     * }
     */
    public function toWireArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'group' => $this->group,
            'is_preset' => $this->isPreset,
            'is_shared' => $this->isShared,
            'is_locked' => $this->isLocked,
            'is_pinned' => $this->isPinned,
            'is_default' => $this->isDefault,
            'can_edit' => $this->canEdit,
            'state' => $this->state,
        ];
    }

    /**
     * Validate and normalize date_start, date_end (with date_end >= date_start), and date_period.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, string>
     */
    private static function sanitizeDateWindow(array $state, TableConfig $config, ?Request $request): array
    {
        $timezone = self::resolveTimezone($config, $request ?? Request::create('/'));
        $rawStart = self::pickDateInput($state, 'date_start', 'calendar_start');
        $rawEnd = self::pickDateInput($state, 'date_end', 'calendar_end');

        $parsedStart = self::parseValidDate($rawStart, $timezone);
        $parsedEnd = self::parseValidDate($rawEnd, $timezone);

        $window = [];

        if ($parsedStart !== null) {
            $window['date_start'] = $parsedStart->toDateString();
        }

        if ($parsedEnd !== null && ($parsedStart === null || ! $parsedEnd->lt($parsedStart))) {
            $window['date_end'] = $parsedEnd->toDateString();
        }

        if (isset($state['date_period']) && is_string($state['date_period'])) {
            $period = strtolower(trim($state['date_period']));

            if (in_array($period, DateWindowResolver::PERIODS, true)) {
                $window['date_period'] = $period;
            }
        }

        return $window;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private static function pickDateInput(array $state, string $primary, string $fallback): ?string
    {
        if (array_key_exists($primary, $state) && $state[$primary] !== null && $state[$primary] !== '') {
            return is_string($state[$primary]) ? $state[$primary] : null;
        }

        if (array_key_exists($fallback, $state) && $state[$fallback] !== null && $state[$fallback] !== '') {
            return is_string($state[$fallback]) ? $state[$fallback] : null;
        }

        return null;
    }

    private static function parseValidDate(?string $raw, string $timezone): ?CarbonImmutable
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);

        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1 || strtotime($trimmed) === false) {
            return null;
        }

        $parsed = date_parse($trimmed);

        if (
            ! is_int($parsed['year'] ?? null)
            || ! is_int($parsed['month'] ?? null)
            || ! is_int($parsed['day'] ?? null)
            || ($parsed['error_count'] ?? 0) > 0
            || ($parsed['warning_count'] ?? 0) > 0
            || ! checkdate($parsed['month'], $parsed['day'], $parsed['year'])
        ) {
            return null;
        }

        try {
            return CarbonImmutable::parse($trimmed, $timezone)->setTimezone($timezone);
        } catch (Throwable) {
            return null;
        }
    }

    private static function resolveTimezone(TableConfig $config, Request $request): string
    {
        $rawTimezone = $config->resolveTimezone($request);

        if ($rawTimezone === '') {
            return 'UTC';
        }

        try {
            new DateTimeZone($rawTimezone);

            return $rawTimezone;
        } catch (Throwable) {
            return 'UTC';
        }
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private static function stringList(array $values): array
    {
        $items = [];

        foreach ($values as $value) {
            if (is_string($value) || is_int($value) || is_float($value)) {
                $items[] = (string) $value;
            }
        }

        return $items;
    }
}
