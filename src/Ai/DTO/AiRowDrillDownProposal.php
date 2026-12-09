<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable live-resolved row drill-down proposal attached to AiQueryProposal.
 */
final readonly class AiRowDrillDownProposal
{
    /**
     * @param  list<string>  $droppedFields
     */
    public function __construct(
        public AiRowDrillDownRule $rule,
        public bool $matched,
        public ?AiRowDrillDownTarget $target = null,
        public bool $hasMoreMatches = false,
        public array $droppedFields = [],
    ) {}

    /**
     * @return array{
     *     matched: bool,
     *     has_more_matches: bool,
     *     rule: array<string, mixed>,
     *     target: array<string, mixed>|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'matched' => $this->matched,
            'has_more_matches' => $this->hasMoreMatches,
            'rule' => $this->rule->toArray(),
            'target' => $this->target?->toArray(),
        ];
    }
}
