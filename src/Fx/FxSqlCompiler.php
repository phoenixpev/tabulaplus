<?php

declare(strict_types=1);

namespace Tabula\Fx;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;
use Tabula\Enums\DateBucket;
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Enums\FxRateMode;
use Tabula\Exceptions\FxRateUnavailableException;
use Tabula\Formulas\CompiledSqlFormula;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Support\JsonPathSql;

/**
 * Compiles portable, parameterized SQL CASE WHEN expressions for FX normalization,
 * and provides bounded chunked PHP fallback planning/accumulation for large transaction_date pair sets.
 */
final class FxSqlCompiler
{
    /**
     * Build an execution plan selecting SQL CASE pushdown (<= sqlCasePairThreshold)
     * or bounded chunked PHP accumulation (above threshold, capped at maxDistinctRatePairs / maxInMemoryRows).
     *
     * @return array{
     *     strategy: 'sql_case'|'chunked_php',
     *     pair_count: int,
     *     sql_case_pair_threshold: int,
     *     max_distinct_rate_pairs: int,
     *     max_in_memory_rows: int,
     *     pair_limit_exceeded: bool,
     *     reason: string|null,
     * }
     */
    public static function buildExecutionPlan(FxExecutionContext $context, int $distinctPairCount): array
    {
        $pairCount = max(0, $distinctPairCount);

        if (! $context->active || $context->rateMode !== FxRateMode::TransactionDate) {
            return [
                'strategy' => 'sql_case',
                'pair_count' => $pairCount,
                'sql_case_pair_threshold' => $context->sqlCasePairThreshold,
                'max_distinct_rate_pairs' => $context->maxDistinctRatePairs,
                'max_in_memory_rows' => $context->maxInMemoryRows,
                'pair_limit_exceeded' => false,
                'reason' => null,
            ];
        }

        if ($pairCount > $context->maxDistinctRatePairs) {
            if ($context->fallbackBehavior === FxFallbackBehavior::Fail) {
                throw FxRateUnavailableException::pairLimitExceeded(
                    $pairCount,
                    $context->maxDistinctRatePairs,
                    $context->reportingCurrency,
                );
            }

            return [
                'strategy' => 'chunked_php',
                'pair_count' => $pairCount,
                'sql_case_pair_threshold' => $context->sqlCasePairThreshold,
                'max_distinct_rate_pairs' => $context->maxDistinctRatePairs,
                'max_in_memory_rows' => $context->maxInMemoryRows,
                'pair_limit_exceeded' => true,
                'reason' => 'max_distinct_rate_pairs_exceeded',
            ];
        }

        if ($pairCount > $context->sqlCasePairThreshold) {
            return [
                'strategy' => 'chunked_php',
                'pair_count' => $pairCount,
                'sql_case_pair_threshold' => $context->sqlCasePairThreshold,
                'max_distinct_rate_pairs' => $context->maxDistinctRatePairs,
                'max_in_memory_rows' => $context->maxInMemoryRows,
                'pair_limit_exceeded' => false,
                'reason' => 'sql_case_pair_threshold_exceeded',
            ];
        }

        return [
            'strategy' => 'sql_case',
            'pair_count' => $pairCount,
            'sql_case_pair_threshold' => $context->sqlCasePairThreshold,
            'max_distinct_rate_pairs' => $context->maxDistinctRatePairs,
            'max_in_memory_rows' => $context->maxInMemoryRows,
            'pair_limit_exceeded' => false,
            'reason' => null,
        ];
    }

    public static function shouldUseChunkedFallback(FxExecutionContext $context, int $distinctPairCount): bool
    {
        return self::buildExecutionPlan($context, $distinctPairCount)['strategy'] === 'chunked_php';
    }

    public static function assertRowLimit(int $processedRows, FxExecutionContext $context): void
    {
        if ($processedRows > $context->maxInMemoryRows) {
            throw FxRateUnavailableException::rowLimitExceeded($context->maxInMemoryRows, $context->reportingCurrency);
        }
    }

    /**
     * Compile a parameterized SQL expression converting an amount expression to the active reporting currency.
     *
     * Factors the amount expression outside the CASE WHEN multiplier so amount bindings are emitted only once.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function compileConvertedExpression(
        EloquentBuilder|QueryBuilder $query,
        CompiledSqlFormula|string $amountSql,
        ?string $currencyColumn,
        FxExecutionContext $context,
        bool $inCents = true,
        ?string $dateColumn = null,
        ?string $fixedCurrency = null,
    ): CompiledSqlFormula {
        $amount = $amountSql instanceof CompiledSqlFormula
            ? $amountSql
            : new CompiledSqlFormula($amountSql);

        if (! $context->active || $context->reportingCurrency === null) {
            return $amount;
        }

        $reportingCurrency = $context->reportingCurrency;
        $numericCast = self::numericCastExpression($query);

        if ($currencyColumn === null || trim($currencyColumn) === '') {
            if ($fixedCurrency === null || trim($fixedCurrency) === '') {
                return new CompiledSqlFormula('NULL');
            }

            $normFixed = FxRateKey::normalizeCurrency($fixedCurrency);

            if ($normFixed === $reportingCurrency) {
                return $amount;
            }

            $multiplier = $context->multiplierFor($normFixed, null, $inCents);

            if ($multiplier === null) {
                return new CompiledSqlFormula('NULL');
            }

            return new CompiledSqlFormula(
                "({$amount->sql}) * {$numericCast}",
                [...$amount->bindings, $multiplier],
            );
        }

        $normCurrencySql = self::normalizedCurrencyExpression($query, $currencyColumn);

        if ($context->rateMode === FxRateMode::TransactionDate && $dateColumn !== null && trim($dateColumn) !== '') {
            $datedMultipliers = $context->datedMultipliers($inCents);

            if (self::shouldUseChunkedFallback($context, count($datedMultipliers))) {
                throw new LogicException(
                    'Cannot compile SQL CASE expression above sql_case_pair_threshold; use FxSqlCompiler::accumulateChunked().',
                );
            }

            $daySql = self::dateDayExpression($query, $dateColumn);
            $whenClauses = ['WHEN '.$normCurrencySql.' = ? THEN 1'];
            $bindings = [...$amount->bindings, $reportingCurrency];

            foreach ($datedMultipliers as $entry) {
                if ($entry['currency'] === $reportingCurrency) {
                    continue;
                }

                if ($entry['date'] === null) {
                    $whenClauses[] = "WHEN {$normCurrencySql} = ? AND {$daySql} IS NULL THEN {$numericCast}";
                    $bindings[] = $entry['currency'];
                    $bindings[] = $entry['multiplier'];
                } else {
                    $whenClauses[] = "WHEN {$normCurrencySql} = ? AND {$daySql} = ? THEN {$numericCast}";
                    $bindings[] = $entry['currency'];
                    $bindings[] = $entry['date'];
                    $bindings[] = $entry['multiplier'];
                }
            }

            $caseSql = 'CASE '.implode(' ', $whenClauses).' ELSE NULL END';

            return new CompiledSqlFormula("({$amount->sql}) * ({$caseSql})", $bindings);
        }

        $spotMultipliers = $context->spotMultipliers($inCents);
        $whenClauses = ['WHEN '.$normCurrencySql.' = ? THEN 1'];
        $bindings = [...$amount->bindings, $reportingCurrency];

        foreach ($spotMultipliers as $currency => $multiplier) {
            if ($currency === $reportingCurrency) {
                continue;
            }

            $whenClauses[] = "WHEN {$normCurrencySql} = ? THEN {$numericCast}";
            $bindings[] = $currency;
            $bindings[] = $multiplier;
        }

        $caseSql = 'CASE '.implode(' ', $whenClauses).' ELSE NULL END';

        return new CompiledSqlFormula("({$amount->sql}) * ({$caseSql})", $bindings);
    }

    /**
     * Compile a NULL-safe SQL aggregate counting non-null amounts whose currency/date lacks a rate.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function compileUnconvertibleCountExpression(
        EloquentBuilder|QueryBuilder $query,
        CompiledSqlFormula|string $amountSql,
        ?string $currencyColumn,
        FxExecutionContext $context,
        ?string $dateColumn = null,
    ): CompiledSqlFormula {
        $amount = $amountSql instanceof CompiledSqlFormula
            ? $amountSql
            : new CompiledSqlFormula($amountSql);

        if (! $context->active || $context->reportingCurrency === null) {
            return new CompiledSqlFormula('0');
        }

        if ($currencyColumn === null || trim($currencyColumn) === '') {
            return new CompiledSqlFormula(
                "COALESCE(SUM(CASE WHEN ({$amount->sql}) IS NULL THEN 0 ELSE 1 END), 0)",
                $amount->bindings,
            );
        }

        $reportingCurrency = $context->reportingCurrency;
        $normCurrencySql = self::normalizedCurrencyExpression($query, $currencyColumn);
        $whenClauses = [
            "WHEN ({$amount->sql}) IS NULL THEN 0",
            "WHEN {$normCurrencySql} = ? THEN 0",
        ];
        $bindings = [...$amount->bindings, $reportingCurrency];

        if ($context->rateMode === FxRateMode::TransactionDate && $dateColumn !== null && trim($dateColumn) !== '') {
            $datedMultipliers = $context->datedMultipliers();

            if (self::shouldUseChunkedFallback($context, count($datedMultipliers))) {
                throw new LogicException(
                    'Cannot compile SQL CASE unconvertible expression above sql_case_pair_threshold; use FxSqlCompiler::accumulateChunked().',
                );
            }

            $daySql = self::dateDayExpression($query, $dateColumn);

            foreach ($datedMultipliers as $entry) {
                if ($entry['currency'] === $reportingCurrency) {
                    continue;
                }

                if ($entry['date'] === null) {
                    $whenClauses[] = "WHEN {$normCurrencySql} = ? AND {$daySql} IS NULL THEN 0";
                    $bindings[] = $entry['currency'];
                } else {
                    $whenClauses[] = "WHEN {$normCurrencySql} = ? AND {$daySql} = ? THEN 0";
                    $bindings[] = $entry['currency'];
                    $bindings[] = $entry['date'];
                }
            }
        } else {
            foreach ($context->spotMultipliers() as $currency => $unusedMultiplier) {
                if ($currency === $reportingCurrency) {
                    continue;
                }

                $whenClauses[] = "WHEN {$normCurrencySql} = ? THEN 0";
                $bindings[] = $currency;
            }
        }

        return new CompiledSqlFormula(
            'COALESCE(SUM(CASE '.implode(' ', $whenClauses).' ELSE 1 END), 0)',
            $bindings,
        );
    }

    /**
     * Discover distinct non-empty uppercase currency codes in a single bounded query.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return array{currencies: list<string>, truncated: bool}
     */
    public static function discoverDistinctCurrencies(
        EloquentBuilder|QueryBuilder $query,
        string $currencyColumn,
        int $limit = 200,
    ): array {
        $cap = max(1, $limit);
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $wrappedCurrency = self::wrapCurrencyColumn($query, $currencyColumn);
        $normCurrency = "UPPER(TRIM({$wrappedCurrency}))";
        $alias = $base->getGrammar()->wrap('tabula_fx_currency');

        $rows = $base
            ->selectRaw("{$normCurrency} AS {$alias}")
            ->whereRaw("{$wrappedCurrency} IS NOT NULL")
            ->distinct()
            ->orderByRaw($normCurrency)
            ->limit($cap + 1)
            ->get();

        $truncated = $rows->count() > $cap;
        $currencies = [];

        foreach ($rows->take($cap) as $row) {
            $value = data_get($row, 'tabula_fx_currency');

            if (! is_string($value)) {
                continue;
            }

            $normalized = FxRateKey::normalizeCurrency($value);

            if ($normalized !== '') {
                $currencies[$normalized] = $normalized;
            }
        }

        ksort($currencies);

        return [
            'currencies' => array_values($currencies),
            'truncated' => $truncated,
        ];
    }

    /**
     * Discover distinct (currency, day) pairs in a single bounded query.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return array{pairs: list<array{currency: string, date: string|null}>, truncated: bool}
     */
    public static function discoverDistinctCurrencyDatePairs(
        EloquentBuilder|QueryBuilder $query,
        string $currencyColumn,
        string $dateColumn,
        int $limit = 500,
    ): array {
        $cap = max(1, $limit);
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $wrappedCurrency = self::wrapCurrencyColumn($query, $currencyColumn);
        $normCurrency = "UPPER(TRIM({$wrappedCurrency}))";
        $daySql = self::dateDayExpression($query, $dateColumn);
        $currencyAlias = $base->getGrammar()->wrap('tabula_fx_currency');
        $dateAlias = $base->getGrammar()->wrap('tabula_fx_date');

        $rows = $base
            ->selectRaw("{$normCurrency} AS {$currencyAlias}, {$daySql} AS {$dateAlias}")
            ->whereRaw("{$wrappedCurrency} IS NOT NULL")
            ->distinct()
            ->orderByRaw("{$normCurrency}, {$daySql}")
            ->limit($cap + 1)
            ->get();

        $truncated = $rows->count() > $cap;
        $pairs = [];

        foreach ($rows->take($cap) as $row) {
            $rawCurrency = data_get($row, 'tabula_fx_currency');

            if (! is_string($rawCurrency)) {
                continue;
            }

            $currency = FxRateKey::normalizeCurrency($rawCurrency);

            if ($currency === '') {
                continue;
            }

            $rawDate = data_get($row, 'tabula_fx_date');
            $date = is_string($rawDate) && trim($rawDate) !== '' ? trim($rawDate) : null;
            $pairs["{$currency}|".($date ?? '')] = [
                'currency' => $currency,
                'date' => $date,
            ];
        }

        ksort($pairs);

        return [
            'pairs' => array_values($pairs),
            'truncated' => $truncated,
        ];
    }

    /**
     * Bounded exact PHP accumulation fallback for transaction_date sets exceeding sql_case_pair_threshold.
     *
     * @param  iterable<iterable<mixed>>  $chunks
     * @param  callable(mixed): array{amount: int|float|string|null, currency: string|null, date: string|null}  $rowExtractor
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
    public static function accumulateChunked(
        iterable $chunks,
        callable $rowExtractor,
        FxExecutionContext $context,
        bool $inCents = true,
        ?int $decimals = null,
    ): array {
        $processedRows = 0;
        $count = 0;
        $sum = '0';
        $min = null;
        $max = null;
        $unconvertibleCount = 0;
        $nativeSums = [];
        $targetScale = $inCents ? 0 : max(0, $decimals ?? 2);

        foreach ($chunks as $chunk) {
            foreach ($chunk as $row) {
                $processedRows++;
                self::assertRowLimit($processedRows, $context);

                $extracted = $rowExtractor($row);
                $amount = $extracted['amount'];

                if ($amount === null) {
                    continue;
                }

                $currency = FxRateKey::normalizeCurrency((string) ($extracted['currency'] ?? ''));
                $date = $extracted['date'] !== null && trim($extracted['date']) !== '' ? trim($extracted['date']) : null;
                $quote = $currency !== '' ? $context->quoteForDate($currency, $date) : null;

                if ($quote === null || $context->reportingCurrency === null) {
                    $context->recordMissingPair($currency !== '' ? $currency : 'UNKNOWN', $context->reportingCurrency);
                    $context->recordUnconvertible();
                    $unconvertibleCount++;

                    if ($context->fallbackBehavior === FxFallbackBehavior::Fail) {
                        $context->assertNoMissingRatesIfFailMode();
                    }

                    if ($context->fallbackBehavior === FxFallbackBehavior::KeepNative) {
                        $nativeKey = $currency !== '' ? $currency : 'UNKNOWN';
                        $nativeSums[$nativeKey] = FxDecimalMath::add($nativeSums[$nativeKey] ?? '0', $amount);
                    }

                    continue;
                }

                $converted = $context->converter->convertDecimal(
                    $amount,
                    $currency,
                    $context->reportingCurrency,
                    $quote->rate,
                    $inCents,
                    $decimals,
                );

                if ($converted === null) {
                    continue;
                }

                $count++;
                $sum = FxDecimalMath::add($sum, $converted);

                if ($min === null || FxDecimalMath::compare($converted, $min) < 0) {
                    $min = $converted;
                }

                if ($max === null || FxDecimalMath::compare($converted, $max) > 0) {
                    $max = $converted;
                }
            }
        }

        if ($context->fallbackBehavior === FxFallbackBehavior::KeepNative && $count > 0 && $context->reportingCurrency !== null) {
            $nativeSums[$context->reportingCurrency] = FxDecimalMath::add(
                $nativeSums[$context->reportingCurrency] ?? '0',
                $sum,
            );
        }

        ksort($nativeSums);

        return [
            'count' => $count,
            'sum' => $count > 0 ? $sum : null,
            'avg' => $count > 0 ? FxDecimalMath::div($sum, $count, $targetScale) : null,
            'min' => $min,
            'max' => $max,
            'unconvertible_count' => $unconvertibleCount,
            'native_sums' => $nativeSums,
            'processed_rows' => $processedRows,
        ];
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function wrapCurrencyColumn(EloquentBuilder|QueryBuilder $query, string $column): string
    {
        return JsonPathSql::isJsonPath($column)
            ? JsonPathSql::extract($query, $column, 'text')
            : SqlSummaryCompiler::wrapColumn($query, $column);
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function normalizedCurrencyExpression(EloquentBuilder|QueryBuilder $query, string $column): string
    {
        return 'UPPER(TRIM('.self::wrapCurrencyColumn($query, $column).'))';
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function dateDayExpression(EloquentBuilder|QueryBuilder $query, string $dateColumn): string
    {
        $wrappedDate = JsonPathSql::isJsonPath($dateColumn)
            ? JsonPathSql::extract($query, $dateColumn, 'text')
            : SqlSummaryCompiler::wrapColumn($query, $dateColumn);
        $driver = $query->getConnection()->getDriverName();

        return DateBucket::Day->sqlExpression($driver, $wrappedDate);
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    private static function numericCastExpression(EloquentBuilder|QueryBuilder $query): string
    {
        $driver = $query->getConnection()->getDriverName();

        return match ($driver) {
            'pgsql' => 'CAST(? AS NUMERIC)',
            'mysql', 'mariadb' => 'CAST(? AS DECIMAL(28, 12))',
            default => 'CAST(? AS REAL)',
        };
    }
}
