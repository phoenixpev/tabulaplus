<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable validated formula proposal and live server-evaluated sample row preview returned to the UI.
 */
final readonly class AiFormulaProposal
{
    /**
     * @param  list<string>  $referencedColumns
     * @param  list<string>  $ambiguities
     * @param  list<string>  $warnings
     * @param  list<AiFormulaPreviewRow>  $previewRows
     */
    public function __construct(
        public string $proposalId,
        public string $label,
        public string $expression,
        public string $format,
        public ?int $decimals,
        public ?string $currencyCode,
        public ?string $prefix,
        public ?string $suffix,
        public bool $sqlSortable,
        public bool $sqlCompilable,
        public ?string $sqlNonCompilableReason,
        public array $referencedColumns,
        public string $explanation,
        public float $confidence,
        public array $ambiguities,
        public array $warnings,
        public array $previewRows,
        public bool $cached,
        public string $schemaHash,
        public ?AiTokenUsage $usage = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'proposal_id' => $this->proposalId,
            'label' => $this->label,
            'expression' => $this->expression,
            'format' => $this->format,
            'decimals' => $this->decimals,
            'currency_code' => $this->currencyCode,
            'prefix' => $this->prefix,
            'suffix' => $this->suffix,
            'sql_sortable' => $this->sqlSortable,
            'sql_compilable' => $this->sqlCompilable,
            'sql_non_compilable_reason' => $this->sqlNonCompilableReason,
            'referenced_columns' => $this->referencedColumns,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'warnings' => $this->warnings,
            'preview_rows' => array_map(
                static fn (AiFormulaPreviewRow $row): array => $row->toArray(),
                $this->previewRows,
            ),
            'cached' => $this->cached,
            'schema_hash' => $this->schemaHash,
        ];
    }
}
