<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Exact Before/After/Delta/Delta% value object for a simulated total or subset.
 */
final readonly class AiWhatIfMetricPair
{
    public function __construct(
        public string $before,
        public string $after,
        public string $delta,
        public ?float $deltaPercent,
        public int|float $beforeRaw,
        public int|float $afterRaw,
        public int|float $deltaRaw,
    ) {}

    /**
     * @return array{
     *     before: string,
     *     after: string,
     *     delta: string,
     *     delta_percent: float|null,
     *     before_raw: int|float,
     *     after_raw: int|float,
     *     delta_raw: int|float,
     * }
     */
    public function toArray(): array
    {
        return [
            'before' => $this->before,
            'after' => $this->after,
            'delta' => $this->delta,
            'delta_percent' => $this->deltaPercent,
            'before_raw' => $this->beforeRaw,
            'after_raw' => $this->afterRaw,
            'delta_raw' => $this->deltaRaw,
        ];
    }
}
