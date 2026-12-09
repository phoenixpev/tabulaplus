<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable server-validated batch cell edit staging response returned by POST {base}/ai/batch-edits.
 */
final readonly class AiBatchEditStagingResult
{
    /**
     * @param  array<string, mixed>|null  $targetQueryPatch
     * @param  list<array{type: string, key: string, label: string, value_label: string}>  $targetChips
     * @param  list<AiStagedCellDraft>  $drafts
     * @param  list<string>  $ambiguities
     * @param  list<array{column_key: string, reason: string}>  $droppedEdits
     * @param  list<string>  $droppedFields
     * @param  array{unauthorized_count: int, locked_count: int, validation_failed_count: int, unchanged_count: int}  $skippedSummary
     * @param  list<array{row_key: string, row_label: string, column: string, column_label: string, messages: list<string>}>  $validationSkipped
     */
    public function __construct(
        public string $proposalId,
        public string $schemaHash,
        public string $targetScope,
        public ?array $targetQueryPatch,
        public array $targetChips,
        public array $drafts,
        public string $explanation,
        public float $confidence,
        public array $ambiguities,
        public array $droppedEdits,
        public array $droppedFields,
        public array $skippedSummary,
        public array $validationSkipped,
        public int $totalMatchingRows,
        public int $affectedRowCount,
        public bool $truncated,
        public int $cappedAt,
        public ?AiTokenUsage $usage = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'proposal_id' => $this->proposalId,
            'schema_hash' => $this->schemaHash,
            'target_scope' => $this->targetScope,
            'target_query_patch' => $this->targetQueryPatch,
            'target_chips' => $this->targetChips,
            'drafts' => array_map(
                static fn (AiStagedCellDraft $draft): array => $draft->toArray(),
                $this->drafts,
            ),
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'dropped_edits' => $this->droppedEdits,
            'dropped_fields' => $this->droppedFields,
            'skipped_summary' => $this->skippedSummary,
            'validation_skipped' => $this->validationSkipped,
            'total_matching_rows' => $this->totalMatchingRows,
            'affected_row_count' => $this->affectedRowCount,
            'truncated' => $this->truncated,
            'capped_at' => $this->cappedAt,
        ];
    }
}
