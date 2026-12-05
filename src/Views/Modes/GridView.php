<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use Illuminate\Http\Request;

/**
 * Responsive card/gallery grid layout mode ("tabula:view-grid").
 */
class GridView extends TableViewMode
{
    /** @var array{sm: int, md: int, lg: int} */
    protected array $columns = ['sm' => 1, 'md' => 2, 'lg' => 3];

    protected ?string $titleColumn = null;

    protected ?string $subtitleColumn = null;

    protected ?string $badgeColumn = null;

    protected ?string $coverColumn = null;

    /** @var list<string> */
    protected array $metaColumns = [];

    public static function make(): static
    {
        return new static;
    }

    public function key(): string
    {
        return 'grid';
    }

    public function label(): string
    {
        return 'Grid';
    }

    public function component(): string
    {
        return 'tabula:view-grid';
    }

    public function icon(): ?string
    {
        return $this->customIcon ?? 'grid';
    }

    public function columns(int $sm = 1, int $md = 2, int $lg = 3): static
    {
        $this->columns = [
            'sm' => max(1, $sm),
            'md' => max(1, $md),
            'lg' => max(1, $lg),
        ];

        return $this;
    }

    public function titleColumn(?string $column): static
    {
        $this->titleColumn = $column;

        return $this;
    }

    public function subtitleColumn(?string $column): static
    {
        $this->subtitleColumn = $column;

        return $this;
    }

    public function badgeColumn(?string $column): static
    {
        $this->badgeColumn = $column;

        return $this;
    }

    public function coverColumn(?string $column): static
    {
        $this->coverColumn = $column;

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function metaColumns(array $columns): static
    {
        $this->metaColumns = array_values(array_map('strval', $columns));

        return $this;
    }

    public function schemaProps(Request $request): array
    {
        return [
            'columns' => $this->columns,
            'title_column' => $this->titleColumn,
            'subtitle_column' => $this->subtitleColumn,
            'badge_column' => $this->badgeColumn,
            'cover_column' => $this->coverColumn,
            'meta_columns' => $this->metaColumns,
        ];
    }
}
