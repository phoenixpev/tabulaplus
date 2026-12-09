<?php

declare(strict_types=1);

namespace Tabula\Query;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\Grammars\Grammar;
use Tabula\Ai\DTO\AiColumnDistribution;
use Tabula\Ai\DTO\AiColumnProfileSpec;
use Tabula\Ai\DTO\AiDistributionProfile;
use Tabula\Support\JsonPathSql;
use Throwable;

/**
 * Compiles portable, bounded SQL aggregate & quantile profiling passes across SQLite, MySQL, MariaDB, and PostgreSQL.
 *
 * @internal
 */
final class SqlOutlierProfileCompiler
{
    public const int MAX_QUANTILE_COLUMNS = 5;

    public const int MAX_ENUM_COLUMNS = 4;

    public const int MAX_ENUM_OPTIONS = 15;

    public const int MAX_CROSS_NULL_PAIRS = 6;

    public const int MAX_CROSS_NULL_VALUES = 3;

    /** @var list<float> */
    private const array QUANTILES = [0.05, 0.25, 0.50, 0.75, 0.95];

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  list<AiColumnProfileSpec>  $columnSpecs
     * @param  list<array{enum_key: string, enum_attribute: string, enum_values: list<string>, target_key: string, target_attribute: string}>  $crossNullPairs
     */
    public static function compileAndExecute(
        EloquentBuilder|QueryBuilder $query,
        TableQueryContext $context,
        array $columnSpecs,
        array $crossNullPairs,
        int $rowScanCap,
        float $sigmaThreshold,
        ?int $maxExecutionMs = null,
    ): AiDistributionProfile {
        $connection = $query->getConnection();
        $effectiveGuardrails = (clone $context->config->resolveGuardrails())->maxExecutionMs($maxExecutionMs);

        return $effectiveGuardrails->runWithTimeout(
            $connection,
            static fn (): AiDistributionProfile => self::executePasses(
                query: $query,
                context: $context,
                columnSpecs: $columnSpecs,
                crossNullPairs: $crossNullPairs,
                rowScanCap: max(1, $rowScanCap),
                sigmaThreshold: $sigmaThreshold,
            ),
            $context->table::class,
        );
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  list<AiColumnProfileSpec>  $columnSpecs
     * @param  list<array{enum_key: string, enum_attribute: string, enum_values: list<string>, target_key: string, target_attribute: string}>  $crossNullPairs
     */
    private static function executePasses(
        EloquentBuilder|QueryBuilder $query,
        TableQueryContext $context,
        array $columnSpecs,
        array $crossNullPairs,
        int $rowScanCap,
        float $sigmaThreshold,
    ): AiDistributionProfile {
        $driver = $query->getConnection()->getDriverName();
        $plan = self::prepareExecutionPlan($query, $columnSpecs, $driver);
        $base = $plan['base'];
        $effectiveSpecs = $plan['specs'];
        $exprByIndex = $plan['exprByIndex'];
        $specByKey = $plan['specByKey'];
        $isSubqueryWrapped = $plan['isSubqueryWrapped'];
        $projected = $plan['projected'];
        $skippedKeys = $plan['skippedKeys'];

        $grammar = $base->getGrammar();
        $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
        $nowUtc = ($context->state->now !== '' ? CarbonImmutable::parse($context->state->now, 'UTC') : CarbonImmutable::now('UTC'))
            ->utc()
            ->toDateTimeString();

        // Pass 1: Total rows + per-column scalar aggregates in 1 query.
        $pass1Selects = ["COUNT(*) AS {$grammar->wrap('tabula_prof_total')}"];
        $pass1Bindings = [];

        foreach ($effectiveSpecs as $idx => $spec) {
            $expr = $exprByIndex[$idx];
            $nnAlias = $grammar->wrap("c{$idx}_nn");
            $nullAlias = $grammar->wrap("c{$idx}_null");

            $pass1Selects[] = "COUNT({$expr}) AS {$nnAlias}";
            $pass1Selects[] = "SUM(CASE WHEN {$expr} IS NULL THEN 1 ELSE 0 END) AS {$nullAlias}";

            if ($spec->kind === 'numeric' || $spec->kind === 'money') {
                $floatCast = self::floatCastSql($driver, $expr);
                $pass1Selects[] = "MIN({$expr}) AS {$grammar->wrap("c{$idx}_min")}";
                $pass1Selects[] = "MAX({$expr}) AS {$grammar->wrap("c{$idx}_max")}";
                $pass1Selects[] = "AVG({$floatCast}) AS {$grammar->wrap("c{$idx}_avg")}";
                $pass1Selects[] = "SUM({$floatCast} * {$floatCast}) AS {$grammar->wrap("c{$idx}_sumsq")}";
                $pass1Selects[] = "SUM(CASE WHEN {$expr} = 0 THEN 1 ELSE 0 END) AS {$grammar->wrap("c{$idx}_zero")}";
                $pass1Selects[] = "SUM(CASE WHEN {$expr} < 0 THEN 1 ELSE 0 END) AS {$grammar->wrap("c{$idx}_neg")}";
            } elseif ($spec->kind === 'date') {
                $pass1Selects[] = "MIN({$expr}) AS {$grammar->wrap("c{$idx}_min")}";
                $pass1Selects[] = "MAX({$expr}) AS {$grammar->wrap("c{$idx}_max")}";
                $pass1Selects[] = "SUM(CASE WHEN {$expr} > ? THEN 1 ELSE 0 END) AS {$grammar->wrap("c{$idx}_future")}";
                $pass1Bindings[] = $nowUtc;
            } elseif ($spec->kind === 'string') {
                $trimTarget = $driver === 'pgsql' ? "CAST({$expr} AS TEXT)" : $expr;
                $pass1Selects[] = "SUM(CASE WHEN {$expr} IS NOT NULL AND TRIM({$trimTarget}) = '' THEN 1 ELSE 0 END) AS {$grammar->wrap("c{$idx}_empty")}";
            } elseif ($spec->kind === 'boolean') {
                $trueCond = $driver === 'pgsql' ? "{$expr} IS TRUE" : "{$expr} = 1";
                $pass1Selects[] = "SUM(CASE WHEN {$trueCond} THEN 1 ELSE 0 END) AS {$grammar->wrap("c{$idx}_true")}";
            }
        }

        $pass1Row = (clone $base)->selectRaw(implode(', ', $pass1Selects), $pass1Bindings)->first();
        $totalRows = $pass1Row !== null ? (int) ($pass1Row->tabula_prof_total ?? 0) : 0;

        if ($totalRows === 0) {
            return new AiDistributionProfile(
                totalRows: 0,
                profiledRows: 0,
                truncated: false,
                profileSource: 'sql',
                columns: self::buildEmptyDistributions($effectiveSpecs),
                crossColumnNullAnomalies: [],
            );
        }

        $truncated = $totalRows > $rowScanCap;
        $colStats = [];
        $quantileIndices = [];

        foreach ($effectiveSpecs as $idx => $spec) {
            $nn = (int) ($pass1Row->{"c{$idx}_nn"} ?? 0);
            $nullCount = (int) ($pass1Row->{"c{$idx}_null"} ?? 0);
            $nullRate = round($nullCount / $totalRows, 6);

            $stat = [
                'nonNullCount' => $nn,
                'nullCount' => $nullCount,
                'nullRate' => $nullRate,
                'emptyStringCount' => null,
                'zeroCount' => null,
                'negativeCount' => null,
                'min' => null,
                'max' => null,
                'avg' => null,
                'stddev' => null,
                'p05' => null,
                'p25' => null,
                'p50' => null,
                'p75' => null,
                'p95' => null,
                'quantileMethod' => null,
                'upperFence' => null,
                'lowerFence' => null,
                'highOutlierCount' => null,
                'lowOutlierCount' => null,
                'futureCount' => null,
                'enumCounts' => [],
            ];

            if ($spec->kind === 'numeric' || $spec->kind === 'money') {
                $stat['zeroCount'] = (int) ($pass1Row->{"c{$idx}_zero"} ?? 0);
                $stat['negativeCount'] = (int) ($pass1Row->{"c{$idx}_neg"} ?? 0);

                if ($nn > 0) {
                    $rawMin = SqlSummaryCompiler::normalizeNumeric($pass1Row->{"c{$idx}_min"} ?? null);
                    $rawMax = SqlSummaryCompiler::normalizeNumeric($pass1Row->{"c{$idx}_max"} ?? null);
                    $avgRaw = (float) ($pass1Row->{"c{$idx}_avg"} ?? 0.0);
                    $sumSqRaw = (float) ($pass1Row->{"c{$idx}_sumsq"} ?? 0.0);
                    $stddevRaw = ($rawMin !== null && $rawMax !== null && (float) $rawMin === (float) $rawMax)
                        ? 0.0
                        : sqrt(max(0.0, ($sumSqRaw / $nn) - ($avgRaw * $avgRaw)));

                    $stat['min'] = $rawMin;
                    $stat['max'] = $rawMax;
                    $stat['avg'] = round($avgRaw, 6);
                    $stat['stddev'] = round($stddevRaw, 6);

                    if ($nn >= 10 && count($quantileIndices) < self::MAX_QUANTILE_COLUMNS) {
                        $quantileIndices[] = $idx;
                    }
                }
            } elseif ($spec->kind === 'date') {
                $stat['futureCount'] = (int) ($pass1Row->{"c{$idx}_future"} ?? 0);

                if ($nn > 0) {
                    $stat['min'] = self::normalizeDateString($pass1Row->{"c{$idx}_min"} ?? null, $tz);
                    $stat['max'] = self::normalizeDateString($pass1Row->{"c{$idx}_max"} ?? null, $tz);
                }
            } elseif ($spec->kind === 'string') {
                $stat['emptyStringCount'] = (int) ($pass1Row->{"c{$idx}_empty"} ?? 0);
            } elseif ($spec->kind === 'boolean') {
                $trueCount = (int) ($pass1Row->{"c{$idx}_true"} ?? 0);
                $falseCount = max(0, $nn - $trueCount);
                $stat['enumCounts'] = [
                    'true' => $trueCount,
                    'false' => $falseCount,
                ];
            }

            $colStats[$idx] = $stat;
        }

        // Pass 2: Quantiles (or stddev fallback above rowScanCap) + Pass 2b outlier tail counts.
        if ($quantileIndices !== []) {
            if (! $truncated) {
                $quantileValues = $driver === 'pgsql'
                    ? self::queryPostgresQuantiles($base, $quantileIndices, $exprByIndex)
                    : self::queryOffsetRankQuantiles($base, $driver, $quantileIndices, $exprByIndex, $colStats);

                $method = $driver === 'pgsql' ? 'percentile_cont' : 'offset_rank';

                foreach ($quantileIndices as $idx) {
                    $q = $quantileValues[$idx] ?? null;

                    if ($q === null) {
                        continue;
                    }

                    $colStats[$idx]['p05'] = round($q['p05'], 6);
                    $colStats[$idx]['p25'] = round($q['p25'], 6);
                    $colStats[$idx]['p50'] = round($q['p50'], 6);
                    $colStats[$idx]['p75'] = round($q['p75'], 6);
                    $colStats[$idx]['p95'] = round($q['p95'], 6);
                    $colStats[$idx]['quantileMethod'] = $method;

                    $iqr = $q['p75'] - $q['p25'];

                    if ($iqr > 0.0) {
                        $colStats[$idx]['upperFence'] = round($q['p75'] + (1.5 * $iqr), 6);
                        $colStats[$idx]['lowerFence'] = round($q['p25'] - (1.5 * $iqr), 6);
                    } elseif (($colStats[$idx]['stddev'] ?? 0.0) > 0.0 && $colStats[$idx]['avg'] !== null) {
                        $colStats[$idx]['upperFence'] = round($colStats[$idx]['avg'] + ($sigmaThreshold * $colStats[$idx]['stddev']), 6);
                        $colStats[$idx]['lowerFence'] = round($colStats[$idx]['avg'] - ($sigmaThreshold * $colStats[$idx]['stddev']), 6);
                    }
                }
            } else {
                foreach ($quantileIndices as $idx) {
                    $colStats[$idx]['quantileMethod'] = 'stddev_fallback';

                    if (($colStats[$idx]['stddev'] ?? 0.0) > 0.0 && $colStats[$idx]['avg'] !== null) {
                        $colStats[$idx]['upperFence'] = round($colStats[$idx]['avg'] + ($sigmaThreshold * $colStats[$idx]['stddev']), 6);
                        $colStats[$idx]['lowerFence'] = round($colStats[$idx]['avg'] - ($sigmaThreshold * $colStats[$idx]['stddev']), 6);
                    }
                }
            }

            // Pass 2b: Batched tail outlier counts for all quantile columns with finite fences.
            $tailSelects = [];
            $tailBindings = [];
            $tailCols = [];

            foreach ($quantileIndices as $idx) {
                $upper = $colStats[$idx]['upperFence'];
                $lower = $colStats[$idx]['lowerFence'];

                if ($upper === null || $lower === null) {
                    $colStats[$idx]['highOutlierCount'] = 0;
                    $colStats[$idx]['lowOutlierCount'] = 0;

                    continue;
                }

                $floatCast = self::floatCastSql($driver, $exprByIndex[$idx]);
                $tailSelects[] = "SUM(CASE WHEN {$floatCast} > ? THEN 1 ELSE 0 END) AS {$grammar->wrap("c{$idx}_high")}";
                $tailBindings[] = $upper;
                $tailSelects[] = "SUM(CASE WHEN {$floatCast} < ? THEN 1 ELSE 0 END) AS {$grammar->wrap("c{$idx}_low")}";
                $tailBindings[] = $lower;
                $tailCols[] = $idx;
            }

            if ($tailSelects !== []) {
                $tailRow = (clone $base)->selectRaw(implode(', ', $tailSelects), $tailBindings)->first();

                foreach ($tailCols as $idx) {
                    $colStats[$idx]['highOutlierCount'] = (int) ($tailRow->{"c{$idx}_high"} ?? 0);
                    $colStats[$idx]['lowOutlierCount'] = (int) ($tailRow->{"c{$idx}_low"} ?? 0);
                }
            }
        }

        // Pass 3: Batched allowlisted enum counts + cross-column null anomaly pairs.
        $pass3Selects = [];
        $pass3Bindings = [];
        $enumPlan = [];
        $enumColCount = 0;

        foreach ($effectiveSpecs as $idx => $spec) {
            if ($spec->kind !== 'enum' || $spec->allowedEnumValues === [] || $enumColCount >= self::MAX_ENUM_COLUMNS) {
                continue;
            }

            $options = array_slice($spec->allowedEnumValues, 0, self::MAX_ENUM_OPTIONS);
            $expr = $exprByIndex[$idx];
            $optMeta = [];

            foreach ($options as $optIdx => $optValue) {
                $alias = "e{$idx}_o{$optIdx}";
                $pass3Selects[] = "SUM(CASE WHEN {$expr} = ? THEN 1 ELSE 0 END) AS {$grammar->wrap($alias)}";
                $pass3Bindings[] = $optValue;
                $optMeta[] = ['alias' => $alias, 'value' => $optValue];
            }

            $placeholders = implode(', ', array_fill(0, count($options), '?'));
            $otherAlias = "e{$idx}_other";
            $pass3Selects[] = "SUM(CASE WHEN {$expr} IS NOT NULL AND {$expr} NOT IN ({$placeholders}) THEN 1 ELSE 0 END) AS {$grammar->wrap($otherAlias)}";
            foreach ($options as $optValue) {
                $pass3Bindings[] = $optValue;
            }

            $enumPlan[$idx] = ['options' => $optMeta, 'otherAlias' => $otherAlias];
            $enumColCount++;
        }

        $pairPlan = [];
        $limitedPairs = array_slice($crossNullPairs, 0, self::MAX_CROSS_NULL_PAIRS);

        foreach ($limitedPairs as $pIdx => $pair) {
            if (isset($skippedKeys[$pair['enum_key']]) || isset($skippedKeys[$pair['target_key']])) {
                continue;
            }

            $enumExpr = isset($specByKey[$pair['enum_key']])
                ? $specByKey[$pair['enum_key']]['expr']
                : self::resolveRawAttributeSql($query, $pair['enum_attribute'], null, $driver, $isSubqueryWrapped, null, $projected);
            $targetExpr = isset($specByKey[$pair['target_key']])
                ? $specByKey[$pair['target_key']]['expr']
                : self::resolveRawAttributeSql($query, $pair['target_attribute'], null, $driver, $isSubqueryWrapped, null, $projected);

            if ($enumExpr === null || $targetExpr === null) {
                continue;
            }

            $enumValues = array_slice($pair['enum_values'], 0, self::MAX_CROSS_NULL_VALUES);
            $valuePlans = [];

            foreach ($enumValues as $vIdx => $enumValue) {
                $totAlias = "p{$pIdx}_v{$vIdx}_tot";
                $missAlias = "p{$pIdx}_v{$vIdx}_miss";

                $pass3Selects[] = "SUM(CASE WHEN {$enumExpr} = ? THEN 1 ELSE 0 END) AS {$grammar->wrap($totAlias)}";
                $pass3Bindings[] = $enumValue;

                $pass3Selects[] = "SUM(CASE WHEN {$enumExpr} = ? AND {$targetExpr} IS NULL THEN 1 ELSE 0 END) AS {$grammar->wrap($missAlias)}";
                $pass3Bindings[] = $enumValue;

                $valuePlans[] = [
                    'enum_value' => $enumValue,
                    'totAlias' => $totAlias,
                    'missAlias' => $missAlias,
                ];
            }

            if ($valuePlans !== []) {
                $pairPlan[] = [
                    'enum_column' => $pair['enum_key'],
                    'target_column' => $pair['target_key'],
                    'values' => $valuePlans,
                ];
            }
        }

        $crossAnomalies = [];

        if ($pass3Selects !== []) {
            $pass3Row = (clone $base)->selectRaw(implode(', ', $pass3Selects), $pass3Bindings)->first();

            foreach ($enumPlan as $idx => $plan) {
                $counts = [];

                foreach ($plan['options'] as $opt) {
                    $counts[$opt['value']] = (int) ($pass3Row->{$opt['alias']} ?? 0);
                }

                $otherCount = (int) ($pass3Row->{$plan['otherAlias']} ?? 0);

                if ($otherCount > 0) {
                    $counts['__other__'] = $otherCount;
                }

                $colStats[$idx]['enumCounts'] = $counts;
            }

            foreach ($pairPlan as $pairEntry) {
                foreach ($pairEntry['values'] as $valEntry) {
                    $groupTotal = (int) ($pass3Row->{$valEntry['totAlias']} ?? 0);
                    $missingCount = (int) ($pass3Row->{$valEntry['missAlias']} ?? 0);

                    if ($missingCount <= 0 || $groupTotal <= 0) {
                        continue;
                    }

                    $missingRate = round($missingCount / $groupTotal, 6);

                    if ($groupTotal > 50 && $missingRate < 0.01) {
                        continue;
                    }

                    $crossAnomalies[] = [
                        'enum_column' => $pairEntry['enum_column'],
                        'enum_value' => $valEntry['enum_value'],
                        'target_column' => $pairEntry['target_column'],
                        'missing_count' => $missingCount,
                        'group_total' => $groupTotal,
                        'missing_rate' => $missingRate,
                    ];
                }
            }
        }

        $distributions = [];

        foreach ($effectiveSpecs as $idx => $spec) {
            $s = $colStats[$idx];
            $distributions[] = new AiColumnDistribution(
                key: $spec->key,
                label: $spec->label,
                kind: $spec->kind,
                nonNullCount: $s['nonNullCount'],
                nullCount: $s['nullCount'],
                nullRate: $s['nullRate'],
                emptyStringCount: $s['emptyStringCount'],
                zeroCount: $s['zeroCount'],
                negativeCount: $s['negativeCount'],
                min: $s['min'],
                max: $s['max'],
                avg: $s['avg'],
                stddev: $s['stddev'],
                p05: $s['p05'],
                p25: $s['p25'],
                p50: $s['p50'],
                p75: $s['p75'],
                p95: $s['p95'],
                quantileMethod: $s['quantileMethod'],
                upperFence: $s['upperFence'],
                lowerFence: $s['lowerFence'],
                highOutlierCount: $s['highOutlierCount'],
                lowOutlierCount: $s['lowOutlierCount'],
                futureCount: $s['futureCount'],
                enumCounts: $s['enumCounts'],
                filterMeta: $spec->toFilterMeta(),
            );
        }

        return new AiDistributionProfile(
            totalRows: $totalRows,
            profiledRows: $totalRows,
            truncated: $truncated,
            profileSource: 'sql',
            columns: $distributions,
            crossColumnNullAnomalies: $crossAnomalies,
        );
    }

    /**
     * @param  list<int>  $quantileIndices
     * @param  array<int, string>  $exprByIndex
     * @return array<int, array{p05: float, p25: float, p50: float, p75: float, p95: float}>
     */
    private static function queryPostgresQuantiles(
        QueryBuilder $base,
        array $quantileIndices,
        array $exprByIndex,
    ): array {
        $grammar = $base->getGrammar();
        $selects = [];

        foreach ($quantileIndices as $idx) {
            $floatCast = self::floatCastSql('pgsql', $exprByIndex[$idx]);

            foreach (self::QUANTILES as $qIdx => $p) {
                $alias = $grammar->wrap("q{$idx}_{$qIdx}");
                $selects[] = "PERCENTILE_CONT({$p}) WITHIN GROUP (ORDER BY {$floatCast}) AS {$alias}";
            }
        }

        if ($selects === []) {
            return [];
        }

        $row = (clone $base)->selectRaw(implode(', ', $selects))->first();

        if ($row === null) {
            return [];
        }

        $out = [];

        foreach ($quantileIndices as $idx) {
            $values = [];

            foreach (self::QUANTILES as $qIdx => $p) {
                $raw = $row->{"q{$idx}_{$qIdx}"} ?? null;

                if (! is_numeric($raw)) {
                    $values = [];

                    break;
                }

                $values[$qIdx] = (float) $raw;
            }

            if (count($values) === 5) {
                $out[$idx] = [
                    'p05' => $values[0],
                    'p25' => $values[1],
                    'p50' => $values[2],
                    'p75' => $values[3],
                    'p95' => $values[4],
                ];
            }
        }

        return $out;
    }

    /**
     * @param  list<int>  $quantileIndices
     * @param  array<int, string>  $exprByIndex
     * @param  array<int, array<string, mixed>>  $colStats
     * @return array<int, array{p05: float, p25: float, p50: float, p75: float, p95: float}>
     */
    private static function queryOffsetRankQuantiles(
        QueryBuilder $base,
        string $driver,
        array $quantileIndices,
        array $exprByIndex,
        array $colStats,
    ): array {
        $outer = $base->getConnection()->query();
        $plan = [];
        $hasAnySubquery = false;

        foreach ($quantileIndices as $idx) {
            $n = (int) ($colStats[$idx]['nonNullCount'] ?? 0);

            if ($n < 10) {
                continue;
            }

            $expr = $exprByIndex[$idx];
            $floatCast = self::floatCastSql($driver, $expr);
            $neededOffsets = [];
            $colBounds = [];

            foreach (self::QUANTILES as $qIdx => $p) {
                $pos = $p * ($n - 1);
                $lo = (int) floor($pos);
                $hi = (int) ceil($pos);
                $frac = $pos - $lo;
                $neededOffsets[$lo] = true;
                $neededOffsets[$hi] = true;
                $colBounds[$qIdx] = ['lo' => $lo, 'hi' => $hi, 'frac' => $frac];
            }

            foreach (array_keys($neededOffsets) as $offset) {
                $alias = "q{$idx}_o{$offset}";
                $sub = (clone $base)
                    ->whereRaw("{$expr} IS NOT NULL")
                    ->selectRaw($floatCast)
                    ->orderByRaw("{$floatCast} ASC")
                    ->limit(1)
                    ->offset($offset);

                $outer->selectSub($sub, $alias);
                $hasAnySubquery = true;
            }

            $plan[$idx] = $colBounds;
        }

        if (! $hasAnySubquery) {
            return [];
        }

        $row = $outer->first();

        if ($row === null) {
            return [];
        }

        $out = [];

        foreach ($plan as $idx => $colBounds) {
            $vals = [];

            foreach ($colBounds as $qIdx => $bound) {
                $loRaw = $row->{"q{$idx}_o{$bound['lo']}"} ?? null;
                $hiRaw = $row->{"q{$idx}_o{$bound['hi']}"} ?? null;

                if (! is_numeric($loRaw) || ! is_numeric($hiRaw)) {
                    $vals = [];

                    break;
                }

                $loVal = (float) $loRaw;
                $hiVal = (float) $hiRaw;
                $vals[$qIdx] = $loVal + ($bound['frac'] * ($hiVal - $loVal));
            }

            if (count($vals) === 5) {
                $out[$idx] = [
                    'p05' => $vals[0],
                    'p25' => $vals[1],
                    'p50' => $vals[2],
                    'p75' => $vals[3],
                    'p95' => $vals[4],
                ];
            }
        }

        return $out;
    }

    /**
     * Count total rows in the scoped query, handling DISTINCT / GROUP BY / HAVING cleanly.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function countQueryRows(EloquentBuilder|QueryBuilder $query): int
    {
        if (! self::requiresSubqueryWrapper($query)) {
            return (int) SqlQueryHelpers::stripOrderingAndSelects($query)->count();
        }

        return (int) self::buildAggregateBaseQuery($query)->count();
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    private static function requiresSubqueryWrapper(EloquentBuilder|QueryBuilder $query): bool
    {
        $raw = $query instanceof EloquentBuilder ? $query->getQuery() : $query;

        return ($raw->groups !== null && $raw->groups !== [])
            || ($raw->havings !== null && $raw->havings !== [])
            || (bool) $raw->distinct;
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    private static function buildAggregateBaseQuery(EloquentBuilder|QueryBuilder $query): QueryBuilder
    {
        if (! self::requiresSubqueryWrapper($query)) {
            return SqlQueryHelpers::stripOrderingAndSelects($query);
        }

        $inner = ($query instanceof EloquentBuilder ? (clone $query)->toBase() : (clone $query))
            ->cloneWithout(['orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['order']);

        if ($inner->columns === null || $inner->columns === [] || $inner->columns === ['*']) {
            self::qualifyInnerBaseStarSelect($query, $inner);
        }

        return $query->getConnection()->query()->fromSub($inner, 'tabula_prof_src');
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  list<AiColumnProfileSpec>  $columnSpecs
     * @return array{
     *     base: QueryBuilder,
     *     specs: list<AiColumnProfileSpec>,
     *     exprByIndex: array<int, string>,
     *     specByKey: array<string, array{idx: int, spec: AiColumnProfileSpec, expr: string}>,
     *     isSubqueryWrapped: bool,
     *     projected: array{has_base_wildcard: bool, columns: array<string, true>}|null,
     *     skippedKeys: array<string, true>,
     * }
     */
    private static function prepareExecutionPlan(
        EloquentBuilder|QueryBuilder $query,
        array $columnSpecs,
        string $driver,
    ): array {
        $isSubqueryWrapped = self::requiresSubqueryWrapper($query);

        if (! $isSubqueryWrapped) {
            $base = SqlQueryHelpers::stripOrderingAndSelects($query);
            $exprByIndex = [];
            $specByKey = [];

            foreach ($columnSpecs as $idx => $spec) {
                $expr = self::resolveSpecSql($query, $spec, $driver, false);
                $exprByIndex[$idx] = $expr;
                $specByKey[$spec->key] = ['idx' => $idx, 'spec' => $spec, 'expr' => $expr];
            }

            return [
                'base' => $base,
                'specs' => $columnSpecs,
                'exprByIndex' => $exprByIndex,
                'specByKey' => $specByKey,
                'isSubqueryWrapped' => false,
                'projected' => null,
                'skippedKeys' => [],
            ];
        }

        $raw = $query instanceof EloquentBuilder ? $query->getQuery() : $query;
        $hasGroupsOrHavings = ($raw->groups !== null && $raw->groups !== [])
            || ($raw->havings !== null && $raw->havings !== []);
        $hasJoins = $raw->joins !== null && $raw->joins !== [];

        $inner = ($query instanceof EloquentBuilder ? (clone $query)->toBase() : (clone $query))
            ->cloneWithout(['orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['order']);

        $grammar = $inner->getGrammar();
        $baseQualifier = self::resolveBaseQualifier($query, $inner);
        $hadBlankColumns = $inner->columns === null || $inner->columns === [] || $inner->columns === ['*'];
        $injectedSelectRawAliases = [];

        if ($hadBlankColumns) {
            self::qualifyInnerBaseStarSelect($query, $inner);

            if (! $hasGroupsOrHavings && ! $hasJoins) {
                foreach ($columnSpecs as $idx => $spec) {
                    if ($spec->selectRaw !== null && $spec->selectRaw !== '') {
                        $stripped = self::stripSelectAlias($spec->selectRaw);

                        if ($stripped !== null) {
                            $alias = "tabula_comp_{$idx}";
                            $inner->selectRaw("({$stripped}) AS {$grammar->wrap($alias)}");
                            $injectedSelectRawAliases[$idx] = $alias;
                        }
                    }
                }
            }

            $projected = null;
        } else {
            $projected = self::extractProjectedColumns($inner, $baseQualifier);
        }

        $base = $query->getConnection()->query()->fromSub($inner, 'tabula_prof_src');
        $effectiveSpecs = [];
        $exprByIndex = [];
        $specByKey = [];
        $skippedKeys = [];

        foreach ($columnSpecs as $idx => $spec) {
            $expr = self::resolveWrappedSpecSql(
                spec: $spec,
                idx: $idx,
                driver: $driver,
                grammar: $grammar,
                injectedSelectRawAliases: $injectedSelectRawAliases,
                projected: $projected,
            );

            if ($expr === null) {
                $skippedKeys[$spec->key] = true;

                continue;
            }

            $newIdx = count($effectiveSpecs);
            $effectiveSpecs[$newIdx] = $spec;
            $exprByIndex[$newIdx] = $expr;
            $specByKey[$spec->key] = ['idx' => $newIdx, 'spec' => $spec, 'expr' => $expr];
        }

        return [
            'base' => $base,
            'specs' => $effectiveSpecs,
            'exprByIndex' => $exprByIndex,
            'specByKey' => $specByKey,
            'isSubqueryWrapped' => true,
            'projected' => $projected,
            'skippedKeys' => $skippedKeys,
        ];
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    private static function resolveBaseQualifier(EloquentBuilder|QueryBuilder $query, QueryBuilder $inner): ?string
    {
        return SqlQueryHelpers::resolveFromQualifier($inner)
            ?? ($query instanceof EloquentBuilder ? $query->getModel()->getTable() : null);
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    private static function qualifyInnerBaseStarSelect(EloquentBuilder|QueryBuilder $query, QueryBuilder $inner): void
    {
        $baseQualifier = self::resolveBaseQualifier($query, $inner);

        if ($baseQualifier !== null && $baseQualifier !== '') {
            $inner->select(["{$baseQualifier}.*"]);

            return;
        }

        if ($query instanceof EloquentBuilder) {
            $inner->select([$query->getModel()->qualifyColumn('*')]);
        }
    }

    /**
     * @param  array<int, string>  $injectedSelectRawAliases
     * @param  array{has_base_wildcard: bool, columns: array<string, true>}|null  $projected
     */
    private static function resolveWrappedSpecSql(
        AiColumnProfileSpec $spec,
        int $idx,
        string $driver,
        Grammar $grammar,
        array $injectedSelectRawAliases,
        ?array $projected,
    ): ?string {
        if ($spec->selectRaw !== null && $spec->selectRaw !== '') {
            if (isset($injectedSelectRawAliases[$idx])) {
                return $grammar->wrap('tabula_prof_src.'.$injectedSelectRawAliases[$idx]);
            }

            if ($projected !== null) {
                $rawAlias = self::extractSelectAlias($spec->selectRaw);
                $unqualifiedAttr = self::stripTableQualifier($spec->attribute);

                foreach (array_filter([$rawAlias, $spec->key, $unqualifiedAttr], static fn (?string $c): bool => $c !== null && $c !== '') as $candidate) {
                    if (isset($projected['columns'][$candidate])) {
                        return $grammar->wrap('tabula_prof_src.'.$candidate);
                    }
                }
            }

            return null;
        }

        $resolvedJsonPath = $spec->jsonPath ?? (JsonPathSql::isJsonPath($spec->attribute) ? $spec->attribute : null);

        if ($resolvedJsonPath !== null) {
            [$baseCol] = JsonPathSql::parse($resolvedJsonPath);

            if ($projected === null || $projected['has_base_wildcard'] || isset($projected['columns'][$baseCol])) {
                $wrappedBase = $grammar->wrap('tabula_prof_src.'.$baseCol);

                return JsonPathSql::compileForDriver($driver, $wrappedBase, $resolvedJsonPath, self::jsonCastForKind($driver, $spec->kind));
            }

            if (isset($projected['columns'][$spec->key])) {
                return $grammar->wrap('tabula_prof_src.'.$spec->key);
            }

            return null;
        }

        $unqualifiedAttr = self::stripTableQualifier($spec->attribute);

        if ($projected === null) {
            return $grammar->wrap('tabula_prof_src.'.$unqualifiedAttr);
        }

        if (isset($projected['columns'][$unqualifiedAttr])) {
            return $grammar->wrap('tabula_prof_src.'.$unqualifiedAttr);
        }

        if ($spec->key !== $unqualifiedAttr && isset($projected['columns'][$spec->key])) {
            return $grammar->wrap('tabula_prof_src.'.$spec->key);
        }

        if ($projected['has_base_wildcard']) {
            return $grammar->wrap('tabula_prof_src.'.$unqualifiedAttr);
        }

        return null;
    }

    /**
     * @return array{has_base_wildcard: bool, columns: array<string, true>}
     */
    private static function extractProjectedColumns(QueryBuilder $inner, ?string $baseQualifier): array
    {
        $grammar = $inner->getGrammar();
        $hasBaseWildcard = false;
        $columns = [];

        foreach ($inner->columns ?? [] as $entry) {
            if ($entry instanceof Expression) {
                $rawSql = (string) $entry->getValue($grammar);

                foreach (self::splitTopLevelCommas($rawSql) as $segment) {
                    self::collectProjectedItem($segment, $baseQualifier, $hasBaseWildcard, $columns);
                }

                continue;
            }

            if (is_string($entry)) {
                self::collectProjectedItem($entry, $baseQualifier, $hasBaseWildcard, $columns);
            }
        }

        return [
            'has_base_wildcard' => $hasBaseWildcard,
            'columns' => $columns,
        ];
    }

    /**
     * @param  array<string, true>  $columns
     */
    private static function collectProjectedItem(
        string $rawItem,
        ?string $baseQualifier,
        bool &$hasBaseWildcard,
        array &$columns,
    ): void {
        $item = trim($rawItem);

        if ($item === '') {
            return;
        }

        if ($item === '*') {
            $hasBaseWildcard = true;

            return;
        }

        if (preg_match('/^(?:[`"\[]?[A-Za-z_][A-Za-z0-9_]*[`"\]]?\.)?[`"\[]?([A-Za-z_][A-Za-z0-9_]*)[`"\]]?\.\*$/', $item, $m) === 1) {
            $tableRef = $m[1];

            if ($baseQualifier === null
                || $tableRef === $baseQualifier
                || $tableRef === self::stripTableQualifier($baseQualifier)) {
                $hasBaseWildcard = true;
            }

            return;
        }

        $alias = self::extractSelectAlias($item);

        if ($alias !== null) {
            $columns[$alias] = true;

            return;
        }

        if (preg_match('/^(?:[`"\[]?[A-Za-z_][A-Za-z0-9_]*[`"\]]?\.)?[`"\[]?([A-Za-z_][A-Za-z0-9_]*)[`"\]]?$/', $item, $m) === 1) {
            $columns[$m[1]] = true;
        }
    }

    /**
     * @return list<string>
     */
    private static function splitTopLevelCommas(string $sql): array
    {
        $parts = [];
        $len = strlen($sql);
        $depth = 0;
        $quote = null;
        $start = 0;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($quote !== null) {
                if ($ch === '\\') {
                    $i++;

                    continue;
                }

                if ($ch === $quote) {
                    if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                        $i++;

                        continue;
                    }

                    $quote = null;
                }

                continue;
            }

            if ($ch === '\'' || $ch === '"' || $ch === '`') {
                $quote = $ch;

                continue;
            }

            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')' && $depth > 0) {
                $depth--;
            } elseif ($ch === ',' && $depth === 0) {
                $parts[] = substr($sql, $start, $i - $start);
                $start = $i + 1;
            }
        }

        $parts[] = substr($sql, $start);

        return $parts;
    }

    private static function stripSelectAlias(string $selectRaw): ?string
    {
        $stripped = preg_replace('/\s+as\s+[`"\[]?[A-Za-z_][A-Za-z0-9_]*[`"\]]?\s*$/i', '', trim($selectRaw));

        return is_string($stripped) && trim($stripped) !== '' ? trim($stripped) : null;
    }

    private static function extractSelectAlias(string $sql): ?string
    {
        if (preg_match('/\s+as\s+[`"\[]?([A-Za-z_][A-Za-z0-9_]*)[`"\]]?\s*$/i', trim($sql), $m) === 1) {
            return $m[1];
        }

        return null;
    }

    private static function stripTableQualifier(string $identifier): string
    {
        if (! str_contains($identifier, '.')) {
            return $identifier;
        }

        return substr($identifier, strrpos($identifier, '.') + 1);
    }

    private static function jsonCastForKind(string $driver, ?string $kind): ?string
    {
        return match ($kind) {
            'numeric', 'money' => 'numeric',
            'boolean' => 'boolean',
            'date' => $driver === 'pgsql' ? 'timestamp' : null,
            default => null,
        };
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    private static function resolveSpecSql(
        EloquentBuilder|QueryBuilder $query,
        AiColumnProfileSpec $spec,
        string $driver,
        bool $isSubqueryWrapped,
    ): string {
        if (! $isSubqueryWrapped && $spec->selectRaw !== null && $spec->selectRaw !== '') {
            $stripped = self::stripSelectAlias($spec->selectRaw);

            if ($stripped !== null) {
                return "({$stripped})";
            }
        }

        return self::resolveRawAttributeSql($query, $spec->attribute, $spec->jsonPath, $driver, $isSubqueryWrapped, $spec->kind)
            ?? SqlSummaryCompiler::wrapColumn($query, $spec->attribute);
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  array{has_base_wildcard: bool, columns: array<string, true>}|null  $projected
     */
    private static function resolveRawAttributeSql(
        EloquentBuilder|QueryBuilder $query,
        string $attribute,
        ?string $jsonPath,
        string $driver,
        bool $isSubqueryWrapped,
        ?string $kind = null,
        ?array $projected = null,
    ): ?string {
        $resolvedJsonPath = $jsonPath ?? (JsonPathSql::isJsonPath($attribute) ? $attribute : null);

        if ($isSubqueryWrapped) {
            $grammar = $query->getConnection()->getQueryGrammar();

            if ($resolvedJsonPath !== null) {
                [$baseColumn] = JsonPathSql::parse($resolvedJsonPath);

                if ($projected !== null && ! $projected['has_base_wildcard'] && ! isset($projected['columns'][$baseColumn])) {
                    return null;
                }

                $wrappedBase = $grammar->wrap('tabula_prof_src.'.$baseColumn);

                return JsonPathSql::compileForDriver($driver, $wrappedBase, $resolvedJsonPath, self::jsonCastForKind($driver, $kind));
            }

            $unqualified = self::stripTableQualifier($attribute);

            if ($projected !== null && ! $projected['has_base_wildcard'] && ! isset($projected['columns'][$unqualified])) {
                return null;
            }

            return $grammar->wrap('tabula_prof_src.'.$unqualified);
        }

        if ($resolvedJsonPath !== null) {
            return JsonPathSql::extract($query, $resolvedJsonPath, self::jsonCastForKind($driver, $kind));
        }

        return SqlSummaryCompiler::wrapColumn($query, $attribute);
    }

    private static function floatCastSql(string $driver, string $expr): string
    {
        return match ($driver) {
            'pgsql' => "CAST({$expr} AS DOUBLE PRECISION)",
            'sqlite' => "CAST({$expr} AS REAL)",
            default => "CAST({$expr} AS DOUBLE)",
        };
    }

    private static function normalizeDateString(mixed $raw, string $timezone): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $str = (string) $raw;

        try {
            return CarbonImmutable::parse($str, 'UTC')->setTimezone($timezone)->toDateString();
        } catch (Throwable) {
            if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $str, $m) === 1) {
                return $m[1];
            }

            return null;
        }
    }

    /**
     * @param  list<AiColumnProfileSpec>  $columnSpecs
     * @return list<AiColumnDistribution>
     */
    public static function buildEmptyDistributions(array $columnSpecs): array
    {
        $empty = [];

        foreach ($columnSpecs as $spec) {
            $empty[] = new AiColumnDistribution(
                key: $spec->key,
                label: $spec->label,
                kind: $spec->kind,
                nonNullCount: 0,
                nullCount: 0,
                nullRate: 0.0,
                emptyStringCount: $spec->kind === 'string' ? 0 : null,
                zeroCount: in_array($spec->kind, ['numeric', 'money'], true) ? 0 : null,
                negativeCount: in_array($spec->kind, ['numeric', 'money'], true) ? 0 : null,
                futureCount: $spec->kind === 'date' ? 0 : null,
                filterMeta: $spec->toFilterMeta(),
            );
        }

        return $empty;
    }
}
