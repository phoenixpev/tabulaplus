<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable validated conditional formatting proposal returned to the HTTP layer and frontend preview banner.
 */
final readonly class AiFormattingProposal
{
    /**
     * @param  list<array<string, mixed>>  $proposedRules
     * @param  list<string>  $ambiguities
     * @param  list<array{index: int, name: ?string, reason: string}>  $droppedRules
     */
    public function __construct(
        public string $proposalId,
        public string $schemaHash,
        public string $mergeMode,
        public array $proposedRules,
        public string $explanation,
        public float $confidence,
        public array $ambiguities,
        public array $droppedRules,
        public bool $cached,
        public ?AiTokenUsage $usage = null,
        public ?AiProposalImpactPreview $impactPreview = null,
        public bool $transient = false,
        public int $maxTransientRules = AiCompoundProposal::MAX_TRANSIENT_RULES,
    ) {}

    public function withCached(bool $cached): self
    {
        return new self(
            proposalId: $this->proposalId,
            schemaHash: $this->schemaHash,
            mergeMode: $this->mergeMode,
            proposedRules: $this->proposedRules,
            explanation: $this->explanation,
            confidence: $this->confidence,
            ambiguities: $this->ambiguities,
            droppedRules: $this->droppedRules,
            cached: $cached,
            usage: $this->usage,
            impactPreview: $this->impactPreview,
            transient: $this->transient,
            maxTransientRules: $this->maxTransientRules,
        );
    }

    public function withImpactPreview(?AiProposalImpactPreview $preview): self
    {
        return new self(
            proposalId: $this->proposalId,
            schemaHash: $this->schemaHash,
            mergeMode: $this->mergeMode,
            proposedRules: $this->proposedRules,
            explanation: $this->explanation,
            confidence: $this->confidence,
            ambiguities: $this->ambiguities,
            droppedRules: $this->droppedRules,
            cached: $this->cached,
            usage: $this->usage,
            impactPreview: $preview,
            transient: $this->transient,
            maxTransientRules: $this->maxTransientRules,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'proposal_id' => $this->proposalId,
            'schema_hash' => $this->schemaHash,
            'merge_mode' => $this->mergeMode,
            'proposed_rules' => $this->proposedRules,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'dropped_rules' => $this->droppedRules,
            'cached' => $this->cached,
            'transient' => $this->transient,
            'max_transient_rules' => $this->maxTransientRules,
        ];

        if ($this->impactPreview !== null) {
            $payload['impact_preview'] = $this->impactPreview->toArray();
        }

        return $payload;
    }
}
