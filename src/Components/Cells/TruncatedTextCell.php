<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Illuminate\Http\Request;
use Tabula\Enums\FullTextDisplay;

/**
 * Truncated text cell component ("tabula:truncated-text") with optional tooltip, info button, and full-text display mode.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends TextCell<TRow>
 */
class TruncatedTextCell extends TextCell
{
    protected int $maxLength = 40;

    protected bool $showTooltip = true;

    protected bool $expandable = false;

    protected bool $infoButton = true;

    protected FullTextDisplay $fullTextDisplay = FullTextDisplay::Hover;

    protected ?string $modalTitle = null;

    public function component(): string
    {
        return 'tabula:truncated-text';
    }

    public function maxLength(int $characters): static
    {
        $this->maxLength = max(1, $characters);

        return $this;
    }

    public function tooltip(bool $show = true): static
    {
        $this->showTooltip = $show;

        return $this;
    }

    public function expandable(bool $expandable = true): static
    {
        $this->expandable = $expandable;

        return $this;
    }

    public function showFullTextIn(FullTextDisplay $display = FullTextDisplay::Hover): static
    {
        $this->fullTextDisplay = $display;

        return $this;
    }

    public function infoButton(bool $enabled = true): static
    {
        $this->infoButton = $enabled;

        return $this;
    }

    public function modalTitle(?string $title = null): static
    {
        $this->modalTitle = $title;

        return $this;
    }

    /**
     * @return array{
     *     monospace: bool,
     *     copyable: bool,
     *     empty_text: string|null,
     *     max_length: int,
     *     show_tooltip: bool,
     *     tooltip: bool,
     *     expandable: bool,
     *     info_button: bool,
     *     full_text_display: 'hover'|'popover'|'modal',
     *     modal_title: string|null,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'max_length' => $this->maxLength,
            'show_tooltip' => $this->showTooltip,
            'tooltip' => $this->showTooltip,
            'expandable' => $this->expandable,
            'info_button' => $this->infoButton,
            'full_text_display' => $this->fullTextDisplay->value,
            'modal_title' => $this->modalTitle,
        ];
    }
}
