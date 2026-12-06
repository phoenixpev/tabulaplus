<?php

declare(strict_types=1);

namespace Tabula\Components;

use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Support\Traits\Macroable;
use Tabula\Columns\Column;
use UnitEnum;

/**
 * Base class for PHP-driven cell components mapping backend column values to frontend registry components.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 */
abstract class CellComponent
{
    use Macroable;

    protected ?string $columnLabel = null;

    public static function make(): static
    {
        return new static;
    }

    public function withColumnLabel(?string $label): static
    {
        $this->columnLabel = $label !== null && trim($label) !== '' ? trim($label) : null;

        return $this;
    }

    public function getColumnLabel(): ?string
    {
        return $this->columnLabel;
    }

    /**
     * Frontend component registry key (e.g. "tabula:text" or "app:custom").
     */
    abstract public function component(): string;

    /**
     * Static props serialized once into the table schema for this column.
     *
     * @return array<string, mixed>
     */
    public function schemaProps(Request $request): array
    {
        return [];
    }

    /**
     * Optional per-row dynamic props serialized alongside each row's cell.
     *
     * @param  TRow  $row
     * @return array<string, mixed>
     */
    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        return [];
    }

    /**
     * Format or normalize the extracted value before JSON wire serialization.
     *
     * @param  TRow  $row
     */
    public function serializeValue(mixed $value, mixed $row): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        return $value;
    }

    /**
     * Whether this component performs default forceFill attribute persistence when saveUsing() is omitted.
     */
    public function usesDefaultSave(): bool
    {
        return false;
    }

    public function allowsRelationSave(): bool
    {
        return false;
    }

    public function hasExplicitSaveRelation(): bool
    {
        return false;
    }

    public function shouldCreateRelationIfMissing(): bool
    {
        return false;
    }

    /**
     * @param  Column<TRow>  $column
     * @return list<string>
     */
    public function getRelationEagerLoads(Column $column): array
    {
        return [];
    }

    /**
     * @param  Column<TRow>  $column
     * @return array{relation: string, attribute: string}|null
     */
    public function resolveSaveRelationTarget(Column $column): ?array
    {
        return null;
    }

    /**
     * Named backend interactions exposed by this component.
     *
     * @return list<ComponentInteraction<TRow>>
     */
    public function interactions(): array
    {
        return [];
    }
}
