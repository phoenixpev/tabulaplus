<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiProposalImpactPreview;
use Tabula\Ai\Enums\AiImpactPreviewStatus;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\FormulaColumn;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Exceptions\TableQueryTimeoutException;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Filters\Filter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Formatting\ConditionalFormattingEvaluator;
use Tabula\Formatting\ConditionalFormattingFieldResolver;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Security\ActorResolver;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Stateless, read-only impact preview resolver computing budgeted row-match counts before Apply.
 */
final class AiImpactPreviewResolver
{
    private const int CHUNK_SIZE = 500;

    public function __construct(
        private readonly TableQueryEngine $queryEngine = new TableQueryEngine,
        private readonly ActorResolver $actorResolver = new ActorResolver,
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {}

    /**
     * Count rows that will match the already-validated proposal state (1–2 COUNT statements, 0 on redaction).
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function forQuery(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        TableQueryState $proposedState,
        TableQueryState $currentState,
        string $schemaHash,
        Request $request,
    ): AiProposalImpactPreview {
        if (! $aiConfig->allowsDryRunPreview()) {
            return AiProposalImpactPreview::unavailable('query', 'capability_disabled');
        }

        if ($table->dataSource() !== null) {
            return AiProposalImpactPreview::unavailable('query', 'data_source_unsupported');
        }

        $builder = TableBuilder::resolve($table, $config, $request);

        if ($this->stateTargetsProtectedColumn($proposedState, $builder, $aiConfig)
            || $this->stateTargetsProtectedColumn($currentState, $builder, $aiConfig)) {
            return AiProposalImpactPreview::redacted('query');
        }

        $cacheTtl = $aiConfig->getDryRunPreviewCacheTtlSeconds();
        $cacheKey = $cacheTtl > 0
            ? $this->buildCacheKey('query', $table, $schemaHash, $proposedState, $currentState, $request)
            : null;
        $cache = $cacheKey !== null ? $this->resolveCacheRepository($aiConfig) : null;

        if ($cache !== null && $cacheKey !== null) {
            $cached = $cache->get($cacheKey);
            if (is_array($cached)) {
                return $this->hydrate($cached)->withCached(true);
            }
        }

        [$matched, $total, $timedOut] = $this->countPair(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            builder: $builder,
            proposedState: $proposedState,
            currentState: $currentState,
            request: $request,
        );

        if ($timedOut) {
            return AiProposalImpactPreview::timeout('query');
        }

        $preview = new AiProposalImpactPreview(
            kind: 'query',
            status: AiImpactPreviewStatus::Ready,
            matchedCount: $matched,
            totalCount: $total,
            deltaVsCurrent: $total === null ? null : $matched - $total,
        );

        if ($cache !== null && $cacheKey !== null) {
            $cache->put($cacheKey, $preview->toArray(), now()->addSeconds($cacheTtl));
        }

        return $preview;
    }

    /**
     * Bounded server-side count of rows matched by already-validated formatting rules.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<array<string, mixed>>  $validatedRules  output of ConditionalFormattingSanitizer::validateOrFail()
     */
    public function forConditionalFormatting(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        array $validatedRules,
        TableQueryState $state,
        Request $request,
    ): AiProposalImpactPreview {
        if (! $aiConfig->allowsDryRunPreview()) {
            return AiProposalImpactPreview::unavailable('conditional_formatting', 'capability_disabled');
        }

        if ($table->dataSource() !== null) {
            return AiProposalImpactPreview::unavailable('conditional_formatting', 'data_source_unsupported');
        }

        $builder = TableBuilder::resolve($table, $config, $request);

        if ($this->stateTargetsProtectedColumn($state, $builder, $aiConfig)
            || $this->rulesTargetProtectedColumn($validatedRules, $builder, $aiConfig)) {
            return AiProposalImpactPreview::redacted('conditional_formatting');
        }

        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));
        $hiddenColumnKeys = TableQueryEngine::resolveHiddenSearchColumnKeys($builder, $config, $request, 'ai_impact_preview');

        $cfConfig = $config->getConditionalFormattingConfig();
        $fieldsByKey = ConditionalFormattingFieldResolver::indexByKey(
            visibleColumns: $visibleColumns,
            builder: $builder,
            request: $request,
            allowColumnComparison: $cfConfig->allowColumnComparison,
        );

        /** @var array<string, Column<mixed>> $columnsByKey */
        $columnsByKey = [];

        foreach ($visibleColumns as $column) {
            $columnsByKey[$column->getKey()] = $column;
        }

        $referencedKeys = $this->extractReferencedColumnKeys($validatedRules);
        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'ai_impact_preview',
        );

        try {
            $query = $this->queryEngine->buildScopedQuery(
                $context,
                forListing: false,
                hiddenColumnKeys: $hiddenColumnKeys,
                applyTab: true,
            );

            $model = $query->getModel();
            $rowKey = $config->getRowKey();
            $selectColumns = [$model->qualifyColumn($rowKey)];
            $formulaOrComputedColumns = [];
            $referencedColumnObjects = [];
            $needsFullRowForValueResolver = false;

            foreach ($referencedKeys as $colKey) {
                $column = $columnsByKey[$colKey] ?? null;

                if ($column === null) {
                    continue;
                }

                $referencedColumnObjects[] = $column;

                if ($column instanceof FormulaColumn || $column instanceof ComputedColumn) {
                    $formulaOrComputedColumns[] = $column;

                    foreach ($column->getSelectColumns() as $extraSelect) {
                        $selectColumns[] = $extraSelect;
                    }

                    continue;
                }

                if ($column->getValueResolver() !== null && $column->getSelectColumns() === []) {
                    $needsFullRowForValueResolver = true;
                }

                if ($column->getJsonPath() !== null) {
                    $baseColumn = explode('->', (string) $column->getJsonPath(), 2)[0];

                    if ($baseColumn !== '') {
                        $selectColumns[] = $model->qualifyColumn($baseColumn);
                    }
                } elseif (! str_contains($column->getAttribute(), '.')) {
                    $attr = $column->getAttribute();

                    if ($attr !== '') {
                        $selectColumns[] = $model->qualifyColumn($attr);
                    }
                } elseif ($column->getSelectColumns() === []) {
                    $needsFullRowForValueResolver = true;
                }

                foreach ($column->getSelectColumns() as $extraSelect) {
                    $selectColumns[] = $extraSelect;
                }
            }

            if ($query->getQuery()->columns === null && ! $needsFullRowForValueResolver) {
                $query->select(array_values(array_unique($selectColumns)));
            }

            foreach ($formulaOrComputedColumns as $specialColumn) {
                if ($specialColumn instanceof FormulaColumn) {
                    $specialColumn->applyFormulaSelect($query, $request);
                } elseif ($specialColumn instanceof ComputedColumn) {
                    $specialColumn->applySelectRaw($query);
                }
            }

            if ($referencedColumnObjects !== []) {
                ExportValueExtractor::applyColumnEagerLoads($query, $referencedColumnObjects, autoLoadDotRelations: true);
            }

            $maxScanRows = $aiConfig->getDryRunPreviewMaxScanRows();

            $orders = is_array($query->getQuery()->orders) ? $query->getQuery()->orders : [];

            if ($orders === []) {
                $query->orderBy($model->qualifyColumn($rowKey));
            }

            $now = $state->now !== ''
                ? CarbonImmutable::parse($state->now, 'UTC')
                : CarbonImmutable::now('UTC');
            $timezone = $state->timezone !== '' ? $state->timezone : 'UTC';

            $run = static function () use (
                $query,
                $maxScanRows,
                $validatedRules,
                $referencedKeys,
                $columnsByKey,
                $fieldsByKey,
                $now,
                $timezone,
            ): array {
                $scanned = 0;
                $matchedUnion = 0;
                $truncated = false;
                $perRuleMatched = array_fill(0, count($validatedRules), 0);

                // shortcut: server formatting counts evaluate only rule-referenced raw columns,
                // not rendered cell values (pills, money formatting, relations). Client-side
                // countRuleMatches() remains the parity reference; upgrade to full
                // TablePayloadSerializer row parity if operators need rendered-value semantics.
                $query->chunk(self::CHUNK_SIZE, static function ($rows) use (
                    &$scanned,
                    &$matchedUnion,
                    &$truncated,
                    &$perRuleMatched,
                    $maxScanRows,
                    $validatedRules,
                    $referencedKeys,
                    $columnsByKey,
                    $fieldsByKey,
                    $now,
                    $timezone,
                ): bool {
                    foreach ($rows as $row) {
                        if ($scanned >= $maxScanRows) {
                            $truncated = true;

                            return false;
                        }

                        $scanned++;
                        $cells = [];

                        foreach ($referencedKeys as $colKey) {
                            $col = $columnsByKey[$colKey] ?? null;

                            if ($col !== null) {
                                $cells[$colKey] = self::normalizeCellValue($col->extractValue($row));
                            }
                        }

                        $rowMatchedAny = false;

                        foreach ($validatedRules as $idx => $rule) {
                            if (($rule['enabled'] ?? true) !== true) {
                                continue;
                            }

                            if (($rule['scope'] ?? 'row') === 'cell') {
                                $targetCol = $rule['target_column'] ?? null;

                                if (! is_string($targetCol) || $targetCol === '' || ! isset($fieldsByKey[$targetCol])) {
                                    continue;
                                }
                            }

                            $condition = $rule['condition'] ?? null;

                            if (is_array($condition)
                                && ConditionalFormattingEvaluator::matchesCondition($condition, $cells, $fieldsByKey, $now, $timezone)) {
                                $perRuleMatched[$idx]++;
                                $rowMatchedAny = true;
                            }
                        }

                        if ($rowMatchedAny) {
                            $matchedUnion++;
                        }
                    }

                    return true;
                });

                $perRuleCounts = [];

                foreach ($validatedRules as $idx => $rule) {
                    $perRuleCounts[] = [
                        'key' => (string) ($rule['id'] ?? "rule_{$idx}"),
                        'label' => (string) ($rule['name'] ?? ''),
                        'matched' => $perRuleMatched[$idx],
                        'total' => $scanned,
                    ];
                }

                return [$matchedUnion, $scanned, $perRuleCounts, $truncated];
            };

            $executionMs = $aiConfig->getDryRunPreviewMaxExecutionMs();
            $guardrails = (clone $config->resolveGuardrails())->maxExecutionMs($executionMs);

            [$matchedUnion, $scanned, $perRuleCounts, $truncated] = $executionMs !== null
                ? $guardrails->runWithTimeout($query->getConnection(), $run, $table::class)
                : $run();
        } catch (TableQueryTimeoutException) {
            return AiProposalImpactPreview::timeout('conditional_formatting');
        }

        return new AiProposalImpactPreview(
            kind: 'conditional_formatting',
            status: AiImpactPreviewStatus::Ready,
            matchedCount: $matchedUnion,
            totalCount: $scanned,
            deltaVsCurrent: $matchedUnion - $scanned,
            perRuleCounts: $perRuleCounts,
            affectedColumnSummary: [],
            truncated: $truncated,
        );
    }

    /**
     * @return array{0: int, 1: int|null, 2: bool}
     */
    private function countPair(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        TableBuilder $builder,
        TableQueryState $proposedState,
        TableQueryState $currentState,
        Request $request,
    ): array {
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));
        $hiddenColumnKeys = TableQueryEngine::resolveHiddenSearchColumnKeys($builder, $config, $request, 'ai_impact_preview');

        $contextFor = static fn (TableQueryState $state): TableQueryContext => new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'ai_impact_preview',
        );

        try {
            // forListing: false → no selects, no eager loads, no sorting: COUNT only.
            $proposedQuery = $this->queryEngine->buildScopedQuery(
                $contextFor($proposedState),
                forListing: false,
                hiddenColumnKeys: $hiddenColumnKeys,
                applyTab: true,
            );

            $proposedNormalized = $proposedState->toArray();
            $currentNormalized = $currentState->toArray();
            unset($proposedNormalized['now'], $currentNormalized['now']);

            $stateChanged = json_encode($proposedNormalized, JSON_THROW_ON_ERROR)
                !== json_encode($currentNormalized, JSON_THROW_ON_ERROR);

            $currentQuery = $stateChanged
                ? $this->queryEngine->buildScopedQuery(
                    $contextFor($currentState),
                    forListing: false,
                    hiddenColumnKeys: $hiddenColumnKeys,
                    applyTab: true,
                )
                : null;

            $run = static function () use ($proposedQuery, $currentQuery): array {
                $matched = (int) (clone $proposedQuery)->toBase()->getCountForPagination();

                return [$matched, $currentQuery !== null
                    ? (int) (clone $currentQuery)->toBase()->getCountForPagination()
                    : $matched];
            };

            $executionMs = $aiConfig->getDryRunPreviewMaxExecutionMs();
            $guardrails = (clone $config->resolveGuardrails())->maxExecutionMs($executionMs);

            $counts = $executionMs !== null
                ? $guardrails->runWithTimeout($proposedQuery->getConnection(), $run, $table::class)
                : $run();
        } catch (TableQueryTimeoutException) {
            return [0, null, true];
        }

        return [$counts[0], $counts[1], false];
    }

    private function stateTargetsProtectedColumn(
        TableQueryState $state,
        TableBuilder $builder,
        AiConfig $aiConfig,
    ): bool {
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitive = $targets['attributes'];
        $blocked = $sensitive + $this->buildProtectedTargetsMap($builder, $aiConfig);

        $filtersByKey = [];

        foreach ($builder->filters() as $filter) {
            $filtersByKey[$filter->getKey()] = $filter;
        }

        foreach ($state->filters as $filterKey => $filterValue) {
            $key = (string) $filterKey;

            if ($this->isTargetProtected($key, $blocked)) {
                return true;
            }

            $filter = $filtersByKey[$key] ?? null;

            if ($filter === null) {
                continue;
            }

            if ($this->isTargetProtected($filter->getKey(), $blocked)
                || $this->isTargetProtected($filter->getColumn(), $blocked)
                || ($filter->getJsonPath() !== null && $this->isTargetProtected((string) $filter->getJsonPath(), $blocked))) {
                return true;
            }

            if ($filter instanceof QueryBuilderFilter
                && $filterValue !== null
                && $filterValue !== ''
                && $filterValue !== []
                && $this->queryBuilderFilterTargetsProtectedColumn($filterValue, $filter, $blocked)) {
                return true;
            }
        }

        foreach ($state->filterPresets as $presetKey) {
            if ($this->isTargetProtected((string) $presetKey, $blocked)) {
                return true;
            }
        }

        if ($state->tab !== null) {
            if ($this->isTargetProtected($state->tab, $blocked)) {
                return true;
            }

            foreach ($builder->tabs() as $tab) {
                if ($tab->getKey() === $state->tab) {
                    $matchColumn = $tab->getMatchColumn();

                    if ($matchColumn !== null && $this->isTargetProtected($matchColumn, $blocked)) {
                        return true;
                    }

                    break;
                }
            }
        }

        if ($state->groupBy !== null) {
            if ($this->isTargetProtected($state->groupBy, $blocked)) {
                return true;
            }

            foreach ($builder->groupByOptions() as $group) {
                if ($group->getKey() === $state->groupBy) {
                    if ($this->isTargetProtected($group->getColumn(), $blocked)
                        || ($group->getJsonPath() !== null && $this->isTargetProtected((string) $group->getJsonPath(), $blocked))) {
                        return true;
                    }

                    break;
                }
            }
        }

        // Free-text search cannot be proven column-scoped. If the table has any masked
        // column, a search count is an oracle over that column's contents.
        // shortcut: conservative blanket suppression; upgrade to per-column searchable
        // allowlists if MaskedTextCell columns ever become individually non-searchable.
        return trim($state->search) !== '' && $sensitive !== [];
    }

    /**
     * @param  list<array<string, mixed>>  $validatedRules
     */
    private function rulesTargetProtectedColumn(
        array $validatedRules,
        TableBuilder $builder,
        AiConfig $aiConfig,
    ): bool {
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $blocked = $targets['attributes'] + $this->buildProtectedTargetsMap($builder, $aiConfig);

        foreach ($validatedRules as $rule) {
            $target = is_string($rule['target_column'] ?? null) ? $rule['target_column'] : null;

            if ($target !== null && $this->isTargetProtected($target, $blocked)) {
                return true;
            }

            if (is_array($rule['condition'] ?? null)) {
                foreach ($this->extractConditionFields($rule['condition']) as $fieldKey) {
                    if ($this->isTargetProtected($fieldKey, $blocked)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, true>  $blocked
     */
    private function queryBuilderFilterTargetsProtectedColumn(
        mixed $value,
        QueryBuilderFilter $filter,
        array $blocked,
    ): bool {
        if (! is_array($value)) {
            return true;
        }

        /** @var array<string, RuleField> $fieldsByKey */
        $fieldsByKey = [];

        foreach ($filter->getFields() as $field) {
            $fieldsByKey[$field->getKey()] = $field;
        }

        return $this->ruleNodeTargetsProtectedColumn($value, $fieldsByKey, $blocked, depth: 1);
    }

    /**
     * @param  array<mixed>  $node
     * @param  array<string, RuleField>  $fieldsByKey
     * @param  array<string, true>  $blocked
     */
    private function ruleNodeTargetsProtectedColumn(
        array $node,
        array $fieldsByKey,
        array $blocked,
        int $depth,
    ): bool {
        if ($depth > 64) {
            return true;
        }

        $rules = $node['rules'] ?? null;

        if (! is_array($rules)) {
            return true;
        }

        foreach ($rules as $child) {
            if (! is_array($child)) {
                return true;
            }

            if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                if ($this->ruleNodeTargetsProtectedColumn($child, $fieldsByKey, $blocked, $depth + 1)) {
                    return true;
                }

                continue;
            }

            $fieldKey = $child['field'] ?? null;

            if (! is_string($fieldKey) || $fieldKey === '') {
                return true;
            }

            if ($this->isTargetProtected($fieldKey, $blocked)) {
                return true;
            }

            $ruleField = $fieldsByKey[$fieldKey] ?? null;

            if ($ruleField === null) {
                return true;
            }

            if ($this->isTargetProtected($ruleField->getKey(), $blocked)
                || $this->isTargetProtected($ruleField->getColumn(), $blocked)
                || ($ruleField->getJsonPath() !== null && $this->isTargetProtected((string) $ruleField->getJsonPath(), $blocked))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, true>
     */
    private function buildProtectedTargetsMap(TableBuilder $builder, AiConfig $aiConfig): array
    {
        $protected = array_fill_keys([
            ...$aiConfig->getExcludedColumns(),
            ...$aiConfig->getExcludedFilters(),
        ], true);

        foreach ($builder->columns() as $col) {
            if ($this->isTargetProtected($col->getKey(), $protected)
                || $this->isTargetProtected($col->getAttribute(), $protected)
                || ($col->getJsonPath() !== null && $this->isTargetProtected((string) $col->getJsonPath(), $protected))) {
                $protected[$col->getKey()] = true;
                $protected[$col->getAttribute()] = true;

                if ($col->getJsonPath() !== null) {
                    $protected[(string) $col->getJsonPath()] = true;
                }
            }
        }

        return $protected;
    }

    /**
     * @param  array<string, true>  $blocked
     */
    private function isTargetProtected(string $target, array $blocked): bool
    {
        if ($target === '') {
            return false;
        }

        if (isset($blocked[$target])) {
            return true;
        }

        try {
            if (TableQueryEngine::matchesSensitiveTarget($target, $blocked)) {
                return true;
            }

            $normalized = JsonPathSql::isJsonPath($target)
                ? JsonPathSql::toEloquentAttribute($target)
                : str_replace('.', '->', $target);

            if (str_contains($normalized, '->')) {
                $parts = explode('->', $normalized);
                $prefix = '';

                foreach ($parts as $idx => $part) {
                    $prefix = $idx === 0 ? $part : "{$prefix}->{$part}";

                    if (isset($blocked[$prefix])) {
                        return true;
                    }
                }
            }

            $childPrefix = "{$normalized}->";

            foreach (array_keys($blocked) as $blockedKey) {
                if (str_starts_with((string) $blockedKey, $childPrefix)) {
                    return true;
                }
            }
        } catch (Throwable) {
            // Fail closed on malformed JSON paths or unexpected target shapes.
            return true;
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $rules
     * @return list<string>
     */
    private function extractReferencedColumnKeys(array $rules): array
    {
        $keys = [];

        foreach ($rules as $rule) {
            if (($rule['scope'] ?? 'row') === 'cell' && is_string($rule['target_column'] ?? null) && $rule['target_column'] !== '') {
                $keys[$rule['target_column']] = true;
            }

            if (is_array($rule['condition'] ?? null)) {
                foreach ($this->extractConditionFields($rule['condition']) as $fieldKey) {
                    $keys[$fieldKey] = true;
                }
            }
        }

        return array_keys($keys);
    }

    /**
     * @param  array<string, mixed>  $condition
     * @return list<string>
     */
    private function extractConditionFields(array $condition): array
    {
        $fields = [];
        $children = $condition['rules'] ?? null;

        if (! is_array($children)) {
            return [];
        }

        foreach ($children as $child) {
            if (! is_array($child)) {
                continue;
            }

            if (array_key_exists('rules', $child) || array_key_exists('combinator', $child)) {
                foreach ($this->extractConditionFields($child) as $nested) {
                    $fields[] = $nested;
                }

                continue;
            }

            if (is_string($child['field'] ?? null) && $child['field'] !== '') {
                $fields[] = $child['field'];
            }

            if (($child['value_type'] ?? null) === 'column'
                && is_string($child['compare_column'] ?? null)
                && $child['compare_column'] !== '') {
                $fields[] = $child['compare_column'];
            }
        }

        return array_values(array_unique($fields));
    }

    private static function normalizeCellValue(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if (is_array($value)) {
            $scalars = [];
            array_walk_recursive($value, static function (mixed $item) use (&$scalars): void {
                $normalized = ScalarNormalizer::enumValue($item);

                if ($normalized instanceof DateTimeInterface) {
                    $scalars[] = $normalized->format(DateTimeInterface::ATOM);
                } elseif (is_scalar($normalized)) {
                    $scalars[] = $normalized;
                }
            });

            if ($scalars === []) {
                return null;
            }

            return count($scalars) === 1 ? $scalars[0] : implode(', ', array_map('strval', $scalars));
        }

        return ScalarNormalizer::enumValue($value);
    }

    private function buildCacheKey(
        string $kind,
        AbstractTable $table,
        string $schemaHash,
        TableQueryState $proposedState,
        TableQueryState $currentState,
        Request $request,
    ): string {
        $proposedForHash = $proposedState->toArray();
        $currentForHash = $currentState->toArray();
        unset($proposedForHash['now'], $currentForHash['now']); // relative-date anchor must not fragment the cache

        return 'tabula:ai:impact:'.hash('sha256', json_encode([
            'kind' => $kind,
            'table_class' => $table::class,
            'table_name' => $table->name(),
            'actor' => $this->actorResolver->resolve($request),
            'tenant' => $this->resolveTenantScope($request),
            'scope' => $table->context()->scopeToken(),
            'route_params' => $table->context()->routeParameters(),
            'schema_hash' => $schemaHash,
            'state_hash' => hash('sha256', json_encode($proposedForHash, JSON_THROW_ON_ERROR)),
            'current_state_hash' => hash('sha256', json_encode($currentForHash, JSON_THROW_ON_ERROR)),
        ], JSON_THROW_ON_ERROR));
    }

    private function resolveCacheRepository(AiConfig $aiConfig): ?CacheRepository
    {
        $store = $aiConfig->getCacheStore();

        try {
            return $store !== null ? Cache::store($store) : Cache::store();
        } catch (Throwable) {
            return null; // cache is a nicety, never a failure mode
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function hydrate(array $payload): AiProposalImpactPreview
    {
        /** @var 'query'|'conditional_formatting'|'batch_edits'|'action' $kind */
        $kind = (string) ($payload['kind'] ?? 'query');

        /** @var list<array{key: string, label: string, matched: int, total: int}> $perRuleCounts */
        $perRuleCounts = is_array($payload['per_rule_counts'] ?? null) ? $payload['per_rule_counts'] : [];

        /** @var list<array{key: string, label: string, kind: 'filter'|'group'|'column'|'field', changed: bool}> $affectedColumnSummary */
        $affectedColumnSummary = is_array($payload['affected_column_summary'] ?? null) ? $payload['affected_column_summary'] : [];

        return new AiProposalImpactPreview(
            kind: $kind,
            status: AiImpactPreviewStatus::tryFrom((string) ($payload['status'] ?? 'unavailable')) ?? AiImpactPreviewStatus::Unavailable,
            matchedCount: is_int($payload['matched_count'] ?? null) ? $payload['matched_count'] : null,
            totalCount: is_int($payload['total_count'] ?? null) ? $payload['total_count'] : null,
            deltaVsCurrent: is_int($payload['delta_vs_current'] ?? null) ? $payload['delta_vs_current'] : null,
            perRuleCounts: $perRuleCounts,
            affectedColumnSummary: $affectedColumnSummary,
            truncated: (bool) ($payload['truncated'] ?? false),
            unavailableReason: is_string($payload['unavailable_reason'] ?? null) ? $payload['unavailable_reason'] : null,
            computedAt: is_string($payload['computed_at'] ?? null) && $payload['computed_at'] !== ''
                ? $payload['computed_at']
                : null,
        );
    }

    private function resolveTenantScope(Request $request): ?string
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager->resolveTenantScope($request);
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)->resolveTenantScope($request)
            : null;
    }
}
