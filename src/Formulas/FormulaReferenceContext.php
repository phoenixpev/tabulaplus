<?php

declare(strict_types=1);

namespace Tabula\Formulas;

use Tabula\Columns\Column;

/**
 * Immutable request-scoped allowlist of columns and metadata available to formulas.
 */
final readonly class FormulaReferenceContext
{
    /**
     * @param  array<string, Column<mixed>>  $allowedColumns
     * @param  list<array{key: string, label: string, value_type: string, sql_compilable: bool}>  $columnMetadata
     * @param  array<string, array{key: string, label: string, value_type: string, sql_compilable: bool}>  $metadataByKey
     */
    public function __construct(
        public array $allowedColumns,
        public array $columnMetadata,
        public array $metadataByKey,
    ) {}

    public static function empty(): self
    {
        return new self([], [], []);
    }

    public function allowsColumn(string $key): bool
    {
        return isset($this->allowedColumns[$key]);
    }

    /**
     * @return Column<mixed>|null
     */
    public function column(string $key): ?Column
    {
        return $this->allowedColumns[$key] ?? null;
    }

    public function valueType(string $key): string
    {
        return $this->metadataByKey[$key]['value_type'] ?? 'unknown';
    }

    public function isSqlCompilable(string $key): bool
    {
        return $this->metadataByKey[$key]['sql_compilable'] ?? false;
    }
}
