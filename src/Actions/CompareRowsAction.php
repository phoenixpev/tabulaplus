<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\Enums\ActionType;
use Tabula\Enums\DetailPresentation;

/**
 * Bulk action preset opening a side-by-side transposed comparison modal across 2..4 selected rows.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends BulkAction<TRow>
 */
class CompareRowsAction extends BulkAction
{
    protected int $minRowsCount = 2;

    protected int $maxRowsCount = 4;

    /** @var list<string>|null */
    protected ?array $compareColumns = null;

    protected bool $differencesOnlyDefault = false;

    protected bool $explicitMaxRows = false;

    public static function make(string $key = 'compare', ?string $label = 'Compare'): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void
    {
        $this->icon = 'scale';
        $this->maxRecords($this->maxRowsCount);
        $this->modal(
            component: 'tabula:compare-rows',
            presentation: DetailPresentation::Modal,
            props: $this->buildModalProps(),
            drawerWidth: 'xl',
        );
    }

    public function minRows(int $min = 2): static
    {
        $this->minRowsCount = max(1, $min);

        if ($this->maxRowsCount < $this->minRowsCount) {
            $this->maxRowsCount = $this->minRowsCount;
            $this->maxRecords($this->maxRowsCount);
        }

        return $this->syncModalConfig();
    }

    public function maxRows(int $max = 4): static
    {
        $this->explicitMaxRows = true;
        $this->maxRowsCount = max($this->minRowsCount, $max);
        $this->maxRecords($this->maxRowsCount);

        return $this->syncModalConfig();
    }

    /**
     * @param  list<string>|null  $columns
     */
    public function columns(?array $columns): static
    {
        $this->compareColumns = $columns !== null ? array_values(array_map('strval', $columns)) : null;

        return $this->syncModalConfig();
    }

    public function highlightDifferencesOnly(bool $default = true): static
    {
        $this->differencesOnlyDefault = $default;

        return $this->syncModalConfig();
    }

    public function getMinRows(): int
    {
        return $this->minRowsCount;
    }

    public function getMaxRows(): int
    {
        return $this->maxRowsCount;
    }

    /**
     * @return list<string>|null
     */
    public function getCompareColumns(): ?array
    {
        return $this->compareColumns;
    }

    public function highlightsDifferencesOnly(): bool
    {
        return $this->differencesOnlyDefault;
    }

    public function hasExplicitMaxRows(): bool
    {
        return $this->explicitMaxRows;
    }

    public function execute(mixed $target, array $input, Request $request, ActionContext $context): mixed
    {
        $rows = $target instanceof Collection ? $target : new Collection($target !== null ? [$target] : []);
        $count = $rows->count();

        if ($count < $this->minRowsCount) {
            return ActionResult::error("Select at least {$this->minRowsCount} rows to compare.")->noRefresh();
        }

        if ($count > $this->maxRowsCount) {
            return ActionResult::error("You can compare at most {$this->maxRowsCount} rows at once.")->noRefresh();
        }

        return ActionResult::success("Prepared comparison for {$count} rows.")
            ->noRefresh()
            ->meta([
                'min_rows' => $this->minRowsCount,
                'max_rows' => $this->maxRowsCount,
                'compare_columns' => $this->compareColumns,
                'differences_only' => $this->differencesOnlyDefault,
                'count' => $count,
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchema(Request $request, bool $forBulk = false): array
    {
        $schema = parent::toSchema($request, $forBulk);
        $schema['min_rows'] = $this->minRowsCount;
        $schema['max_rows'] = $this->maxRowsCount;

        if ($this->compareColumns !== null) {
            $schema['compare_columns'] = $this->compareColumns;
        }

        return $schema;
    }

    private function syncModalConfig(): static
    {
        if ($this->type === ActionType::Modal) {
            $this->modalProps = $this->buildModalProps();
        }

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildModalProps(): array
    {
        return [
            'min_rows' => $this->minRowsCount,
            'max_rows' => $this->maxRowsCount,
            'compare_columns' => $this->compareColumns,
            'differences_only' => $this->differencesOnlyDefault,
        ];
    }
}
