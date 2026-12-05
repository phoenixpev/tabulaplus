<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Tabula\AbstractTable;
use Tabula\Enums\DetailPresentation;

/**
 * Modal/drawer action preset hydrating a child AbstractTable inside a managed dialog.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Action<TRow>
 */
class TableModalAction extends Action
{
    public static function make(string $key = 'table_modal', ?string $label = 'View Records'): static
    {
        return new static($key, $label);
    }

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function table(
        string $tableClass,
        ?Closure $configure = null,
        DetailPresentation $presentation = DetailPresentation::Modal,
        string $drawerWidth = 'xl',
    ): static {
        return $this->tableModal($tableClass, $configure, $presentation, $drawerWidth);
    }

    public function presentation(DetailPresentation $presentation): static
    {
        $this->modalPresentation = $presentation;

        return $this;
    }

    public function drawerWidth(string $width): static
    {
        $this->modalDrawerWidth = $width;

        return $this;
    }
}
