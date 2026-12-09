<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use Tabula\Query\TableQueryState;

/**
 * Immutable validated query proposal returned to the HTTP layer and frontend preview bar.
 */
final readonly class AiQueryProposal
{
    /**
     * @param  array<string, mixed>  $patch
     * @param  list<array{type: string, key: string, label: string, value_label: string}>  $appliedChips
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     */
    public function __construct(
        public string $proposalId,
        public TableQueryState $validatedState,
        public array $patch,
        public array $appliedChips,
        public string $explanation,
        public float $confidence,
        public array $ambiguities,
        public array $droppedFields,
        public bool $cached,
        public string $schemaHash,
        public ?AiTokenUsage $usage = null,
        public ?AiCompareRowsRule $compareRowsRule = null,
        public ?AiCompareRowsProposal $compareRows = null,
    ) {}

    public function withCached(bool $cached): self
    {
        return new self(
            proposalId: $this->proposalId,
            validatedState: $this->validatedState,
            patch: $this->patch,
            appliedChips: $this->appliedChips,
            explanation: $this->explanation,
            confidence: $this->confidence,
            ambiguities: $this->ambiguities,
            droppedFields: $this->droppedFields,
            cached: $cached,
            schemaHash: $this->schemaHash,
            usage: $this->usage,
            compareRowsRule: $this->compareRowsRule,
            compareRows: $this->compareRows,
        );
    }

    public function withCompareRows(?AiCompareRowsProposal $compareRows): self
    {
        return new self(
            proposalId: $this->proposalId,
            validatedState: $this->validatedState,
            patch: $this->patch,
            appliedChips: $this->appliedChips,
            explanation: $this->explanation,
            confidence: $this->confidence,
            ambiguities: $this->ambiguities,
            droppedFields: $this->droppedFields,
            cached: $this->cached,
            schemaHash: $this->schemaHash,
            usage: $this->usage,
            compareRowsRule: $this->compareRowsRule,
            compareRows: $compareRows,
        );
    }

    /**
     * Serialize rule-level translation for response caching without storing live row payloads.
     *
     * @return array<string, mixed>
     */
    public function toCacheArray(): array
    {
        $payload = [
            'proposal_id' => $this->proposalId,
            'schema_hash' => $this->schemaHash,
            'patch' => $this->patch,
            'validated_state' => $this->validatedState->toArray(),
            'applied_chips' => $this->appliedChips,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'dropped_fields' => $this->droppedFields,
            'cached' => $this->cached,
        ];

        if ($this->compareRowsRule !== null) {
            $payload['compare_rows_rule'] = $this->compareRowsRule->toArray();
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'proposal_id' => $this->proposalId,
            'schema_hash' => $this->schemaHash,
            'patch' => $this->patch,
            'validated_state' => $this->validatedState->toArray(),
            'applied_chips' => $this->appliedChips,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'dropped_fields' => $this->droppedFields,
            'cached' => $this->cached,
        ];

        if ($this->compareRows !== null) {
            $payload['compare_rows'] = $this->compareRows->toArray();
        }

        return $payload;
    }
}
