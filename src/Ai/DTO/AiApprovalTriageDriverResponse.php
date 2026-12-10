<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable raw driver response returned by TableAiApprovalTriageDriver::triageApprovals().
 */
final readonly class AiApprovalTriageDriverResponse
{
    /**
     * @param  list<string>  $bullets
     * @param  list<array<string, mixed>>  $priorityCallouts
     * @param  list<array<string, mixed>>  $filterChips
     */
    public function __construct(
        public string $headline,
        public array $bullets = [],
        public array $priorityCallouts = [],
        public array $filterChips = [],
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
            'headline' => $this->headline,
            'bullets' => $this->bullets,
            'priority_callouts' => $this->priorityCallouts,
            'filter_chips' => $this->filterChips,
            'usage' => $this->usage?->toArray(),
            'model' => $this->model,
        ];
    }
}
