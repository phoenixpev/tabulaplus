<?php

declare(strict_types=1);

namespace Tabula\Filters;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Macroable;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;

/**
 * Base declarative filter definition deriving UI schema, validation rules, and query clauses.
 *
 * @template TRow of Model = Model
 */
abstract class Filter
{
    use Macroable;

    protected string $key;

    protected string $label;

    protected string $column;

    protected ?string $jsonPath = null;

    protected ?string $dependsOn = null;

    protected ?Closure $dependsOnScope = null;

    protected bool $clearOnParentChange = true;

    protected bool $disabledWhenParentEmpty = false;

    protected ?Closure $queryCallback = null;

    protected mixed $default = null;

    protected ?string $placeholder = null;

    protected bool|Closure $visible = true;

    /** @var array<string, mixed> */
    protected array $meta = [];

    final protected function __construct(string $key, ?string $label = null)
    {
        $this->key = $key;
        $this->label = $label ?? Str::headline($key);
        $this->column = $key;

        $this->setUp();
    }

    public static function make(string $key, ?string $label = null): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void {}

    public function column(string $column): static
    {
        $this->column = $column;

        return $this;
    }

    public function jsonPath(string $path): static
    {
        $normalized = JsonPathSql::toEloquentAttribute($path);
        $this->jsonPath = $normalized;
        $this->column = $normalized;

        return $this;
    }

    public function dependsOn(string $parentFilter, Closure $scope): static
    {
        $this->dependsOn = $parentFilter;
        $this->dependsOnScope = $scope;

        return $this;
    }

    public function clearOnParentChange(bool $clear = true): static
    {
        $this->clearOnParentChange = $clear;

        return $this;
    }

    public function disabledWhenParentEmpty(bool $disabled = true): static
    {
        $this->disabledWhenParentEmpty = $disabled;

        return $this;
    }

    public function query(Closure $callback): static
    {
        $this->queryCallback = $callback;

        return $this;
    }

    public function default(mixed $value): static
    {
        $this->default = $value;

        return $this;
    }

    public function placeholder(?string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function visible(bool|Closure $condition): static
    {
        $this->visible = $condition;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function meta(array $meta): static
    {
        $this->meta = $meta;

        return $this;
    }

    abstract public function type(): string;

    /**
     * Validation rule map relative to this filter's key ('' represents the filter key itself).
     *
     * @return array<string, list<mixed>>
     */
    abstract public function validationRules(Request $request): array;

    /**
     * Table-aware validation rule map allowing async/cascading filters to verify values against scoped queries.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $allFilterValues
     * @return array<string, list<mixed>>
     */
    public function validationRulesForTable(AbstractTable $table, Request $request, array $allFilterValues = []): array
    {
        return $this->validationRules($request);
    }

    /**
     * @param  Builder<TRow>  $query
     */
    abstract public function apply(Builder $query, mixed $value, TableQueryContext $context): void;

    public function isVisible(Request $request): bool
    {
        if ($this->visible instanceof Closure) {
            return (bool) ($this->visible)($request);
        }

        return $this->visible;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getColumn(): string
    {
        return $this->column;
    }

    public function getJsonPath(): ?string
    {
        return $this->jsonPath;
    }

    public function hasJsonPath(): bool
    {
        return $this->jsonPath !== null;
    }

    public function getDependsOn(): ?string
    {
        return $this->dependsOn;
    }

    public function getDependsOnScope(): ?Closure
    {
        return $this->dependsOnScope;
    }

    public function getQueryCallback(): ?Closure
    {
        return $this->queryCallback;
    }

    public function shouldClearOnParentChange(): bool
    {
        return $this->clearOnParentChange;
    }

    public function isDisabledWhenParentEmpty(): bool
    {
        return $this->disabledWhenParentEmpty;
    }

    public function getDefault(): mixed
    {
        return $this->default;
    }

    public function getPlaceholder(): ?string
    {
        return $this->placeholder;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchema(Request $request): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type(),
            'placeholder' => $this->placeholder,
            'default' => $this->default,
            'depends_on' => $this->dependsOn,
            'disabled_when_parent_empty' => $this->disabledWhenParentEmpty,
            'meta' => $this->meta,
        ];
    }

    protected function usesDotRelation(): bool
    {
        return $this->jsonPath === null && str_contains($this->column, '.');
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function splitDotRelation(): array
    {
        $pos = (int) strrpos($this->column, '.');

        return [
            substr($this->column, 0, $pos),
            substr($this->column, $pos + 1),
        ];
    }

    /**
     * @param  Builder<TRow>  $query
     * @param  Closure(Builder<Model>, string): void  $callback
     */
    protected function applyQualifiedColumn(Builder $query, Closure $callback): void
    {
        if ($this->usesDotRelation()) {
            [$relation, $column] = $this->splitDotRelation();

            $query->whereHas($relation, static function (Builder $relationQuery) use ($callback, $column): void {
                $callback($relationQuery, $relationQuery->getModel()->qualifyColumn($column));
            });

            return;
        }

        $callback($query, $query->getModel()->qualifyColumn($this->column));
    }

    /**
     * Apply parent dependsOn scope to an options query when a non-empty parent filter value is present.
     *
     * @param  Builder<Model>  $query
     * @param  array<string, mixed>  $parentValues
     */
    protected function applyDependsOnScope(Builder $query, array $parentValues, Request $request): void
    {
        if ($this->dependsOn === null || $this->dependsOnScope === null) {
            return;
        }

        $parentValue = $parentValues[$this->dependsOn] ?? null;

        if ($this->isEmptyFilterValue($parentValue)) {
            return;
        }

        ($this->dependsOnScope)($query, $parentValue, $request);
    }

    /**
     * @param  array<string, mixed>  $parentValues
     */
    protected function isMissingRequiredParent(array $parentValues): bool
    {
        if (! $this->disabledWhenParentEmpty || $this->dependsOn === null) {
            return false;
        }

        return $this->isEmptyFilterValue($parentValues[$this->dependsOn] ?? null);
    }

    protected function isEmptyFilterValue(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    /**
     * Shared paginated option resolver for SelectFilter and MultiSelectFilter.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $depends
     * @param  array<int|string, mixed>|Closure|class-string<BackedEnum>  $staticOptions
     * @return array{options: list<array{value: string, label: string}>, has_more: bool}
     */
    protected function queryFilterOptions(
        AbstractTable $table,
        Request $request,
        string $search,
        int $page,
        int $perPage,
        array $depends,
        ?Closure $asyncBaseQuery,
        ?Closure $asyncSearchUsing,
        string $asyncValueKey,
        string $asyncLabelKey,
        bool $optionsFromQuery,
        ?string $optionsLabelColumn,
        ?string $optionsValueColumn,
        array|Closure|string $staticOptions,
    ): array {
        if ($this->isMissingRequiredParent($depends)) {
            return [
                'options' => [],
                'has_more' => false,
            ];
        }

        $trimmed = trim($search);
        $offset = max(0, ($page - 1) * $perPage);

        if ($asyncBaseQuery !== null) {
            /** @var Builder<Model> $query */
            $query = $asyncBaseQuery($request);
            $this->applyDependsOnScope($query, $depends, $request);

            if ($trimmed !== '') {
                if ($asyncSearchUsing !== null) {
                    $asyncSearchUsing($query, $trimmed, $request);
                } else {
                    $this->applyOptionLikeFilter($query, $query->getModel()->qualifyColumn($asyncLabelKey), $trimmed);
                }
            }

            if (empty($query->getQuery()->orders)) {
                $query->orderBy($query->getModel()->qualifyColumn($asyncLabelKey));
            }

            $rows = $query->offset($offset)->limit($perPage + 1)->get();
            $hasMore = $rows->count() > $perPage;
            $items = [];

            foreach ($rows->take($perPage) as $row) {
                $val = data_get($row, $asyncValueKey);
                $lbl = data_get($row, $asyncLabelKey);

                if ($val === null) {
                    continue;
                }

                $items[] = [
                    'value' => $this->stringifyOptionScalar($val),
                    'label' => $lbl !== null ? $this->stringifyOptionScalar($lbl) : $this->stringifyOptionScalar($val),
                ];
            }

            return [
                'options' => $items,
                'has_more' => $hasMore,
            ];
        }

        if ($optionsFromQuery) {
            $query = $table->query();
            $config = $table->resolveConfig();
            TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);
            $this->applyDependsOnScope($query, $depends, $request);

            if ($this->jsonPath !== null) {
                $expr = JsonPathSql::extract($query, $this->jsonPath);
                $base = (clone $query)
                    ->toBase()
                    ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
                    ->cloneWithoutBindings(['select', 'order'])
                    ->selectRaw("{$expr} AS tabula_opt_val")
                    ->distinct()
                    ->whereRaw("{$expr} IS NOT NULL");

                if ($trimmed !== '') {
                    $this->applyRawOptionLikeFilter($base, $query->getConnection()->getDriverName(), $expr, $trimmed);
                }

                $rows = $base
                    ->orderByRaw("{$expr} ASC")
                    ->offset($offset)
                    ->limit($perPage + 1)
                    ->get();

                $hasMore = $rows->count() > $perPage;
                $items = [];

                foreach ($rows->take($perPage) as $row) {
                    $val = $row->tabula_opt_val ?? null;

                    if ($val === null || $val === '') {
                        continue;
                    }

                    $str = $this->stringifyOptionScalar($val);
                    $items[] = [
                        'value' => $str,
                        'label' => $str,
                    ];
                }

                return [
                    'options' => $items,
                    'has_more' => $hasMore,
                ];
            }

            $valueCol = $optionsValueColumn ?? $this->column;
            $labelCol = $optionsLabelColumn ?? $valueCol;
            $qualifiedVal = $query->getModel()->qualifyColumn($valueCol);
            $qualifiedLbl = $query->getModel()->qualifyColumn($labelCol);

            $base = (clone $query)
                ->toBase()
                ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
                ->cloneWithoutBindings(['select', 'order']);

            $grammar = $base->getGrammar();

            if ($qualifiedVal === $qualifiedLbl) {
                $base->selectRaw($grammar->wrap($qualifiedVal).' AS tabula_opt_val')
                    ->distinct()
                    ->whereNotNull($qualifiedVal);
            } else {
                $base->selectRaw($grammar->wrap($qualifiedVal).' AS tabula_opt_val, '.$grammar->wrap($qualifiedLbl).' AS tabula_opt_label')
                    ->distinct()
                    ->whereNotNull($qualifiedVal);
            }

            if ($trimmed !== '') {
                $this->applyRawOptionLikeFilter(
                    $base,
                    $query->getConnection()->getDriverName(),
                    $grammar->wrap($qualifiedLbl),
                    $trimmed,
                );
            }

            $orderCol = $qualifiedVal === $qualifiedLbl ? 'tabula_opt_val' : 'tabula_opt_label';
            $rows = $base
                ->orderBy($orderCol, 'asc')
                ->offset($offset)
                ->limit($perPage + 1)
                ->get();

            $hasMore = $rows->count() > $perPage;
            $items = [];

            foreach ($rows->take($perPage) as $row) {
                $val = $row->tabula_opt_val ?? null;

                if ($val === null || $val === '') {
                    continue;
                }

                $lbl = $qualifiedVal === $qualifiedLbl ? $val : ($row->tabula_opt_label ?? $val);
                $items[] = [
                    'value' => $this->stringifyOptionScalar($val),
                    'label' => $this->stringifyOptionScalar($lbl),
                ];
            }

            return [
                'options' => $items,
                'has_more' => $hasMore,
            ];
        }

        $all = $this->normalizeOptions($staticOptions, $request);

        if ($trimmed !== '') {
            $all = array_values(array_filter(
                $all,
                static fn (array $opt): bool => mb_stripos($opt['label'], $trimmed, 0, 'UTF-8') !== false
                    || mb_stripos($opt['value'], $trimmed, 0, 'UTF-8') !== false,
            ));
        }

        $slice = array_slice($all, $offset, $perPage + 1);
        $hasMore = count($slice) > $perPage;

        return [
            'options' => array_slice($slice, 0, $perPage),
            'has_more' => $hasMore,
        ];
    }

    /**
     * Shared tenant-safe selected-option hydration for SelectFilter and MultiSelectFilter.
     *
     * @param  list<string|int>  $selectedValues
     * @param  AbstractTable<mixed>|null  $table
     * @param  array<string, mixed>  $allFilterValues
     * @param  array<int|string, mixed>|Closure|class-string<BackedEnum>  $staticOptions
     * @return list<array{value: string, label: string}>
     */
    protected function resolveSelectedOptions(
        array $selectedValues,
        Request $request,
        ?AbstractTable $table,
        array $allFilterValues,
        ?Closure $asyncBaseQuery,
        string $asyncValueKey,
        string $asyncLabelKey,
        bool $optionsFromQuery,
        ?string $optionsLabelColumn,
        ?string $optionsValueColumn,
        array|Closure|string $staticOptions,
    ): array {
        $normalized = array_values(array_unique(array_filter(
            array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $selectedValues),
            static fn (string $v): bool => $v !== '',
        )));

        if ($normalized === [] || $this->isMissingRequiredParent($allFilterValues)) {
            return [];
        }

        if ($asyncBaseQuery !== null) {
            /** @var Builder<Model> $query */
            $query = $asyncBaseQuery($request);
            $this->applyDependsOnScope($query, $allFilterValues, $request);

            $qualifiedKey = $query->getModel()->qualifyColumn($asyncValueKey);
            $rows = $query->whereIn($qualifiedKey, $normalized)->get();
            $items = [];

            foreach ($rows as $row) {
                $val = data_get($row, $asyncValueKey);
                $lbl = data_get($row, $asyncLabelKey);

                if ($val === null) {
                    continue;
                }

                $items[] = [
                    'value' => $this->stringifyOptionScalar($val),
                    'label' => $lbl !== null ? $this->stringifyOptionScalar($lbl) : $this->stringifyOptionScalar($val),
                ];
            }

            return $items;
        }

        if ($optionsFromQuery && $table !== null) {
            $query = $table->query();
            $config = $table->resolveConfig();
            TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);
            $this->applyDependsOnScope($query, $allFilterValues, $request);

            if ($this->jsonPath !== null) {
                $expr = JsonPathSql::extract($query, $this->jsonPath);
                $rows = (clone $query)
                    ->toBase()
                    ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
                    ->cloneWithoutBindings(['select', 'order'])
                    ->selectRaw("{$expr} AS tabula_opt_val")
                    ->distinct()
                    ->whereIn(JsonPathSql::expression($query, $this->jsonPath), $normalized)
                    ->get();

                $items = [];

                foreach ($rows as $row) {
                    $val = $row->tabula_opt_val ?? null;

                    if ($val === null || $val === '') {
                        continue;
                    }

                    $str = $this->stringifyOptionScalar($val);
                    $items[] = ['value' => $str, 'label' => $str];
                }

                return $items;
            }

            $valueCol = $optionsValueColumn ?? $this->column;
            $labelCol = $optionsLabelColumn ?? $valueCol;
            $qualifiedVal = $query->getModel()->qualifyColumn($valueCol);
            $qualifiedLbl = $query->getModel()->qualifyColumn($labelCol);

            $base = (clone $query)
                ->toBase()
                ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
                ->cloneWithoutBindings(['select', 'order'])
                ->whereIn($qualifiedVal, $normalized)
                ->distinct();

            $grammar = $base->getGrammar();

            if ($qualifiedVal === $qualifiedLbl) {
                $base->selectRaw($grammar->wrap($qualifiedVal).' AS tabula_opt_val');
            } else {
                $base->selectRaw($grammar->wrap($qualifiedVal).' AS tabula_opt_val, '.$grammar->wrap($qualifiedLbl).' AS tabula_opt_label');
            }

            $rows = $base->get();
            $items = [];

            foreach ($rows as $row) {
                $val = $row->tabula_opt_val ?? null;

                if ($val === null || $val === '') {
                    continue;
                }

                $lbl = $qualifiedVal === $qualifiedLbl ? $val : ($row->tabula_opt_label ?? $val);
                $items[] = [
                    'value' => $this->stringifyOptionScalar($val),
                    'label' => $this->stringifyOptionScalar($lbl),
                ];
            }

            return $items;
        }

        $all = $this->normalizeOptions($staticOptions, $request);

        return array_values(array_filter(
            $all,
            static fn (array $opt): bool => in_array($opt['value'], $normalized, true),
        ));
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyOptionLikeFilter(Builder $query, string $qualifiedColumn, string $search): void
    {
        $this->applyRawOptionLikeFilter(
            $query->getQuery(),
            $query->getConnection()->getDriverName(),
            $query->getQuery()->getGrammar()->wrap($qualifiedColumn),
            $search,
        );
    }

    private function applyRawOptionLikeFilter(
        \Illuminate\Database\Query\Builder $base,
        string $driver,
        string $wrappedExpression,
        string $search,
    ): void {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
        $pattern = "%{$escaped}%";

        if ($driver === 'pgsql') {
            $base->whereRaw("{$wrappedExpression} ILIKE ? ESCAPE '\\'", [$pattern]);

            return;
        }

        $base->whereRaw(
            "LOWER({$wrappedExpression}) LIKE ? ESCAPE '\\'",
            [mb_strtolower($pattern, 'UTF-8')],
        );
    }

    private function stringifyOptionScalar(mixed $value): string
    {
        return ScalarNormalizer::toString($value);
    }

    /**
     * @return Column<mixed>|null
     */
    protected function findTargetColumn(TableQueryContext $context): ?Column
    {
        foreach ($context->visibleColumns as $column) {
            if ($column->getKey() === $this->column || $column->getAttribute() === $this->column) {
                return $column;
            }
        }

        return null;
    }

    /**
     * @param  array<int|string, mixed>|Closure|class-string<BackedEnum>  $source
     * @return list<array{value: string, label: string}>
     */
    protected function normalizeOptions(array|Closure|string $source, Request $request): array
    {
        if ($source instanceof Closure) {
            $source = $source($request);
        }

        if (is_string($source) && enum_exists($source) && is_subclass_of($source, BackedEnum::class)) {
            $items = [];

            foreach ($source::cases() as $case) {
                $items[] = [
                    'value' => (string) $case->value,
                    'label' => method_exists($case, 'label')
                        ? (string) $case->label()
                        : Str::headline($case->name),
                ];
            }

            return $items;
        }

        if (! is_array($source)) {
            return [];
        }

        $items = [];

        foreach ($source as $key => $entry) {
            if (is_array($entry) && array_key_exists('value', $entry)) {
                $items[] = [
                    'value' => (string) $entry['value'],
                    'label' => (string) ($entry['label'] ?? $entry['value']),
                ];

                continue;
            }

            $items[] = [
                'value' => (string) $key,
                'label' => is_scalar($entry) ? (string) $entry : (string) $key,
            ];
        }

        return $items;
    }
}
