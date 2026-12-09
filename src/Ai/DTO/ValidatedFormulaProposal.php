<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable intermediate representation produced by AiFormulaProposalValidator after AST & metadata verification.
 */
final readonly class ValidatedFormulaProposal
{
    /**
     * @param  list<string>  $referencedColumns
     * @param  list<string>  $ambiguities
     * @param  list<string>  $warnings
     * @param  list<string>  $droppedFields
     */
    public function __construct(
        public object $ast,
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
        public array $droppedFields = [],
        public ?AiTokenUsage $usage = null,
    ) {}
}
