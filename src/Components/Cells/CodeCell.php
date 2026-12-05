<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Illuminate\Http\Request;

/**
 * Monospace machine-identifier cell component ("tabula:code") with built-in copy support and optional tail masking.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends TextCell<TRow>
 */
class CodeCell extends TextCell
{
    protected bool $monospace = true;

    protected bool $copyable = true;

    protected ?int $maskTail = null;

    protected ?string $prefix = null;

    protected ?string $suffix = null;

    public function component(): string
    {
        return 'tabula:code';
    }

    public function mask(bool|int $visibleTailChars = true): static
    {
        if ($visibleTailChars === false) {
            $this->maskTail = null;

            return $this;
        }

        $this->maskTail = $visibleTailChars === true ? 4 : max(0, $visibleTailChars);

        return $this;
    }

    public function prefix(?string $prefix): static
    {
        $this->prefix = $prefix;

        return $this;
    }

    public function suffix(?string $suffix): static
    {
        $this->suffix = $suffix;

        return $this;
    }

    /**
     * @return array{
     *     monospace: bool,
     *     copyable: bool,
     *     empty_text: string|null,
     *     mask_tail: int|null,
     *     prefix: string|null,
     *     suffix: string|null,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'mask_tail' => $this->maskTail,
            'prefix' => $this->prefix,
            'suffix' => $this->suffix,
        ];
    }
}
