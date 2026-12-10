<?php

declare(strict_types=1);

namespace Tabula\Ai\Evals;

use Carbon\CarbonImmutable;

/**
 * Aggregated metrics, threshold checks, baseline regressions, and canonical JSON/console output for an eval run.
 */
final readonly class AiEvalReport
{
    /**
     * @param  list<array{
     *     id: string,
     *     table: string,
     *     capability: string,
     *     status: string,
     *     passed: bool,
     *     errored: bool,
     *     duration_ms: float,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     total_tokens: int,
     *     estimated_cost_usd: float|null,
     *     schema_fallback: bool,
     *     dropped_fields: list<string>,
     *     failures: list<string>
     * }>  $cases
     * @param  array<string, array{cases: int, passed: int, accuracy: float}>  $capabilities
     * @param  array<string, mixed>  $thresholds
     * @param  list<string>  $regressions
     */
    public function __construct(
        public array $cases,
        public array $capabilities,
        public int $casesTotal,
        public int $casesPassed,
        public int $casesFailed,
        public int $casesErrored,
        public float $accuracy,
        public int $schemaFallbackCount,
        public float $schemaFallbackRate,
        public float $p50LatencyMs,
        public float $p95LatencyMs,
        public float $maxLatencyMs,
        public int $promptTokens,
        public int $completionTokens,
        public int $totalTokens,
        public ?float $estimatedCostUsd,
        public array $thresholds,
        public array $regressions,
        public bool $hasErroredCases,
        public string $dataset = 'golden',
        public string $mode = 'deterministic',
        public string $driver = 'fake',
        public ?string $generatedAt = null,
    ) {}

    /**
     * @param  array<string, mixed>  $thresholds
     * @param  array<string, mixed>|null  $baseline
     */
    public function withThresholdsAndBaseline(array $thresholds, ?array $baseline = null): self
    {
        $normalizedThresholds = [
            'min_accuracy' => isset($thresholds['min_accuracy']) && is_numeric($thresholds['min_accuracy'])
                ? (float) $thresholds['min_accuracy']
                : null,
            'max_schema_fallback_rate' => isset($thresholds['max_schema_fallback_rate']) && is_numeric($thresholds['max_schema_fallback_rate'])
                ? (float) $thresholds['max_schema_fallback_rate']
                : null,
            'max_p95_latency_ms' => isset($thresholds['max_p95_latency_ms']) && is_numeric($thresholds['max_p95_latency_ms'])
                ? (float) $thresholds['max_p95_latency_ms']
                : null,
            'max_total_tokens' => isset($thresholds['max_total_tokens']) && is_numeric($thresholds['max_total_tokens'])
                ? (int) $thresholds['max_total_tokens']
                : null,
        ];

        $regressions = $this->regressions;

        if ($baseline !== null) {
            $baseTotals = is_array($baseline['totals'] ?? null) ? $baseline['totals'] : [];

            if (is_numeric($baseTotals['accuracy'] ?? null)) {
                $baseAccuracy = (float) $baseTotals['accuracy'];

                if ($this->accuracy < ($baseAccuracy - 0.02)) {
                    $regressions[] = sprintf(
                        'accuracy regressed from %.4f to %.4f (drop > 0.02)',
                        $baseAccuracy,
                        $this->accuracy,
                    );
                }
            }

            if (is_numeric($baseTotals['schema_fallback_rate'] ?? null)) {
                $baseFallbackRate = (float) $baseTotals['schema_fallback_rate'];

                if ($this->schemaFallbackRate > ($baseFallbackRate + 0.02)) {
                    $regressions[] = sprintf(
                        'schema_fallback_rate regressed from %.4f to %.4f (increase > 0.02)',
                        $baseFallbackRate,
                        $this->schemaFallbackRate,
                    );
                }
            }

            $baseLatency = is_array($baseTotals['latency_ms'] ?? null) ? $baseTotals['latency_ms'] : [];

            if (is_numeric($baseLatency['p95'] ?? null)) {
                $baseP95 = (float) $baseLatency['p95'];

                if ($baseP95 > 0.0
                    && $this->p95LatencyMs > ($baseP95 * 1.15)
                    && ($this->p95LatencyMs - $baseP95) >= 1.0
                ) {
                    $regressions[] = sprintf(
                        'p95 latency regressed from %.2fms to %.2fms (> +15%%)',
                        $baseP95,
                        $this->p95LatencyMs,
                    );
                }
            }

            $baseTokens = is_array($baseTotals['tokens'] ?? null) ? $baseTotals['tokens'] : [];

            if (is_numeric($baseTokens['total'] ?? null)) {
                $baseTotalTokens = (int) $baseTokens['total'];

                if ($baseTotalTokens > 0 && $this->totalTokens > ($baseTotalTokens * 1.10)) {
                    $regressions[] = sprintf(
                        'total_tokens regressed from %d to %d (> +10%%)',
                        $baseTotalTokens,
                        $this->totalTokens,
                    );
                }
            }
        }

        return new self(
            cases: $this->cases,
            capabilities: $this->capabilities,
            casesTotal: $this->casesTotal,
            casesPassed: $this->casesPassed,
            casesFailed: $this->casesFailed,
            casesErrored: $this->casesErrored,
            accuracy: $this->accuracy,
            schemaFallbackCount: $this->schemaFallbackCount,
            schemaFallbackRate: $this->schemaFallbackRate,
            p50LatencyMs: $this->p50LatencyMs,
            p95LatencyMs: $this->p95LatencyMs,
            maxLatencyMs: $this->maxLatencyMs,
            promptTokens: $this->promptTokens,
            completionTokens: $this->completionTokens,
            totalTokens: $this->totalTokens,
            estimatedCostUsd: $this->estimatedCostUsd,
            thresholds: $normalizedThresholds,
            regressions: array_values(array_unique($regressions)),
            hasErroredCases: $this->hasErroredCases,
            dataset: $this->dataset,
            mode: $this->mode,
            driver: $this->driver,
            generatedAt: $this->generatedAt,
        );
    }

    public function passesEnforcedThresholds(): bool
    {
        if ($this->thresholdBreaches() !== []) {
            return false;
        }

        return $this->regressions === [];
    }

    /**
     * @return list<string>
     */
    public function thresholdBreaches(): array
    {
        $breaches = [];

        if (is_numeric($this->thresholds['min_accuracy'] ?? null)) {
            $min = (float) $this->thresholds['min_accuracy'];

            if ($this->accuracy < $min) {
                $breaches[] = sprintf('accuracy %.4f is below min_accuracy %.4f', $this->accuracy, $min);
            }
        }

        if (is_numeric($this->thresholds['max_schema_fallback_rate'] ?? null)) {
            $max = (float) $this->thresholds['max_schema_fallback_rate'];

            if ($this->schemaFallbackRate > $max) {
                $breaches[] = sprintf('schema_fallback_rate %.4f exceeds max_schema_fallback_rate %.4f', $this->schemaFallbackRate, $max);
            }
        }

        if (is_numeric($this->thresholds['max_p95_latency_ms'] ?? null)) {
            $max = (float) $this->thresholds['max_p95_latency_ms'];

            if ($this->p95LatencyMs > $max) {
                $breaches[] = sprintf('p95_latency_ms %.2f exceeds max_p95_latency_ms %.2f', $this->p95LatencyMs, $max);
            }
        }

        if (is_numeric($this->thresholds['max_total_tokens'] ?? null)) {
            $max = (int) $this->thresholds['max_total_tokens'];

            if ($this->totalTokens > $max) {
                $breaches[] = sprintf('total_tokens %d exceeds max_total_tokens %d', $this->totalTokens, $max);
            }
        }

        return $breaches;
    }

    /**
     * Canonical JSON shape (--format=json / --update-baseline).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => 1,
            'dataset' => $this->dataset,
            'generated_at' => $this->generatedAt ?? CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            'mode' => $this->mode,
            'driver' => $this->driver,
            'totals' => [
                'cases' => $this->casesTotal,
                'passed' => $this->casesPassed,
                'failed' => $this->casesFailed,
                'errored' => $this->casesErrored,
                'accuracy' => $this->accuracy,
                'schema_fallback_count' => $this->schemaFallbackCount,
                'schema_fallback_rate' => $this->schemaFallbackRate,
                'latency_ms' => [
                    'p50' => $this->p50LatencyMs,
                    'p95' => $this->p95LatencyMs,
                    'max' => $this->maxLatencyMs,
                ],
                'tokens' => [
                    'prompt' => $this->promptTokens,
                    'completion' => $this->completionTokens,
                    'total' => $this->totalTokens,
                ],
                'estimated_cost_usd' => $this->estimatedCostUsd,
            ],
            'capabilities' => $this->capabilities,
            'thresholds' => $this->thresholds,
            'regressions' => $this->regressions,
            'cases' => $this->cases,
        ];
    }

    /**
     * @return list<list<string>>
     */
    public function toTableRows(): array
    {
        $rows = [];

        foreach ($this->cases as $case) {
            $rows[] = [
                $case['id'],
                $case['table'],
                $case['capability'],
                $case['status'],
                $case['errored'] ? 'ERROR' : ($case['passed'] ? 'PASS' : 'FAIL'),
                sprintf('%.1fms', $case['duration_ms']),
                (string) $case['total_tokens'],
                $case['schema_fallback'] ? 'yes' : 'no',
                $case['failures'] === [] ? '-' : implode('; ', $case['failures']),
            ];
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    public function toSummaryLines(): array
    {
        $lines = [
            sprintf(
                'Dataset [%s] (%s/%s): %d/%d passed (accuracy: %.2f%%, failed: %d, errored: %d)',
                $this->dataset,
                $this->mode,
                $this->driver,
                $this->casesPassed,
                $this->casesTotal,
                $this->accuracy * 100.0,
                $this->casesFailed,
                $this->casesErrored,
            ),
            sprintf(
                'Latency p50=%.2fms p95=%.2fms max=%.2fms | Schema fallbacks=%d (%.2f%%) | Tokens=%d',
                $this->p50LatencyMs,
                $this->p95LatencyMs,
                $this->maxLatencyMs,
                $this->schemaFallbackCount,
                $this->schemaFallbackRate * 100.0,
                $this->totalTokens,
            ),
        ];

        foreach ($this->thresholdBreaches() as $breach) {
            $lines[] = "Threshold breach: {$breach}";
        }

        foreach ($this->regressions as $regression) {
            $lines[] = "Regression: {$regression}";
        }

        return $lines;
    }
}
