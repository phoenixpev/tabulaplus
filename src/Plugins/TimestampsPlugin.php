<?php

declare(strict_types=1);

namespace Tabula\Plugins;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\DateColumn;
use Tabula\Contracts\TablePlugin;
use Tabula\TableBuilder;

/**
 * Appends standard created_at and updated_at DateColumns without duplicating existing column keys.
 */
final readonly class TimestampsPlugin implements TablePlugin
{
    public function __construct(
        public bool $created = true,
        public bool $updated = true,
        public bool $sortable = true,
        public bool $hiddenByDefault = false,
        public string $format = 'datetime',
    ) {}

    public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void
    {
        if ($this->created) {
            $builder->addColumn(
                DateColumn::make('created_at', 'Created At')
                    ->format($this->format)
                    ->sortable($this->sortable)
                    ->hiddenByDefault($this->hiddenByDefault),
            );
        }

        if ($this->updated) {
            $builder->addColumn(
                DateColumn::make('updated_at', 'Updated At')
                    ->format($this->format)
                    ->sortable($this->sortable)
                    ->hiddenByDefault($this->hiddenByDefault),
            );
        }
    }
}
