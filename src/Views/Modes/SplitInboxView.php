<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use Illuminate\Http\Request;

/**
 * Two-pane master-detail split inbox layout mode ("tabula:view-split").
 */
class SplitInboxView extends TableViewMode
{
    protected string $listWidth = '360px';

    protected ?string $titleColumn = null;

    protected ?string $subtitleColumn = null;

    /** @var list<string> */
    protected array $badgeColumns = [];

    protected ?string $timestampColumn = null;

    public static function make(): static
    {
        return new static;
    }

    public function key(): string
    {
        return 'split';
    }

    public function label(): string
    {
        return 'Split Inbox';
    }

    public function component(): string
    {
        return 'tabula:view-split';
    }

    public function icon(): ?string
    {
        return $this->customIcon ?? 'columns';
    }

    public function viewType(): string
    {
        return 'split_inbox';
    }

    public function listWidth(string $width = '360px'): static
    {
        $this->listWidth = $width;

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

    public function schemaProps(Request $request): array
    {
        return [
            'list_width' => $this->listWidth,
            'title_column' => $this->titleColumn,
            'subtitle_column' => $this->subtitleColumn,
            'badge_columns' => $this->badgeColumns,
            'timestamp_column' => $this->timestampColumn,
        ];
    }
}
