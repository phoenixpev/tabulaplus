<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\TableBuilder;

/**
 * Composable plugin contract bundling reusable columns, filters, actions, views, and config hooks.
 */
interface TablePlugin
{
    public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void;
}
