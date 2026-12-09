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
        public ?AiRowDrillDownRule $rowDrillDownRule = null,
        public ?AiRowDrillDownProposal $rowDrillDown = null,
        public ?AiChartProposal $chartProposal = null,
        public ?AiChartPreviewResult $chartPreview = null,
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
            rowDrillDownRule: $this->rowDrillDownRule,
            rowDrillDown: $this->rowDrillDown,
            chartProposal: $this->chartProposal,
            chartPreview: $this->chartPreview,
        );
    }

    public function withRowDrillDown(?AiRowDrillDownProposal $proposal): self
    {
        $mergedDropped = $proposal !== null && $proposal->droppedFields !== []
            ? array_values(array_unique([...$this->droppedFields, ...$proposal->droppedFields]))
            : $this->droppedFields;

        return new self(
            proposalId: $this->proposalId,
            validatedState: $this->validatedState,
            patch: $this->patch,
            appliedChips: $this->appliedChips,
            explanation: $this->explanation,
            confidence: $this->confidence,
            ambiguities: $this->ambiguities,
            droppedFields: $mergedDropped,
            cached: $this->cached,
            schemaHash: $this->schemaHash,
            usage: $this->usage,
            rowDrillDownRule: $this->rowDrillDownRule,
            rowDrillDown: $proposal,
            chartProposal: $this->chartProposal,
            chartPreview: $this->chartPreview,
        );
    }

    public function withChartPreview(?AiChartPreviewResult $chartPreview): self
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
            rowDrillDownRule: $this->rowDrillDownRule,
            rowDrillDown: $this->rowDrillDown,
            chartProposal: $this->chartProposal,
            chartPreview: $chartPreview,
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
            'patch' => $this->patch,
            'validated_state' => $this->validatedState->toArray(),
            'applied_chips' => $this->appliedChips,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'dropped_fields' => $this->droppedFields,
            'cached' => $this->cached,
        ];

        if ($this->rowDrillDown !== null) {
            $payload['row_drill_down'] = $this->rowDrillDown->toArray();
        }

        if ($this->chartProposal !== null) {
            $payload['chart_proposal'] = $this->chartProposal->toArray();
        }

        if ($this->chartPreview !== null) {
            $payload['chart_preview'] = $this->chartPreview->toArray();
        }

        return $payload;
    }

    /**
     * Cache-safe representation storing rule/proposal specs only (never resolved row data, tb1_ keys, or live chart_preview numbers).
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

        if ($this->rowDrillDownRule !== null) {
            $payload['row_drill_down_rule'] = $this->rowDrillDownRule->toCacheArray();
        }

        if ($this->chartProposal !== null) {
            $payload['chart_proposal'] = $this->chartProposal->toArray();
        }

        return $payload;
    }
}
