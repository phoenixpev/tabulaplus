<?php

declare(strict_types=1);

namespace Tabula\Tree;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use ReflectionFunction;
use Tabula\Enums\Aggregate;
use Tabula\Enums\TreeRollupScope;
use Tabula\Query\TableQueryContext;
use Tabula\TableBuilder;
use Tabula\Views\Modes\TreeGridView;

/**
 * Resolves parent-node rollup aggregations across SQL CTEs, in-memory trees, and custom rollupUsing callbacks.
 *
 * @internal
 */
final class TreeRollupResolver
{
    public function __construct(
        private readonly TreeQueryCompiler $compiler = new TreeQueryCompiler,
    ) {}

    /**
     * Build map of [columnKey => attribute] from visible columns for default rollup source resolution.
     *
     * @return array<string, string>
     */
    public static function resolveColumnAttributeMap(TableQueryContext $context): array
    {
        $map = [];

        foreach ($context->visibleColumns as $column) {
            if (! $column->hasJsonPath()) {
                $map[$column->getKey()] = $column->getAttribute();
            }
        }

        return $map;
    }

    /**
     * Compute SQL + custom rollups for a page/batch of hydrated models (used for Lazy roots, children, and affected_rows).
     *
     * @param  EloquentBuilder<Model>  $baseScopedQuery  Unfiltered tenant+tab scoped query
     * @param  Collection<int, Model>  $models
     * @param  array<string, bool>  $hasChildrenById  Raw ID string => hasChildren
     * @return array<string, array<string, array{
     *     value: int|float|string|null,
     *     formatted?: string|null,
     *     aggregate: string,
     *     label?: string|null,
     *     scope: string,
     * }>>
     */
    public function resolveForSqlModels(
        EloquentBuilder $baseScopedQuery,
        TreeGridView $view,
        TableQueryContext $context,
        Collection $models,
        array $hasChildrenById,
        string $rowKey,
        int $effectiveMaxDepth,
    ): array {
        if ($models->isEmpty() || ! $view->hasRollups()) {
            return [];
        }

        $modelsById = [];
        $leafTargetIds = [];
        $branchTargetIds = [];

        foreach ($models as $model) {
            $rawId = $model->getAttribute($rowKey);

            if (! is_int($rawId) && ! is_string($rawId)) {
                continue;
            }

            $idKey = (string) $rawId;
            $modelsById[$idKey] = $model;

            if ($hasChildrenById[$idKey] ?? false) {
                $branchTargetIds[] = $rawId;
            } else {
                $leafTargetIds[] = $rawId;
            }
        }

        $builder = TableBuilder::resolve($context->table, $context->config, $context->request);
        $rollups = $view->resolveAuthorizedRollups($builder, $context->request, $context->endpoint, $context->config);
        $customCallback = $view->getRollupUsing();

        if ($rollups === [] && $customCallback === null) {
            return [];
        }

        $result = [];

        if ($rollups !== []) {
            $branchRollups = [];
            $leafRollups = [];

            foreach ($rollups as $colKey => $rollup) {
                $branchRollups[$colKey] = $rollup;

                if ($rollup->shouldIncludeInLeaves()) {
                    $leafRollups[$colKey] = $rollup;
                }
            }

            $attrMap = self::resolveColumnAttributeMap($context);

            if ($branchTargetIds !== [] && $branchRollups !== []) {
                $computed = $this->compiler->computeDescendantRollups(
                    baseQuery: $baseScopedQuery,
                    view: $view,
                    rootIds: $branchTargetIds,
                    rollups: $branchRollups,
                    rowKey: $rowKey,
                    maxDepth: $effectiveMaxDepth,
                    columnAttributeMap: $attrMap,
                );

                foreach ($computed as $idKey => $entries) {
                    foreach ($entries as $colKey => $entry) {
                        if (isset($modelsById[$idKey], $branchRollups[$colKey])) {
                            $formatted = $branchRollups[$colKey]->formatValue($entry['value'], $modelsById[$idKey]);
                            if ($formatted !== null) {
                                $entry['formatted'] = $formatted;
                            }
                        }

                        $result[$idKey][$colKey] = $entry;
                    }
                }
            }

            if ($leafTargetIds !== [] && $leafRollups !== []) {
                $computedLeaves = $this->compiler->computeDescendantRollups(
                    baseQuery: $baseScopedQuery,
                    view: $view,
                    rootIds: $leafTargetIds,
                    rollups: $leafRollups,
                    rowKey: $rowKey,
                    maxDepth: $effectiveMaxDepth,
                    columnAttributeMap: $attrMap,
                );

                foreach ($computedLeaves as $idKey => $entries) {
                    foreach ($entries as $colKey => $entry) {
                        if (isset($modelsById[$idKey], $leafRollups[$colKey])) {
                            $formatted = $leafRollups[$colKey]->formatValue($entry['value'], $modelsById[$idKey]);
                            if ($formatted !== null) {
                                $entry['formatted'] = $formatted;
                            }
                        }

                        $result[$idKey][$colKey] = $entry;
                    }
                }
            }
        }

        if ($customCallback !== null) {
            $customMap = $this->evaluateCustomRollups($customCallback, $models, $context, $rollups, $view);

            foreach ($customMap as $idKey => $entries) {
                foreach ($entries as $colKey => $entry) {
                    $result[$idKey][$colKey] = $entry;
                }
            }
        }

        return $result;
    }

    /**
     * Evaluate TreeGridView::rollupUsing() callback and normalize returned map to TreeRollupCellValue entries.
     *
     * @param  Collection<int, mixed>  $nodes
     * @param  array<string, TreeRollup>  $declaredRollups
     * @return array<string, array<string, array{
     *     value: int|float|string|null,
     *     formatted?: string|null,
     *     aggregate: string,
     *     label?: string|null,
     *     scope: string,
     * }>>
     */
    public function evaluateCustomRollups(
        Closure $callback,
        Collection $nodes,
        TableQueryContext $context,
        array $declaredRollups = [],
        ?TreeGridView $view = null,
    ): array {
        if ($nodes->isEmpty()) {
            return [];
        }

        $reflection = new ReflectionFunction($callback);
        $raw = count($reflection->getParameters()) >= 2
            ? $callback($nodes, $context)
            : $callback($nodes);

        if (! is_array($raw)) {
            return [];
        }

        $builder = $view !== null
            ? TableBuilder::resolve($context->table, $context->config, $context->request)
            : null;
        $normalized = [];

        foreach ($raw as $rawNodeId => $columns) {
            if (! is_array($columns)) {
                continue;
            }

            if ($view !== null && $builder !== null) {
                $columns = $view->filterAuthorizedRollupValues(
                    $columns,
                    $builder,
                    $context->request,
                    $context->endpoint,
                    $context->config,
                );
            }

            if ($columns === []) {
                continue;
            }

            $idKey = (string) $rawNodeId;

            foreach ($columns as $colKey => $entry) {
                $colStr = (string) $colKey;
                $declared = $declaredRollups[$colStr] ?? null;

                if (is_array($entry)) {
                    $value = $entry['value'] ?? null;

                    if ($value !== null && ! is_int($value) && ! is_float($value) && ! is_string($value)) {
                        $value = null;
                    }

                    $aggregate = is_string($entry['aggregate'] ?? null)
                        ? $entry['aggregate']
                        : ($declared?->getAggregate()->value ?? 'custom');
                    $scope = is_string($entry['scope'] ?? null)
                        ? $entry['scope']
                        : ($declared?->getScope()->value ?? TreeRollupScope::SelfAndDescendants->value);
                    $label = array_key_exists('label', $entry) && (is_string($entry['label']) || $entry['label'] === null)
                        ? $entry['label']
                        : $declared?->getLabel($colStr);
                    $formatted = array_key_exists('formatted', $entry) && (is_string($entry['formatted']) || $entry['formatted'] === null)
                        ? $entry['formatted']
                        : $declared?->formatValue($value);

                    $normalized[$idKey][$colStr] = [
                        'value' => $value,
                        'formatted' => $formatted,
                        'aggregate' => $aggregate,
                        'label' => $label,
                        'scope' => $scope,
                    ];
                } elseif (is_int($entry) || is_float($entry) || is_string($entry) || $entry === null) {
                    $normalized[$idKey][$colStr] = [
                        'value' => $entry,
                        'formatted' => $declared?->formatValue($entry),
                        'aggregate' => $declared?->getAggregate()->value ?? 'custom',
                        'label' => $declared?->getLabel($colStr),
                        'scope' => $declared?->getScope()->value ?? TreeRollupScope::SelfAndDescendants->value,
                    ];
                }
            }
        }

        return $normalized;
    }

    public static function normalizeNumber(int|float|null $value, Aggregate $aggregate): int|float|null
    {
        if ($value === null) {
            return $aggregate === Aggregate::Count ? 0 : null;
        }

        if ($aggregate === Aggregate::Count) {
            return (int) $value;
        }

        $float = (float) $value;
        $rounded = round($float, 6);

        if (abs($rounded - round($rounded)) < 1e-9 && abs($rounded) <= PHP_INT_MAX) {
            return (int) round($rounded);
        }

        return $rounded;
    }
}
