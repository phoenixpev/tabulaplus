<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable aggregate-only distribution profile passed to OutlierInvestigationAiDriver.
 */
final readonly class AiDistributionProfile
{
    /**
     * @param  'sql'|'collection'|'aggregates_only'  $profileSource
     * @param  list<AiColumnDistribution>  $columns
     * @param  list<array{
     *     enum_column: string,
     *     enum_value: string,
     *     target_column: string,
     *     missing_count: int,
     *     group_total: int,
     *     missing_rate: float,
     * }>  $crossColumnNullAnomalies
     */
    public function __construct(
        public int $totalRows,
        public int $profiledRows,
        public bool $truncated,
        public string $profileSource,
        public array $columns,
        public array $crossColumnNullAnomalies = [],
        public ?AiAggregateSnapshot $aggregates = null,
    ) {}

    public function withTruncated(bool $truncated): self
    {
        return new self(
            totalRows: $this->totalRows,
            profiledRows: $this->profiledRows,
            truncated: $truncated,
            profileSource: $this->profileSource,
            columns: $this->columns,
            crossColumnNullAnomalies: $this->crossColumnNullAnomalies,
            aggregates: $this->aggregates,
        );
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode($this->toArray(), JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'total_rows' => $this->totalRows,
            'profiled_rows' => $this->profiledRows,
            'truncated' => $this->truncated,
            'profile_source' => $this->profileSource,
            'columns' => array_map(
                static fn (AiColumnDistribution $col): array => $col->toArray(),
                $this->columns,
            ),
            'cross_column_null_anomalies' => $this->crossColumnNullAnomalies,
            'aggregates' => $this->aggregates?->toArray(),
        ];
    }
}
