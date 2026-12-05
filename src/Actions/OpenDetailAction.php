<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Tabula\Enums\ActionType;
use Tabula\Enums\DetailPresentation;

/**
 * Row action preset opening the row's ExpandableRow inline panel or slide-over drawer.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends RowAction<TRow>
 */
class OpenDetailAction extends RowAction
{
    protected DetailPresentation $detailPresentation = DetailPresentation::Inline;

    public static function make(string $key = 'open_detail', ?string $label = 'Details'): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void
    {
        $this->type = ActionType::Frontend;
        $this->icon = 'eye';
        $this->frontend('tabula:open-detail', ['presentation' => $this->detailPresentation->value]);
    }

    public function presentation(DetailPresentation $presentation): static
    {
        $this->detailPresentation = $presentation;
        $this->frontend('tabula:open-detail', ['presentation' => $presentation->value]);

        return $this;
    }
}
