<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Per-currency (or plain numeric) simulation bucket keeping heterogeneous currencies strictly separated.
 */
final readonly class AiWhatIfCurrencyResult
{
    /**
     * @param  list<AiWhatIfGroupBreakdown>  $groups
     */
    public function __construct(
        public ?string $currency,
        public int $exponent,
        public bool $inCents,
        public int $totalRows,
        public int $affectedRows,
        public int $unaffectedRows,
        public int $nullTargetRows,
        public AiWhatIfMetricPair $overall,
        public AiWhatIfMetricPair $affectedSubset,
        public array $groups = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'currency' => $this->currency,
            'exponent' => $this->exponent,
            'in_cents' => $this->inCents,
            'total_rows' => $this->totalRows,
            'affected_rows' => $this->affectedRows,
            'unaffected_rows' => $this->unaffectedRows,
            'null_target_rows' => $this->nullTargetRows,
            'overall' => $this->overall->toArray(),
            'affected_subset' => $this->affectedSubset->toArray(),
            'groups' => array_map(
                static fn (AiWhatIfGroupBreakdown $group): array => $group->toArray(),
                $this->groups,
            ),
        ];
    }
}
