<?php

declare(strict_types=1);

namespace Tabula\Query;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\FormulaColumn;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Enums\FxRateMode;
use Tabula\Enums\SummaryScope;
use Tabula\Formulas\CompiledSqlFormula;
use Tabula\Fx\FxDecimalMath;
use Tabula\Fx\FxExecutionContext;
use Tabula\Fx\FxRateKey;
use Tabula\Fx\FxSqlCompiler;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\CustomSummary;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\Summaries\Summarizer;
use Tabula\Support\Iso4217;
use Tabula\Support\JsonPathSql;

/**
 * Compiles portable SQL aggregate expressions and executes batched footer/selection summaries.
 *
 * @internal
 */
final class SqlSummaryCompiler
{
    public static function resolveSqlFunction(Summarizer $summarizer): ?string
    {
        return match (true) {
            $summarizer instanceof Sum => 'SUM',
            $summarizer instanceof Average => 'AVG',
            $summarizer instanceof Min => 'MIN',
            $summarizer instanceof Max => 'MAX',
            $summarizer instanceof Count => 'COUNT',
            default => null,
        };
    }

    public static function resolveAggregateNameSqlFunction(string $aggregate): string
    {
        return match (strtolower($aggregate)) {
            'sum' => 'SUM',
            'avg', 'average' => 'AVG',
            'min' => 'MIN',
            'max' => 'MAX',
            'count' => 'COUNT',
            default => throw new InvalidArgumentException("Unsupported summary aggregate [{$aggregate}]."),
        };
    }

    /**
     * Resolve the wrapped SQL expression for a column/target aggregate parameter.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  Column<mixed>|null  $column
     */
    public static function resolveTargetSql(
        EloquentBuilder|QueryBuilder $query,
        ?Column $column = null,
        ?string $target = null,
        bool $forceCountStar = false,
    ): string {
        return self::resolveTargetSqlCompiled($query, $column, $target, $forceCountStar)->sql;
    }

    /**
     * Resolve the wrapped SQL expression and bindings for a column/target aggregate parameter.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  Column<mixed>|null  $column
     */
    public static function resolveTargetSqlCompiled(
        EloquentBuilder|QueryBuilder $query,
        ?Column $column = null,
        ?string $target = null,
        bool $forceCountStar = false,
    ): CompiledSqlFormula {
        if ($forceCountStar) {
            return new CompiledSqlFormula('*');
        }

        if ($column !== null) {
            if ($column instanceof FormulaColumn) {
                $compiled = $column->compileForQuery($query);

                if ($compiled !== null) {
                    return new CompiledSqlFormula("({$compiled->sql})", $compiled->bindings);
                }

                throw new InvalidArgumentException("Formula column [{$column->getKey()}] cannot be compiled to SQL.");
            }

            if ($column->hasJsonPath()) {
                return new CompiledSqlFormula(JsonPathSql::extract($query, (string) $column->getJsonPath(), 'numeric'));
            }

            if ($query instanceof EloquentBuilder && $column instanceof ComputedColumn && $column->getSelectRaw() !== null) {
                $stripped = preg_replace('/\s+as\s+[A-Za-z0-9_"`]+$/i', '', trim($column->getSelectRaw()));

                return new CompiledSqlFormula(is_string($stripped) && $stripped !== '' ? $stripped : $column->getAttribute());
            }

            return new CompiledSqlFormula(self::wrapColumn($query, $column->getAttribute()));
        }

        if ($target === null || $target === '*') {
            return new CompiledSqlFormula('*');
        }

        if (JsonPathSql::isJsonPath($target)) {
            return new CompiledSqlFormula(JsonPathSql::extract($query, $target, 'numeric'));
        }

        return new CompiledSqlFormula(self::wrapColumn($query, $target));
    }

    /**
     * Qualify (when Eloquent) and wrap a column identifier using the builder's SQL grammar.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function wrapColumn(EloquentBuilder|QueryBuilder $query, string $column): string
    {
        if ($column === '*') {
            return '*';
        }

        $target = $query instanceof EloquentBuilder
            ? $query->getModel()->qualifyColumn($column)
            : $column;

        return self::grammarFor($query)->wrap($target);
    }

    /**
     * Resolve FX currency metadata for a MoneyCell column when FX normalization is active.
     *
     * @param  Column<mixed>|null  $column
     * @return array{currency_column: string|null, fixed_currency: string|null, in_cents: bool, decimals: int}|null
     */
    public static function resolveMoneyColumnMeta(?Column $column, ?FxExecutionContext $fxContext): ?array
    {
        if ($column === null || $fxContext === null || ! $fxContext->active) {
            return null;
        }

        $component = $column->getComponent();

        if (! $component instanceof MoneyCell) {
            return null;
        }

        $currencyColumn = $component->getCurrencyColumn() ?? $fxContext->fxColumn;
        $fixedCurrency = $component->getCurrencyColumn() === null ? $component->getCurrency() : null;

        return [
            'currency_column' => $currencyColumn,
            'fixed_currency' => $fixedCurrency,
            'in_cents' => $component->isInCents(),
            'decimals' => Iso4217::exponent($fxContext->reportingCurrency ?? $component->getCurrency()),
        ];
    }

    /**
     * Determine whether an FX-normalized aggregate requires chunked PHP fallback instead of SQL CASE.
     */
    public static function needsChunkedFxFallback(
        ?FxExecutionContext $fxContext,
        ?string $currencyColumn,
        bool $inCents = true,
    ): bool {
        if ($fxContext === null || ! $fxContext->active || $currencyColumn === null || trim($currencyColumn) === '') {
            return false;
        }

        if ($fxContext->rateMode !== FxRateMode::TransactionDate || $fxContext->dateColumn === null || trim($fxContext->dateColumn) === '') {
            return false;
        }

        return $fxContext->usesChunkedFallback()
            || FxSqlCompiler::shouldUseChunkedFallback($fxContext, count($fxContext->datedMultipliers($inCents)));
    }

    /**
     * Round and normalize an FX-converted aggregate value consistently with FxConverter.
     */
    public static function normalizeFxAggregate(
        mixed $value,
        bool $inCents,
        ?int $decimals,
        string $sqlFn,
        ?string $reportingCurrency = null,
    ): int|float|null {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
            return null;
        }

        if (strtoupper($sqlFn) === 'COUNT') {
            return (int) $value;
        }

        // Remove IEEE-754 representation dust (e.g. 669.9999999999999 -> 670) before half-up rounding.
        $cleaned = is_string($value)
            ? FxDecimalMath::normalize($value)
            : FxDecimalMath::normalize(sprintf('%.10F', (float) $value));

        if (strtoupper($sqlFn) === 'AVG') {
            $rounded = round((float) $cleaned, 6);

            return fmod($rounded, 1.0) === 0.0 ? (int) $rounded : $rounded;
        }

        if ($inCents) {
            return (int) FxDecimalMath::roundHalfUp($cleaned, 0, true);
        }

        $scale = max(0, $decimals ?? ($reportingCurrency !== null ? Iso4217::exponent($reportingCurrency) : 2));
        $rounded = FxDecimalMath::roundHalfUp($cleaned, $scale, true);

        return str_contains($rounded, '.') ? (float) $rounded : (int) $rounded;
    }

    /**
     * Execute bounded chunked PHP FX accumulation for transaction_date sets exceeding sql_case_pair_threshold.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return array{
     *     count: int,
     *     sum: string|null,
     *     avg: string|null,
     *     min: string|null,
     *     max: string|null,
     *     unconvertible_count: int,
     *     native_sums: array<string, string>,
     *     processed_rows: int,
     * }
     */
    public static function executeChunkedFxAggregate(
        EloquentBuilder|QueryBuilder $query,
        CompiledSqlFormula $amountTarget,
        string $currencyColumn,
        FxExecutionContext $fxContext,
        bool $inCents = true,
        ?int $decimals = null,
    ): array {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $currExpr = FxSqlCompiler::wrapCurrencyColumn($query, $currencyColumn);
        $selects = [
            "({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_amount')}",
            "{$currExpr} AS {$grammar->wrap('tabula_fx_currency')}",
        ];
        $bindings = $amountTarget->bindings;

        if ($fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '') {
            $dayExpr = FxSqlCompiler::dateDayExpression($query, $fxContext->dateColumn);
            $selects[] = "{$dayExpr} AS {$grammar->wrap('tabula_fx_date')}";
        } else {
            $selects[] = "NULL AS {$grammar->wrap('tabula_fx_date')}";
        }

        /** @var LazyCollection<int, object> $cursor */
        $cursor = (clone $base)
            ->selectRaw(implode(', ', $selects), $bindings)
            ->cursor();

        return FxSqlCompiler::accumulateChunked(
            chunks: $cursor->chunk(1000),
            rowExtractor: static fn (object $row): array => [
                'amount' => is_numeric($row->tabula_fx_amount ?? null)
                    ? (is_int($row->tabula_fx_amount) ? $row->tabula_fx_amount : (string) $row->tabula_fx_amount)
                    : null,
                'currency' => is_string($row->tabula_fx_currency ?? null) ? $row->tabula_fx_currency : null,
                'date' => is_string($row->tabula_fx_date ?? null) ? $row->tabula_fx_date : null,
            ],
            context: $fxContext,
            inCents: $inCents,
            decimals: $decimals,
        );
    }

    /**
     * Resolve KeepNative multi-currency aggregate map consolidating convertible currencies into reportingCurrency
     * while segregating unconvertible currencies under their native ISO code.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return array<string, int|float>
     */
    public static function executeKeepNativeFxAggregate(
        EloquentBuilder|QueryBuilder $query,
        CompiledSqlFormula $amountTarget,
        string $currencyColumn,
        string $sqlFn,
        FxExecutionContext $fxContext,
        bool $inCents = true,
        ?int $decimals = null,
    ): array {
        if ($fxContext->reportingCurrency === null) {
            return [];
        }

        $upperFn = strtoupper($sqlFn);
        $reporting = $fxContext->reportingCurrency;

        if (self::needsChunkedFxFallback($fxContext, $currencyColumn, $inCents)) {
            $base = SqlQueryHelpers::stripOrderingAndSelects($query);
            $grammar = $base->getGrammar();
            $currExpr = FxSqlCompiler::wrapCurrencyColumn($query, $currencyColumn);
            $selects = [
                "({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_amount')}",
                "{$currExpr} AS {$grammar->wrap('tabula_fx_currency')}",
            ];

            if ($fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '') {
                $dayExpr = FxSqlCompiler::dateDayExpression($query, $fxContext->dateColumn);
                $selects[] = "{$dayExpr} AS {$grammar->wrap('tabula_fx_date')}";
            } else {
                $selects[] = "NULL AS {$grammar->wrap('tabula_fx_date')}";
            }

            /** @var LazyCollection<int, object> $cursor */
            $cursor = (clone $base)
                ->selectRaw(implode(', ', $selects), $amountTarget->bindings)
                ->cursor();

            $buckets = [];
            $processedRows = 0;

            foreach ($cursor as $row) {
                $processedRows++;
                FxSqlCompiler::assertRowLimit($processedRows, $fxContext);

                $rawAmt = $row->tabula_fx_amount ?? null;

                if ($rawAmt === null || ! is_numeric($rawAmt)) {
                    continue;
                }

                $amount = is_int($rawAmt) ? $rawAmt : (string) $rawAmt;
                $currency = is_string($row->tabula_fx_currency ?? null)
                    ? FxRateKey::normalizeCurrency($row->tabula_fx_currency)
                    : '';
                $date = is_string($row->tabula_fx_date ?? null) && trim($row->tabula_fx_date) !== ''
                    ? trim($row->tabula_fx_date)
                    : null;
                $quote = $currency !== '' ? $fxContext->quoteForDate($currency, $date) : null;

                if ($quote === null) {
                    $targetBucket = $currency !== '' ? $currency : 'UNKNOWN';
                    $fxContext->recordMissingPair($targetBucket, $reporting);
                    $fxContext->recordUnconvertible();
                    $fxContext->assertNoMissingRatesIfFailMode();
                    $val = FxDecimalMath::normalize((string) $amount);
                } else {
                    $converted = $fxContext->converter->convertDecimal(
                        $amount,
                        $currency,
                        $reporting,
                        $quote->rate,
                        $inCents,
                        $decimals,
                    );

                    if ($converted === null) {
                        continue;
                    }

                    $targetBucket = $reporting;
                    $val = $converted;
                }

                $buckets[$targetBucket] ??= ['sum' => '0', 'cnt' => 0, 'min' => null, 'max' => null];
                $buckets[$targetBucket]['cnt']++;
                $buckets[$targetBucket]['sum'] = FxDecimalMath::add($buckets[$targetBucket]['sum'], $val);

                if ($buckets[$targetBucket]['min'] === null || FxDecimalMath::compare($val, $buckets[$targetBucket]['min']) < 0) {
                    $buckets[$targetBucket]['min'] = $val;
                }

                if ($buckets[$targetBucket]['max'] === null || FxDecimalMath::compare($val, $buckets[$targetBucket]['max']) > 0) {
                    $buckets[$targetBucket]['max'] = $val;
                }
            }

            return self::finalizeKeepNativeBuckets($buckets, $upperFn, $inCents, $decimals);
        }

        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $normCurrencySql = FxSqlCompiler::normalizedCurrencyExpression($query, $currencyColumn);
        $isDated = $fxContext->rateMode === FxRateMode::TransactionDate
            && $fxContext->dateColumn !== null
            && trim($fxContext->dateColumn) !== '';
        $daySql = $isDated ? FxSqlCompiler::dateDayExpression($query, (string) $fxContext->dateColumn) : null;

        $selects = [
            "{$normCurrencySql} AS {$grammar->wrap('tabula_fx_curr')}",
            "SUM({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_sum')}",
            "COUNT({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_cnt')}",
            "MIN({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_min')}",
            "MAX({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_max')}",
        ];
        $bindings = [
            ...$amountTarget->bindings,
            ...$amountTarget->bindings,
            ...$amountTarget->bindings,
            ...$amountTarget->bindings,
        ];

        $stmt = clone $base;

        if ($daySql !== null) {
            $selects[] = "{$daySql} AS {$grammar->wrap('tabula_fx_date')}";
            $stmt->selectRaw(implode(', ', $selects), $bindings)
                ->groupByRaw("{$normCurrencySql}, {$daySql}");
        } else {
            $stmt->selectRaw(implode(', ', $selects), $bindings)
                ->groupByRaw($normCurrencySql);
        }

        $rows = $stmt->get();
        $buckets = [];

        foreach ($rows as $row) {
            $cnt = (int) ($row->tabula_fx_cnt ?? 0);

            if ($cnt <= 0) {
                continue;
            }

            $rawCurr = is_string($row->tabula_fx_curr ?? null) ? FxRateKey::normalizeCurrency($row->tabula_fx_curr) : '';
            $rawDate = $isDated && is_string($row->tabula_fx_date ?? null) && trim($row->tabula_fx_date) !== ''
                ? trim($row->tabula_fx_date)
                : null;
            $rawSum = $row->tabula_fx_sum ?? null;
            $rawMin = $row->tabula_fx_min ?? null;
            $rawMax = $row->tabula_fx_max ?? null;

            $quote = $rawCurr !== ''
                ? ($isDated ? $fxContext->quoteForDate($rawCurr, $rawDate) : $fxContext->quoteFor($rawCurr))
                : null;

            if ($quote !== null) {
                $targetBucket = $reporting;
                $sumVal = $rawSum !== null ? $fxContext->converter->convertDecimal((string) $rawSum, $rawCurr, $reporting, $quote->rate, $inCents, $decimals) : null;
                $minVal = $rawMin !== null ? $fxContext->converter->convertDecimal((string) $rawMin, $rawCurr, $reporting, $quote->rate, $inCents, $decimals) : null;
                $maxVal = $rawMax !== null ? $fxContext->converter->convertDecimal((string) $rawMax, $rawCurr, $reporting, $quote->rate, $inCents, $decimals) : null;
            } else {
                $targetBucket = $rawCurr !== '' ? $rawCurr : 'UNKNOWN';
                $fxContext->recordMissingPair($targetBucket, $reporting);
                $fxContext->recordUnconvertible($cnt);
                $sumVal = $rawSum !== null ? FxDecimalMath::normalize((string) $rawSum) : null;
                $minVal = $rawMin !== null ? FxDecimalMath::normalize((string) $rawMin) : null;
                $maxVal = $rawMax !== null ? FxDecimalMath::normalize((string) $rawMax) : null;
            }

            $buckets[$targetBucket] ??= ['sum' => '0', 'cnt' => 0, 'min' => null, 'max' => null];
            $buckets[$targetBucket]['cnt'] += $cnt;

            if ($sumVal !== null) {
                $buckets[$targetBucket]['sum'] = FxDecimalMath::add($buckets[$targetBucket]['sum'], $sumVal);
            }

            if ($minVal !== null && ($buckets[$targetBucket]['min'] === null || FxDecimalMath::compare($minVal, $buckets[$targetBucket]['min']) < 0)) {
                $buckets[$targetBucket]['min'] = $minVal;
            }

            if ($maxVal !== null && ($buckets[$targetBucket]['max'] === null || FxDecimalMath::compare($maxVal, $buckets[$targetBucket]['max']) > 0)) {
                $buckets[$targetBucket]['max'] = $maxVal;
            }
        }

        return self::finalizeKeepNativeBuckets($buckets, $upperFn, $inCents, $decimals);
    }

    /**
     * @param  array<string, array{sum: string, cnt: int, min: string|null, max: string|null}>  $buckets
     * @return array<string, int|float>
     */
    private static function finalizeKeepNativeBuckets(
        array $buckets,
        string $upperFn,
        bool $inCents,
        ?int $decimals,
    ): array {
        $out = [];

        foreach ($buckets as $curr => $acc) {
            if ($acc['cnt'] <= 0) {
                continue;
            }

            $raw = match ($upperFn) {
                'AVG' => FxDecimalMath::div($acc['sum'], $acc['cnt'], $inCents ? 6 : max(2, $decimals ?? 2)),
                'MIN' => $acc['min'],
                'MAX' => $acc['max'],
                default => $acc['sum'],
            };

            $norm = self::normalizeFxAggregate($raw, $inCents, $decimals, $upperFn, $curr);

            if ($norm !== null) {
                $out[$curr] = $norm;
            }
        }

        ksort($out);

        return $out;
    }

    /**
     * Execute batched scalar SQL summaries for DataSource::summarize().
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  array<int|string, mixed>  $summaries
     * @param  array<string, Column<mixed>>  $columnsByKey
     * @return array<string, mixed>
     */
    public static function executeDataSourceSummaries(
        EloquentBuilder|QueryBuilder $query,
        array $summaries,
        string $aliasPrefix = 'tabula_sum_',
        array $columnsByKey = [],
        ?FxExecutionContext $fxContext = null,
    ): array {
        if ($summaries === []) {
            return [];
        }

        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $expressions = [];
        $bindings = [];
        $keyMap = [];
        $skipped = [];
        $index = 0;

        foreach ($summaries as $summaryKey => $definition) {
            $column = is_array($definition) && is_string($definition['column'] ?? null)
                ? $definition['column']
                : (string) $summaryKey;
            $aggregate = is_array($definition) && is_string($definition['aggregate'] ?? null)
                ? strtolower($definition['aggregate'])
                : (is_string($definition) ? strtolower($definition) : 'sum');

            $sqlFn = self::resolveAggregateNameSqlFunction($aggregate);
            $colObj = $columnsByKey[$column] ?? null;
            $isCount = $sqlFn === 'COUNT';

            if ($colObj instanceof FormulaColumn && ! $isCount) {
                $compiledFormula = $colObj->compileForQuery($query);

                if ($compiledFormula === null) {
                    $skipped[(string) $summaryKey] = null;

                    continue;
                }

                $compiledTarget = new CompiledSqlFormula("({$compiledFormula->sql})", $compiledFormula->bindings);
            } else {
                $compiledTarget = self::resolveTargetSqlCompiled($query, $colObj, $column, $isCount);
            }

            $fxMeta = null;

            if (! $isCount && $fxContext !== null && $fxContext->active) {
                $fxMeta = self::resolveMoneyColumnMeta($colObj, $fxContext);

                if ($fxMeta === null && is_array($definition) && (array_key_exists('currency_column', $definition) || array_key_exists('currency', $definition))) {
                    $fxMeta = [
                        'currency_column' => is_string($definition['currency_column'] ?? null) ? $definition['currency_column'] : $fxContext->fxColumn,
                        'fixed_currency' => is_string($definition['currency'] ?? null) ? $definition['currency'] : null,
                        'in_cents' => (bool) ($definition['in_cents'] ?? true),
                        'decimals' => (int) ($definition['decimals'] ?? 2),
                    ];
                }
            }

            if ($fxMeta !== null && $fxContext !== null) {
                $currCol = $fxMeta['currency_column'];
                $inCents = $fxMeta['in_cents'];
                $decimals = $fxMeta['decimals'];

                if ($fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative && $fxContext->hasMissingRates() && $currCol !== null) {
                    $skipped[(string) $summaryKey] = self::executeKeepNativeFxAggregate($query, $compiledTarget, $currCol, $sqlFn, $fxContext, $inCents, $decimals);

                    continue;
                }

                if ($currCol !== null && self::needsChunkedFxFallback($fxContext, $currCol, $inCents)) {
                    $accum = self::executeChunkedFxAggregate($query, $compiledTarget, $currCol, $fxContext, $inCents, $decimals);
                    $raw = match ($sqlFn) {
                        'AVG' => $accum['avg'],
                        'MIN' => $accum['min'],
                        'MAX' => $accum['max'],
                        default => $accum['sum'],
                    };
                    $skipped[(string) $summaryKey] = self::normalizeFxAggregate($raw, $inCents, $decimals, $sqlFn, $fxContext->reportingCurrency);

                    continue;
                }

                $compiledTarget = FxSqlCompiler::compileConvertedExpression(
                    $query,
                    $compiledTarget,
                    $currCol,
                    $fxContext,
                    $inCents,
                    $fxContext->dateColumn,
                    $fxMeta['fixed_currency'],
                );
            }

            $alias = "{$aliasPrefix}{$index}";

            $expressions[] = "{$sqlFn}({$compiledTarget->sql}) AS {$grammar->wrap($alias)}";
            array_push($bindings, ...$compiledTarget->bindings);
            $keyMap[$alias] = [
                'outputKey' => (string) $summaryKey,
                'sqlFn' => $sqlFn,
                'fxMeta' => $fxMeta,
            ];
            $index++;
        }

        if ($expressions === []) {
            return $skipped;
        }

        $row = $base->selectRaw(implode(', ', $expressions), $bindings)->first();

        if ($row === null) {
            return $skipped;
        }

        $results = $skipped;

        foreach ($keyMap as $alias => $meta) {
            $val = $row->{$alias} ?? null;

            if ($meta['fxMeta'] !== null && $fxContext !== null) {
                $results[$meta['outputKey']] = self::normalizeFxAggregate(
                    $val,
                    $meta['fxMeta']['in_cents'],
                    $meta['fxMeta']['decimals'],
                    $meta['sqlFn'],
                    $fxContext->reportingCurrency,
                );

                continue;
            }

            if (is_string($val) && is_numeric($val)) {
                $val = str_contains($val, '.') ? (float) $val : (int) $val;
            }

            $results[$meta['outputKey']] = $val;
        }

        return $results;
    }

    /**
     * Execute batched SQL summaries for Filtered/Both summarizers (1 scalar query + 1 GROUP BY query per currency column).
     *
     * @param  EloquentBuilder<Model>  $query
     * @param  list<Column<mixed>>  $summaryColumns
     * @return array<string, array<int, mixed>>
     */
    public static function executeBatchedColumnSummaries(
        EloquentBuilder $query,
        array $summaryColumns,
        ?FxExecutionContext $fxContext = null,
    ): array {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();

        $results = [];
        $scalarExpressions = [];
        $scalarBindings = [];
        $scalarMeta = [];
        $groupedByCurrencyCol = [];
        $scalarIndex = 0;

        foreach ($summaryColumns as $column) {
            $colKey = $column->getKey();

            foreach ($column->getSummarizers() as $idx => $summarizer) {
                if (! in_array($summarizer->getScope(), [SummaryScope::Filtered, SummaryScope::Both], true)) {
                    continue;
                }

                if ($summarizer instanceof CustomSummary) {
                    $results[$colKey][$idx] = ($summarizer->getResolver())(clone $query, $colKey);

                    continue;
                }

                $sqlFn = self::resolveSqlFunction($summarizer);

                if ($sqlFn === null) {
                    continue;
                }

                $isCount = $summarizer instanceof Count;

                if ($column instanceof FormulaColumn && ! $isCount) {
                    $compiledFormula = $column->compileForQuery($query);

                    if ($compiledFormula === null) {
                        continue;
                    }

                    $compiledTarget = new CompiledSqlFormula("({$compiledFormula->sql})", $compiledFormula->bindings);
                } else {
                    $compiledTarget = self::resolveTargetSqlCompiled($query, $column, null, $isCount);
                }

                $fxMeta = ! $isCount ? self::resolveMoneyColumnMeta($column, $fxContext) : null;

                if ($fxMeta !== null && $fxContext !== null) {
                    $currCol = $fxMeta['currency_column'];
                    $inCents = $fxMeta['in_cents'];
                    $decimals = $fxMeta['decimals'];

                    if ($fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative && $fxContext->hasMissingRates() && $currCol !== null) {
                        $results[$colKey][$idx] = self::executeKeepNativeFxAggregate($query, $compiledTarget, $currCol, $sqlFn, $fxContext, $inCents, $decimals);

                        continue;
                    }

                    if ($currCol !== null && self::needsChunkedFxFallback($fxContext, $currCol, $inCents)) {
                        $accum = self::executeChunkedFxAggregate($query, $compiledTarget, $currCol, $fxContext, $inCents, $decimals);
                        $raw = match ($sqlFn) {
                            'AVG' => $accum['avg'],
                            'MIN' => $accum['min'],
                            'MAX' => $accum['max'],
                            default => $accum['sum'],
                        };
                        $results[$colKey][$idx] = self::normalizeFxAggregate($raw, $inCents, $decimals, $sqlFn, $fxContext->reportingCurrency);

                        continue;
                    }

                    $compiledTarget = FxSqlCompiler::compileConvertedExpression(
                        $query,
                        $compiledTarget,
                        $currCol,
                        $fxContext,
                        $inCents,
                        $fxContext->dateColumn,
                        $fxMeta['fixed_currency'],
                    );
                } elseif ($summarizer->isGroupByCurrency()) {
                    $component = $column->getComponent();
                    $currencyCol = $component instanceof MoneyCell ? $component->getCurrencyColumn() : null;

                    if ($currencyCol !== null) {
                        $groupedByCurrencyCol[$currencyCol][] = [
                            'colKey' => $colKey,
                            'idx' => $idx,
                            'sqlFn' => $sqlFn,
                            'targetSql' => $compiledTarget->sql,
                            'bindings' => $compiledTarget->bindings,
                        ];

                        continue;
                    }
                }

                $alias = "tabula_sum_{$scalarIndex}";
                $scalarExpressions[] = "{$sqlFn}({$compiledTarget->sql}) AS {$grammar->wrap($alias)}";
                array_push($scalarBindings, ...$compiledTarget->bindings);
                $scalarMeta[$alias] = [
                    'colKey' => $colKey,
                    'idx' => $idx,
                    'column' => $column,
                    'summarizer' => $summarizer,
                    'sqlFn' => $sqlFn,
                    'fxMeta' => $fxMeta,
                ];
                $scalarIndex++;
            }
        }

        if ($scalarExpressions !== []) {
            $row = (clone $base)->selectRaw(implode(', ', $scalarExpressions), $scalarBindings)->first();

            foreach ($scalarMeta as $alias => $meta) {
                $rawVal = $row?->{$alias} ?? null;

                if ($meta['fxMeta'] !== null && $fxContext !== null) {
                    $val = self::normalizeFxAggregate(
                        $rawVal,
                        $meta['fxMeta']['in_cents'],
                        $meta['fxMeta']['decimals'],
                        $meta['sqlFn'],
                        $fxContext->reportingCurrency,
                    );
                } else {
                    $val = self::normalizeNumeric($rawVal);

                    if ($meta['summarizer']->isGroupByCurrency()) {
                        $component = $meta['column']->getComponent();
                        $currency = $component instanceof MoneyCell ? $component->getCurrency() : 'USD';
                        $val = $val === null ? [] : [$currency => $val];
                    }
                }

                $results[$meta['colKey']][$meta['idx']] = $val;
            }
        }

        foreach ($groupedByCurrencyCol as $currencyCol => $items) {
            $qualifiedCurrency = $query->getModel()->qualifyColumn($currencyCol);
            $wrappedCurrency = $grammar->wrap($qualifiedCurrency);
            $selects = ["{$wrappedCurrency} AS tabula_currency"];
            $groupBindings = [];

            foreach ($items as $itemIdx => $item) {
                $alias = "tabula_gsum_{$itemIdx}";
                $selects[] = "{$item['sqlFn']}({$item['targetSql']}) AS {$grammar->wrap($alias)}";
                array_push($groupBindings, ...$item['bindings']);
                $results[$item['colKey']][$item['idx']] = [];
            }

            $rows = (clone $base)
                ->selectRaw(implode(', ', $selects), $groupBindings)
                ->groupBy($qualifiedCurrency)
                ->get();

            foreach ($rows as $row) {
                $currency = $row->tabula_currency ?? null;
                $currencyKey = $currency !== null && $currency !== '' ? (string) $currency : 'UNKNOWN';

                foreach ($items as $itemIdx => $item) {
                    $alias = "tabula_gsum_{$itemIdx}";
                    $val = self::normalizeNumeric($row->{$alias} ?? null);

                    if ($val !== null) {
                        $results[$item['colKey']][$item['idx']][$currencyKey] = $val;
                    }
                }
            }
        }

        return $results;
    }

    /**
     * Execute batched selection summaries across Eloquent query definitions.
     *
     * @param  EloquentBuilder<Model>  $query
     * @param  array<string, list<Summarizer>>  $definitions
     * @param  array<string, Column<mixed>>  $columnsByKey
     * @return array<string, list<array<string, mixed>>>
     */
    public static function executeSelectionSummaries(
        EloquentBuilder $query,
        array $definitions,
        bool $isEmpty = false,
        ?FxExecutionContext $fxContext = null,
        array $columnsByKey = [],
    ): array {
        if ($definitions === []) {
            return [];
        }

        $output = [];

        if ($isEmpty) {
            foreach ($definitions as $columnKey => $summarizers) {
                $colObj = $columnsByKey[$columnKey] ?? null;
                $fxMeta = $colObj !== null ? self::resolveMoneyColumnMeta($colObj, $fxContext) : null;
                $output[$columnKey] = [];

                foreach ($summarizers as $summarizer) {
                    $isCount = $summarizer instanceof Count;
                    $entry = [
                        'key' => $summarizer->getKey(),
                        'label' => $summarizer->getLabel(),
                        'value' => $isCount ? 0 : null,
                        'scope' => SummaryScope::Filtered->value,
                    ];

                    if (! $isCount && $fxMeta !== null && $fxContext !== null && $fxContext->reportingCurrency !== null) {
                        $entry['currency'] = $fxContext->reportingCurrency;
                        $entry['fx_normalized'] = true;
                    }

                    $output[$columnKey][] = $entry;
                }
            }

            return $output;
        }

        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();

        $sqlExpressions = [];
        $sqlBindings = [];
        $sqlMeta = [];
        $groupedByCurrencyCol = [];
        $index = 0;

        foreach ($definitions as $columnKey => $summarizers) {
            $output[$columnKey] = [];
            $colObj = $columnsByKey[$columnKey] ?? null;

            foreach ($summarizers as $pos => $summarizer) {
                if ($summarizer instanceof CustomSummary) {
                    $val = ($summarizer->getResolver())(clone $query, $columnKey);
                    $output[$columnKey][$pos] = [
                        'key' => $summarizer->getKey(),
                        'label' => $summarizer->getLabel(),
                        'value' => $val,
                        'scope' => SummaryScope::Filtered->value,
                    ];

                    continue;
                }

                $sqlFn = self::resolveSqlFunction($summarizer);

                if ($sqlFn === null) {
                    continue;
                }

                $isCount = $summarizer instanceof Count;

                if ($colObj instanceof FormulaColumn && ! $isCount) {
                    $compiledFormula = $colObj->compileForQuery($query);

                    if ($compiledFormula === null) {
                        continue;
                    }

                    $compiledTarget = new CompiledSqlFormula("({$compiledFormula->sql})", $compiledFormula->bindings);
                } else {
                    $compiledTarget = self::resolveTargetSqlCompiled($query, $colObj, $columnKey, $isCount);
                }

                $fxMeta = ! $isCount ? self::resolveMoneyColumnMeta($colObj, $fxContext) : null;

                if ($fxMeta !== null && $fxContext !== null) {
                    $currCol = $fxMeta['currency_column'];
                    $inCents = $fxMeta['in_cents'];
                    $decimals = $fxMeta['decimals'];

                    if ($fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative && $fxContext->hasMissingRates() && $currCol !== null) {
                        $map = self::executeKeepNativeFxAggregate($query, $compiledTarget, $currCol, $sqlFn, $fxContext, $inCents, $decimals);
                        $entry = [
                            'key' => $summarizer->getKey(),
                            'label' => $summarizer->getLabel(),
                            'value' => $map,
                            'scope' => SummaryScope::Filtered->value,
                            'fx_normalized' => false,
                        ];

                        if ($fxContext->getUnconvertibleCount() > 0) {
                            $entry['unconvertible_count'] = $fxContext->getUnconvertibleCount();
                        }

                        $output[$columnKey][$pos] = $entry;

                        continue;
                    }

                    if ($currCol !== null && self::needsChunkedFxFallback($fxContext, $currCol, $inCents)) {
                        $accum = self::executeChunkedFxAggregate($query, $compiledTarget, $currCol, $fxContext, $inCents, $decimals);
                        $raw = match ($sqlFn) {
                            'AVG' => $accum['avg'],
                            'MIN' => $accum['min'],
                            'MAX' => $accum['max'],
                            default => $accum['sum'],
                        };
                        $entry = [
                            'key' => $summarizer->getKey(),
                            'label' => $summarizer->getLabel(),
                            'value' => self::normalizeFxAggregate($raw, $inCents, $decimals, $sqlFn, $fxContext->reportingCurrency),
                            'scope' => SummaryScope::Filtered->value,
                            'currency' => $fxContext->reportingCurrency,
                            'fx_normalized' => true,
                        ];

                        if ($accum['unconvertible_count'] > 0) {
                            $entry['unconvertible_count'] = $accum['unconvertible_count'];
                        }

                        $output[$columnKey][$pos] = $entry;

                        continue;
                    }

                    $compiledTarget = FxSqlCompiler::compileConvertedExpression(
                        $query,
                        $compiledTarget,
                        $currCol,
                        $fxContext,
                        $inCents,
                        $fxContext->dateColumn,
                        $fxMeta['fixed_currency'],
                    );
                } elseif ($summarizer->isGroupByCurrency()) {
                    $component = $colObj?->getComponent();
                    $currencyCol = $component instanceof MoneyCell ? $component->getCurrencyColumn() : null;

                    if ($currencyCol !== null) {
                        $groupedByCurrencyCol[$currencyCol][] = [
                            'colKey' => $columnKey,
                            'pos' => $pos,
                            'sqlFn' => $sqlFn,
                            'targetSql' => $compiledTarget->sql,
                            'bindings' => $compiledTarget->bindings,
                            'summarizer' => $summarizer,
                        ];

                        continue;
                    }
                }

                $alias = "tabula_sel_sum_{$index}";
                $sqlExpressions[] = "{$sqlFn}({$compiledTarget->sql}) AS {$grammar->wrap($alias)}";
                array_push($sqlBindings, ...$compiledTarget->bindings);
                $sqlMeta[$alias] = [$columnKey, $pos, $summarizer, $colObj, $sqlFn, $fxMeta];
                $index++;
            }
        }

        if ($sqlExpressions !== []) {
            $row = (clone $base)->selectRaw(implode(', ', $sqlExpressions), $sqlBindings)->first();

            foreach ($sqlMeta as $alias => [$columnKey, $pos, $summarizer, $colObj, $sqlFn, $fxMeta]) {
                $rawVal = $row?->{$alias} ?? null;

                if ($fxMeta !== null && $fxContext !== null) {
                    $val = self::normalizeFxAggregate(
                        $rawVal,
                        $fxMeta['in_cents'],
                        $fxMeta['decimals'],
                        $sqlFn,
                        $fxContext->reportingCurrency,
                    );
                    $entry = [
                        'key' => $summarizer->getKey(),
                        'label' => $summarizer->getLabel(),
                        'value' => $val,
                        'scope' => SummaryScope::Filtered->value,
                        'currency' => $fxContext->reportingCurrency,
                        'fx_normalized' => true,
                    ];

                    if ($fxContext->getUnconvertibleCount() > 0) {
                        $entry['unconvertible_count'] = $fxContext->getUnconvertibleCount();
                    }

                    $output[$columnKey][$pos] = $entry;

                    continue;
                }

                $val = self::normalizeNumeric($rawVal);

                if ($summarizer->isGroupByCurrency()) {
                    $component = $colObj?->getComponent();
                    $currency = $component instanceof MoneyCell ? $component->getCurrency() : 'USD';
                    $val = $val === null ? [] : [$currency => $val];
                }

                $output[$columnKey][$pos] = [
                    'key' => $summarizer->getKey(),
                    'label' => $summarizer->getLabel(),
                    'value' => $val,
                    'scope' => SummaryScope::Filtered->value,
                ];
            }
        }

        foreach ($groupedByCurrencyCol as $currencyCol => $items) {
            $qualifiedCurrency = $query->getModel()->qualifyColumn($currencyCol);
            $wrappedCurrency = $grammar->wrap($qualifiedCurrency);
            $selects = ["{$wrappedCurrency} AS tabula_sel_currency"];
            $groupBindings = [];

            foreach ($items as $itemIdx => $item) {
                $alias = "tabula_sel_gsum_{$itemIdx}";
                $selects[] = "{$item['sqlFn']}({$item['targetSql']}) AS {$grammar->wrap($alias)}";
                array_push($groupBindings, ...$item['bindings']);
                $output[$item['colKey']][$item['pos']] = [
                    'key' => $item['summarizer']->getKey(),
                    'label' => $item['summarizer']->getLabel(),
                    'value' => [],
                    'scope' => SummaryScope::Filtered->value,
                ];
            }

            $rows = (clone $base)
                ->selectRaw(implode(', ', $selects), $groupBindings)
                ->groupBy($qualifiedCurrency)
                ->get();

            foreach ($rows as $row) {
                $currency = $row->tabula_sel_currency ?? null;
                $currencyKey = $currency !== null && $currency !== '' ? (string) $currency : 'UNKNOWN';

                foreach ($items as $itemIdx => $item) {
                    $alias = "tabula_sel_gsum_{$itemIdx}";
                    $val = self::normalizeNumeric($row->{$alias} ?? null);

                    if ($val !== null) {
                        $output[$item['colKey']][$item['pos']]['value'][$currencyKey] = $val;
                    }
                }
            }
        }

        foreach ($output as $columnKey => $entries) {
            ksort($entries);
            $output[$columnKey] = array_values($entries);
        }

        return $output;
    }

    public static function normalizeNumeric(mixed $value): int|float|null
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return str_contains($value, '.') ? (float) $value : (int) $value;
        }

        return null;
    }

    public static function normalizeChartNumber(mixed $value): int|float
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return fmod($value, 1.0) === 0.0 ? (int) $value : $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return str_contains($value, '.') ? (float) $value : (int) $value;
        }

        return 0;
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    private static function grammarFor(EloquentBuilder|QueryBuilder $query): Grammar
    {
        return $query instanceof EloquentBuilder
            ? $query->getQuery()->getGrammar()
            : $query->getGrammar();
    }
}
