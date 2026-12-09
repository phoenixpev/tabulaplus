<?php

declare(strict_types=1);

namespace Tabula\Ai;

use BackedEnum;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiColumnProfileSpec;
use Tabula\Ai\DTO\AiDistributionProfile;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Components\Cells\ActionButtonCell;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\ProgressCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Contracts\SupportsOutlierProfiling;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\CallbackFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\Filter;
use Tabula\Filters\HasRelationFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Filters\TrashedFilter;
use Tabula\Query\SqlOutlierProfileCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Support\JsonPathSql;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Orchestrates 4-layer sensitive-column stripping, filter unit mapping, and bounded
 * zero-PII distribution profiling across SQL and Collection DataSources.
 */
final class AiOutlierProfiler
{
    public function __construct(
        private readonly TableQueryEngine $engine,
        private readonly AiSchemaSanitizer $sanitizer,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function profile(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        TableQueryState $state,
        AiTableSchema $schema,
        Request $request,
    ): AiDistributionProfile {
        $builder = TableBuilder::resolve($table, $config, $request);
        $customDataSource = $table->dataSource();

        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'ai_investigate',
        );

        [$specs, $truncatedByColumns, $crossNullPairs] = $this->selectProfileableColumns(
            builder: $builder,
            aiConfig: $aiConfig,
            request: $request,
            isCollectionSource: $customDataSource instanceof CollectionDataSource,
        );

        $effectiveMaxMs = $this->resolveEffectiveMaxExecutionMs($config, $aiConfig);
        $rowScanCap = $aiConfig->getOutlierRowScanCap();
        $sigmaThreshold = $aiConfig->getOutlierSigmaThreshold();

        if ($customDataSource instanceof SupportsOutlierProfiling) {
            $profile = $customDataSource->profileOutlierDistributions(
                context: $context,
                columnSpecs: $specs,
                crossNullPairs: $crossNullPairs,
                rowScanCap: $rowScanCap,
                sigmaThreshold: $sigmaThreshold,
                maxExecutionMs: $effectiveMaxMs,
            );
        } elseif ($customDataSource !== null) {
            $execution = $this->engine->execute($table, $config, $state, $request, [
                'endpoint' => 'ai_investigate',
                'include_counts' => true,
                'include_summaries' => true,
                'include_groups' => true,
                'include_charts' => true,
            ]);
            $snapshot = $this->sanitizer->buildAggregateSnapshot($table, $config, $aiConfig, $execution, $request);
            $totalRows = $snapshot->totalRows ?? $execution->result->rows->count();

            $profile = new AiDistributionProfile(
                totalRows: $totalRows,
                profiledRows: $totalRows,
                truncated: $truncatedByColumns,
                profileSource: 'aggregates_only',
                columns: [],
                crossColumnNullAnomalies: [],
                aggregates: $snapshot,
            );
        } else {
            $query = $this->engine->buildScopedQuery($context, forListing: false);
            $profile = SqlOutlierProfileCompiler::compileAndExecute(
                query: $query,
                context: $context,
                columnSpecs: $specs,
                crossNullPairs: $crossNullPairs,
                rowScanCap: $rowScanCap,
                sigmaThreshold: $sigmaThreshold,
                maxExecutionMs: $effectiveMaxMs,
            );
        }

        if ($truncatedByColumns && ! $profile->truncated && $profile->totalRows > 0) {
            return $profile->withTruncated(true);
        }

        return $profile;
    }

    /**
     * Select, strip, prioritize, and map allowlisted columns to AiColumnProfileSpec + cross-column null pairs.
     *
     * @return array{
     *     0: list<AiColumnProfileSpec>,
     *     1: bool,
     *     2: list<array{enum_key: string, enum_attribute: string, enum_values: list<string>, target_key: string, target_attribute: string}>,
     * }
     */
    public function selectProfileableColumns(
        TableBuilder $builder,
        AiConfig $aiConfig,
        Request $request,
        bool $isCollectionSource = false,
    ): array {
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());
        $excludedFilters = array_flip($aiConfig->getExcludedFilters());

        $directFilters = [];
        $qbFilters = [];

        foreach ($builder->filters() as $filter) {
            if (! $filter->isVisible($request) || isset($excludedFilters[$filter->getKey()])) {
                continue;
            }

            if ($filter instanceof QueryBuilderFilter) {
                $safeFields = [];

                foreach ($filter->getFields() as $field) {
                    if (TableQueryEngine::matchesSensitiveTarget($field->getKey(), $sensitiveAttributes)
                        || TableQueryEngine::matchesSensitiveTarget($field->getColumn(), $sensitiveAttributes)
                        || TableQueryEngine::matchesSensitiveTarget($field->getJsonPath(), $sensitiveAttributes)
                        || isset($excludedColumns[$field->getKey()])
                        || isset($excludedColumns[$field->getColumn()])) {
                        continue;
                    }

                    $safeFields[] = $field;
                }

                if ($safeFields !== []) {
                    $qbFilters[] = ['filter' => $filter, 'fields' => $safeFields];
                }

                continue;
            }

            if ($filter instanceof HasRelationFilter || $filter instanceof TrashedFilter) {
                continue;
            }

            if (TableQueryEngine::matchesSensitiveTarget($filter->getKey(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($filter->getColumn(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($filter->getJsonPath(), $sensitiveAttributes)) {
                continue;
            }

            $directFilters[] = $filter;
        }

        $scored = [];
        $orderIdx = 0;

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            $component = $column->getComponent();

            if ($component instanceof MaskedTextCell
                || $component instanceof ActionButtonCell
                || $component instanceof TagListCell) {
                continue;
            }

            $key = $column->getKey();
            $attribute = $column->getAttribute();
            $jsonPath = $column->getJsonPath();

            if (isset($sensitiveKeys[$key])
                || isset($excludedColumns[$key])
                || isset($excludedColumns[$attribute])
                || TableQueryEngine::matchesSensitiveTarget($key, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($attribute, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($jsonPath, $sensitiveAttributes)) {
                continue;
            }

            if ($jsonPath === null && str_contains($attribute, '.')) {
                continue;
            }

            $selectRaw = $column instanceof ComputedColumn ? $column->getSelectRaw() : null;

            if ($column instanceof ComputedColumn && $selectRaw === null) {
                continue;
            }

            if (! $isCollectionSource
                && $column->getValueResolver() !== null
                && $selectRaw === null
                && $jsonPath === null
                && ! JsonPathSql::isJsonPath($attribute)) {
                continue;
            }

            if (! $isCollectionSource && $column->isRelationAggregate() && $column->isSubqueryAlias()) {
                continue;
            }

            $matchedDirect = $this->matchDirectFilter($column, $directFilters);
            $matchedQb = $this->matchQueryBuilderField($column, $qbFilters);

            $filterKey = $matchedDirect?->getKey() ?? ($matchedQb !== null ? $matchedQb['filter']->getKey() : null);
            $filterType = $matchedDirect?->type() ?? ($matchedQb !== null ? 'query_builder' : null);
            $filterMultiplier = $matchedDirect instanceof NumberRangeFilter
                ? $matchedDirect->getMultiplier()
                : ($matchedQb !== null ? $matchedQb['field']->getMultiplier() : 1);

            $supportsNullFilter = $matchedQb !== null
                && in_array('is_empty', $matchedQb['field']->getOperators(), true);

            $inCents = $component instanceof MoneyCell ? $component->isInCents() : false;
            $currency = $component instanceof MoneyCell ? $component->getCurrency() : null;

            $allowedEnumValues = $this->extractAllowedEnumValues(
                column: $column,
                matchedDirect: $matchedDirect,
                matchedQbField: $matchedQb['field'] ?? null,
                maxOptions: $aiConfig->getMaxEnumOptions(),
                request: $request,
            );

            $kind = $this->detectColumnKind($column, $matchedDirect, $matchedQb['field'] ?? null, $allowedEnumValues);

            $spec = new AiColumnProfileSpec(
                key: $key,
                label: $column->getLabel(),
                attribute: $attribute,
                jsonPath: $jsonPath,
                kind: $kind,
                filterKey: $filterKey,
                filterType: $filterType,
                filterMultiplier: $filterMultiplier,
                inCents: $inCents,
                currency: $currency,
                allowedEnumValues: $allowedEnumValues,
                supportsNullFilter: $supportsNullFilter,
                selectRaw: $selectRaw,
            );

            $filterTier = $matchedDirect !== null ? 120 : ($matchedQb !== null ? 100 : 0);
            $kindTier = match ($kind) {
                'money', 'numeric' => 50,
                'date' => 40,
                'enum' => 30,
                'boolean' => 20,
                default => 10,
            };

            $scored[] = [
                'spec' => $spec,
                'score' => $filterTier + $kindTier,
                'order' => $orderIdx++,
            ];
        }

        usort($scored, static function (array $a, array $b): int {
            $cmp = $b['score'] <=> $a['score'];

            return $cmp !== 0 ? $cmp : ($a['order'] <=> $b['order']);
        });

        $maxCols = $aiConfig->getOutlierMaxProfiledColumns();
        $truncatedByColumns = count($scored) > $maxCols;
        $selected = array_map(
            static fn (array $entry): AiColumnProfileSpec => $entry['spec'],
            array_slice($scored, 0, $maxCols),
        );

        $crossNullPairs = $this->buildCrossColumnNullPairs($selected);

        return [$selected, $truncatedByColumns, $crossNullPairs];
    }

    public static function resolveEffectiveMaxExecutionMs(TableConfig $config, AiConfig $aiConfig): ?int
    {
        $tableMs = $config->resolveGuardrails()->getMaxExecutionMs();
        $aiMs = $aiConfig->getOutlierMaxExecutionMs();

        if ($tableMs !== null && $aiMs !== null) {
            return min($tableMs, $aiMs);
        }

        return $tableMs ?? $aiMs;
    }

    /**
     * @param  Column<mixed>  $column
     * @param  list<Filter<mixed>>  $directFilters
     * @return Filter<mixed>|null
     */
    private function matchDirectFilter(Column $column, array $directFilters): ?Filter
    {
        $key = $column->getKey();
        $attr = $column->getAttribute();
        $jsonPath = $column->getJsonPath();

        $best = null;
        $bestRank = -1;

        foreach ($directFilters as $filter) {
            $matches = $filter->getKey() === $key
                || $filter->getColumn() === $attr
                || ($jsonPath !== null && $filter->getJsonPath() === $jsonPath);

            if (! $matches) {
                continue;
            }

            $rank = $filter instanceof CallbackFilter ? 1 : 10;

            if ($rank > $bestRank) {
                $best = $filter;
                $bestRank = $rank;
            }
        }

        return $best;
    }

    /**
     * @param  Column<mixed>  $column
     * @param  list<array{filter: QueryBuilderFilter<mixed>, fields: list<RuleField>}>  $qbFilters
     * @return array{filter: QueryBuilderFilter<mixed>, field: RuleField}|null
     */
    private function matchQueryBuilderField(Column $column, array $qbFilters): ?array
    {
        $key = $column->getKey();
        $attr = $column->getAttribute();
        $jsonPath = $column->getJsonPath();

        foreach ($qbFilters as $entry) {
            foreach ($entry['fields'] as $field) {
                if ($field->getColumn() === $attr
                    || $field->getKey() === $key
                    || ($jsonPath !== null && $field->getJsonPath() === $jsonPath)) {
                    return ['filter' => $entry['filter'], 'field' => $field];
                }
            }
        }

        return null;
    }

    /**
     * @param  Column<mixed>  $column
     * @param  Filter<mixed>|null  $matchedDirect
     * @return list<string>
     */
    private function extractAllowedEnumValues(
        Column $column,
        ?Filter $matchedDirect,
        ?RuleField $matchedQbField,
        int $maxOptions,
        Request $request,
    ): array {
        $values = [];
        $component = $column->getComponent();

        if ($component instanceof EnumCell && $component->getEnumClass() !== null) {
            $enumClass = $component->getEnumClass();

            if (enum_exists($enumClass) && is_subclass_of($enumClass, BackedEnum::class)) {
                foreach ($enumClass::cases() as $case) {
                    $values[] = (string) $case->value;
                }
            }
        }

        if ($values === [] && $matchedDirect instanceof SelectFilter && ! $matchedDirect->isAsync()) {
            $schema = $matchedDirect->toSchema($request);
            $options = is_array($schema['options'] ?? null) ? $schema['options'] : [];

            foreach ($options as $opt) {
                if (is_array($opt) && array_key_exists('value', $opt)) {
                    $val = (string) $opt['value'];

                    if ($val !== '') {
                        $values[] = $val;
                    }
                }
            }
        }

        if ($values === [] && $matchedQbField !== null && $matchedQbField->getType() === 'enum') {
            $allowed = $matchedQbField->allowedOptionValues();

            if ($allowed !== null) {
                $values = $allowed;
            }
        }

        return array_slice(array_values(array_unique($values)), 0, $maxOptions);
    }

    /**
     * @param  Column<mixed>  $column
     * @param  Filter<mixed>|null  $matchedDirect
     * @param  list<string>  $allowedEnumValues
     * @return 'numeric'|'money'|'date'|'enum'|'boolean'|'string'
     */
    private function detectColumnKind(Column $column, ?Filter $matchedDirect, ?RuleField $matchedQbField, array $allowedEnumValues): string
    {
        $component = $column->getComponent();
        $qbType = $matchedQbField?->getType();

        if ($column instanceof MoneyColumn || $component instanceof MoneyCell) {
            return 'money';
        }

        if ($column instanceof NumberColumn
            || $column instanceof CountColumn
            || $column instanceof SumColumn
            || $component instanceof NumberCell
            || $component instanceof ProgressCell
            || $matchedDirect instanceof NumberRangeFilter
            || $qbType === 'number') {
            return 'numeric';
        }

        if ($column instanceof DateColumn
            || $component instanceof DateCell
            || $matchedDirect instanceof DateRangeFilter
            || $qbType === 'date') {
            return 'date';
        }

        if ($column instanceof BooleanColumn
            || $component instanceof BooleanCell
            || $component instanceof ToggleCell
            || $component instanceof CheckboxCell
            || $matchedDirect instanceof BooleanFilter
            || $qbType === 'boolean') {
            return 'boolean';
        }

        if ($column instanceof EnumColumn
            || $component instanceof EnumCell
            || ($matchedDirect instanceof SelectFilter && ! $matchedDirect->isAsync() && $allowedEnumValues !== [])
            || $allowedEnumValues !== []) {
            return 'enum';
        }

        return 'string';
    }

    /**
     * @param  list<AiColumnProfileSpec>  $specs
     * @return list<array{enum_key: string, enum_attribute: string, enum_values: list<string>, target_key: string, target_attribute: string}>
     */
    private function buildCrossColumnNullPairs(array $specs): array
    {
        $enumSpecs = [];
        $targetSpecs = [];

        foreach ($specs as $spec) {
            if ($spec->kind === 'enum' && $spec->allowedEnumValues !== []) {
                $enumSpecs[] = $spec;
            } elseif (in_array($spec->kind, ['date', 'numeric', 'money'], true)) {
                $targetSpecs[] = $spec;
            }
        }

        if ($enumSpecs === [] || $targetSpecs === []) {
            return [];
        }

        // Prioritize target columns that have a filter or null-rule support, and date columns before numeric.
        usort($targetSpecs, static function (AiColumnProfileSpec $a, AiColumnProfileSpec $b): int {
            $aScore = ($a->supportsNullFilter ? 4 : 0) + ($a->filterKey !== null ? 2 : 0) + ($a->kind === 'date' ? 1 : 0);
            $bScore = ($b->supportsNullFilter ? 4 : 0) + ($b->filterKey !== null ? 2 : 0) + ($b->kind === 'date' ? 1 : 0);

            return $bScore <=> $aScore;
        });

        $pairs = [];

        foreach ($enumSpecs as $enumSpec) {
            $topValues = array_slice($enumSpec->allowedEnumValues, 0, SqlOutlierProfileCompiler::MAX_CROSS_NULL_VALUES);

            if ($topValues === []) {
                continue;
            }

            foreach ($targetSpecs as $targetSpec) {
                $pairs[] = [
                    'enum_key' => $enumSpec->key,
                    'enum_attribute' => $enumSpec->attribute,
                    'enum_values' => $topValues,
                    'target_key' => $targetSpec->key,
                    'target_attribute' => $targetSpec->attribute,
                ];

                if (count($pairs) >= SqlOutlierProfileCompiler::MAX_CROSS_NULL_PAIRS) {
                    return $pairs;
                }
            }
        }

        return $pairs;
    }
}
