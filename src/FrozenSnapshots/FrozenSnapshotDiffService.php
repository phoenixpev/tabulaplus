<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\AbstractTable;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Columns\Column;
use Tabula\Columns\FormulaColumn;
use Tabula\Components\Cells\ApprovalStatusCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\TextCell;
use Tabula\Exceptions\FrozenSnapshotConflictException;
use Tabula\Exceptions\FrozenSnapshotIntegrityException;
use Tabula\Exceptions\FrozenSnapshotLimitException;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Filters\Filter;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotDiffResult;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotIntegrityStatus;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Compares a verified frozen snapshot's rows and summary totals against live query execution under the snapshot's query_state.
 */
final class FrozenSnapshotDiffService
{
    public function __construct(
        private readonly FrozenSnapshotManager $manager,
        private readonly FrozenSnapshotSigner $signer,
        private readonly FrozenSnapshotReader $reader,
        private readonly TableQueryEngine $engine,
        private readonly TableRequestValidator $validator,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array{page?: int, per_page?: int, filter?: string|null}  $query
     */
    public function diff(
        AbstractTable $table,
        TableConfig $config,
        FrozenSnapshotConfig $frozenConfig,
        FrozenSnapshotRecord $record,
        Request $request,
        array $query = [],
    ): FrozenSnapshotDiffResult {
        if (! $record->status->isReadyForRead()) {
            throw FrozenSnapshotConflictException::notReady($record->status);
        }

        $blobs = $this->manager->blobsForConfig($frozenConfig);
        $integrity = $this->signer->verify($record, $blobs, verifyRowStream: true, request: $request);

        if ($integrity->status !== FrozenSnapshotIntegrityStatus::Verified) {
            throw FrozenSnapshotIntegrityException::fromVerification($integrity);
        }

        $maxDiffRows = $frozenConfig->getMaxDiffRows();

        if ($record->rowCount > $maxDiffRows) {
            throw FrozenSnapshotLimitException::diffLimitExceeded($record->rowCount, $maxDiffRows);
        }

        $projection = $this->reader->resolveViewerProjection($table, $config, $frozenConfig, $record, $request);
        $visibleKeys = array_keys($projection['visible_key_set']);

        /** @var array<string, array{row_ref: ?string, cells: array<string, mixed>, seen: bool}> $frozenIndex */
        $frozenIndex = [];

        foreach ($this->reader->streamBlobRows($blobs, $record) as $decodedRow) {
            $projected = $this->reader->projectRowForViewer($decodedRow, $projection);
            $fp = $projected['_row_fp'] !== '' ? $projected['_row_fp'] : ('idx:'.$projected['_idx']);
            $frozenIndex[$fp] = [
                'row_ref' => $projected['_ref'],
                'cells' => $projected['cells'],
                'seen' => false,
            ];
        }

        $liveState = $this->validator->validateQueryStateArray($table, $config, $record->queryState, $request);
        $builder = TableBuilder::resolve($table, $config, $request);
        /** @var array<string, Column<mixed>> $liveColsByKey */
        $liveColsByKey = [];

        foreach ($builder->columns() as $col) {
            if (isset($projection['visible_key_set'][$col->getKey()])) {
                $liveColsByKey[$col->getKey()] = $col;
            }
        }

        $liveColumns = array_values($liveColsByKey);
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $f): bool => $f->isVisible($request),
        ));

        $queryContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: $liveState,
            request: $request,
            visibleColumns: $liveColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'get',
        );

        $customDataSource = $table->dataSource();
        $rowKeyCol = $config->getRowKey();
        $signingKeyId = $record->signingKeyId;

        if ($customDataSource === null) {
            $countQuery = $this->engine->buildScopedQuery($queryContext, forListing: false, applyTab: true);
            $liveTotal = (int) (clone $countQuery)->setEagerLoads([])->toBase()->getCountForPagination();

            if ($liveTotal > $maxDiffRows) {
                throw FrozenSnapshotLimitException::diffLimitExceeded($liveTotal, $maxDiffRows);
            }
        }

        $liveRowCount = 0;
        $addedCount = 0;
        $modifiedCount = 0;
        $unchangedCount = 0;
        $allChanges = [];
        $firstPageModels = new Collection;

        $processLiveChunk = function (Collection $chunkModels) use (
            $table,
            $queryContext,
            $request,
            $liveColumns,
            $liveColsByKey,
            $visibleKeys,
            $record,
            $rowKeyCol,
            $signingKeyId,
            $maxDiffRows,
            &$frozenIndex,
            &$liveRowCount,
            &$addedCount,
            &$modifiedCount,
            &$unchangedCount,
            &$allChanges,
            &$firstPageModels,
        ): void {
            if ($chunkModels->isEmpty()) {
                return;
            }

            $pageData = $table->afterPaginate($chunkModels, $queryContext);
            $queryContext->withPageData($pageData);
            $table->authorizeMany($chunkModels, $request);

            if ($firstPageModels->isEmpty()) {
                $firstPageModels = $chunkModels;
            }

            $approvalChains = [];

            foreach ($liveColumns as $col) {
                $comp = $col->getComponent();

                if ($comp instanceof ApprovalStatusCell && $comp->getChain() !== null) {
                    $approvalChains[$comp->getChain()->getKey()] = $comp->getChain();
                }
            }

            if ($approvalChains !== []) {
                $approvalEngine = ApprovalEngine::resolveInstance();

                foreach ($approvalChains as $chain) {
                    $approvalEngine->preloadForPage($chain, $chunkModels, $request);
                }
            }

            foreach ($chunkModels as $row) {
                $liveRowCount++;

                if ($liveRowCount > $maxDiffRows) {
                    throw FrozenSnapshotLimitException::diffLimitExceeded($liveRowCount, $maxDiffRows);
                }

                $rawKey = data_get($row, $rowKeyCol);
                $keyInput = (is_int($rawKey) || (is_string($rawKey) && $rawKey !== ''))
                    ? $rawKey
                    : ('__idx:'.($liveRowCount - 1));
                $fp = $this->signer->rowFingerprint($table->name(), $keyInput, $signingKeyId);

                $liveCells = [];
                $liveRef = null;

                foreach ($visibleKeys as $colKey) {
                    $col = $liveColsByKey[$colKey] ?? null;

                    if ($col === null) {
                        $liveCells[$colKey] = null;

                        continue;
                    }

                    if ($col instanceof FormulaColumn) {
                        $col->activateRequest($request);
                    }

                    $component = $col->getComponent();
                    $rawValue = $col->extractValue($row);

                    if ($component instanceof MaskedTextCell) {
                        $allowUnmasked = $record->maskedMode === 'unmasked' && $component->allowsExportUnmasked($request);
                        $liveCells[$colKey] = $allowUnmasked
                            ? TextCell::make()->serializeValue($rawValue, $row)
                            : $component->serializeValue($rawValue, $row);
                    } elseif ($component instanceof ApprovalStatusCell) {
                        $props = $component->rowProps($row, $rawValue, $request);
                        $liveCells[$colKey] = $props !== [] ? $props : null;
                    } else {
                        $liveCells[$colKey] = $component->serializeValue($rawValue, $row);
                    }

                    if ($liveRef === null && ! ($component instanceof MaskedTextCell) && is_scalar($liveCells[$colKey]) && (string) $liveCells[$colKey] !== '') {
                        $liveRef = (string) $liveCells[$colKey];
                    }
                }

                if (! isset($frozenIndex[$fp])) {
                    $addedCount++;
                    $allChanges[] = [
                        'type' => 'added',
                        'row_ref' => $liveRef,
                        'row_fp' => $fp,
                        'frozen_cells' => null,
                        'live_cells' => $liveCells,
                        'changed_columns' => [],
                    ];

                    continue;
                }

                $frozenIndex[$fp]['seen'] = true;
                $frozenCells = $frozenIndex[$fp]['cells'];
                $changedColumns = [];

                foreach ($visibleKeys as $colKey) {
                    $frozenVal = $frozenCells[$colKey] ?? null;
                    $liveVal = $liveCells[$colKey] ?? null;

                    if (! $this->valuesEqual($frozenVal, $liveVal)) {
                        $changedColumns[] = [
                            'column' => $colKey,
                            'frozen' => $frozenVal,
                            'live' => $liveVal,
                        ];
                    }
                }

                if ($changedColumns !== []) {
                    $modifiedCount++;
                    $allChanges[] = [
                        'type' => 'modified',
                        'row_ref' => $frozenIndex[$fp]['row_ref'] ?? $liveRef,
                        'row_fp' => $fp,
                        'frozen_cells' => $frozenCells,
                        'live_cells' => $liveCells,
                        'changed_columns' => $changedColumns,
                    ];
                } else {
                    $unchangedCount++;
                }
            }
        };

        $chunkSize = $frozenConfig->getChunkSize();

        if ($customDataSource !== null) {
            $activeMode = TableQueryEngine::resolveActiveViewMode($queryContext);
            $activeMode?->modifyQuery($queryContext);
            $buffer = [];

            foreach ($customDataSource->cursor($queryContext) as $row) {
                $buffer[] = $row;

                if (count($buffer) >= $chunkSize) {
                    $processLiveChunk(new Collection($buffer));
                    $buffer = [];
                }
            }

            if ($buffer !== []) {
                $processLiveChunk(new Collection($buffer));
            }
        } else {
            $hiddenColumnKeys = TableQueryEngine::resolveHiddenSearchColumnKeys($builder, $config, $request, 'get');
            $scopedQuery = $this->engine->buildScopedQuery($queryContext, forListing: true, hiddenColumnKeys: $hiddenColumnKeys);
            ExportValueExtractor::applyColumnEagerLoads($scopedQuery, $liveColumns, autoLoadDotRelations: true);
            $qualifiedKey = $this->manager->ensureRowKeySelected($scopedQuery, $rowKeyCol);
            $lastId = null;

            do {
                $chunk = (clone $scopedQuery)->reorder()->forPageAfterId($chunkSize, $lastId, $qualifiedKey)->get();
                $count = $chunk->count();

                if ($count === 0) {
                    break;
                }

                $processLiveChunk($chunk);
                $lastModel = $chunk->last();
                $lastId = $lastModel !== null ? data_get($lastModel, $rowKeyCol) : null;
                unset($chunk);
            } while ($count === $chunkSize && $lastId !== null);
        }

        $removedCount = 0;

        foreach ($frozenIndex as $fp => $entry) {
            if ($entry['seen']) {
                continue;
            }

            $removedCount++;
            $allChanges[] = [
                'type' => 'removed',
                'row_ref' => $entry['row_ref'],
                'row_fp' => $fp,
                'frozen_cells' => $entry['cells'],
                'live_cells' => null,
                'changed_columns' => [],
            ];
        }

        $summaryColumns = array_values(array_filter(
            $liveColumns,
            static fn (Column $col): bool => $col->hasSummarizers(),
        ));

        $liveSummaries = $summaryColumns !== []
            ? $this->engine->computeColumnSummaries(
                context: $queryContext,
                summaryColumns: $summaryColumns,
                pageModels: $firstPageModels,
                customDataSource: $customDataSource,
                skipFiltered: false,
                scopedQuery: $customDataSource === null
                    ? $this->engine->buildScopedQuery($queryContext, forListing: false, applyTab: true)
                    : null,
            )
            : [];

        $summaryDeltas = $this->computeSummaryDeltas($record->summaryTotals, $liveSummaries, $projection['visible_key_set']);

        $filterType = is_string($query['filter'] ?? null) ? strtolower(trim($query['filter'])) : 'all';

        if (in_array($filterType, ['modified', 'added', 'removed'], true)) {
            $filteredChanges = array_values(array_filter(
                $allChanges,
                static fn (array $item): bool => $item['type'] === $filterType,
            ));
        } else {
            $filteredChanges = $allChanges;
        }

        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, min(200, (int) ($query['per_page'] ?? 25)));
        $totalChanges = count($filteredChanges);
        $lastPage = max(1, (int) ceil($totalChanges / $perPage));
        $offset = ($page - 1) * $perPage;
        $pagedChanges = array_values(array_slice($filteredChanges, $offset, $perPage));
        $from = $totalChanges > 0 && $pagedChanges !== [] ? $offset + 1 : null;
        $to = $from !== null ? $offset + count($pagedChanges) : null;

        return new FrozenSnapshotDiffResult(
            snapshotId: $record->id,
            integrity: $integrity,
            frozenRowCount: $record->rowCount,
            liveRowCount: $liveRowCount,
            addedCount: $addedCount,
            removedCount: $removedCount,
            modifiedCount: $modifiedCount,
            unchangedCount: $unchangedCount,
            summaryDeltas: $summaryDeltas,
            changes: $pagedChanges,
            meta: [
                'mode' => 'offset',
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $totalChanges,
                'total_is_estimate' => false,
                'total_capped' => false,
                'last_page' => $lastPage,
                'from' => $from,
                'to' => $to,
                'next_cursor' => null,
                'prev_cursor' => null,
                'has_more' => $page < $lastPage,
                'has_previous' => $page > 1,
            ],
        );
    }

    private function valuesEqual(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return (float) $a === (float) $b;
        }

        return $a === $b;
    }

    /**
     * @param  array<string, mixed>  $frozenSummaries
     * @param  array<string, mixed>  $liveSummaries
     * @param  array<string, true>  $visibleKeySet
     * @return array<string, list<array{
     *     key: string,
     *     label: string,
     *     frozen: int|float|string|null,
     *     live: int|float|string|null,
     *     delta: int|float|null,
     *     delta_percent: float|null,
     * }>>
     */
    private function computeSummaryDeltas(array $frozenSummaries, array $liveSummaries, array $visibleKeySet): array
    {
        $deltas = [];
        $allKeys = array_unique(array_merge(array_keys($frozenSummaries), array_keys($liveSummaries)));

        foreach ($allKeys as $colKey) {
            if (! isset($visibleKeySet[(string) $colKey])) {
                continue;
            }

            $frozenList = is_array($frozenSummaries[$colKey] ?? null) ? $frozenSummaries[$colKey] : [];
            $liveList = is_array($liveSummaries[$colKey] ?? null) ? $liveSummaries[$colKey] : [];

            $frozenByKey = [];

            foreach ($frozenList as $item) {
                if (is_array($item)) {
                    $id = (string) ($item['key'] ?? '').':'.(string) ($item['scope'] ?? 'filtered');
                    $frozenByKey[$id] = $item;
                }
            }

            $liveByKey = [];

            foreach ($liveList as $item) {
                if (is_array($item)) {
                    $id = (string) ($item['key'] ?? '').':'.(string) ($item['scope'] ?? 'filtered');
                    $liveByKey[$id] = $item;
                }
            }

            $entryKeys = array_unique(array_merge(array_keys($frozenByKey), array_keys($liveByKey)));
            $colDeltas = [];

            foreach ($entryKeys as $entryKey) {
                $fItem = $frozenByKey[$entryKey] ?? null;
                $lItem = $liveByKey[$entryKey] ?? null;
                $fVal = $fItem['value'] ?? null;
                $lVal = $lItem['value'] ?? null;

                $delta = null;
                $deltaPct = null;

                if (is_numeric($fVal) && is_numeric($lVal)) {
                    $fNum = (float) $fVal;
                    $lNum = (float) $lVal;
                    $diff = $lNum - $fNum;
                    $delta = fmod($diff, 1.0) === 0.0 ? (int) $diff : round($diff, 6);

                    if ($fNum !== 0.0) {
                        $deltaPct = round(($diff / abs($fNum)) * 100.0, 2);
                    }
                }

                $colDeltas[] = [
                    'key' => (string) ($fItem['key'] ?? $lItem['key'] ?? ''),
                    'label' => (string) ($fItem['label'] ?? $lItem['label'] ?? ''),
                    'frozen' => is_scalar($fVal) ? $fVal : null,
                    'live' => is_scalar($lVal) ? $lVal : null,
                    'delta' => $delta,
                    'delta_percent' => $deltaPct,
                ];
            }

            if ($colDeltas !== []) {
                $deltas[(string) $colKey] = $colDeltas;
            }
        }

        return $deltas;
    }
}
