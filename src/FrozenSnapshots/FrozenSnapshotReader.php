<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots;

use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Http\Request;
use JsonException;
use SplPriorityQueue;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\FrozenSnapshotBlobStorage;
use Tabula\Exceptions\FrozenSnapshotConflictException;
use Tabula\Exceptions\FrozenSnapshotIntegrityException;
use Tabula\Exceptions\FrozenSnapshotLimitException;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotIntegrityStatus;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\TabulaManager;

/**
 * Streaming NDJSON/gzip archive reader supporting viewer column intersection, search, bounded-heap multi-column sorting, and read-only projection.
 */
final class FrozenSnapshotReader
{
    public function __construct(
        private readonly FrozenSnapshotManager $manager,
        private readonly FrozenSnapshotSigner $signer,
    ) {}

    /**
     * Read and paginate a frozen snapshot for Archive Mode viewing.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array{page?: int, per_page?: int, search?: string|null, sort?: string|array<int, array{column: string, direction?: string}>|null}  $query
     * @return array<string, mixed>
     */
    public function read(
        AbstractTable $table,
        TableConfig $config,
        FrozenSnapshotConfig $frozenConfig,
        FrozenSnapshotRecord $record,
        Request $request,
        array $query = [],
        bool $canSignOff = false,
        bool $canDelete = false,
    ): array {
        if (! $record->status->isReadyForRead()) {
            throw FrozenSnapshotConflictException::notReady($record->status);
        }

        $blobs = $this->manager->blobsForConfig($frozenConfig);
        $integrity = $this->signer->verify($record, $blobs, verifyRowStream: true, request: $request);

        if ($integrity->status === FrozenSnapshotIntegrityStatus::Tampered && $frozenConfig->blocksTamperedReads()) {
            throw FrozenSnapshotIntegrityException::fromVerification($integrity);
        }

        $projection = $this->resolveViewerProjection($table, $config, $frozenConfig, $record, $request);
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, min(200, (int) ($query['per_page'] ?? $config->getDefaultPerPage())));
        $search = is_string($query['search'] ?? null) ? mb_substr(trim($query['search']), 0, 200, 'UTF-8') : '';
        $sortClauses = $this->parseSortClauses($query['sort'] ?? null, $projection['columns']);

        $offset = ($page - 1) * $perPage;
        $matchedTotal = 0;
        $pageRows = [];

        if ($integrity->reason !== 'blob_missing') {
            $ignoreMalformed = $integrity->status !== FrozenSnapshotIntegrityStatus::Verified;

            if ($sortClauses !== []) {
                $maxSortableOffset = ContainerConfig::int('tabula.frozen_snapshots.max_sortable_offset', 10000, 1);

                if (($offset + $perPage) > $maxSortableOffset) {
                    throw FrozenSnapshotLimitException::sortOffsetExceeded($offset + $perPage, $maxSortableOffset);
                }

                $heapLimit = $offset + $perPage;
                $heap = new class($sortClauses, $projection['types']) extends SplPriorityQueue
                {
                    /**
                     * @param  list<array{column: string, direction: 'asc'|'desc'}>  $sorts
                     * @param  array<string, string>  $types
                     */
                    public function __construct(
                        private readonly array $sorts,
                        private readonly array $types,
                    ) {}

                    public function compare(mixed $priority1, mixed $priority2): int
                    {
                        /** @var array<string, mixed> $a */
                        $a = $priority1;
                        /** @var array<string, mixed> $b */
                        $b = $priority2;

                        // Invert comparison so the WORST item among the top-K sits at the root for O(log K) eviction.
                        return FrozenSnapshotReader::compareRows($a, $b, $this->sorts, $this->types);
                    }
                };

                foreach ($this->streamBlobRows($blobs, $record, ignoreMalformed: $ignoreMalformed) as $decodedRow) {
                    $projected = $this->projectRowForViewer($decodedRow, $projection);

                    if ($search !== '' && ! $this->matchesSearch($projected['cells'], $projection['searchable_keys'], $search)) {
                        continue;
                    }

                    $matchedTotal++;
                    $sortItem = [
                        '_idx' => (int) ($decodedRow['_idx'] ?? 0),
                        'cells' => $projected['cells'],
                        'row' => $projected,
                    ];

                    $heap->insert($sortItem, $sortItem);

                    if ($heap->count() > $heapLimit) {
                        $heap->extract();
                    }
                }

                $ordered = [];

                while (! $heap->isEmpty()) {
                    $item = $heap->extract();
                    $ordered[] = $item['row'];
                }

                $ordered = array_reverse($ordered);
                $pageRows = array_values(array_slice($ordered, $offset, $perPage));
            } else {
                foreach ($this->streamBlobRows($blobs, $record, ignoreMalformed: $ignoreMalformed) as $decodedRow) {
                    $projected = $this->projectRowForViewer($decodedRow, $projection);

                    if ($search !== '' && ! $this->matchesSearch($projected['cells'], $projection['searchable_keys'], $search)) {
                        continue;
                    }

                    if ($matchedTotal >= $offset && count($pageRows) < $perPage) {
                        $pageRows[] = $projected;
                    }

                    $matchedTotal++;
                }
            }
        }

        $formattedRows = [];

        foreach ($pageRows as $row) {
            $formatted = [
                '_key' => "frozen:{$record->id}:{$row['_idx']}",
                '_ref' => $row['_ref'],
                '_selectable' => false,
                'cells' => $row['cells'],
                'meta' => [],
            ];

            if ($row['_tone'] !== null) {
                $formatted['_tone'] = $row['_tone'];
            }

            if ($row['_component_props'] !== []) {
                $formatted['_component_props'] = $row['_component_props'];
            }

            if ($row['_cell_meta'] !== []) {
                $formatted['_cell_meta'] = $row['_cell_meta'];
            }

            $formattedRows[] = $formatted;
        }

        $lastPage = max(1, (int) ceil($matchedTotal / $perPage));
        $from = $matchedTotal > 0 && $formattedRows !== [] ? $offset + 1 : null;
        $to = $from !== null ? $offset + count($formattedRows) : null;

        $visibleSummaries = [];

        foreach ($record->summaryTotals as $colKey => $entries) {
            if (isset($projection['visible_key_set'][(string) $colKey])) {
                $visibleSummaries[(string) $colKey] = $entries;
            }
        }

        return [
            'contract_version' => TabulaManager::CONTRACT_VERSION,
            'frozen_snapshot' => $record->toSummaryArray(
                canSignOff: $canSignOff,
                canDelete: $canDelete,
                includeQueryState: true,
            ),
            'integrity' => $integrity->toArray(),
            'read_only' => true,
            'capabilities' => [
                'component_interactions' => false,
                'batch_cell_editing' => false,
                'row_selection' => false,
                'reorderable' => false,
                'imports' => false,
                'quick_create' => null,
                'row_actions' => [],
                'bulk_actions' => [],
                'frozen_archive_read_only' => true,
            ],
            'columns' => $projection['schema_columns'],
            'data' => $formattedRows,
            'summaries' => $visibleSummaries,
            'meta' => [
                'mode' => 'offset',
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $matchedTotal,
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
        ];
    }

    /**
     * Intersect snapshot columns with viewer visibility and enforce re-masking for unmasked snapshots.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     columns: list<array<string, mixed>>,
     *     schema_columns: list<array<string, mixed>>,
     *     visible_key_set: array<string, true>,
     *     searchable_keys: list<string>,
     *     types: array<string, string>,
     *     remask_cells: array<string, MaskedTextCell>,
     *     masked_key_set: array<string, true>,
     * }
     */
    public function resolveViewerProjection(
        AbstractTable $table,
        TableConfig $config,
        FrozenSnapshotConfig $frozenConfig,
        FrozenSnapshotRecord $record,
        Request $request,
    ): array {
        $builder = TableBuilder::resolve($table, $config, $request);
        /** @var array<string, Column<mixed>> $liveByKey */
        $liveByKey = [];

        foreach ($builder->columns() as $col) {
            $liveByKey[$col->getKey()] = $col;
        }

        $excluded = array_flip($frozenConfig->getExcludedColumns());
        $enforceVisibility = $frozenConfig->enforcesViewerColumnVisibility();

        $columns = [];
        $schemaColumns = [];
        $visibleKeySet = [];
        $searchableKeys = [];
        $types = [];
        $remaskCells = [];
        $maskedKeySet = [];

        foreach ($record->columnsManifest as $entry) {
            $colKey = (string) ($entry['key'] ?? '');

            if ($colKey === '' || isset($excluded[$colKey])) {
                continue;
            }

            $liveCol = $liveByKey[$colKey] ?? null;

            if ($enforceVisibility && ($liveCol === null || ! $liveCol->isVisible($request))) {
                continue;
            }

            $isMasked = (bool) ($entry['masked'] ?? false) || ($liveCol?->getComponent() instanceof MaskedTextCell);

            if ($isMasked) {
                $maskedKeySet[$colKey] = true;
            }

            if ($record->maskedMode === 'unmasked' && $isMasked) {
                $liveComp = $liveCol?->getComponent();
                $canUnmask = $liveComp instanceof MaskedTextCell && $liveComp->allowsExportUnmasked($request);

                if (! $canUnmask) {
                    $remaskCells[$colKey] = $liveComp instanceof MaskedTextCell ? $liveComp : MaskedTextCell::make();
                }
            }

            $visibleKeySet[$colKey] = true;
            $types[$colKey] = (string) ($entry['type'] ?? 'string');

            if ((bool) ($entry['searchable'] ?? false)) {
                $searchableKeys[] = $colKey;
            }

            $columns[] = $entry;
            $schemaColumns[] = [
                'key' => $colKey,
                'label' => (string) ($entry['label'] ?? $colKey),
                'component' => (string) ($entry['component'] ?? 'tabula:text'),
                'align' => (string) ($entry['align'] ?? 'left'),
                'sortable' => (bool) ($entry['sortable'] ?? false),
                'masked' => $isMasked,
            ];
        }

        if ($searchableKeys === []) {
            foreach ($columns as $entry) {
                $k = (string) $entry['key'];

                if (! isset($maskedKeySet[$k])) {
                    $searchableKeys[] = $k;
                }
            }
        }

        return [
            'columns' => $columns,
            'schema_columns' => $schemaColumns,
            'visible_key_set' => $visibleKeySet,
            'searchable_keys' => $searchableKeys,
            'types' => $types,
            'remask_cells' => $remaskCells,
            'masked_key_set' => $maskedKeySet,
        ];
    }

    /**
     * Stream decoded NDJSON lines from a frozen blob in constant O(1) memory.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function streamBlobRows(
        FrozenSnapshotBlobStorage $blobs,
        FrozenSnapshotRecord $record,
        bool $ignoreMalformed = false,
    ): Generator {
        $stream = $blobs->readStream($record->storagePath);

        if (! is_resource($stream)) {
            return;
        }

        $inflateCtx = $record->compression === 'gzip' ? inflate_init(ZLIB_ENCODING_GZIP) : null;
        $buffer = '';

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 65536);

                if ($chunk === false) {
                    break;
                }

                if ($chunk === '') {
                    continue;
                }

                if ($record->compression === 'gzip') {
                    if ($inflateCtx === null || $inflateCtx === false) {
                        break;
                    }

                    $decompressed = @inflate_add($inflateCtx, $chunk, ZLIB_NO_FLUSH);

                    if (! is_string($decompressed)) {
                        break;
                    }

                    $buffer .= $decompressed;
                } else {
                    $buffer .= $chunk;
                }

                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = substr($buffer, 0, $pos);
                    $buffer = substr($buffer, $pos + 1);

                    if ($line === '') {
                        continue;
                    }

                    $decoded = $this->decodeNdjsonLine($line, $ignoreMalformed);

                    if ($decoded !== null) {
                        yield $decoded;
                    }
                }
            }

            if ($record->compression === 'gzip' && $inflateCtx !== null && $inflateCtx !== false) {
                $tail = @inflate_add($inflateCtx, '', ZLIB_FINISH);

                if (is_string($tail) && $tail !== '') {
                    $buffer .= $tail;
                }
            }

            if (trim($buffer) !== '') {
                foreach (explode("\n", $buffer) as $line) {
                    if ($line === '') {
                        continue;
                    }

                    $decoded = $this->decodeNdjsonLine($line, $ignoreMalformed);

                    if ($decoded !== null) {
                        yield $decoded;
                    }
                }
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeNdjsonLine(string $line, bool $ignoreMalformed): ?array
    {
        try {
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            if ($ignoreMalformed) {
                return null;
            }

            throw $e;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Project a single raw NDJSON row onto viewer-visible columns and re-mask PII when unauthorized.
     *
     * @param  array<string, mixed>  $decodedRow
     * @param  array{
     *     columns: list<array<string, mixed>>,
     *     visible_key_set: array<string, true>,
     *     remask_cells: array<string, MaskedTextCell>,
     *     masked_key_set: array<string, true>,
     * }  $projection
     * @return array{
     *     _idx: int,
     *     _ref: string|null,
     *     _row_fp: string,
     *     _tone: string|null,
     *     cells: array<string, mixed>,
     *     _component_props: array<string, mixed>,
     *     _cell_meta: array<string, mixed>,
     * }
     */
    public function projectRowForViewer(array $decodedRow, array $projection): array
    {
        $rawCells = is_array($decodedRow['cells'] ?? null) ? $decodedRow['cells'] : [];
        $rawProps = is_array($decodedRow['_component_props'] ?? null) ? $decodedRow['_component_props'] : [];
        $rawMeta = is_array($decodedRow['_cell_meta'] ?? null) ? $decodedRow['_cell_meta'] : [];

        $cells = [];
        $props = [];
        $cellMeta = [];

        foreach ($projection['visible_key_set'] as $colKey => $_) {
            $value = $rawCells[$colKey] ?? null;

            if (isset($projection['remask_cells'][$colKey])) {
                $value = $projection['remask_cells'][$colKey]->serializeValue($value, $rawCells);
            }

            $cells[$colKey] = $value;

            if (isset($rawProps[$colKey]) && is_array($rawProps[$colKey])) {
                $props[$colKey] = $rawProps[$colKey];
            }

            if (isset($rawMeta[$colKey]) && is_array($rawMeta[$colKey])) {
                $cellMeta[$colKey] = $rawMeta[$colKey];
            }
        }

        $refCol = is_string($decodedRow['_ref_col'] ?? null) ? $decodedRow['_ref_col'] : null;
        $ref = is_string($decodedRow['_ref'] ?? null) ? $decodedRow['_ref'] : null;

        if ($refCol !== null && ! isset($projection['visible_key_set'][$refCol])) {
            $ref = null;

            foreach ($cells as $colKey => $val) {
                if (! isset($projection['masked_key_set'][$colKey]) && is_scalar($val) && (string) $val !== '') {
                    $ref = (string) $val;

                    break;
                }
            }
        }

        return [
            '_idx' => (int) ($decodedRow['_idx'] ?? 0),
            '_ref' => $ref,
            '_row_fp' => (string) ($decodedRow['_row_fp'] ?? ''),
            '_tone' => is_string($decodedRow['_tone'] ?? null) ? $decodedRow['_tone'] : null,
            'cells' => $cells,
            '_component_props' => $props,
            '_cell_meta' => $cellMeta,
        ];
    }

    /**
     * Compare two candidate heap rows so worst-ordered item has positive priority for top-K eviction.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @param  list<array{column: string, direction: 'asc'|'desc'}>  $sorts
     * @param  array<string, string>  $types
     */
    public static function compareRows(array $a, array $b, array $sorts, array $types): int
    {
        $cellsA = is_array($a['cells'] ?? null) ? $a['cells'] : [];
        $cellsB = is_array($b['cells'] ?? null) ? $b['cells'] : [];

        foreach ($sorts as $clause) {
            $col = $clause['column'];
            $valA = $cellsA[$col] ?? null;
            $valB = $cellsB[$col] ?? null;
            $type = $types[$col] ?? 'string';

            $cmp = self::compareValues($valA, $valB, $type);

            if ($cmp !== 0) {
                return $clause['direction'] === 'desc' ? -$cmp : $cmp;
            }
        }

        return ((int) ($a['_idx'] ?? 0)) <=> ((int) ($b['_idx'] ?? 0));
    }

    private static function compareValues(mixed $a, mixed $b, string $type): int
    {
        $aNull = $a === null || $a === '';
        $bNull = $b === null || $b === '';

        if ($aNull && $bNull) {
            return 0;
        }

        if ($aNull) {
            return 1;
        }

        if ($bNull) {
            return -1;
        }

        if (in_array($type, ['number', 'money'], true) || (is_numeric($a) && is_numeric($b))) {
            return ((float) $a) <=> ((float) $b);
        }

        if ($type === 'boolean' || (is_bool($a) && is_bool($b))) {
            return ((int) (bool) $a) <=> ((int) (bool) $b);
        }

        if ($type === 'date') {
            try {
                $tsA = CarbonImmutable::parse((string) $a, 'UTC')->getTimestamp();
                $tsB = CarbonImmutable::parse((string) $b, 'UTC')->getTimestamp();

                if ($tsA !== $tsB) {
                    return $tsA <=> $tsB;
                }
            } catch (\Throwable) {
            }
        }

        $strA = is_scalar($a) ? (string) $a : json_encode($a, JSON_THROW_ON_ERROR);
        $strB = is_scalar($b) ? (string) $b : json_encode($b, JSON_THROW_ON_ERROR);
        $nat = strnatcasecmp($strA, $strB);

        return $nat !== 0 ? $nat : strcmp($strA, $strB);
    }

    /**
     * @param  list<array<string, mixed>>  $viewerColumns
     * @return list<array{column: string, direction: 'asc'|'desc'}>
     */
    private function parseSortClauses(mixed $rawSort, array $viewerColumns): array
    {
        $sortable = [];

        foreach ($viewerColumns as $col) {
            if ((bool) ($col['sortable'] ?? false)) {
                $sortable[(string) $col['key']] = true;
            }
        }

        $clauses = [];

        if (is_string($rawSort) && trim($rawSort) !== '') {
            foreach (explode(',', $rawSort) as $part) {
                $segments = explode(':', trim($part), 2);
                $col = trim($segments[0]);
                $dir = strtolower(trim($segments[1] ?? 'asc'));

                if ($col !== '' && isset($sortable[$col])) {
                    $clauses[] = [
                        'column' => $col,
                        'direction' => $dir === 'desc' ? 'desc' : 'asc',
                    ];
                }
            }
        } elseif (is_array($rawSort)) {
            foreach ($rawSort as $entry) {
                if (! is_array($entry) || ! is_string($entry['column'] ?? null)) {
                    continue;
                }

                $col = trim($entry['column']);
                $dir = strtolower(trim((string) ($entry['direction'] ?? 'asc')));

                if ($col !== '' && isset($sortable[$col])) {
                    $clauses[] = [
                        'column' => $col,
                        'direction' => $dir === 'desc' ? 'desc' : 'asc',
                    ];
                }
            }
        }

        return $clauses;
    }

    /**
     * @param  array<string, mixed>  $cells
     * @param  list<string>  $searchableKeys
     */
    private function matchesSearch(array $cells, array $searchableKeys, string $search): bool
    {
        foreach ($searchableKeys as $key) {
            $val = $cells[$key] ?? null;

            if ($val === null) {
                continue;
            }

            $text = is_scalar($val)
                ? (is_bool($val) ? ($val ? 'true' : 'false') : (string) $val)
                : json_encode($val, JSON_THROW_ON_ERROR);

            if ($text !== '' && mb_stripos($text, $search, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        return false;
    }
}
