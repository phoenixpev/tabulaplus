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
     * @param  list<array{type: string, key: string, label: string, value_label: string, meta?: array<string, mixed>}>  $appliedChips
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
        public ?string $responseLocale = null,
        public ?string $responseDir = null,
        public ?AiWorkflowPrefill $prefill = null,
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
            responseLocale: $this->responseLocale,
            responseDir: $this->responseDir,
            prefill: $this->prefill,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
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

        if ($this->prefill !== null) {
            $data['prefill'] = $this->prefill->toArray();
        }

        if ($this->responseLocale !== null) {
            $data['response_locale'] = $this->responseLocale;
            $data['response_dir'] = $this->responseDir;
        }

        return $data;
    }
}
