<?php

declare(strict_types=1);

namespace Tabula\Search;

use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use stdClass;
use Stringable;
use Tabula\Columns\Column;
use Tabula\Columns\DateColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Enums\SearchMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\Filter;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryContext;
use Tabula\Support\JsonPathSql;
use Throwable;
use UnitEnum;

/**
 * Applies wildcard-escaped, driver-portable global search clauses and optional allowlisted structured tokens.
 */
final class SearchQueryApplier
{
    public function __construct(
        private readonly StructuredSearchParser $parser = new StructuredSearchParser,
    ) {}

    /**
     * @param  Builder<Model>  $query
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<string>  $hiddenColumnKeys
     */
    public function apply(
        Builder $query,
        SearchConfig $config,
        string $term,
        array $visibleColumns,
        TableQueryContext $context,
        array $hiddenColumnKeys = [],
    ): void {
        $trimmed = trim($term);

        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') < $config->getMinLength()) {
            return;
        }

        $customQuery = $config->getQueryCallback();

        if ($customQuery !== null) {
            $customQuery($query, $trimmed, $context);

            return;
        }

        $effectiveText = $trimmed;

        if ($config->isStructured()) {
            $parsed = $this->parser->parse($trimmed, $visibleColumns, $context->visibleFilters);

            foreach ($parsed['tokens'] as $token) {
                $this->applyStructuredTokenEloquent($query, $token, $context);
            }

            $effectiveText = $parsed['free_text'];
        }

        if ($effectiveText === '') {
            return;
        }

        $targets = $this->resolveTargets($config, $visibleColumns, $hiddenColumnKeys);

        if ($targets === []) {
            return;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $effectiveText);
        $mode = $config->getMode();
        $pattern = match ($mode) {
            SearchMode::Contains, SearchMode::Custom => "%{$escaped}%",
            SearchMode::StartsWith => "{$escaped}%",
            SearchMode::Exact => $escaped,
        };

        $query->where(function (Builder $nested) use ($targets, $mode, $pattern, $effectiveText, $context): void {
            $isFirst = true;

            foreach ($targets as $target) {
                $boolean = $isFirst ? 'and' : 'or';
                $isFirst = false;

                if ($target['callback'] !== null) {
                    $callback = $target['callback'];
                    $nested->where(
                        static function (Builder $sub) use ($callback, $effectiveText, $context): void {
                            $callback($sub, $effectiveText, $context);
                        },
                        boolean: $boolean,
                    );

                    continue;
                }

                if ($target['jsonPath'] !== null) {
                    $expr = JsonPathSql::extract($nested, $target['jsonPath']);
                    $this->applyExpressionMatch($nested, $expr, $mode, $pattern, $effectiveText, $boolean);

                    continue;
                }

                $attribute = $target['attribute'];

                if (str_contains($attribute, '.')) {
                    $pos = (int) strrpos($attribute, '.');
                    $relation = substr($attribute, 0, $pos);
                    $field = substr($attribute, $pos + 1);

                    $callback = function (Builder $relQuery) use ($field, $mode, $pattern, $effectiveText): void {
                        $this->applyColumnMatch(
                            $relQuery,
                            $relQuery->getModel()->qualifyColumn($field),
                            $mode,
                            $pattern,
                            $effectiveText,
                            'and',
                        );
                    };

                    if ($boolean === 'or') {
                        $nested->orWhereHas($relation, $callback);
                    } else {
                        $nested->whereHas($relation, $callback);
                    }

                    continue;
                }

                $this->applyColumnMatch(
                    $nested,
                    $nested->getModel()->qualifyColumn($attribute),
                    $mode,
                    $pattern,
                    $effectiveText,
                    $boolean,
                );
            }
        });
    }

    /**
     * Apply global search (and structured tokens if enabled) onto an Illuminate\Database\Query\Builder.
     *
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<string>  $hiddenColumnKeys
     */
    public function applyToQueryBuilder(
        QueryBuilder $query,
        SearchConfig $config,
        string $term,
        array $visibleColumns,
        TableQueryContext $context,
        array $hiddenColumnKeys = [],
    ): void {
        $trimmed = trim($term);

        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') < $config->getMinLength()) {
            return;
        }

        $effectiveText = $trimmed;

        if ($config->isStructured()) {
            $parsed = $this->parser->parse($trimmed, $visibleColumns, $context->visibleFilters);

            foreach ($parsed['tokens'] as $token) {
                $this->applyStructuredTokenQueryBuilder($query, $token, $context);
            }

            $effectiveText = $parsed['free_text'];
        }

        if ($effectiveText === '') {
            return;
        }

        $targets = $this->resolveTargets($config, $visibleColumns, $hiddenColumnKeys);

        if ($targets === []) {
            return;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $effectiveText);
        $mode = $config->getMode();
        $pattern = match ($mode) {
            SearchMode::Contains, SearchMode::Custom => "%{$escaped}%",
            SearchMode::StartsWith => "{$escaped}%",
            SearchMode::Exact => $escaped,
        };

        $query->where(function (QueryBuilder $nested) use ($targets, $mode, $pattern, $effectiveText): void {
            $isFirst = true;

            foreach ($targets as $target) {
                if ($target['callback'] !== null || str_contains($target['attribute'], '.')) {
                    continue;
                }

                $boolean = $isFirst ? 'and' : 'or';
                $isFirst = false;

                $wrapped = $target['jsonPath'] !== null
                    ? JsonPathSql::extract($nested, $target['jsonPath'])
                    : $nested->getGrammar()->wrap($target['attribute']);

                $this->applyExpressionMatchToConnection($nested, $nested->getConnection()->getDriverName(), $wrapped, $mode, $pattern, $effectiveText, $boolean);
            }
        });
    }

    /**
     * Compile global search (plus allowlisted structured search tokens) into a reusable in-memory row predicate.
     *
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<string>  $hiddenColumnKeys
     * @return Closure(mixed): bool
     */
    public function compileRowMatcher(
        SearchConfig $config,
        string $term,
        array $visibleColumns,
        TableQueryContext $context,
        array $hiddenColumnKeys = [],
    ): Closure {
        $trimmed = trim($term);

        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') < $config->getMinLength()) {
            return static fn (mixed $row): bool => true;
        }

        $effectiveText = $trimmed;
        $tokenMatchers = [];

        if ($config->isStructured()) {
            $parsed = $this->parser->parse($trimmed, $visibleColumns, $context->visibleFilters);

            foreach ($parsed['tokens'] as $token) {
                $matcher = $this->compileStructuredTokenMatcher($token, $context);

                if ($matcher !== null) {
                    $tokenMatchers[] = $matcher;
                }
            }

            $effectiveText = $parsed['free_text'];
        }

        $compiledTargets = [];
        $needle = '';
        $mode = $config->getMode();

        if ($effectiveText !== '') {
            $targets = $this->resolveTargets($config, $visibleColumns, $hiddenColumnKeys);

            if ($targets !== []) {
                $needle = mb_strtolower($effectiveText, 'UTF-8');

                foreach ($targets as $target) {
                    $dotKey = $target['jsonPath'] !== null
                        ? str_replace('->', '.', $target['jsonPath'])
                        : $target['attribute'];
                    $compiledTargets[] = [
                        'dotKey' => $dotKey,
                        'segments' => self::splitDotSegments($dotKey),
                    ];
                }
            }
        }

        if ($tokenMatchers === [] && $compiledTargets === []) {
            return static fn (mixed $row): bool => true;
        }

        return static function (mixed $row) use ($tokenMatchers, $compiledTargets, $needle, $mode): bool {
            foreach ($tokenMatchers as $matcher) {
                if (! $matcher($row)) {
                    return false;
                }
            }

            if ($compiledTargets === []) {
                return true;
            }

            foreach ($compiledTargets as $target) {
                $raw = self::readDotValue($row, $target['dotKey'], $target['segments']);

                if ($raw instanceof BackedEnum) {
                    $raw = $raw->value;
                } elseif ($raw instanceof UnitEnum) {
                    $raw = $raw->name;
                }

                if ($raw === null || is_array($raw) || is_object($raw)) {
                    continue;
                }

                $haystack = mb_strtolower((string) $raw, 'UTF-8');

                $hit = match ($mode) {
                    SearchMode::Exact => $haystack === $needle,
                    SearchMode::StartsWith => str_starts_with($haystack, $needle),
                    default => str_contains($haystack, $needle),
                };

                if ($hit) {
                    return true;
                }
            }

            return false;
        };
    }

    /**
     * Evaluate global search (plus allowlisted structured search tokens) in memory for Collection/Scout sources.
     *
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<string>  $hiddenColumnKeys
     */
    public function matchesRow(
        mixed $row,
        SearchConfig $config,
        string $term,
        array $visibleColumns,
        TableQueryContext $context,
        array $hiddenColumnKeys = [],
    ): bool {
        return ($this->compileRowMatcher($config, $term, $visibleColumns, $context, $hiddenColumnKeys))($row);
    }

    /**
     * @param  array{
     *     field: string,
     *     negated: bool,
     *     operator: string,
     *     value: string,
     *     column: Column<mixed>|null,
     *     filter: Filter<mixed>|null,
     * }  $token
     * @param  Builder<Model>  $query
     */
    private function applyStructuredTokenEloquent(Builder $query, array $token, TableQueryContext $context): void
    {
        $filter = $token['filter'];
        $column = $token['column'];
        $negated = $token['negated'];
        $operator = $token['operator'];
        $rawVal = $token['value'];

        if (! $negated && $filter instanceof SelectFilter && $operator === '=') {
            $filter->apply($query, $rawVal, $context);

            return;
        }

        if (! $negated && $filter instanceof MultiSelectFilter && $operator === '=') {
            $filter->apply($query, [$rawVal], $context);

            return;
        }

        if ($filter instanceof BooleanFilter && $operator === '=') {
            $boolVal = $this->parseBooleanString($rawVal);

            if ($boolVal !== null) {
                $filter->apply($query, $negated ? ! $boolVal : $boolVal, $context);
            }

            return;
        }

        if (! $negated && $filter instanceof NumberRangeFilter && is_numeric($rawVal) && in_array($operator, ['=', '>=', '<='], true)) {
            $range = match ($operator) {
                '>=' => ['min' => $rawVal],
                '<=' => ['max' => $rawVal],
                default => ['min' => $rawVal, 'max' => $rawVal],
            };
            $filter->apply($query, $range, $context);

            return;
        }

        if (! $negated && $filter instanceof DateRangeFilter && in_array($operator, ['=', '>=', '<='], true) && $this->isDateLike($rawVal)) {
            $range = match ($operator) {
                '>=' => ['from' => $rawVal],
                '<=' => ['to' => $rawVal],
                default => ['from' => $rawVal, 'to' => $rawVal],
            };
            $filter->apply($query, $range, $context);

            return;
        }

        $targetAttribute = $column?->getAttribute() ?? $filter?->getColumn() ?? $token['field'];
        $jsonPath = $column?->getJsonPath() ?? $filter?->getJsonPath();
        $isNumeric = ($column instanceof NumberColumn || $filter instanceof NumberRangeFilter) && is_numeric($rawVal);
        $isDate = ($column instanceof DateColumn || $filter instanceof DateRangeFilter) && $this->isDateLike($rawVal);

        $applyExpr = function (Builder|QueryBuilder $q, string $wrapped, string $driver) use ($operator, $negated, $rawVal, $isNumeric, $isDate, $context): void {
            $this->applyTokenExpression($q, $wrapped, $driver, $operator, $negated, $rawVal, $isNumeric, $isDate, $context);
        };

        if ($jsonPath !== null) {
            $expr = JsonPathSql::extract($query, $jsonPath, $isNumeric ? 'numeric' : null);
            $applyExpr($query, $expr, $query->getConnection()->getDriverName());

            return;
        }

        if (str_contains($targetAttribute, '.')) {
            $pos = (int) strrpos($targetAttribute, '.');
            $relation = substr($targetAttribute, 0, $pos);
            $attr = substr($targetAttribute, $pos + 1);

            $relCallback = static function (Builder $relQuery) use ($attr, $applyExpr): void {
                $wrapped = $relQuery->getQuery()->getGrammar()->wrap($relQuery->getModel()->qualifyColumn($attr));
                $applyExpr($relQuery, $wrapped, $relQuery->getConnection()->getDriverName());
            };

            if ($negated) {
                $query->whereDoesntHave($relation, static function (Builder $relQuery) use ($attr, $operator, $rawVal, $isNumeric, $isDate, $context): void {
                    $wrapped = $relQuery->getQuery()->getGrammar()->wrap($relQuery->getModel()->qualifyColumn($attr));
                    $this->applyTokenExpression($relQuery, $wrapped, $relQuery->getConnection()->getDriverName(), $operator, false, $rawVal, $isNumeric, $isDate, $context);
                });
            } else {
                $query->whereHas($relation, $relCallback);
            }

            return;
        }

        $wrapped = $query->getQuery()->getGrammar()->wrap($query->getModel()->qualifyColumn($targetAttribute));
        $applyExpr($query, $wrapped, $query->getConnection()->getDriverName());
    }

    /**
     * @param  array{
     *     field: string,
     *     negated: bool,
     *     operator: string,
     *     value: string,
     *     column: Column<mixed>|null,
     *     filter: Filter<mixed>|null,
     * }  $token
     */
    private function applyStructuredTokenQueryBuilder(QueryBuilder $query, array $token, TableQueryContext $context): void
    {
        $column = $token['column'];
        $filter = $token['filter'];
        $targetAttribute = $column?->getAttribute() ?? $filter?->getColumn() ?? $token['field'];

        if (str_contains($targetAttribute, '.')) {
            return;
        }

        $jsonPath = $column?->getJsonPath() ?? $filter?->getJsonPath();
        $isNumeric = ($column instanceof NumberColumn || $filter instanceof NumberRangeFilter) && is_numeric($token['value']);
        $isDate = ($column instanceof DateColumn || $filter instanceof DateRangeFilter) && $this->isDateLike($token['value']);

        $wrapped = $jsonPath !== null
            ? JsonPathSql::extract($query, $jsonPath, $isNumeric ? 'numeric' : null)
            : $query->getGrammar()->wrap($targetAttribute);

        $rawVal = $token['value'];

        if ($filter instanceof BooleanFilter && $token['operator'] === '=') {
            $bool = $this->parseBooleanString($rawVal);

            if ($bool !== null) {
                $query->whereRaw("{$wrapped} = ?", [$token['negated'] ? ! $bool : $bool]);
            }

            return;
        }

        $this->applyTokenExpression(
            $query,
            $wrapped,
            $query->getConnection()->getDriverName(),
            $token['operator'],
            $token['negated'],
            $rawVal,
            $isNumeric,
            $isDate,
            $context,
        );
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     */
    private function applyTokenExpression(
        Builder|QueryBuilder $query,
        string $wrappedExpr,
        string $driver,
        string $operator,
        bool $negated,
        string $rawValue,
        bool $isNumeric,
        bool $isDate,
        TableQueryContext $context,
    ): void {
        if ($isDate) {
            $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';

            try {
                $parsed = CarbonImmutable::parse($rawValue, $tz);
            } catch (Throwable) {
                $parsed = null;
            }

            if ($parsed !== null) {
                $start = $parsed->startOfDay()->utc()->toDateTimeString();
                $end = $parsed->endOfDay()->utc()->toDateTimeString();
                $effectiveOp = $negated ? $this->invertComparisonOperator($operator) : $operator;

                match ($effectiveOp) {
                    '>' => $query->whereRaw("{$wrappedExpr} > ?", [$end]),
                    '>=' => $query->whereRaw("{$wrappedExpr} >= ?", [$start]),
                    '<' => $query->whereRaw("{$wrappedExpr} < ?", [$start]),
                    '<=' => $query->whereRaw("{$wrappedExpr} <= ?", [$end]),
                    '!=' => $query->whereRaw("({$wrappedExpr} IS NULL OR {$wrappedExpr} < ? OR {$wrappedExpr} > ?)", [$start, $end]),
                    default => $query->whereRaw("({$wrappedExpr} >= ? AND {$wrappedExpr} <= ?)", [$start, $end]),
                };

                return;
            }
        }

        if ($isNumeric) {
            $numVal = str_contains($rawValue, '.') ? (float) $rawValue : (int) $rawValue;
            $effectiveOp = $negated ? $this->invertComparisonOperator($operator) : $operator;

            if ($effectiveOp === '!=') {
                $query->whereRaw("({$wrappedExpr} IS NULL OR {$wrappedExpr} != ?)", [$numVal]);
            } else {
                $query->whereRaw("{$wrappedExpr} {$effectiveOp} ?", [$numVal]);
            }

            return;
        }

        if ($operator !== '=') {
            $effectiveOp = $negated ? $this->invertComparisonOperator($operator) : $operator;
            $query->whereRaw("{$wrappedExpr} {$effectiveOp} ?", [$rawValue]);

            return;
        }

        $lower = mb_strtolower($rawValue, 'UTF-8');

        if ($negated) {
            $query->whereRaw("({$wrappedExpr} IS NULL OR LOWER({$wrappedExpr}) != ?)", [$lower]);
        } else {
            $query->whereRaw("LOWER({$wrappedExpr}) = ?", [$lower]);
        }
    }

    /**
     * Compile a single parsed structured search token into an in-memory row predicate.
     *
     * @param  array{
     *     field: string,
     *     negated: bool,
     *     operator: string,
     *     value: string,
     *     column: Column<mixed>|null,
     *     filter: Filter<mixed>|null,
     * }  $token
     * @return Closure(mixed): bool|null
     */
    private function compileStructuredTokenMatcher(array $token, TableQueryContext $context): ?Closure
    {
        $column = $token['column'];
        $filter = $token['filter'];
        $jsonPath = $column?->getJsonPath() ?? $filter?->getJsonPath();
        $attr = $column?->getAttribute() ?? $filter?->getColumn() ?? $token['field'];
        $dotKey = $jsonPath !== null ? str_replace('->', '.', $jsonPath) : $attr;
        $segments = self::splitDotSegments($dotKey);

        $rawValue = $token['value'];
        $negated = $token['negated'];
        $operator = $token['operator'];

        if ($filter instanceof BooleanFilter && $operator === '=') {
            $bool = $this->parseBooleanString($rawValue);

            if ($bool === null) {
                return null;
            }

            $expected = $negated ? ! $bool : $bool;

            return static function (mixed $row) use ($dotKey, $segments, $expected): bool {
                $actual = self::readDotValue($row, $dotKey, $segments);

                if ($actual instanceof BackedEnum) {
                    $actual = $actual->value;
                } elseif ($actual instanceof UnitEnum) {
                    $actual = $actual->name;
                }

                return (bool) $actual === $expected;
            };
        }

        if (($column instanceof DateColumn || $filter instanceof DateRangeFilter) && $this->isDateLike($rawValue)) {
            $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
            $target = CarbonImmutable::parse($rawValue, $tz);
            $startTs = $target->startOfDay()->utc()->getTimestamp();
            $endTs = $target->endOfDay()->utc()->getTimestamp();
            $utcTz = new DateTimeZone('UTC');

            return static function (mixed $row) use ($dotKey, $segments, $operator, $negated, $startTs, $endTs, $utcTz): bool {
                $actual = self::readDotValue($row, $dotKey, $segments);

                if ($actual instanceof BackedEnum) {
                    $actual = $actual->value;
                } elseif ($actual instanceof UnitEnum) {
                    $actual = $actual->name;
                }

                if ($actual === null || $actual === '') {
                    return $negated;
                }

                $actualTs = self::parseUtcTimestamp($actual, $utcTz);

                $hit = match ($operator) {
                    '>' => $actualTs > $endTs,
                    '>=' => $actualTs >= $startTs,
                    '<' => $actualTs < $startTs,
                    '<=' => $actualTs <= $endTs,
                    default => $actualTs >= $startTs && $actualTs <= $endTs,
                };

                return $negated ? ! $hit : $hit;
            };
        }

        if (is_numeric($rawValue) && ($column instanceof NumberColumn || $filter instanceof NumberRangeFilter || $operator !== '=')) {
            $bound = (float) $rawValue;

            return static function (mixed $row) use ($dotKey, $segments, $operator, $negated, $bound): bool {
                $actual = self::readDotValue($row, $dotKey, $segments);

                if ($actual instanceof BackedEnum) {
                    $actual = $actual->value;
                } elseif ($actual instanceof UnitEnum) {
                    $actual = $actual->name;
                }

                if (! is_numeric($actual)) {
                    return $negated;
                }

                $a = (float) $actual;
                $hit = match ($operator) {
                    '>' => $a > $bound,
                    '>=' => $a >= $bound,
                    '<' => $a < $bound,
                    '<=' => $a <= $bound,
                    default => $a == $bound,
                };

                return $negated ? ! $hit : $hit;
            };
        }

        $expectedLower = mb_strtolower($rawValue, 'UTF-8');

        return static function (mixed $row) use ($dotKey, $segments, $negated, $expectedLower): bool {
            $actual = self::readDotValue($row, $dotKey, $segments);

            if ($actual instanceof BackedEnum) {
                $actual = $actual->value;
            } elseif ($actual instanceof UnitEnum) {
                $actual = $actual->name;
            }

            $hit = $actual !== null
                && ! is_array($actual)
                && (! is_object($actual) || $actual instanceof Stringable)
                && mb_strtolower((string) $actual, 'UTF-8') === $expectedLower;

            return $negated ? ! $hit : $hit;
        };
    }

    /**
     * @internal
     */
    public static function unwrapEnum(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        return $value;
    }

    /**
     * @internal
     *
     * @return list<string>
     */
    public static function splitDotSegments(string $dotKey): array
    {
        return str_contains($dotKey, '.') ? explode('.', $dotKey) : [$dotKey];
    }

    /**
     * @internal
     *
     * @param  list<string>  $segments
     */
    public static function readDotValue(mixed $row, string $dotKey, array $segments): mixed
    {
        if (str_contains($dotKey, '*') || str_contains($dotKey, '{')) {
            return data_get($row, $dotKey);
        }

        if (is_array($row) && count($segments) === 1) {
            return $row[$segments[0]] ?? null;
        }

        $cursor = $row;

        foreach ($segments as $segment) {
            if (is_array($cursor)) {
                if (! array_key_exists($segment, $cursor)) {
                    return null;
                }

                $cursor = $cursor[$segment];
            } elseif ($cursor instanceof stdClass) {
                if (! isset($cursor->{$segment})) {
                    return null;
                }

                $cursor = $cursor->{$segment};
            } elseif (is_object($cursor)) {
                return data_get($row, $dotKey);
            } else {
                return null;
            }
        }

        return $cursor;
    }

    /**
     * @internal
     */
    public static function parseUtcTimestamp(mixed $actual, DateTimeZone $utcTz): int
    {
        if ($actual instanceof DateTimeInterface) {
            return $actual->getTimestamp();
        }

        $str = (string) $actual;

        try {
            return (new DateTimeImmutable($str, $utcTz))->getTimestamp();
        } catch (Throwable) {
            return CarbonImmutable::parse($str, 'UTC')->getTimestamp();
        }
    }

    private function invertComparisonOperator(string $operator): string
    {
        return match ($operator) {
            '>' => '<=',
            '>=' => '<',
            '<' => '>=',
            '<=' => '>',
            '=' => '!=',
            default => $operator,
        };
    }

    private function parseBooleanString(string $raw): ?bool
    {
        return match (strtolower($raw)) {
            'true', '1', 'yes' => true,
            'false', '0', 'no' => false,
            default => null,
        };
    }

    private function isDateLike(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            return false;
        }

        try {
            CarbonImmutable::parse($value);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<string>  $hiddenColumnKeys
     * @return list<array{attribute: string, jsonPath: string|null, callback: Closure|null}>
     */
    private function resolveTargets(SearchConfig $config, array $visibleColumns, array $hiddenColumnKeys): array
    {
        $byKey = [];

        foreach ($visibleColumns as $column) {
            $byKey[$column->getKey()] = $column;
        }

        $hiddenLookup = [];

        foreach ($hiddenColumnKeys as $hiddenKey) {
            $hiddenLookup[$hiddenKey] = true;

            if (JsonPathSql::isJsonPath($hiddenKey)) {
                $hiddenLookup[str_replace('->', '.', $hiddenKey)] = true;
            }
        }

        $targets = [];

        if (! $config->isAuto() && $config->getColumns() !== []) {
            foreach ($config->getColumns() as $columnKey) {
                if ($this->isHiddenSearchTarget($columnKey, $hiddenLookup)) {
                    continue;
                }

                if (isset($byKey[$columnKey])) {
                    $column = $byKey[$columnKey];

                    if ($this->isHiddenSearchTarget($column->getAttribute(), $hiddenLookup)
                        || ($column->getJsonPath() !== null && $this->isHiddenSearchTarget((string) $column->getJsonPath(), $hiddenLookup))) {
                        continue;
                    }

                    $targets[] = [
                        'attribute' => $column->getAttribute(),
                        'jsonPath' => $column->getJsonPath(),
                        'callback' => $column->getSearchCallback(),
                    ];

                    continue;
                }

                $targets[] = [
                    'attribute' => $columnKey,
                    'jsonPath' => JsonPathSql::isJsonPath($columnKey) ? $columnKey : null,
                    'callback' => null,
                ];
            }

            return $targets;
        }

        foreach ($visibleColumns as $column) {
            if (! $column->isSearchable()) {
                continue;
            }

            $targets[] = [
                'attribute' => $column->getAttribute(),
                'jsonPath' => $column->getJsonPath(),
                'callback' => $column->getSearchCallback(),
            ];
        }

        return $targets;
    }

    /**
     * @param  array<string, true>  $hiddenLookup
     */
    private function isHiddenSearchTarget(string $columnKey, array $hiddenLookup): bool
    {
        if (isset($hiddenLookup[$columnKey])) {
            return true;
        }

        if (JsonPathSql::isJsonPath($columnKey)) {
            try {
                if (isset($hiddenLookup[JsonPathSql::toEloquentAttribute($columnKey)])) {
                    return true;
                }
            } catch (\InvalidArgumentException) {
            }
        } elseif (str_contains($columnKey, '.') && isset($hiddenLookup[str_replace('.', '->', $columnKey)])) {
            return true;
        }

        return false;
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyColumnMatch(
        Builder $query,
        string $qualifiedColumn,
        SearchMode $mode,
        string $pattern,
        string $trimmed,
        string $boolean,
    ): void {
        $wrapped = $query->getQuery()->getGrammar()->wrap($qualifiedColumn);
        $this->applyExpressionMatch($query, $wrapped, $mode, $pattern, $trimmed, $boolean);
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyExpressionMatch(
        Builder $query,
        string $wrappedExpression,
        SearchMode $mode,
        string $pattern,
        string $trimmed,
        string $boolean,
    ): void {
        $this->applyExpressionMatchToConnection(
            $query,
            $query->getConnection()->getDriverName(),
            $wrappedExpression,
            $mode,
            $pattern,
            $trimmed,
            $boolean,
        );
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     */
    private function applyExpressionMatchToConnection(
        Builder|QueryBuilder $query,
        string $driver,
        string $wrappedExpression,
        SearchMode $mode,
        string $pattern,
        string $trimmed,
        string $boolean,
    ): void {
        $method = $boolean === 'or' ? 'orWhereRaw' : 'whereRaw';

        if ($driver === 'pgsql') {
            $query->{$method}("{$wrappedExpression} ILIKE ? ESCAPE '\\'", [$pattern]);

            return;
        }

        if ($mode === SearchMode::Exact) {
            $query->{$method}("LOWER({$wrappedExpression}) = ?", [mb_strtolower($trimmed, 'UTF-8')]);

            return;
        }

        $query->{$method}(
            "LOWER({$wrappedExpression}) LIKE ? ESCAPE '\\'",
            [mb_strtolower($pattern, 'UTF-8')],
        );
    }
}
