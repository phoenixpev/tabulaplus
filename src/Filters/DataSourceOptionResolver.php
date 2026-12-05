<?php

declare(strict_types=1);

namespace Tabula\Filters;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Contracts\DataSource;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\TableBuilder;

/**
 * Shared option resolver delegating optionsFromQuery() lookups to custom DataSource adapters.
 *
 * @internal
 */
final class DataSourceOptionResolver
{
    /**
     * @param  DataSource<mixed>  $dataSource
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $depends
     * @return array{options: list<array{value: string, label: string}>, has_more: bool}
     */
    public static function fetch(
        DataSource $dataSource,
        AbstractTable $table,
        Filter $filter,
        ?string $valueColumn,
        Request $request,
        string $search,
        int $page,
        int $perPage,
        array $depends,
    ): array {
        if (! $dataSource->capabilities()->distinctOptions) {
            return ['options' => [], 'has_more' => false];
        }

        $context = self::buildContext($table, $request, $depends);
        $targetColumn = $filter->getJsonPath() ?? ($valueColumn ?? $filter->getColumn());
        $offset = max(0, ($page - 1) * $perPage);
        $raw = $dataSource->distinctOptions($context, $targetColumn, $search, $offset + $perPage + 1);
        $normalized = self::normalizeItems($raw);
        $slice = array_slice($normalized, $offset, $perPage + 1);

        return [
            'options' => array_slice($slice, 0, $perPage),
            'has_more' => count($slice) > $perPage,
        ];
    }

    /**
     * @param  DataSource<mixed>  $dataSource
     * @param  AbstractTable<mixed>  $table
     * @param  list<string|int>  $selectedValues
     * @param  array<string, mixed>  $allFilterValues
     * @return list<array{value: string, label: string}>
     */
    public static function resolveSelected(
        DataSource $dataSource,
        AbstractTable $table,
        Filter $filter,
        ?string $valueColumn,
        array $selectedValues,
        Request $request,
        array $allFilterValues,
    ): array {
        $wanted = array_values(array_unique(array_filter(
            array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $selectedValues),
            static fn (string $v): bool => $v !== '',
        )));

        if ($wanted === [] || ! $dataSource->capabilities()->distinctOptions) {
            return [];
        }

        $context = self::buildContext($table, $request, $allFilterValues);
        $targetColumn = $filter->getJsonPath() ?? ($valueColumn ?? $filter->getColumn());
        $options = self::normalizeItems($dataSource->distinctOptions($context, $targetColumn, '', 1000));
        $indexed = [];

        foreach ($options as $opt) {
            $indexed[$opt['value']] = $opt;
        }

        $matched = [];

        foreach ($wanted as $val) {
            if (isset($indexed[$val])) {
                $matched[] = $indexed[$val];
            }
        }

        return $matched;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $filters
     */
    private static function buildContext(AbstractTable $table, Request $request, array $filters): TableQueryContext
    {
        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $f): bool => $f->isVisible($request),
        ));

        return new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState(
                filters: $filters,
                now: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
                timezone: $config->resolveTimezone($request),
            ),
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'filter_options',
        );
    }

    /**
     * @param  list<array<string, mixed>>  $raw
     * @return list<array{value: string, label: string}>
     */
    private static function normalizeItems(array $raw): array
    {
        $items = [];

        foreach ($raw as $entry) {
            if (! array_key_exists('value', $entry)) {
                continue;
            }

            $value = (string) $entry['value'];
            $items[] = [
                'value' => $value,
                'label' => isset($entry['label']) ? (string) $entry['label'] : $value,
            ];
        }

        return $items;
    }
}
