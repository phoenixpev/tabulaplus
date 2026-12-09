<?php

declare(strict_types=1);

namespace Tabula\Actions\DryRun;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\BulkAction;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Support\SchemaColumnCache;
use Tabula\TableConfig;

/**
 * Read-only evaluation context passed to previewImpact(), warnWhen(), blockWhen(), and custom dryRun() closures.
 */
final class DryRunContext
{
    private const int ID_CHUNK_SIZE = 500;

    /**
     * @param  Builder<Model>  $baseQuery
     * @param  list<int|string>|null  $eligibleIds
     * @param  array<string, mixed>  $input
     * @param  AbstractTable<mixed>  $table
     * @param  BulkAction<mixed>  $action
     * @param  list<DryRunSkippedReason>  $skippedReasons
     * @param  list<array{key: string, label: string}>  $sampleColumns
     * @param  list<array{_key: string, cells: array<string, mixed>}>  $sampleRows
     * @param  list<Column<mixed>>  $visibleColumns
     */
    public function __construct(
        private readonly Builder $baseQuery,
        private readonly string $qualifiedKey,
        private readonly ?array $eligibleIds,
        private readonly int $eligibleCount,
        private readonly int $skippedCount,
        private readonly int $totalMatchedCount,
        private readonly int $evaluatedCount,
        private readonly bool $isSampled,
        private readonly string $evaluationMode,
        private readonly bool $willQueue,
        private readonly array $input,
        private readonly Request $request,
        private readonly AbstractTable $table,
        private readonly TableConfig $config,
        private readonly BulkAction $action,
        private readonly array $skippedReasons = [],
        private readonly array $sampleColumns = [],
        private readonly array $sampleRows = [],
        private readonly array $visibleColumns = [],
    ) {}

    /**
     * Return a cloned Eloquent query scoped exclusively to authorized, eligible rows.
     *
     * @return Builder<Model>
     */
    public function eligibleQuery(): Builder
    {
        if ($this->eligibleIds === null) {
            return clone $this->baseQuery;
        }

        if ($this->eligibleIds === []) {
            return (clone $this->baseQuery)->whereRaw('1 = 0');
        }

        if (count($this->eligibleIds) > self::ID_CHUNK_SIZE && $this->allIntegerIds($this->eligibleIds)) {
            /** @var list<int> $intIds */
            $intIds = $this->eligibleIds;

            return (clone $this->baseQuery)->whereIntegerInRaw($this->qualifiedKey, $intIds);
        }

        return (clone $this->baseQuery)->whereIn($this->qualifiedKey, $this->eligibleIds);
    }

    public function eligibleCount(): int
    {
        return $this->eligibleCount;
    }

    public function skippedCount(): int
    {
        return $this->skippedCount;
    }

    public function totalMatchedCount(): int
    {
        return $this->totalMatchedCount;
    }

    public function evaluatedCount(): int
    {
        return $this->evaluatedCount;
    }

    public function isSampled(): bool
    {
        return $this->isSampled;
    }

    public function evaluationMode(): string
    {
        return $this->evaluationMode;
    }

    public function willQueue(): bool
    {
        return $this->willQueue;
    }

    /**
     * @return list<DryRunSkippedReason>
     */
    public function skippedReasons(): array
    {
        return $this->skippedReasons;
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    public function sampleColumns(): array
    {
        return $this->sampleColumns;
    }

    /**
     * @return list<array{_key: string, cells: array<string, mixed>}>
     */
    public function sampleRows(): array
    {
        return $this->sampleRows;
    }

    public function input(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->input;
        }

        return data_get($this->input, $key, $default);
    }

    public function request(): Request
    {
        return $this->request;
    }

    /**
     * @return AbstractTable<mixed>
     */
    public function table(): AbstractTable
    {
        return $this->table;
    }

    public function config(): TableConfig
    {
        return $this->config;
    }

    /**
     * @return BulkAction<mixed>
     */
    public function action(): BulkAction
    {
        return $this->action;
    }

    public function sum(string $column): int|float
    {
        if ($this->eligibleCount === 0) {
            return 0;
        }

        $matchedCol = $this->findColumnForKeyOrAttribute($column);
        $total = 0;
        $hasFloat = false;

        foreach ($this->chunkedTargetQueries() as $chunkQuery) {
            $base = SqlQueryHelpers::stripOrderingAndSelects($chunkQuery);
            $grammar = $base->getGrammar();
            $targetSql = SqlSummaryCompiler::resolveTargetSql($chunkQuery, $matchedCol, $column);
            $row = $base->selectRaw("SUM({$targetSql}) AS {$grammar->wrap('tabula_dr_sum')}")->first();
            $val = SqlSummaryCompiler::normalizeNumeric($row?->tabula_dr_sum ?? null);

            if ($val !== null) {
                if (is_float($val)) {
                    $hasFloat = true;
                }

                $total += $val;
            }
        }

        return $hasFloat ? (float) $total : $total;
    }

    /**
     * @return array<string, int|float>
     */
    public function sumByCurrency(string $column, ?string $currencyColumn = null, string $defaultCurrency = 'USD'): array
    {
        if ($this->eligibleCount === 0) {
            return [];
        }

        $matchedCol = $this->findColumnForKeyOrAttribute($column);
        $resolvedCurrencyCol = $currencyColumn;
        $fallbackCurrency = $defaultCurrency;

        if ($resolvedCurrencyCol === null) {
            $component = $matchedCol?->getComponent();

            if ($component instanceof MoneyCell) {
                $resolvedCurrencyCol = $component->getCurrencyColumn();
                $fallbackCurrency = $component->getCurrency();
            }

            if ($resolvedCurrencyCol === null) {
                $model = $this->baseQuery->getModel();

                if (SchemaColumnCache::nullable($this->baseQuery->getConnection(), $model->getTable(), 'currency') !== null) {
                    $resolvedCurrencyCol = 'currency';
                }
            }
        }

        if ($resolvedCurrencyCol === null || $resolvedCurrencyCol === '') {
            return [$fallbackCurrency => $this->sum($column)];
        }

        $totals = [];

        foreach ($this->chunkedTargetQueries() as $chunkQuery) {
            $base = SqlQueryHelpers::stripOrderingAndSelects($chunkQuery);
            $grammar = $base->getGrammar();
            $targetSql = SqlSummaryCompiler::resolveTargetSql($chunkQuery, $matchedCol, $column);
            $qualifiedCurrency = $chunkQuery->getModel()->qualifyColumn($resolvedCurrencyCol);
            $wrappedCurrency = $grammar->wrap($qualifiedCurrency);

            $rows = $base
                ->selectRaw("{$wrappedCurrency} AS tabula_dr_currency, SUM({$targetSql}) AS {$grammar->wrap('tabula_dr_sum')}")
                ->groupBy($qualifiedCurrency)
                ->get();

            foreach ($rows as $row) {
                $rawCur = $row->tabula_dr_currency ?? null;
                $currencyKey = is_string($rawCur) && $rawCur !== '' ? $rawCur : $fallbackCurrency;
                $val = SqlSummaryCompiler::normalizeNumeric($row->tabula_dr_sum ?? null);

                if ($val === null) {
                    continue;
                }

                $totals[$currencyKey] = ($totals[$currencyKey] ?? 0) + $val;
            }
        }

        ksort($totals);

        return $totals;
    }

    public function avg(string $column): int|float|null
    {
        if ($this->eligibleCount === 0) {
            return null;
        }

        $matchedCol = $this->findColumnForKeyOrAttribute($column);
        $totalSum = 0.0;
        $totalCount = 0;

        foreach ($this->chunkedTargetQueries() as $chunkQuery) {
            $base = SqlQueryHelpers::stripOrderingAndSelects($chunkQuery);
            $grammar = $base->getGrammar();
            $targetSql = SqlSummaryCompiler::resolveTargetSql($chunkQuery, $matchedCol, $column);
            $row = $base->selectRaw(
                "SUM({$targetSql}) AS {$grammar->wrap('tabula_dr_sum')}, COUNT({$targetSql}) AS {$grammar->wrap('tabula_dr_cnt')}",
            )->first();

            $sumVal = SqlSummaryCompiler::normalizeNumeric($row?->tabula_dr_sum ?? null);
            $cntVal = (int) ($row?->tabula_dr_cnt ?? 0);

            if ($sumVal !== null && $cntVal > 0) {
                $totalSum += (float) $sumVal;
                $totalCount += $cntVal;
            }
        }

        return $totalCount > 0 ? $totalSum / $totalCount : null;
    }

    public function min(string $column): int|float|null
    {
        return $this->aggregateExtreme($column, 'MIN');
    }

    public function max(string $column): int|float|null
    {
        return $this->aggregateExtreme($column, 'MAX');
    }

    private function aggregateExtreme(string $column, string $sqlFn): int|float|null
    {
        if ($this->eligibleCount === 0) {
            return null;
        }

        $matchedCol = $this->findColumnForKeyOrAttribute($column);
        $best = null;

        foreach ($this->chunkedTargetQueries() as $chunkQuery) {
            $base = SqlQueryHelpers::stripOrderingAndSelects($chunkQuery);
            $grammar = $base->getGrammar();
            $targetSql = SqlSummaryCompiler::resolveTargetSql($chunkQuery, $matchedCol, $column);
            $row = $base->selectRaw("{$sqlFn}({$targetSql}) AS {$grammar->wrap('tabula_dr_val')}")->first();
            $val = SqlSummaryCompiler::normalizeNumeric($row?->tabula_dr_val ?? null);

            if ($val !== null && ($best === null || ($sqlFn === 'MIN' ? $val < $best : $val > $best))) {
                $best = $val;
            }
        }

        return $best;
    }

    /**
     * @return list<Builder<Model>>
     */
    private function chunkedTargetQueries(): array
    {
        if ($this->eligibleIds === null) {
            return [clone $this->baseQuery];
        }

        if ($this->eligibleIds === []) {
            return [];
        }

        $queries = [];

        foreach (array_chunk($this->eligibleIds, self::ID_CHUNK_SIZE) as $idChunk) {
            $queries[] = (clone $this->baseQuery)->whereIn($this->qualifiedKey, $idChunk);
        }

        return $queries;
    }

    /**
     * @param  list<int|string>  $ids
     */
    private function allIntegerIds(array $ids): bool
    {
        foreach ($ids as $id) {
            if (! is_int($id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return Column<mixed>|null
     */
    private function findColumnForKeyOrAttribute(string $column): ?Column
    {
        foreach ($this->visibleColumns as $col) {
            if ($col->getKey() === $column || $col->getAttribute() === $column) {
                return $col;
            }
        }

        return null;
    }
}
