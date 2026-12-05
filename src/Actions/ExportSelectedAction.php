<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Tabula\Enums\ActionType;

/**
 * Bulk action preset triggering export for currently selected rows/cohort.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends BulkAction<TRow>
 */
class ExportSelectedAction extends BulkAction
{
    protected string $exportFormat = 'csv';

    public static function make(string $key = 'export_selected', ?string $label = 'Export Selected'): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void
    {
        $this->type = ActionType::Frontend;
        $this->icon = 'arrow-down-tray';
        $this->frontend('tabula:export-selected', ['format' => $this->exportFormat]);
    }

    public function format(string $format): static
    {
        $this->exportFormat = $format;
        $this->frontend('tabula:export-selected', ['format' => $format]);

        return $this;
    }
}
