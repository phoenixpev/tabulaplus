<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Http\Request;
use Tabula\Columns\Column;
use Tabula\TableBuilder;

/**
 * Decoupled bridge contract resolving eligible conditional formatting field schemas from visible columns.
 */
interface AiFormattingFieldResolver
{
    /**
     * Resolve formattable field definitions for the current viewer's visible columns.
     *
     * @param  list<Column<mixed>>  $visibleColumns
     * @return list<array<string, mixed>>
     */
    public function resolve(array $visibleColumns, TableBuilder $builder, Request $request): array;
}
