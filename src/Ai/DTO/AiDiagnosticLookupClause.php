<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable allowlisted lookup predicate used in Mode 1 missing-record diagnostics.
 */
final readonly class AiDiagnosticLookupClause
{
    public function __construct(
        public string $column,
        public string $operator,
        public string $value,
    ) {}

    /**
     * @return array{column: string, operator: string, value: string}
     */
    public function toArray(): array
    {
        return [
            'column' => $this->column,
            'operator' => $this->operator,
            'value' => $this->value,
        ];
    }
}
