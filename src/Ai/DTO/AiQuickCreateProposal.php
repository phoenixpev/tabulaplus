<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable validated quick-create pre-fill proposal returned to the HTTP layer and <TableQuickCreateRow>.
 */
final readonly class AiQuickCreateProposal
{
    /**
     * @param  'fill_empty'|'overwrite'  $mergeMode
     * @param  array<string, mixed>  $values
     * @param  array<string, AiQuickCreateFieldResult>  $fields
     * @param  array<string, list<string>>  $validationErrors
     * @param  list<array{field: string, label: string, reason: string}>  $missingRequiredFields
     * @param  list<string>  $droppedFields
     * @param  list<string>  $warnings
     */
    public function __construct(
        public string $proposalId,
        public string $schemaHash,
        public string $mergeMode,
        public array $values,
        public array $fields,
        public array $validationErrors,
        public array $missingRequiredFields,
        public array $droppedFields,
        public array $warnings,
        public string $explanation,
        public float $confidence,
        public bool $readyToCreate,
        public bool $cached,
        public ?AiTokenUsage $usage = null,
    ) {}

    public function withCached(bool $cached): self
    {
        return new self(
            proposalId: $this->proposalId,
            schemaHash: $this->schemaHash,
            mergeMode: $this->mergeMode,
            values: $this->values,
            fields: $this->fields,
            validationErrors: $this->validationErrors,
            missingRequiredFields: $this->missingRequiredFields,
            droppedFields: $this->droppedFields,
            warnings: $this->warnings,
            explanation: $this->explanation,
            confidence: $this->confidence,
            readyToCreate: $this->readyToCreate,
            cached: $cached,
            usage: $this->usage,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $serializedFields = [];

        foreach ($this->fields as $name => $result) {
            $serializedFields[$name] = $result->toArray();
        }

        return [
            'proposal_id' => $this->proposalId,
            'schema_hash' => $this->schemaHash,
            'merge_mode' => $this->mergeMode,
            'values' => $this->values,
            'fields' => $serializedFields,
            'validation_errors' => $this->validationErrors,
            'missing_required_fields' => $this->missingRequiredFields,
            'dropped_fields' => $this->droppedFields,
            'warnings' => $this->warnings,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ready_to_create' => $this->readyToCreate,
            'cached' => $this->cached,
        ];
    }
}
