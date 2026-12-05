<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use BackedEnum;
use Illuminate\Http\Request;
use Stringable;
use Tabula\Components\CellComponent;
use UnitEnum;

/**
 * Standard text cell component ("tabula:text").
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends CellComponent<TRow>
 */
class TextCell extends CellComponent
{
    protected bool $monospace = false;

    protected bool $copyable = false;

    protected ?string $emptyText = '—';

    public function component(): string
    {
        return 'tabula:text';
    }

    public function monospace(bool $enabled = true): static
    {
        $this->monospace = $enabled;

        return $this;
    }

    public function copyable(bool $enabled = true): static
    {
        $this->copyable = $enabled;

        return $this;
    }

    public function emptyText(?string $text): static
    {
        $this->emptyText = $text;

        return $this;
    }

    /**
     * @return array{monospace: bool, copyable: bool, empty_text: string|null}
     */
    public function schemaProps(Request $request): array
    {
        return [
            'monospace' => $this->monospace,
            'copyable' => $this->copyable,
            'empty_text' => $this->emptyText,
        ];
    }

    public function serializeValue(mixed $value, mixed $row): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if (is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        return json_encode($value, JSON_THROW_ON_ERROR);
    }
}
