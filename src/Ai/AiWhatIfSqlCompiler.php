<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Tabula\Ai\DTO\AiSimulatableColumn;
use Tabula\Ai\DTO\AiSimulationDimension;
use Tabula\Ai\Enums\AiWhatIfOperation;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Grouping\GroupSummaryResolver;
use Tabula\Grouping\RowGroup;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Support\JsonPathSql;

/**
 * Compiles dialect-safe, 100% parameterized aggregate SQL queries for SQLite, MySQL/MariaDB, and PostgreSQL.
 *
 * @internal
 */
final class AiWhatIfSqlCompiler
{
    /**
     * @param  EloquentBuilder<Model>  $query
     * @param  Column<mixed>  $column
     */
    public function resolveTargetSql(EloquentBuilder $query, Column $column): string
    {
        return SqlSummaryCompiler::resolveTargetSql($query, $column);
    }

    /**
     * @param  EloquentBuilder<Model>  $query
     */
    public function resolveCurrencySql(EloquentBuilder $query, ?string $currencyColumn): ?string
    {
        if ($currencyColumn === null || $currencyColumn === '') {
            return null;
        }

        if (JsonPathSql::isJsonPath($currencyColumn)) {
            return JsonPathSql::extract($query, $currencyColumn);
        }

        return SqlSummaryCompiler::wrapColumn($query, $currencyColumn);
    }

    /**
     * @param  EloquentBuilder<Model>  $query
     * @param  Column<mixed>|null  $dimColumn
     */
    public function resolveDimensionSql(
        EloquentBuilder $query,
        AiSimulationDimension $dimension,
        ?RowGroup $rowGroup = null,
        ?Column $dimColumn = null,
    ): string {
        $driver = $query->getConnection()->getDriverName();

        if ($dimension->source === 'row_group' && $rowGroup !== null) {
            return (new GroupSummaryResolver)->resolveGroupExpression($query, $driver, $rowGroup);
        }

        if ($dimension->jsonPath !== null) {
            return JsonPathSql::extract($query, $dimension->jsonPath);
        }

        if ($dimColumn instanceof ComputedColumn && $dimColumn->getSelectRaw() !== null) {
            $stripped = preg_replace('/\s+as\s+[A-Za-z0-9_"`]+$/i', '', trim($dimColumn->getSelectRaw()));

            return is_string($stripped) && $stripped !== '' ? $stripped : $dimension->attribute;
        }

        return SqlSummaryCompiler::wrapColumn($query, $dimension->attribute);
    }

    /**
     * Execute baseline counts and pre-transform sums grouped by optional currency and dimension.
     *
     * @param  EloquentBuilder<Model>  $query
     * @return list<object>
     */
    public function executeBaselineBuckets(
        EloquentBuilder $query,
        string $targetSql,
        ?string $currencySql,
        ?string $dimensionSql,
    ): array {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $expr = "({$targetSql})";

        $selects = [];
        $groupBys = [];

        if ($currencySql !== null) {
            $selects[] = "({$currencySql}) AS {$grammar->wrap('tabula_currency')}";
            $groupBys[] = "({$currencySql})";
        }

        if ($dimensionSql !== null) {
            $selects[] = "({$dimensionSql}) AS {$grammar->wrap('tabula_group_key')}";
            $groupBys[] = "({$dimensionSql})";
        }

        $selects[] = "COUNT(*) AS {$grammar->wrap('tabula_total_rows')}";
        $selects[] = "COUNT({$expr}) AS {$grammar->wrap('tabula_non_null_rows')}";
        $selects[] = "SUM({$expr}) AS {$grammar->wrap('tabula_before_sum')}";

        $builder = (clone $base)->selectRaw(implode(', ', $selects));

        if ($groupBys !== []) {
            $builder->groupByRaw(implode(', ', $groupBys));
        }

        return $builder->get()->all();
    }

    /**
     * Execute transformed aggregate sums grouped by optional currency and dimension for a given exponent.
     *
     * @param  EloquentBuilder<Model>  $query
     * @param  list<string>|null  $filterCurrencyCodes
     * @param  list<string>|null  $excludeCurrencyCodes
     * @return list<object>
     */
    public function executeTransformedBuckets(
        EloquentBuilder $query,
        AiSimulatableColumn $targetMeta,
        string $targetSql,
        ?string $currencySql,
        ?string $dimensionSql,
        AiWhatIfOperation $operation,
        string $valueDecimal,
        ?string $clampMinDecimal,
        ?string $clampMaxDecimal,
        int $exponent,
        ?array $filterCurrencyCodes = null,
        bool $includeNullOrEmptyCurrency = false,
        ?array $excludeCurrencyCodes = null,
    ): array {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $driver = $base->getConnection()->getDriverName();
        $expr = "({$targetSql})";

        $compiled = $this->compileTransformedSumSql(
            driver: $driver,
            targetSql: $targetSql,
            operation: $operation,
            valueDecimal: $valueDecimal,
            clampMinDecimal: $clampMinDecimal,
            clampMaxDecimal: $clampMaxDecimal,
            inCents: $targetMeta->inCents,
            exponent: $exponent,
        );

        $selects = [];
        $groupBys = [];

        if ($currencySql !== null) {
            $selects[] = "({$currencySql}) AS {$grammar->wrap('tabula_currency')}";
            $groupBys[] = "({$currencySql})";
        }

        if ($dimensionSql !== null) {
            $selects[] = "({$dimensionSql}) AS {$grammar->wrap('tabula_group_key')}";
            $groupBys[] = "({$dimensionSql})";
        }

        $selects[] = "COUNT(*) AS {$grammar->wrap('tabula_total_rows')}";
        $selects[] = "COUNT({$expr}) AS {$grammar->wrap('tabula_non_null_rows')}";
        $selects[] = "SUM({$expr}) AS {$grammar->wrap('tabula_before_sum')}";
        $selects[] = "{$compiled['sql']} AS {$grammar->wrap('tabula_after_sum')}";

        $builder = (clone $base)->selectRaw(implode(', ', $selects), $compiled['bindings']);

        if ($currencySql !== null) {
            $this->applyCurrencyPartitionFilter(
                builder: $builder,
                currencySql: $currencySql,
                filterCurrencyCodes: $filterCurrencyCodes,
                includeNullOrEmptyCurrency: $includeNullOrEmptyCurrency,
                excludeCurrencyCodes: $excludeCurrencyCodes,
            );
        }

        if ($groupBys !== []) {
            $builder->groupByRaw(implode(', ', $groupBys));
        }

        return $builder->get()->all();
    }

    /**
     * Partition aggregate queries by currency allowlist or bounded non-default exclusion list.
     *
     * @param  list<string>|null  $filterCurrencyCodes
     * @param  list<string>|null  $excludeCurrencyCodes
     */
    private function applyCurrencyPartitionFilter(
        QueryBuilder $builder,
        string $currencySql,
        ?array $filterCurrencyCodes,
        bool $includeNullOrEmptyCurrency,
        ?array $excludeCurrencyCodes,
    ): void {
        if ($excludeCurrencyCodes !== null) {
            $excluded = $this->normalizeCurrencyCodes($excludeCurrencyCodes);

            if ($includeNullOrEmptyCurrency) {
                if ($excluded === []) {
                    return;
                }

                $placeholders = implode(', ', array_fill(0, count($excluded), '?'));
                $builder->where(function ($sub) use ($currencySql, $placeholders, $excluded): void {
                    $sub->whereRaw("UPPER(TRIM({$currencySql})) NOT IN ({$placeholders})", $excluded)
                        ->orWhereRaw("({$currencySql} IS NULL OR TRIM({$currencySql}) = '')");
                });

                return;
            }

            $builder->where(function ($sub) use ($currencySql, $excluded): void {
                $sub->whereRaw("({$currencySql} IS NOT NULL AND TRIM({$currencySql}) <> '')");

                if ($excluded !== []) {
                    $placeholders = implode(', ', array_fill(0, count($excluded), '?'));
                    $sub->whereRaw("UPPER(TRIM({$currencySql})) NOT IN ({$placeholders})", $excluded);
                }
            });

            return;
        }

        if ($filterCurrencyCodes === null && ! $includeNullOrEmptyCurrency) {
            return;
        }

        $codes = $this->normalizeCurrencyCodes($filterCurrencyCodes ?? []);

        if ($codes === [] && ! $includeNullOrEmptyCurrency) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where(function ($sub) use ($currencySql, $codes, $includeNullOrEmptyCurrency): void {
            if ($codes !== []) {
                $placeholders = implode(', ', array_fill(0, count($codes), '?'));
                $sub->whereRaw("UPPER(TRIM({$currencySql})) IN ({$placeholders})", $codes);
            }

            if ($includeNullOrEmptyCurrency) {
                $clause = "({$currencySql} IS NULL OR TRIM({$currencySql}) = '')";

                if ($codes !== []) {
                    $sub->orWhereRaw($clause);
                } else {
                    $sub->whereRaw($clause);
                }
            }
        });
    }

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    private function normalizeCurrencyCodes(array $codes): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn (string $code): string => strtoupper(trim($code)), $codes),
            static fn (string $code): bool => $code !== '',
        )));
    }

    /**
     * Compile a dialect-safe, 100% parameterized SUM(...) SQL expression for per-row simulation transformation.
     *
     * @return array{sql: string, bindings: list<int|float|string>}
     */
    public function compileTransformedSumSql(
        string $driver,
        string $targetSql,
        AiWhatIfOperation $operation,
        string $valueDecimal,
        ?string $clampMinDecimal,
        ?string $clampMaxDecimal,
        bool $inCents,
        int $exponent,
    ): array {
        $expr = "({$targetSql})";
        $param = $this->paramExpr($driver, $inCents);

        if ($operation === AiWhatIfOperation::SetConstant) {
            $targetVal = $inCents ? AiDecimalMath::toMinorUnits($valueDecimal, $exponent) : $valueDecimal;

            if ($clampMinDecimal !== null) {
                $minVal = $inCents ? AiDecimalMath::toMinorUnits($clampMinDecimal, $exponent) : $clampMinDecimal;

                if (AiDecimalMath::compare($targetVal, $minVal) < 0) {
                    $targetVal = $minVal;
                }
            }

            if ($clampMaxDecimal !== null) {
                $maxVal = $inCents ? AiDecimalMath::toMinorUnits($clampMaxDecimal, $exponent) : $clampMaxDecimal;

                if (AiDecimalMath::compare($targetVal, $maxVal) > 0) {
                    $targetVal = $maxVal;
                }
            }

            $bound = $this->bindScalar($driver, $targetVal, $inCents);

            return [
                'sql' => "SUM(CASE WHEN {$expr} IS NULL THEN 0 ELSE {$param} END)",
                'bindings' => [$bound],
            ];
        }

        [$innerSql, $innerBindings] = $this->compileInnerOperationSql(
            driver: $driver,
            expr: $expr,
            operation: $operation,
            valueDecimal: $valueDecimal,
            inCents: $inCents,
            exponent: $exponent,
        );

        $finalSql = $innerSql;
        $finalBindings = $innerBindings;

        $minBound = $clampMinDecimal !== null
            ? $this->bindScalar($driver, $inCents ? AiDecimalMath::toMinorUnits($clampMinDecimal, $exponent) : $clampMinDecimal, $inCents)
            : null;
        $maxBound = $clampMaxDecimal !== null
            ? $this->bindScalar($driver, $inCents ? AiDecimalMath::toMinorUnits($clampMaxDecimal, $exponent) : $clampMaxDecimal, $inCents)
            : null;

        if ($minBound !== null && $maxBound !== null) {
            $finalSql = "(CASE WHEN ({$innerSql}) < {$param} THEN {$param} WHEN ({$innerSql}) > {$param} THEN {$param} ELSE ({$innerSql}) END)";
            $finalBindings = [
                ...$innerBindings,
                $minBound,
                $minBound,
                ...$innerBindings,
                $maxBound,
                $maxBound,
                ...$innerBindings,
            ];
        } elseif ($minBound !== null) {
            $finalSql = "(CASE WHEN ({$innerSql}) < {$param} THEN {$param} ELSE ({$innerSql}) END)";
            $finalBindings = [
                ...$innerBindings,
                $minBound,
                $minBound,
                ...$innerBindings,
            ];
        } elseif ($maxBound !== null) {
            $finalSql = "(CASE WHEN ({$innerSql}) > {$param} THEN {$param} ELSE ({$innerSql}) END)";
            $finalBindings = [
                ...$innerBindings,
                $maxBound,
                $maxBound,
                ...$innerBindings,
            ];
        }

        return [
            'sql' => "SUM(CASE WHEN {$expr} IS NULL THEN 0 ELSE ({$finalSql}) END)",
            'bindings' => $finalBindings,
        ];
    }

    /**
     * @return array{0: string, 1: list<int|float|string>}
     */
    private function compileInnerOperationSql(
        string $driver,
        string $expr,
        AiWhatIfOperation $operation,
        string $valueDecimal,
        bool $inCents,
        int $exponent,
    ): array {
        if ($operation->isPercentBased()) {
            $factorDecimal = match ($operation) {
                AiWhatIfOperation::DiscountPercent => AiDecimalMath::shiftDecimal(AiDecimalMath::sub('100', $valueDecimal), -2),
                AiWhatIfOperation::MarkupPercent => AiDecimalMath::shiftDecimal(AiDecimalMath::add('100', $valueDecimal), -2),
                AiWhatIfOperation::MultiplyPercent => AiDecimalMath::shiftDecimal($valueDecimal, -2),
            };

            if ($inCents) {
                if ($driver === 'pgsql') {
                    return ["ROUND(CAST({$expr} AS NUMERIC) * CAST(? AS NUMERIC), 0)", [$factorDecimal]];
                }

                if (in_array($driver, ['mysql', 'mariadb'], true)) {
                    return ["ROUND(CAST({$expr} AS DECIMAL(24,4)) * CAST(? AS DECIMAL(24,10)), 0)", [$factorDecimal]];
                }

                ['num' => $numStr, 'den' => $denStr] = AiDecimalMath::toRationalFraction($operation, $valueDecimal);

                if ($numStr === '0') {
                    return ['0', []];
                }

                if ($numStr === $denStr) {
                    return [$expr, []];
                }

                if (strlen($numStr) <= 9 && strlen($denStr) <= 9) {
                    $num = (int) $numStr;
                    $den = (int) $denStr;
                    $safeMax = intdiv(PHP_INT_MAX, max(1, 2 * max(abs($num), $den)));
                    $factorFloat = (float) $factorDecimal;

                    if ($den % 2 === 0) {
                        $halfDen = intdiv($den, 2);

                        return [
                            "(CASE WHEN CAST({$expr} AS INTEGER) = {$expr} AND CAST({$expr} AS INTEGER) BETWEEN ? AND ? THEN (CASE WHEN CAST({$expr} AS INTEGER) >= 0 THEN ((CAST({$expr} AS INTEGER) * ? + ?) / ?) ELSE ((CAST({$expr} AS INTEGER) * ? - ?) / ?) END) ELSE ROUND({$expr} * ?, 0) END)",
                            [-$safeMax, $safeMax, $num, $halfDen, $den, $num, $halfDen, $den, $factorFloat],
                        ];
                    }

                    $twoNum = $num * 2;
                    $twoDen = $den * 2;

                    return [
                        "(CASE WHEN CAST({$expr} AS INTEGER) = {$expr} AND CAST({$expr} AS INTEGER) BETWEEN ? AND ? THEN (CASE WHEN CAST({$expr} AS INTEGER) >= 0 THEN ((CAST({$expr} AS INTEGER) * ? + ?) / ?) ELSE ((CAST({$expr} AS INTEGER) * ? - ?) / ?) END) ELSE ROUND({$expr} * ?, 0) END)",
                        [-$safeMax, $safeMax, $twoNum, $den, $twoDen, $twoNum, $den, $twoDen, $factorFloat],
                    ];
                }

                return ["ROUND({$expr} * ?, 0)", [(float) $factorDecimal]];
            }

            if ($driver === 'pgsql') {
                return ["(CAST({$expr} AS NUMERIC) * CAST(? AS NUMERIC))", [$factorDecimal]];
            }

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                return ["(CAST({$expr} AS DECIMAL(24,6)) * CAST(? AS DECIMAL(24,10)))", [$factorDecimal]];
            }

            ['num' => $numStr, 'den' => $denStr] = AiDecimalMath::toRationalFraction($operation, $valueDecimal);

            if ($numStr === '0') {
                return ['0', []];
            }

            if ($numStr === $denStr) {
                return [$expr, []];
            }

            if (strlen($numStr) <= 9 && strlen($denStr) <= 9) {
                return ["(({$expr} * CAST(? AS REAL)) / ?)", [(int) $numStr, (int) $denStr]];
            }

            return ["({$expr} * ?)", [(float) $factorDecimal]];
        }

        $displayOrMinor = $inCents
            ? AiDecimalMath::toMinorUnits($valueDecimal, $exponent)
            : $valueDecimal;
        $bound = $this->bindScalar($driver, $displayOrMinor, $inCents);
        $param = $this->paramExpr($driver, $inCents);

        return match ($operation) {
            AiWhatIfOperation::AddConstant => match ($driver) {
                'pgsql' => ["(CAST({$expr} AS NUMERIC) + {$param})", [$bound]],
                'mysql', 'mariadb' => ["(CAST({$expr} AS DECIMAL(24,6)) + {$param})", [$bound]],
                default => ["({$expr} + {$param})", [$bound]],
            },
            AiWhatIfOperation::CapMax => [
                "(CASE WHEN {$expr} > {$param} THEN {$param} ELSE {$expr} END)",
                [$bound, $bound],
            ],
            AiWhatIfOperation::FloorMin => [
                "(CASE WHEN {$expr} < {$param} THEN {$param} ELSE {$expr} END)",
                [$bound, $bound],
            ],
        };
    }

    private function paramExpr(string $driver, bool $inCents): string
    {
        if ($driver === 'pgsql') {
            return 'CAST(? AS NUMERIC)';
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return $inCents ? 'CAST(? AS SIGNED)' : 'CAST(? AS DECIMAL(24,6))';
        }

        return '?';
    }

    private function bindScalar(string $driver, string $normalizedDecimal, bool $inCents): int|float|string
    {
        if ($driver === 'sqlite') {
            return AiDecimalMath::toJsonNumber($normalizedDecimal);
        }

        if ($inCents) {
            $intVal = (int) $normalizedDecimal;

            return (string) $intVal === $normalizedDecimal ? $intVal : $normalizedDecimal;
        }

        return $normalizedDecimal;
    }
}
