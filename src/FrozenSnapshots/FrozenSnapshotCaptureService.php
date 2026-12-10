<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\FormulaColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Components\Cells\ApprovalStatusCell;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\TextCell;
use Tabula\Contracts\FrozenSnapshotBlobStorage;
use Tabula\Contracts\FrozenSnapshotStore;
use Tabula\Enums\ExecutionMode;
use Tabula\Events\FrozenSnapshotCaptured;
use Tabula\Events\FrozenSnapshotCaptureStarted;
use Tabula\Exceptions\FrozenSnapshotLimitException;
use Tabula\Exceptions\FrozenSnapshotStoreUnavailableException;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Filters\Filter;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotVerificationResult;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotIntegrityStatus;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotStatus;
use Tabula\FrozenSnapshots\Enums\MaskedColumnPolicy;
use Tabula\Jobs\CaptureFrozenSnapshotJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\ActorResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Orchestrates point-in-time streaming capture, masked-cell protection, summary evaluation, and sealing of frozen snapshots.
 */
final class FrozenSnapshotCaptureService
{
    public function __construct(
        private readonly FrozenSnapshotManager $manager,
        private readonly FrozenSnapshotSigner $signer,
        private readonly TableQueryEngine $engine,
        private readonly TableRequestValidator $validator,
        private readonly TablePayloadSerializer $serializer,
        private readonly ActorResolver $actorResolver,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array{
     *     period_label?: string|null,
     *     description?: string|null,
     *     retention_days?: int|null,
     *     state?: array<string, mixed>|null,
     * }  $input
     * @return array{
     *     queued: bool,
     *     snapshot: FrozenSnapshotRecord,
     *     integrity?: FrozenSnapshotVerificationResult,
     * }
     */
    public function capture(
        AbstractTable $table,
        TableConfig $config,
        FrozenSnapshotConfig $frozenConfig,
        Request $request,
        array $input,
    ): array {
        $store = $this->manager->store($frozenConfig->getStoreDriver());

        if (! $store->isServerBacked()) {
            throw new FrozenSnapshotStoreUnavailableException;
        }

        $tenantScope = $this->manager->resolveTenantScope($request);
        $scopeChain = $table->context()->scopeChain();
        $scopeFingerprint = $this->manager->resolveScopeFingerprint($table);

        $maxPerTable = $frozenConfig->getMaxSnapshotsPerTable();

        if ($maxPerTable !== null) {
            $existing = $store->list(
                $table->name(),
                $tenantScope,
                ['scope_fingerprint' => $scopeFingerprint],
                1,
                1,
            );

            if ($existing->total >= $maxPerTable) {
                throw FrozenSnapshotLimitException::snapshotLimitExceeded($maxPerTable);
            }
        }

        $frozenAt = CarbonImmutable::now('UTC')->startOfSecond();
        $periodLabel = $this->sanitizeText((string) ($input['period_label'] ?? ''), 160);

        if ($frozenConfig->requiresPeriodLabel() && $periodLabel === '') {
            throw ValidationException::withMessages([
                'period_label' => [trans('tabula::tabula.validation.required', ['attribute' => 'period_label'])],
            ]);
        }

        if ($periodLabel === '') {
            $periodLabel = 'Snapshot '.$frozenAt->format('Y-m-d H:i:s').'Z';
        }

        $rawDescription = $input['description'] ?? null;
        $description = is_string($rawDescription) ? $this->sanitizeText($rawDescription, 2000) : null;

        if ($description === '') {
            $description = null;
        }

        $retentionDays = array_key_exists('retention_days', $input) && $input['retention_days'] !== null
            ? (int) $input['retention_days']
            : $frozenConfig->getDefaultRetentionDays();

        if ($retentionDays !== null) {
            $minRetention = $frozenConfig->getMinRetentionDays();
            $maxRetention = $frozenConfig->getMaxRetentionDays();

            if ($minRetention !== null && $retentionDays < $minRetention) {
                throw ValidationException::withMessages([
                    'retention_days' => ["Retention days must be at least {$minRetention}."],
                ]);
            }

            if ($maxRetention !== null && $retentionDays > $maxRetention) {
                throw ValidationException::withMessages([
                    'retention_days' => ["Retention days may not be greater than {$maxRetention}."],
                ]);
            }
        }

        $isPermanentlyLocked = $frozenConfig->isPermanentlyLocked();
        $lockedUntil = (! $isPermanentlyLocked && $retentionDays !== null && $retentionDays > 0)
            ? $frozenAt->addDays($retentionDays)
            : null;
        $expiresAfterDays = $frozenConfig->getExpiresAfterDays();
        $expiresAt = $expiresAfterDays !== null ? $frozenAt->addDays($expiresAfterDays) : null;

        $rawState = is_array($input['state'] ?? null) ? $input['state'] : [];
        $state = $this->validator->validateQueryStateArray($table, $config, $rawState, $request);
        $builder = TableBuilder::resolve($table, $config, $request);

        ['columns' => $capturedColumns, 'manifest' => $columnsManifest, 'masked_mode' => $maskedMode] = $this->resolveCapturedColumns(
            $builder,
            $frozenConfig,
            $request,
        );

        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        $queryContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $capturedColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'get',
        );

        $maxRows = $frozenConfig->getMaxRows();
        $matchedCount = $this->estimateRowCount($table, $config, $queryContext, $maxRows);

        if ($matchedCount > $maxRows) {
            throw FrozenSnapshotLimitException::rowLimitExceeded($matchedCount, $maxRows);
        }

        $mode = $frozenConfig->getMode();
        $shouldQueue = $mode === ExecutionMode::Queued
            || ($mode === ExecutionMode::Auto && $matchedCount > $frozenConfig->getSyncRowThreshold());

        $snapshotId = (string) Str::ulid();
        $compression = $frozenConfig->getCompression();
        $ext = $compression === 'gzip' ? 'ndjson.gz' : 'ndjson';
        $safeTableSlug = preg_replace('/[^A-Za-z0-9_-]+/', '-', $table->name()) ?: 'table';
        $storagePath = sprintf('%s/%s/%s.%s', $frozenConfig->getPath(), $safeTableSlug, $snapshotId, $ext);
        $storageDisk = $frozenConfig->getBlobDriver() === 'array'
            ? 'array'
            : ($frozenConfig->getDisk() ?? 'local');

        $actorId = $this->actorResolver->resolve($request);
        $user = $request->user();
        $createdByType = $user instanceof Model ? $user->getMorphClass() : ($user !== null ? $user::class : null);
        $rawAuthId = $user?->getAuthIdentifier();
        $createdById = is_scalar($rawAuthId) ? (string) $rawAuthId : null;
        $createdByName = $this->resolveUserName($user);

        $schemaHash = $this->serializer->computeSchemaHash($table, $config, $state, $request);
        $columnsFingerprint = hash('sha256', FrozenSnapshotSigner::canonicalJson($columnsManifest));

        $baseRecord = new FrozenSnapshotRecord(
            id: $snapshotId,
            tableName: $table->name(),
            tenantScope: $tenantScope,
            scopeFingerprint: $scopeFingerprint,
            periodLabel: $periodLabel,
            description: $description,
            status: FrozenSnapshotStatus::Pending,
            frozenAt: $frozenAt,
            queryState: $state->toArray(),
            schemaHash: $schemaHash,
            columnsFingerprint: $columnsFingerprint,
            columnsManifest: $columnsManifest,
            summaryTotals: [],
            rowCount: 0,
            maskedMode: $maskedMode,
            storageDisk: $storageDisk,
            storagePath: $storagePath,
            compression: $compression,
            blobSizeBytes: 0,
            blobSha256: null,
            formatVersion: 1,
            rowStreamHash: null,
            contentHash: null,
            signingKeyId: null,
            signature: null,
            createdByActorId: $actorId,
            createdByType: $createdByType,
            createdById: $createdById,
            createdByName: $createdByName,
            requiredSignOffs: $frozenConfig->getRequiredSignOffCount(),
            signOffs: [],
            signedOffAt: null,
            isPermanentlyLocked: $isPermanentlyLocked,
            lockedUntil: $lockedUntil,
            expiresAt: $expiresAt,
            errorMessage: null,
        );

        $this->dispatchEvent(new FrozenSnapshotCaptureStarted(
            tableName: $table->name(),
            snapshotId: $snapshotId,
            periodLabel: $periodLabel,
            tenantScope: $tenantScope,
            actorId: $actorId,
            queued: $shouldQueue,
        ));

        $blobs = $this->manager->blobsForConfig($frozenConfig);

        if ($shouldQueue) {
            $pendingRecord = $store->create($baseRecord);
            $execContext = TableExecutionContext::capture($table, $config, $state, $request, $actorId, $scopeChain);

            $pendingDispatch = CaptureFrozenSnapshotJob::dispatch(
                snapshotId: $pendingRecord->id,
                tableName: $pendingRecord->tableName,
                tenantScope: $pendingRecord->tenantScope,
                executionContext: $execContext,
                storeDriver: $frozenConfig->getStoreDriver(),
                blobDriver: $frozenConfig->getBlobDriver(),
            );

            $queueConnection = $frozenConfig->getQueueConnection();

            if ($queueConnection !== null) {
                $pendingDispatch->onConnection($queueConnection);
            }

            $pendingDispatch->onQueue($frozenConfig->getQueue());

            return [
                'queued' => true,
                'snapshot' => $pendingRecord,
            ];
        }

        $sealed = $this->executeCaptureForRecord(
            table: $table,
            config: $config,
            frozenConfig: $frozenConfig,
            state: $state,
            request: $request,
            record: $baseRecord,
            store: $store,
            blobs: $blobs,
            persistAsNew: true,
        );

        return [
            'queued' => false,
            'snapshot' => $sealed,
            'integrity' => new FrozenSnapshotVerificationResult(
                status: FrozenSnapshotIntegrityStatus::Verified,
                checkedAt: CarbonImmutable::now('UTC'),
                reason: null,
            ),
        ];
    }

    /**
     * Stream rows, write compressed NDJSON blob, compute digests, seal HMAC envelope, and persist Ready record.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function executeCaptureForRecord(
        AbstractTable $table,
        TableConfig $config,
        FrozenSnapshotConfig $frozenConfig,
        TableQueryState $state,
        Request $request,
        FrozenSnapshotRecord $record,
        FrozenSnapshotStore $store,
        FrozenSnapshotBlobStorage $blobs,
        bool $persistAsNew = false,
    ): FrozenSnapshotRecord {
        $builder = TableBuilder::resolve($table, $config, $request);

        ['columns' => $capturedColumns, 'manifest' => $columnsManifest, 'masked_mode' => $maskedMode] = $this->resolveCapturedColumns(
            $builder,
            $frozenConfig,
            $request,
        );

        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        $queryContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $capturedColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'get',
        );

        $columnsFingerprint = hash('sha256', FrozenSnapshotSigner::canonicalJson($columnsManifest));
        $signingKeyId = $this->signer->activeKeyId();
        $rowKeyCol = $config->getRowKey();
        $maxRows = $frozenConfig->getMaxRows();
        $chunkSize = $frozenConfig->getChunkSize();
        $compression = $record->compression;
        $maskedPolicy = $frozenConfig->getMaskedColumnPolicy();
        $frozenAtIso = $record->frozenAt->utc()->toIso8601ZuluString();

        $summaryColumns = array_values(array_filter(
            $capturedColumns,
            static fn (Column $col): bool => $col->hasSummarizers(),
        ));

        $tempStream = fopen('php://temp/maxmemory:2097152', 'w+b');

        if ($tempStream === false) {
            throw new \RuntimeException('Unable to open temporary stream for frozen snapshot capture.');
        }

        $rowHashCtx = hash_init('sha256');
        $blobHashCtx = hash_init('sha256');
        $deflateCtx = $compression === 'gzip' ? deflate_init(ZLIB_ENCODING_GZIP) : null;
        $blobBytes = 0;
        $rowCount = 0;
        $firstPageModels = new Collection;

        $writeLine = static function (string $line) use ($tempStream, $rowHashCtx, $blobHashCtx, $deflateCtx, $compression, &$blobBytes): void {
            hash_update($rowHashCtx, $line);

            if ($compression === 'gzip' && $deflateCtx !== null && $deflateCtx !== false) {
                $compressed = deflate_add($deflateCtx, $line, ZLIB_NO_FLUSH);

                if (is_string($compressed) && $compressed !== '') {
                    hash_update($blobHashCtx, $compressed);
                    fwrite($tempStream, $compressed);
                    $blobBytes += strlen($compressed);
                }

                return;
            }

            hash_update($blobHashCtx, $line);
            fwrite($tempStream, $line);
            $blobBytes += strlen($line);
        };

        $customDataSource = $table->dataSource();
        $approvalChains = $this->extractApprovalChains($capturedColumns);

        try {
            $processChunk = function (Collection $chunkModels) use (
                $table,
                $queryContext,
                $request,
                $capturedColumns,
                $approvalChains,
                $maskedPolicy,
                $state,
                $frozenAtIso,
                $rowKeyCol,
                $signingKeyId,
                $maxRows,
                $writeLine,
                &$rowCount,
                &$firstPageModels,
            ): void {
                if ($chunkModels->isEmpty()) {
                    return;
                }

                $pageData = $table->afterPaginate($chunkModels, $queryContext);
                $chunkContext = $queryContext->withPageData($pageData);
                $table->authorizeMany($chunkModels, $request);

                if ($firstPageModels->isEmpty()) {
                    $firstPageModels = $chunkModels;
                }

                if ($approvalChains !== []) {
                    $approvalEngine = ApprovalEngine::resolveInstance();

                    foreach ($approvalChains as $chain) {
                        $approvalEngine->preloadForPage($chain, $chunkModels, $request);
                    }
                }

                foreach ($chunkModels as $row) {
                    if ($rowCount >= $maxRows) {
                        throw FrozenSnapshotLimitException::rowLimitExceeded($rowCount + 1, $maxRows);
                    }

                    $idx = $rowCount;
                    $rowCount++;

                    $rawKey = data_get($row, $rowKeyCol);
                    $keyInput = (is_int($rawKey) || (is_string($rawKey) && $rawKey !== '')) ? $rawKey : "__idx:{$idx}";
                    $rowFp = $this->signer->rowFingerprint($table->name(), $keyInput, $signingKeyId);

                    $cells = [];
                    $componentProps = [];
                    $cellMeta = [];
                    $rowRef = null;
                    $rowRefCol = null;

                    foreach ($capturedColumns as $col) {
                        if ($col instanceof FormulaColumn) {
                            $col->activateRequest($request);
                        }

                        $colKey = $col->getKey();
                        $component = $col->getComponent();
                        $rawValue = $col->extractValue($row);

                        if ($component instanceof MaskedTextCell) {
                            $allowUnmasked = $maskedPolicy === MaskedColumnPolicy::AllowUnmaskedIfAuthorized
                                && $component->allowsExportUnmasked($request);
                            $cells[$colKey] = $allowUnmasked
                                ? TextCell::make()->serializeValue($rawValue, $row)
                                : $component->serializeValue($rawValue, $row);
                            $rowProps = [];
                        } elseif ($component instanceof ApprovalStatusCell) {
                            $rowProps = $component->rowProps($row, $rawValue, $request);
                            $cells[$colKey] = $rowProps !== [] ? $rowProps : null;
                        } else {
                            $cells[$colKey] = $component->serializeValue($rawValue, $row);
                            $rowProps = $component->rowProps($row, $rawValue, $request);
                        }

                        if ($rowProps !== []) {
                            $componentProps[$colKey] = $rowProps;
                        }

                        $resolvedMeta = $col->resolveCellMeta($row, $rawValue, $state->timezone, $frozenAtIso);

                        if ($resolvedMeta !== []) {
                            $cellMeta[$colKey] = $resolvedMeta;
                        }

                        if ($rowRef === null && ! ($component instanceof MaskedTextCell) && is_scalar($cells[$colKey]) && (string) $cells[$colKey] !== '') {
                            $rowRef = (string) $cells[$colKey];
                            $rowRefCol = $colKey;
                        }
                    }

                    $frozenRow = [
                        '_idx' => $idx,
                        '_ref' => $rowRef,
                        '_ref_col' => $rowRefCol,
                        '_row_fp' => $rowFp,
                        '_tone' => $table->rowTone($row),
                        'cells' => $cells,
                        '_component_props' => $componentProps,
                        '_cell_meta' => $cellMeta,
                    ];

                    $writeLine(FrozenSnapshotSigner::canonicalJson($frozenRow)."\n");
                }
            };

            if ($customDataSource !== null) {
                $activeMode = TableQueryEngine::resolveActiveViewMode($queryContext);
                $activeMode?->modifyQuery($queryContext);
                $buffer = [];

                foreach ($customDataSource->cursor($queryContext) as $row) {
                    $buffer[] = $row;

                    if (count($buffer) >= $chunkSize) {
                        $processChunk(new Collection($buffer));
                        $buffer = [];
                    }
                }

                if ($buffer !== []) {
                    $processChunk(new Collection($buffer));
                }
            } else {
                $hasExplicitOrders = $state->sort !== []
                    || $state->groupBy !== null
                    || ($table->query()->getQuery()->orders ?? []) !== [];
                $hiddenColumnKeys = TableQueryEngine::resolveHiddenSearchColumnKeys($builder, $config, $request, 'get');
                $scopedQuery = $this->engine->buildScopedQuery(
                    $queryContext,
                    forListing: true,
                    hiddenColumnKeys: $hiddenColumnKeys,
                );
                ExportValueExtractor::applyColumnEagerLoads($scopedQuery, $capturedColumns, autoLoadDotRelations: true);

                $qualifiedKey = $this->manager->ensureRowKeySelected($scopedQuery, $rowKeyCol);

                if (! $hasExplicitOrders) {
                    $lastId = null;

                    do {
                        $chunk = (clone $scopedQuery)->reorder()->forPageAfterId($chunkSize, $lastId, $qualifiedKey)->get();
                        $count = $chunk->count();

                        if ($count === 0) {
                            break;
                        }

                        $processChunk($chunk);
                        $lastModel = $chunk->last();
                        $lastId = $lastModel !== null ? data_get($lastModel, $rowKeyCol) : null;
                        unset($chunk);
                    } while ($count === $chunkSize && $lastId !== null);
                } else {
                    $orderedQuery = (clone $scopedQuery)->orderBy($qualifiedKey, 'asc');
                    $page = 1;

                    do {
                        $chunk = (clone $orderedQuery)->forPage($page, $chunkSize)->get();
                        $count = $chunk->count();

                        if ($count === 0) {
                            break;
                        }

                        $processChunk($chunk);
                        $page++;
                        unset($chunk);
                    } while ($count === $chunkSize);
                }
            }

            if ($compression === 'gzip' && $deflateCtx !== null && $deflateCtx !== false) {
                $tail = deflate_add($deflateCtx, '', ZLIB_FINISH);

                if (is_string($tail) && $tail !== '') {
                    hash_update($blobHashCtx, $tail);
                    fwrite($tempStream, $tail);
                    $blobBytes += strlen($tail);
                }
            }

            $rowStreamHash = hash_final($rowHashCtx);
            $blobSha256 = hash_final($blobHashCtx);

            $summaryTotals = $summaryColumns !== []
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

            $blobs->writeStream(
                path: $record->storagePath,
                stream: $tempStream,
                lockedUntil: $record->lockedUntil,
            );
        } finally {
            fclose($tempStream);
        }

        $readyCandidate = $record->with([
            'status' => FrozenSnapshotStatus::Ready,
            'columnsFingerprint' => $columnsFingerprint,
            'columnsManifest' => $columnsManifest,
            'summaryTotals' => $summaryTotals,
            'rowCount' => $rowCount,
            'maskedMode' => $maskedMode,
            'blobSizeBytes' => $blobBytes,
            'blobSha256' => $blobSha256,
            'rowStreamHash' => $rowStreamHash,
        ]);

        $sealed = $this->signer->seal($readyCandidate);

        $persisted = $persistAsNew
            ? $store->create($sealed)
            : $store->markReady($sealed);

        $this->dispatchEvent(new FrozenSnapshotCaptured(
            tableName: $persisted->tableName,
            snapshotId: $persisted->id,
            periodLabel: $persisted->periodLabel,
            tenantScope: $persisted->tenantScope,
            actorId: $persisted->createdByActorId,
            rowCount: $persisted->rowCount,
            blobSizeBytes: $persisted->blobSizeBytes,
            contentHash: (string) $persisted->contentHash,
            signingKeyId: (string) $persisted->signingKeyId,
        ));

        return $persisted;
    }

    /**
     * @return array{
     *     columns: list<Column<mixed>>,
     *     manifest: list<array<string, mixed>>,
     *     masked_mode: string,
     * }
     */
    private function resolveCapturedColumns(
        TableBuilder $builder,
        FrozenSnapshotConfig $frozenConfig,
        Request $request,
    ): array {
        $excluded = array_flip($frozenConfig->getExcludedColumns());
        $policy = $frozenConfig->getMaskedColumnPolicy();
        $sensitiveKeys = $policy === MaskedColumnPolicy::Omit
            ? TableQueryEngine::resolveSensitiveColumnTargets($builder)['keys']
            : [];

        $captured = [];
        $manifest = [];
        $hasUnmaskedColumn = false;

        foreach ($builder->columns() as $col) {
            if (! $col->isVisible($request)) {
                continue;
            }

            $colKey = $col->getKey();

            if (isset($excluded[$colKey])) {
                continue;
            }

            $component = $col->getComponent();
            $isMasked = $component instanceof MaskedTextCell;

            if ($policy === MaskedColumnPolicy::Omit && ($isMasked || $col->isSensitive() || isset($sensitiveKeys[$colKey]))) {
                continue;
            }

            $captured[] = $col;

            $props = $component->schemaProps($request);

            if ($isMasked) {
                $props['revealable'] = false;

                if ($policy === MaskedColumnPolicy::AllowUnmaskedIfAuthorized && $component->allowsExportUnmasked($request)) {
                    $hasUnmaskedColumn = true;
                }
            }

            $manifest[] = [
                'key' => $colKey,
                'label' => $col->getLabel(),
                'component' => $component->component(),
                'align' => $col->getAlign()->value,
                'sortable' => $col->isSortable(),
                'searchable' => $col->isSearchable(),
                'type' => $this->resolveColumnType($col),
                'masked' => $isMasked,
                'component_props' => $props,
            ];
        }

        $maskedMode = match ($policy) {
            MaskedColumnPolicy::Omit => 'omit',
            MaskedColumnPolicy::AllowUnmaskedIfAuthorized => $hasUnmaskedColumn ? 'unmasked' : 'redacted',
            MaskedColumnPolicy::Redacted => 'redacted',
        };

        return [
            'columns' => $captured,
            'manifest' => $manifest,
            'masked_mode' => $maskedMode,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function estimateRowCount(
        AbstractTable $table,
        TableConfig $config,
        TableQueryContext $queryContext,
        int $maxRows,
    ): int {
        $customDataSource = $table->dataSource();

        if ($customDataSource !== null) {
            $result = $customDataSource->execute($queryContext);

            if ($result->total !== null) {
                return $result->total;
            }

            $count = 0;

            foreach ($customDataSource->cursor($queryContext) as $_) {
                $count++;

                if ($count > $maxRows) {
                    return $count;
                }
            }

            return $count;
        }

        $query = $this->engine->buildScopedQuery($queryContext, forListing: false, applyTab: true);

        return (int) (clone $query)->setEagerLoads([])->toBase()->getCountForPagination();
    }

    /**
     * @param  Column<mixed>  $column
     */
    private function resolveColumnType(Column $column): string
    {
        $component = $column->getComponent();

        return match (true) {
            $column instanceof MoneyColumn, $component instanceof MoneyCell => 'money',
            $column instanceof NumberColumn, $column instanceof CountColumn, $column instanceof SumColumn, $component instanceof NumberCell => 'number',
            $column instanceof DateColumn, $component instanceof DateCell => 'date',
            $column instanceof BooleanColumn, $column instanceof ExistsColumn, $component instanceof BooleanCell => 'boolean',
            default => 'string',
        };
    }

    /**
     * @param  list<Column<mixed>>  $columns
     * @return array<string, ApprovalChain>
     */
    private function extractApprovalChains(array $columns): array
    {
        $chains = [];

        foreach ($columns as $col) {
            $comp = $col->getComponent();

            if ($comp instanceof ApprovalStatusCell && $comp->getChain() !== null) {
                $chain = $comp->getChain();
                $chains[$chain->getKey()] = $chain;
            }
        }

        return $chains;
    }

    private function resolveUserName(mixed $user): ?string
    {
        if ($user === null) {
            return null;
        }

        foreach (['name', 'full_name', 'email'] as $attr) {
            $val = data_get($user, $attr);

            if (is_string($val) && trim($val) !== '') {
                return mb_substr(trim($val), 0, 160);
            }
        }

        return null;
    }

    private function sanitizeText(string $value, int $maxLength): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
        $trimmed = trim(is_string($clean) ? $clean : $value);

        return mb_substr($trimmed, 0, $maxLength, 'UTF-8');
    }

    private function dispatchEvent(object $event): void
    {
        if (! ContainerConfig::bool('tabula.observability.events', true)) {
            return;
        }

        $container = Container::getInstance();

        if ($container->bound('events')) {
            try {
                $container->make('events')->dispatch($event);
            } catch (Throwable) {
            }
        }
    }
}
