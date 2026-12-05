<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use BackedEnum;
use Closure;
use Illuminate\Http\Request;
use Stringable;
use UnitEnum;

/**
 * Stacked primary + muted subtitle cell component ("tabula:stack").
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends TextCell<TRow>
 */
class StackCell extends TextCell
{
    protected string|Closure|null $subtitle = null;

    protected bool $subtitleMonospace = false;

    protected bool $truncate = true;

    public function component(): string
    {
        return 'tabula:stack';
    }

    public function subtitle(string|Closure|null $source): static
    {
        $this->subtitle = $source;

        return $this;
    }

    public function subtitleMonospace(bool $enabled = true): static
    {
        $this->subtitleMonospace = $enabled;

        return $this;
    }

    public function truncate(bool $enabled = true): static
    {
        $this->truncate = $enabled;

        return $this;
    }

    /**
     * @return array{
     *     monospace: bool,
     *     copyable: bool,
     *     empty_text: string|null,
     *     subtitle_monospace: bool,
     *     truncate: bool,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'subtitle_monospace' => $this->subtitleMonospace,
            'truncate' => $this->truncate,
        ];
    }

    /**
     * @return array{subtitle?: string}
     */
    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        $resolved = $this->resolveSubtitle($row, $value, $request);

        return $resolved !== null ? ['subtitle' => $resolved] : [];
    }

    protected function resolveSubtitle(mixed $row, mixed $value, Request $request): ?string
    {
        if ($this->subtitle === null) {
            return null;
        }

        $raw = $this->subtitle instanceof Closure
            ? ($this->subtitle)($row, $value, $request)
            : data_get($row, $this->subtitle);

        if ($raw === null || $raw === '') {
            return null;
        }

        if ($raw instanceof BackedEnum) {
            return (string) $raw->value;
        }

        if ($raw instanceof UnitEnum) {
            return $raw->name;
        }

        if (is_scalar($raw) || $raw instanceof Stringable) {
            return (string) $raw;
        }

        return null;
    }
}
