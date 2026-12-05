<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Closure;
use Illuminate\Http\Request;
use Stringable;

/**
 * Avatar + stacked text cell component ("tabula:avatar") with initials fallback.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends StackCell<TRow>
 */
class AvatarCell extends StackCell
{
    protected string|Closure|null $image = null;

    protected ?Closure $initialsResolver = null;

    protected string $size = 'md';

    protected string $shape = 'circle';

    protected string|Closure|null $alt = null;

    public function component(): string
    {
        return 'tabula:avatar';
    }

    public function image(string|Closure|null $source): static
    {
        $this->image = $source;

        return $this;
    }

    public function initials(?Closure $resolver): static
    {
        $this->initialsResolver = $resolver;

        return $this;
    }

    public function size(string $size = 'md'): static
    {
        $this->size = in_array($size, ['sm', 'md', 'lg'], true) ? $size : 'md';

        return $this;
    }

    public function shape(string $shape = 'circle'): static
    {
        $this->shape = in_array($shape, ['circle', 'rounded'], true) ? $shape : 'circle';

        return $this;
    }

    public function alt(string|Closure|null $alt): static
    {
        $this->alt = $alt;

        return $this;
    }

    /**
     * @return array{
     *     monospace: bool,
     *     copyable: bool,
     *     empty_text: string|null,
     *     subtitle_monospace: bool,
     *     truncate: bool,
     *     size: string,
     *     shape: string,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'size' => $this->size,
            'shape' => $this->shape,
        ];
    }

    /**
     * @return array{subtitle?: string, image_url: string|null, initials: string, alt: string}
     */
    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        $parentProps = parent::rowProps($row, $value, $request);

        return [
            ...$parentProps,
            'image_url' => $this->resolveImageUrl($row, $value, $request),
            'initials' => $this->resolveInitials($row, $value),
            'alt' => $this->resolveAlt($row, $value, $request),
        ];
    }

    protected function resolveImageUrl(mixed $row, mixed $value, Request $request): ?string
    {
        if ($this->image === null) {
            return null;
        }

        $resolved = $this->image instanceof Closure
            ? ($this->image)($row, $value, $request)
            : data_get($row, $this->image);

        return is_string($resolved) && $resolved !== '' ? $resolved : null;
    }

    protected function resolveInitials(mixed $row, mixed $value): string
    {
        if ($this->initialsResolver !== null) {
            $custom = ($this->initialsResolver)($row, $value);

            return is_string($custom) ? $custom : '';
        }

        $text = $this->serializeValue($value, $row);

        if ($text === null || trim($text) === '') {
            return '';
        }

        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);

        if (! is_array($words) || $words === []) {
            return '';
        }

        $letters = '';

        foreach (array_slice($words, 0, 2) as $word) {
            $letters .= mb_substr($word, 0, 1, 'UTF-8');
        }

        return mb_strtoupper($letters, 'UTF-8');
    }

    protected function resolveAlt(mixed $row, mixed $value, Request $request): string
    {
        if ($this->alt === null) {
            return '';
        }

        $resolved = $this->alt instanceof Closure
            ? ($this->alt)($row, $value, $request)
            : $this->alt;

        if (is_scalar($resolved) || $resolved instanceof Stringable) {
            return (string) $resolved;
        }

        return '';
    }
}
