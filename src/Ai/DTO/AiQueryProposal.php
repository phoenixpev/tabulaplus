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
        );
    }

    /**
     * Cacheable payload containing only validated query state and pure pinning/comparison/prefill rules (never resolved rows).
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

        return $payload;
    }
}
