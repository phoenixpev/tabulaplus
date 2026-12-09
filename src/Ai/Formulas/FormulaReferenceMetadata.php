<?php

declare(strict_types=1);

namespace Tabula\Ai\Formulas;

use Tabula\Columns\Column;

/**
 * Immutable request-scoped allowlist of visible, non-masked, non-sensitive columns referenceable in AI formulas.
 */
final readonly class FormulaReferenceMetadata
{
    /**
     * @param  array<string, Column<mixed>>  $allowedColumns
     * @param  array<string, array{
     *     key: string,
     *     label: string,
     *     value_type: string,
     *     sql_compilable: bool,
     *     description?: string,
     *     unit?: string,
     * }>  $columnMeta
     */
    public function __construct(
        public array $allowedColumns,
        public array $columnMeta,
        public ?object $nativeContext = null,
    ) {}

    public function hasColumn(string $key): bool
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

    public function isSqlCompilable(string $key): bool
    {
        return (bool) ($this->columnMeta[$key]['sql_compilable'] ?? false);
    }

    /**
     * @return list<array{
     *     key: string,
     *     label: string,
     *     value_type: string,
     *     sql_compilable: bool,
     *     description?: string,
     *     unit?: string,
     * }>
     */
    public function toSchemaColumns(): array
    {
        return array_values($this->columnMeta);
    }
}
