<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Dispatch envelope pairing the validated stage-1 route with stage-2 proposals and partial failure diagnostics.
 */
final readonly class AiRoutedProposalResult
{
    /**
     * @param  array<string, array<string, mixed>>  $proposals  token => existing payload's toArray()
     * @param  list<array{capability: string, status: int, code: string, message: string}>  $partialFailures
     */
    public function __construct(
        public AiIntentRouteResult $route,
        public array $proposals = [],
        public array $partialFailures = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'route' => $this->route->toArray(),
            'dispatch' => $this->route->dispatch,
            'proposals' => $this->proposals,
            'partial_failures' => $this->partialFailures,
        ];
    }
}
