<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Validation\ValidationException;
use Tabula\Columns\Column;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Decoupled bridge contract delegating rule validation and per-viewer read reconciliation to FEAT-06.
 */
interface AiFormattingRuleSanitizer
{
    /**
     * Validate and normalize candidate conditional formatting rules or throw ValidationException on failure.
     *
     * @param  array<mixed>  $rawRules
     * @param  list<Column<mixed>>  $visibleColumns
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException
     */
    public function validateOrFail(array $rawRules, TableConfig $config, array $visibleColumns, TableBuilder $builder): array;

    /**
     * Prune unauthorized or stale conditional formatting rules for the current viewer without throwing.
     *
     * @param  array<mixed>  $rawRules
     * @param  list<Column<mixed>>  $visibleColumns
     * @return list<array<string, mixed>>
     */
    public function sanitizeForRead(array $rawRules, TableConfig $config, array $visibleColumns, TableBuilder $builder): array;
}
