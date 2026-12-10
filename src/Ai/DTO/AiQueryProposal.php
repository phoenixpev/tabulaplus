<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use Tabula\Query\TableQueryState;

/**
 * Immutable validated query proposal returned to the HTTP layer and frontend preview bar.
 */
final readonly class AiQueryProposal
{
    /** @var array<string, mixed> */
    public array $uiPatch;

    public ?AiRowPinRule $rowPinRule;

    public ?AiRowPinProposal $rowPinning;

    public ?AiCompareRowsRule $compareRowsRule;

    public ?AiCompareRowsProposal $compareRows;

    public ?string $responseLocale;

    public ?string $responseDir;

    public ?AiWorkflowPrefill $prefill;

    /**
     * @param  array<string, mixed>  $patch
     * @param  list<array{type: string, key: string, label: string, value_label: string, meta?: array<string, mixed>}>  $appliedChips
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     * @param  array<string, mixed>|string  $uiPatch
     * @param  list<AiClarificationPrompt>  $clarifications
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
        array|string $uiPatch = [],
        AiRowPinRule|string|null $rowPinRule = null,
        ?AiRowPinProposal $rowPinning = null,
        ?AiCompareRowsRule $compareRowsRule = null,
        ?AiCompareRowsProposal $compareRows = null,
        ?string $responseLocale = null,
        ?string $responseDir = null,
        ?AiWorkflowPrefill $prefill = null,
        public ?AiRowDrillDownRule $rowDrillDownRule = null,
        public ?AiRowDrillDownProposal $rowDrillDown = null,
        public ?AiChartProposal $chartProposal = null,
        public ?AiChartPreviewResult $chartPreview = null,
        public array $clarifications = [],
        public ?AiProposalImpactPreview $impactPreview = null,
    ) {
        $this->uiPatch = is_array($uiPatch) ? $uiPatch : [];
        $this->rowPinRule = $rowPinRule instanceof AiRowPinRule ? $rowPinRule : null;
        $this->rowPinning = $rowPinning;
        $this->compareRowsRule = $compareRowsRule;
        $this->compareRows = $compareRows;
        $this->responseLocale = is_string($uiPatch)
            ? ($uiPatch !== '' ? $uiPatch : $responseLocale)
            : $responseLocale;
        $this->responseDir = is_string($rowPinRule)
            ? ($rowPinRule !== '' ? $rowPinRule : $responseDir)
            : $responseDir;
        $this->prefill = $prefill;
    }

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
            uiPatch: $this->uiPatch,
            rowPinRule: $this->rowPinRule,
            rowPinning: $this->rowPinning,
            compareRowsRule: $this->compareRowsRule,
            compareRows: $this->compareRows,
            responseLocale: $this->responseLocale,
            responseDir: $this->responseDir,
            prefill: $this->prefill,
            rowDrillDownRule: $this->rowDrillDownRule,
            rowDrillDown: $this->rowDrillDown,
            chartProposal: $this->chartProposal,
            chartPreview: $this->chartPreview,
            clarifications: $this->clarifications,
            impactPreview: $this->impactPreview,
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
            uiPatch: $this->uiPatch,
            rowPinRule: $this->rowPinRule,
            rowPinning: $this->rowPinning,
            compareRowsRule: $this->compareRowsRule,
            compareRows: $this->compareRows,
            responseLocale: $this->responseLocale,
            responseDir: $this->responseDir,
            prefill: $this->prefill,
            rowDrillDownRule: $this->rowDrillDownRule,
            rowDrillDown: $proposal,
            chartProposal: $this->chartProposal,
            chartPreview: $this->chartPreview,
            clarifications: $this->clarifications,
            impactPreview: $this->impactPreview,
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
            uiPatch: $this->uiPatch,
            rowPinRule: $this->rowPinRule,
            rowPinning: $this->rowPinning,
            compareRowsRule: $this->compareRowsRule,
            compareRows: $this->compareRows,
            responseLocale: $this->responseLocale,
            responseDir: $this->responseDir,
            prefill: $this->prefill,
            rowDrillDownRule: $this->rowDrillDownRule,
            rowDrillDown: $this->rowDrillDown,
            chartProposal: $this->chartProposal,
            chartPreview: $chartPreview,
            clarifications: $this->clarifications,
            impactPreview: $this->impactPreview,
        );
    }

    public function withRowPinning(?AiRowPinProposal $rowPinning): self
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
            uiPatch: $this->uiPatch,
            rowPinRule: $this->rowPinRule,
            rowPinning: $rowPinning,
            compareRowsRule: $this->compareRowsRule,
            compareRows: $this->compareRows,
            responseLocale: $this->responseLocale,
            responseDir: $this->responseDir,
            prefill: $this->prefill,
            rowDrillDownRule: $this->rowDrillDownRule,
            rowDrillDown: $this->rowDrillDown,
            chartProposal: $this->chartProposal,
            chartPreview: $this->chartPreview,
            clarifications: $this->clarifications,
            impactPreview: $this->impactPreview,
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
            uiPatch: $this->uiPatch,
            rowPinRule: $this->rowPinRule,
            rowPinning: $this->rowPinning,
            compareRowsRule: $this->compareRowsRule,
            compareRows: $compareRows,
            responseLocale: $this->responseLocale,
            responseDir: $this->responseDir,
            prefill: $this->prefill,
            rowDrillDownRule: $this->rowDrillDownRule,
            rowDrillDown: $this->rowDrillDown,
            chartProposal: $this->chartProposal,
            chartPreview: $this->chartPreview,
            clarifications: $this->clarifications,
            impactPreview: $this->impactPreview,
        );
    }

    /**
     * @param  list<AiClarificationPrompt>  $clarifications
     * @param  list<string>|null  $droppedFields
     * @param  list<string>|null  $ambiguities
     */
    public function withClarifications(array $clarifications, ?array $droppedFields = null, ?array $ambiguities = null): self
    {
        $mergedDropped = $droppedFields !== null
            ? array_values(array_unique([...$this->droppedFields, ...$droppedFields]))
            : $this->droppedFields;

        return new self(
            proposalId: $this->proposalId,
            validatedState: $this->validatedState,
            patch: $this->patch,
            appliedChips: $this->appliedChips,
            explanation: $this->explanation,
            confidence: $this->confidence,
            ambiguities: $ambiguities ?? $this->ambiguities,
            droppedFields: $mergedDropped,
            cached: $this->cached,
            schemaHash: $this->schemaHash,
            usage: $this->usage,
            uiPatch: $this->uiPatch,
            rowPinRule: $this->rowPinRule,
            rowPinning: $this->rowPinning,
            compareRowsRule: $this->compareRowsRule,
            compareRows: $this->compareRows,
            responseLocale: $this->responseLocale,
            responseDir: $this->responseDir,
            prefill: $this->prefill,
            rowDrillDownRule: $this->rowDrillDownRule,
            rowDrillDown: $this->rowDrillDown,
            chartProposal: $this->chartProposal,
            chartPreview: $this->chartPreview,
            clarifications: $clarifications,
            impactPreview: $this->impactPreview,
        );
    }

    /**
     * Cache-safe payload containing only validated query state and pure rule/proposal specs (never resolved rows, tb1_ keys, or live chart_preview numbers).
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
            'row_pin_rule' => $this->rowPinRule?->toCacheArray(),
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'dropped_fields' => $this->droppedFields,
        ];

        if ($this->uiPatch !== []) {
            $payload['ui_patch'] = $this->uiPatch;
        }

        if ($this->compareRowsRule !== null) {
            $payload['compare_rows_rule'] = $this->compareRowsRule->toArray();
        }

        if ($this->prefill !== null) {
            $payload['prefill'] = $this->prefill->toArray();
        }

        if ($this->responseLocale !== null) {
            $payload['response_locale'] = $this->responseLocale;
            $payload['response_dir'] = $this->responseDir;
        }

        if ($this->rowDrillDownRule !== null) {
            $payload['row_drill_down_rule'] = $this->rowDrillDownRule->toCacheArray();
        }

        if ($this->chartProposal !== null) {
            $payload['chart_proposal'] = $this->chartProposal->toArray();
        }

        if ($this->clarifications !== []) {
            $payload['clarifications'] = array_map(
                static fn (AiClarificationPrompt $prompt): array => $prompt->toArray(),
                $this->clarifications,
            );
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
            'row_pinning' => $this->rowPinning?->toArray(),
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'dropped_fields' => $this->droppedFields,
            'cached' => $this->cached,
        ];

        if ($this->uiPatch !== []) {
            $payload['ui_patch'] = $this->uiPatch;
        }

        if ($this->compareRows !== null) {
            $payload['compare_rows'] = $this->compareRows->toArray();
        }

        if ($this->prefill !== null) {
            $payload['prefill'] = $this->prefill->toArray();
        }

        if ($this->responseLocale !== null) {
            $payload['response_locale'] = $this->responseLocale;
            $payload['response_dir'] = $this->responseDir;
        }

        if ($this->rowDrillDown !== null) {
            $payload['row_drill_down'] = $this->rowDrillDown->toArray();
        }

        if ($this->chartProposal !== null) {
            $payload['chart_proposal'] = $this->chartProposal->toArray();
        }

        if ($this->chartPreview !== null) {
            $payload['chart_preview'] = $this->chartPreview->toArray();
        }

        if ($this->clarifications !== []) {
            $payload['clarifications'] = array_map(
                static fn (AiClarificationPrompt $prompt): array => $prompt->toArray(),
                $this->clarifications,
            );
        }

        if ($this->impactPreview !== null) {
            $payload['impact_preview'] = $this->impactPreview->toArray();
        }

        return $payload;
    }

    public function withImpactPreview(?AiProposalImpactPreview $impactPreview): self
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
            uiPatch: $this->uiPatch,
            rowPinRule: $this->rowPinRule,
            rowPinning: $this->rowPinning,
            compareRowsRule: $this->compareRowsRule,
            compareRows: $this->compareRows,
            responseLocale: $this->responseLocale,
            responseDir: $this->responseDir,
            prefill: $this->prefill,
            rowDrillDownRule: $this->rowDrillDownRule,
            rowDrillDown: $this->rowDrillDown,
            chartProposal: $this->chartProposal,
            chartPreview: $this->chartPreview,
            clarifications: $this->clarifications,
            impactPreview: $impactPreview,
        );
    }
}
