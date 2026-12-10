<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable raw driver response returned by OutlierInvestigationAiDriver::investigateOutliers() prior to PHP validation.
 */
final readonly class AiOutlierInvestigationDriverResponse
{
    /**
     * @param  'findings'|'clean'  $status
     * @param  list<array<string, mixed>>  $cards
     */
    public function __construct(
        public string $status,
        public string $summary,
        public array $cards = [],
        public ?AiTokenUsage $usage = null,
        public ?string $model = null,
        public bool $schemaFallback = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'summary' => $this->summary,
            'cards' => $this->cards,
            'usage' => $this->usage?->toArray(),
            'model' => $this->model,
        ];
    }
}
