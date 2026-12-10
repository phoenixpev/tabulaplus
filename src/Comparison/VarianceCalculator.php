<?php

declare(strict_types=1);

namespace Tabula\Comparison;

use Tabula\Enums\ComparisonFormat;
use Tabula\Enums\ComparisonPolarity;
use Tabula\Enums\ZeroBaselineBehavior;

/**
 * Pure, stateless variance calculator for single-metric and segregated multi-currency comparisons.
 */
final class VarianceCalculator
{
    /**
     * Compute variance delta, percentage change, direction, sentiment, and baseline status.
     *
     * @return array{
     *     current: int|float|null,
     *     prior: int|float|null,
     *     delta: int|float|null,
     *     delta_percent: float|null,
     *     direction: 'up'|'down'|'flat'|'none',
     *     sentiment: 'positive'|'negative'|'neutral',
     *     status: 'ok'|'zero_baseline'|'new'|'capped'|'missing_current'|'currency_mismatch',
     * }
     */
    public static function compute(
        int|float|null $current,
        int|float|null $prior,
        ComparisonPolarity $polarity = ComparisonPolarity::HigherIsBetter,
        ZeroBaselineBehavior $zeroBaseline = ZeroBaselineBehavior::Na,
        float $infinityCapPercent = 999.9,
        bool $coerceNullPriorToZero = true,
    ): array {
        if ($current === null) {
            return [
                'current' => null,
                'prior' => $prior,
                'delta' => null,
                'delta_percent' => null,
                'direction' => 'none',
                'sentiment' => 'neutral',
                'status' => 'missing_current',
            ];
        }

        if ($prior === null && ! $coerceNullPriorToZero) {
            return [
                'current' => $current,
                'prior' => null,
                'delta' => null,
                'delta_percent' => null,
                'direction' => 'none',
                'sentiment' => 'neutral',
                'status' => 'zero_baseline',
            ];
        }

        $priorVal = $prior ?? 0;

        if (is_int($current) && is_int($priorVal)) {
            $delta = $current - $priorVal;
        } else {
            $rounded = round((float) $current - (float) $priorVal, 6);
            $delta = $rounded == 0.0 ? 0.0 : $rounded;
        }

        if ($delta > 0) {
            $direction = 'up';
        } elseif ($delta < 0) {
            $direction = 'down';
        } else {
            $direction = 'flat';
        }

        if ((float) $priorVal === 0.0) {
            if ((float) $current === 0.0) {
                $deltaPercent = 0.0;
                $direction = 'flat';
                $status = 'ok';
            } else {
                $deltaPercent = match ($zeroBaseline) {
                    ZeroBaselineBehavior::InfinityCap => round($current > 0 ? abs($infinityCapPercent) : -abs($infinityCapPercent), 2),
                    ZeroBaselineBehavior::Na, ZeroBaselineBehavior::New => null,
                };
                $status = match ($zeroBaseline) {
                    ZeroBaselineBehavior::Na => 'zero_baseline',
                    ZeroBaselineBehavior::New => 'new',
                    ZeroBaselineBehavior::InfinityCap => 'capped',
                };
            }
        } else {
            $rawPct = (((float) $current - (float) $priorVal) / abs((float) $priorVal)) * 100.0;
            $deltaPercent = round($rawPct, 2);

            if ($deltaPercent === -0.0) {
                $deltaPercent = 0.0;
            }

            $status = 'ok';
        }

        $sentiment = self::resolveSentiment($direction, $polarity);

        return [
            'current' => $current,
            'prior' => $priorVal,
            'delta' => $delta,
            'delta_percent' => $deltaPercent,
            'direction' => $direction,
            'sentiment' => $sentiment,
            'status' => $status,
        ];
    }

    /**
     * Compute a segregated per-currency variance map across the sorted union of current and prior currency keys.
     *
     * Never sums mixed currencies together and suppresses cross-currency sparklines when >1 currency is present.
     *
     * @param  array<string, int|float|null>  $currentByCurrency
     * @param  array<string, int|float|null>  $priorByCurrency
     * @param  array<string, array<string, mixed>>|null  $sparklinesByCurrency
     * @return array{
     *     by_currency: array<string, array<string, mixed>>,
     *     polarity: string,
     *     format: string,
     *     sparkline_omitted_reason?: 'multi_currency'|null,
     * }
     */
    public static function computeMultiCurrency(
        array $currentByCurrency,
        array $priorByCurrency,
        ComparisonPolarity $polarity = ComparisonPolarity::HigherIsBetter,
        ComparisonFormat $format = ComparisonFormat::DeltaAndPercent,
        ZeroBaselineBehavior $zeroBaseline = ZeroBaselineBehavior::Na,
        float $infinityCapPercent = 999.9,
        bool $coerceNullPriorToZero = true,
        bool $sparklineRequested = false,
        ?array $sparklinesByCurrency = null,
    ): array {
        $currencies = array_values(array_unique([
            ...array_map('strval', array_keys($currentByCurrency)),
            ...array_map('strval', array_keys($priorByCurrency)),
        ]));
        sort($currencies, SORT_STRING);

        $isMultiCurrency = count($currencies) > 1;
        $byCurrency = [];

        foreach ($currencies as $currency) {
            $currVal = array_key_exists($currency, $currentByCurrency)
                ? $currentByCurrency[$currency]
                : ($coerceNullPriorToZero ? 0 : null);
            $priorVal = array_key_exists($currency, $priorByCurrency)
                ? $priorByCurrency[$currency]
                : null;

            $metric = self::compute(
                current: $currVal,
                prior: $priorVal,
                polarity: $polarity,
                zeroBaseline: $zeroBaseline,
                infinityCapPercent: $infinityCapPercent,
                coerceNullPriorToZero: $coerceNullPriorToZero,
            );

            if ($sparklineRequested && ! $isMultiCurrency && isset($sparklinesByCurrency[$currency])) {
                $metric['sparkline'] = $sparklinesByCurrency[$currency];
            }

            $byCurrency[$currency] = $metric;
        }

        $payload = [
            'by_currency' => $byCurrency,
            'polarity' => $polarity->value,
            'format' => $format->value,
        ];

        if ($sparklineRequested && $isMultiCurrency) {
            $payload['sparkline_omitted_reason'] = 'multi_currency';
        }

        return $payload;
    }

    /**
     * @param  'up'|'down'|'flat'|'none'  $direction
     * @return 'positive'|'negative'|'neutral'
     */
    public static function resolveSentiment(string $direction, ComparisonPolarity $polarity): string
    {
        if ($direction === 'flat' || $direction === 'none' || $polarity === ComparisonPolarity::Neutral) {
            return 'neutral';
        }

        if ($polarity === ComparisonPolarity::HigherIsBetter) {
            return $direction === 'up' ? 'positive' : 'negative';
        }

        return $direction === 'up' ? 'negative' : 'positive';
    }
}
