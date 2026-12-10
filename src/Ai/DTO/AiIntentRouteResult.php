<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Validated, allowlist-intersected stage-1 intent route result safe to serialize on the wire.
 */
final readonly class AiIntentRouteResult
{
    /**
     * @param  list<string>  $capabilities  ordered, 1..N, subset of the gated set, never empty
     * @param  list<string>  $alternatives  gated but not selected
     * @param  list<array{capability: string, reason: string}>  $excluded
     */
    public function __construct(
        public string $routeId,
        public array $capabilities,
        public array $alternatives,
        public array $excluded,
        public string $primary,
        public float $confidence,
        public string $reason,
        public string $routedBy,
        public string $dispatch,
        public ?string $degraded,
        public string $schemaHash,
        public bool $cached = false,
        public ?AiTokenUsage $usage = null,
        public ?string $model = null,
    ) {}

    /**
     * Excludes $usage/$model (mirrors AiFormattingProposal::toArray()).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'route_id' => $this->routeId,
            'capabilities' => $this->capabilities,
            'alternatives' => $this->alternatives,
            'excluded' => $this->excluded,
            'primary' => $this->primary,
            'confidence' => $this->confidence,
            'reason' => $this->reason,
            'routed_by' => $this->routedBy,
            'dispatch' => $this->dispatch,
            'degraded' => $this->degraded,
            'schema_hash' => $this->schemaHash,
            'cached' => $this->cached,
        ];
    }
}
