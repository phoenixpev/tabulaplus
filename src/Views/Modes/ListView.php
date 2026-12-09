<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use Illuminate\Http\Request;

/**
 * Compact single-column inbox/feed layout mode ("tabula:view-list").
 */
class ListView extends TableViewMode
{
    protected ?string $titleColumn = null;

    protected ?string $subtitleColumn = null;

    protected ?string $avatarColumn = null;

    /** @var list<string> */
    protected array $badgeColumns = [];

    protected ?string $timestampColumn = null;

    /** @var list<string> */
    protected array $metaColumns = [];

    public static function make(): static
    {
        return new static;
    }

    public function key(): string
    {
        return 'list';
    }

    public function label(): string
    {
        return 'List';
    }

    public function component(): string
    {
        return 'tabula:view-list';
    }

    public function icon(): ?string
    {
        return $this->customIcon ?? 'list';
    }

    public function viewType(): string
    {
        return 'list';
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

    public function avatarColumn(?string $column): static
    {
        $this->avatarColumn = $column;

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function badgeColumns(array $columns): static
    {
        $this->badgeColumns = array_values(array_map('strval', $columns));

        return $this;
    }

    public function timestampColumn(?string $column): static
    {
        $this->timestampColumn = $column;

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
            'title_column' => $this->titleColumn,
            'subtitle_column' => $this->subtitleColumn,
            'avatar_column' => $this->avatarColumn,
            'badge_columns' => $this->badgeColumns,
            'timestamp_column' => $this->timestampColumn,
            'meta_columns' => $this->metaColumns,
        ];
    }
}
