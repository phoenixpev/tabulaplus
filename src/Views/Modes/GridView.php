<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\TableConfig;

/**
 * Responsive card/gallery grid layout mode ("tabula:view-grid").
 */
class GridView extends TableViewMode
{
    /** @var array{sm: int, md: int, lg: int} */
    protected array $columns = ['sm' => 1, 'md' => 2, 'lg' => 3];

    protected int $itemsPerRow = 3;

    /** @var list<int>|null */
    protected ?array $rowsPerPageOptions = null;

    protected ?int $defaultRowsPerPage = null;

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

    public function viewType(): string
    {
        return 'grid';
    }

    public function columns(int $sm = 1, int $md = 2, int $lg = 3): static
    {
        $clampedLg = max(1, min(6, $lg));
        $this->itemsPerRow = $clampedLg;
        $this->columns = [
            'sm' => max(1, min(6, $sm)),
            'md' => max(1, min(6, $md)),
            'lg' => $clampedLg,
        ];

        return $this;
    }

    public function itemsPerRow(int $count, ?int $sm = null, ?int $md = null, ?int $lg = null): static
    {
        $clamped = max(1, min(6, $count));
        $this->itemsPerRow = $clamped;
        $this->columns = [
            'sm' => max(1, min(6, $sm ?? 1)),
            'md' => max(1, min(6, $md ?? min(2, $clamped))),
            'lg' => max(1, min(6, $lg ?? $clamped)),
        ];

        return $this;
    }

    /**
     * @param  array<array-key, int|numeric-string>  $options
     */
    public function rowsPerPageOptions(array $options): static
    {
        if ($options === []) {
            $this->rowsPerPageOptions = null;

            return $this;
        }

        $normalized = array_values(array_unique(array_map(
            static fn (mixed $v): int => max(1, (int) $v),
            $options,
        )));
        sort($normalized);

        $this->rowsPerPageOptions = $normalized;

        return $this;
    }

    public function defaultRowsPerPage(int $rows): static
    {
        $this->defaultRowsPerPage = max(1, $rows);

        return $this;
    }

    public function getItemsPerRow(): int
    {
        return $this->itemsPerRow;
    }

    /**
     * @return non-empty-list<int>
     */
    public function getRowsPerPageOptions(TableConfig $config): array
    {
        if ($this->rowsPerPageOptions !== null) {
            $candidates = $this->rowsPerPageOptions;
        } else {
            $candidates = [2, 3, 4, 6];

            if ($this->defaultRowsPerPage !== null && ! in_array($this->defaultRowsPerPage, $candidates, true)) {
                $candidates[] = $this->defaultRowsPerPage;
                sort($candidates);
            }
        }

        $maxPerPage = $config->getMaxPerPage();
        $filtered = array_values(array_filter(
            $candidates,
            fn (int $rows): bool => ($rows * $this->itemsPerRow) <= $maxPerPage,
        ));

        return $filtered !== [] ? $filtered : [1];
    }

    public function getDefaultRowsPerPage(TableConfig $config): int
    {
        $options = $this->getRowsPerPageOptions($config);
        $target = $this->defaultRowsPerPage ?? max(1, (int) round($config->getDefaultPerPage() / $this->itemsPerRow));

        return self::nearestSortedOption($target, $options);
    }

    /**
     * @return non-empty-list<int>
     */
    public function getAllowedPerPageOptions(TableConfig $config): array
    {
        return array_map(
            fn (int $rows): int => $rows * $this->itemsPerRow,
            $this->getRowsPerPageOptions($config),
        );
    }

    public function getDefaultPerPage(TableConfig $config): int
    {
        return $this->getDefaultRowsPerPage($config) * $this->itemsPerRow;
    }

    /**
     * Pick the closest option from a non-empty ascending list, preferring smaller values on ties.
     *
     * @param  non-empty-list<int>  $sortedOptions
     */
    public static function nearestSortedOption(float|int $target, array $sortedOptions): int
    {
        $best = $sortedOptions[0];
        $bestDiff = abs($best - $target);

        foreach ($sortedOptions as $option) {
            $diff = abs($option - $target);

            if ($diff < $bestDiff) {
                $best = $option;
                $bestDiff = $diff;
            }
        }

        return $best;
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

    public function aiViewMetadata(
        Request $request,
        array $sensitivityContext,
        int $maxEnumOptions = 50,
    ): array {
        return [
            'items_per_row' => $this->itemsPerRow,
        ];
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return array<string, mixed>
     */
    protected function resolveSchemaProps(
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        return $this->schemaProps($request, $table, $config);
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     */
    public function schemaProps(
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        $resolvedConfig = $config ?? ($table !== null ? $table->resolveConfig() : TableConfig::make());

        return [
            'columns' => $this->columns,
            'items_per_row' => $this->itemsPerRow,
            'rows_per_page_options' => $this->getRowsPerPageOptions($resolvedConfig),
            'default_rows_per_page' => $this->getDefaultRowsPerPage($resolvedConfig),
            'title_column' => $this->titleColumn,
            'subtitle_column' => $this->subtitleColumn,
            'badge_column' => $this->badgeColumn,
            'cover_column' => $this->coverColumn,
            'meta_columns' => $this->metaColumns,
        ];
    }
}
