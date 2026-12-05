<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Illuminate\Http\Request;

/**
 * Truncated text cell component ("tabula:truncated-text") with optional tooltip and inline expand toggle.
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

    /**
     * @return array{
     *     monospace: bool,
     *     copyable: bool,
     *     empty_text: string|null,
     *     max_length: int,
     *     show_tooltip: bool,
     *     expandable: bool,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'max_length' => $this->maxLength,
            'show_tooltip' => $this->showTooltip,
            'expandable' => $this->expandable,
        ];
    }
}
