<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

/**
 * Classic Tabula grid layout mode ("tabula:view-table").
 */
class TableView extends TableViewMode
{
    public static function make(): static
    {
        return new static;
    }

    public function key(): string
    {
        return 'table';
    }

    public function label(): string
    {
        return 'Table';
    }

    public function component(): string
    {
        return 'tabula:view-table';
    }

    public function icon(): ?string
    {
        return $this->customIcon ?? 'table';
    }

    public function viewType(): string
    {
        return 'table';
    }
}
