<?php

declare(strict_types=1);

namespace Tabula\Plugins;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\ForceDeleteAction;
use Tabula\Actions\RestoreAction;
use Tabula\Contracts\TablePlugin;
use Tabula\Filters\TrashedFilter;
use Tabula\TableBuilder;

/**
 * Adds SoftDeletes TrashedFilter, RestoreAction, and ForceDeleteAction to a table without duplicating existing keys.
 */
final readonly class SoftDeletesPlugin implements TablePlugin
{
    public function __construct(
        public bool $trashedFilter = true,
        public bool $rowActions = true,
        public bool $bulkActions = true,
    ) {}

    public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void
    {
        if ($this->trashedFilter) {
            $builder->addFilter(TrashedFilter::make('trashed', 'Trashed'));
        }

        if ($this->rowActions) {
            $builder->addRowAction(RestoreAction::make());
            $builder->addRowAction(ForceDeleteAction::make());
        }

        if ($this->bulkActions) {
            $builder->addBulkAction(RestoreAction::make());
            $builder->addBulkAction(ForceDeleteAction::make());
        }
    }
}
