<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable zero-PII outlier investigation request passed to OutlierInvestigationAiDriver::investigateOutliers().
 */
final readonly class AiOutlierInvestigationRequest
{
    /**
     * @param  array<string, mixed>  $activeState
     */
    public function __construct(
        public string $tableName,
        public ?string $prompt,
        public AiTableSchema $schema,
        public array $activeState,
        public AiDistributionProfile $profile,
        public int $maxCards,
        public int $maxOutputTokens,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'table_name' => $this->tableName,
            'prompt' => $this->prompt,
            'schema' => $this->schema->toArray(),
            'active_state' => $this->activeState,
            'profile' => $this->profile->toArray(),
            'max_cards' => $this->maxCards,
            'max_output_tokens' => $this->maxOutputTokens,
        ];
    }
}
