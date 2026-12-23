<?php

declare(strict_types=1);

namespace Tabula\Imports;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Stringable;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Automations\RowTriggers\RowTriggerEngine;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ImportMatchMode;
use Tabula\Enums\RowTriggerEvent;
use Tabula\Imports\Profiles\ImportMappingProfileManager;
use Tabula\Imports\Profiles\ImportMappingProfileResolver;
use Tabula\Imports\Profiles\ImportProfileSanitizer;
use Tabula\Imports\Transforms\ImportTransformValidator;
use Tabula\Jobs\ImportTableRowsJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryState;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\TableConfig;
use UnitEnum;

/**
 * Executes sync or resumable chunked queued imports strictly scoped through $table->query() and fillScope().
 */
final class ImportExecutor
{
    private const int UPSERT_WHERE_IN_CHUNK_SIZE = 500;

    public function __construct(
        private readonly ImportPreviewService $previewService,
        private readonly ActorResolver $actorResolver = new ActorResolver,
        private readonly ?TableRouteRegistry $routeRegistry = null,
        private readonly ImportRelationResolver $relationResolver = new ImportRelationResolver,
        private readonly ImportChildSheetResolver $childSheetResolver = new ImportChildSheetResolver,
        private readonly ImportTransformValidator $transformValidator = new ImportTransformValidator,
        private readonly ImportProfileSanitizer $profileSanitizer = new ImportProfileSanitizer,
        private readonly ?ImportMappingProfileManager $profileManager = null,
        private readonly ?ImportMappingProfileResolver $profileResolver = null,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, string>  $mapping
     * @param  array<string, list<string>>|null  $slotMappings
     * @param  array<string, list<array<string, mixed>>>|null  $transforms
     * @param  array<string, string|int|float|bool|null>|null  $columnDefaults
     * @param  array<string, string>|null  $sheetMappings
     * @return array<string, mixed>
     */
    public function commit(
        AbstractTable $table,
        TableConfig $config,
        ImportConfig $importConfig,
        string $importToken,
        array $mapping,
        bool $skipInvalidRows,
        Request $request,
        ?array $slotMappings = null,
        ?string $profileId = null,
        ?array $transforms = null,
        ?array $columnDefaults = null,
        ?array $sheetMappings = null,
        ?string $matchMode = null,
        ?bool $canViewProfiles = null,
    ): array {
        [, $profilesAuthorized] = $this->authorizeProfilesOrFail(
            table: $table,
            importConfig: $importConfig,
            request: $request,
            config: $config,
            canViewProfiles: $canViewProfiles,
            profileId: $profileId,
            transforms: $transforms,
            columnDefaults: $columnDefaults,
            sheetMappings: $sheetMappings,
            matchMode: $matchMode,
        );

        $execute = function () use (
            $table,
            $config,
            $importConfig,
            $importToken,
            $mapping,
            $skipInvalidRows,
            $request,
            $slotMappings,
            $profileId,
            $transforms,
            $columnDefaults,
            $sheetMappings,
            $matchMode,
            $profilesAuthorized,
        ): array {
            $metadata = $this->previewService->readMetadata($importToken);

            if ($metadata === null || ($metadata['table_name'] ?? null) !== $table->name()) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            $actorId = $this->actorResolver->resolve($request);

            if (($metadata['owner_id'] ?? null) !== $actorId) {
                throw new AccessDeniedHttpException(UnauthorizedMessageResolver::resolve($request, 'import data'));
            }

            $currentStatus = $metadata['status'] ?? null;

            if ($currentStatus !== 'preview') {
                return [
                    'http_status' => 409,
                    'body' => [
                        'message' => trans('tabula::tabula.errors.import_already_committed'),
                        'code' => 'import_already_committed',
                        'status' => $currentStatus,
                    ],
                ];
            }

            /** @var list<string> $headers */
            $headers = array_values(array_map('strval', (array) ($metadata['headers'] ?? [])));

            /** @var list<array<string, mixed>> $rawRows */
            $rawRows = array_values((array) ($metadata['raw_rows'] ?? []));

            $effectiveSlotMappings = $slotMappings;

            if ($effectiveSlotMappings === null && isset($metadata['detected_slot_mappings']) && is_array($metadata['detected_slot_mappings'])) {
                $effectiveSlotMappings = $metadata['detected_slot_mappings'];
            }

            $companionSheets = ($metadata['sheets_payload_file'] ?? false) === true
                ? $this->previewService->readSheetsPayload($importToken)
                : null;
            $primarySheetName = isset($metadata['primary_sheet_name']) && is_string($metadata['primary_sheet_name'])
                ? $metadata['primary_sheet_name']
                : null;

            [
                'profile_id' => $effectiveProfileId,
                'transforms' => $effectiveTransforms,
                'column_defaults' => $effectiveDefaults,
                'sheet_mappings' => $effectiveSheetMappings,
                'match_mode' => $effectiveMatchMode,
            ] = $this->resolveCommitOverrides(
                table: $table,
                importConfig: $importConfig,
                metadata: $metadata,
                request: $request,
                profileId: $profileId,
                transforms: $transforms,
                columnDefaults: $columnDefaults,
                sheetMappings: $sheetMappings,
                matchMode: $matchMode,
                config: $config,
                canViewProfiles: $profilesAuthorized,
            );

            if (! $profilesAuthorized) {
                unset(
                    $metadata['profile_id'],
                    $metadata['match_mode'],
                    $metadata['transforms'],
                    $metadata['column_defaults'],
                    $metadata['sheet_mappings'],
                );
            }

            $evaluation = $this->previewService->evaluateRows(
                importConfig: $importConfig,
                headers: $headers,
                rawRows: $rawRows,
                mapping: $mapping,
                request: $request,
                slotMappings: $effectiveSlotMappings,
                companionSheets: $companionSheets,
                table: $table,
                transforms: $effectiveTransforms,
                columnDefaults: $effectiveDefaults,
                sheetMappings: $effectiveSheetMappings,
                matchMode: $effectiveMatchMode,
                timezone: $config->resolveTimezone($request),
            );
            $disk = $this->previewService->disk();
            $ttlMinutes = $this->previewService->ttlMinutes();
            $errorReportPath = $metadata['error_report_path'] ?? null;
            $errorReportUrl = $metadata['error_report_url'] ?? null;

            if ($evaluation['rejected_rows'] !== []) {
                $errorReportPath = $this->previewService->writeErrorReport(
                    $disk,
                    $importToken,
                    $headers,
                    $evaluation['rejected_rows'],
                    $primarySheetName,
                );
                $errorReportUrl = $this->routeRegistry?->importErrorsSignedUrl($table, $config, $importToken, $ttlMinutes);
            }

            if ($evaluation['invalid_count'] > 0 && ! $skipInvalidRows) {
                $metadata['error_report_path'] = $errorReportPath;
                $metadata['error_report_url'] = $errorReportUrl;
                $this->previewService->writeMetadata($disk, $importToken, $metadata);

                $validationErrors = [];

                foreach ($evaluation['errors'] as $err) {
                    $key = isset($err['sheet']) && is_string($err['sheet']) && $err['sheet'] !== ''
                        ? "sheets.{$err['sheet']}.{$err['row']}.{$err['field']}"
                        : "rows.{$err['row']}.{$err['field']}";
                    $validationErrors[$key][] = $err['message'];
                }

                throw ValidationException::withMessages($validationErrors);
            }

            $validRows = $evaluation['valid_rows'];
            $validCount = count($validRows);
            $skippedCount = $evaluation['invalid_count'];
            $externalParents = is_array($evaluation['external_parents'] ?? null) ? $evaluation['external_parents'] : [];

            $mode = $importConfig->getMode();
            $isQueued = $mode === ExecutionMode::Queued
                || ($mode === ExecutionMode::Auto && $validCount > $importConfig->getQueueThreshold());

            if ($profilesAuthorized) {
                if ($effectiveProfileId !== null) {
                    $metadata['profile_id'] = $effectiveProfileId;
                }

                if ($effectiveMatchMode !== ImportMatchMode::Upsert) {
                    $metadata['match_mode'] = $effectiveMatchMode->value;
                }

                if ($effectiveTransforms !== []) {
                    $metadata['transforms'] = $effectiveTransforms;
                }

                if ($effectiveDefaults !== []) {
                    $metadata['column_defaults'] = $effectiveDefaults;
                }

                if ($effectiveSheetMappings !== []) {
                    $metadata['sheet_mappings'] = $effectiveSheetMappings;
                }
            }

            if (! $isQueued) {
                $imported = 0;
                $updated = 0;
                $chunkSize = max(1, $importConfig->getChunkSize());

                foreach (array_chunk($validRows, $chunkSize) as $chunk) {
                    $chunkSkipped = 0;
                    $counts = $this->persistChunk($table, $importConfig, $chunk, $request, $effectiveMatchMode, $chunkSkipped);
                    $imported += $counts['imported'];
                    $updated += $counts['updated'];
                    $skippedCount += $chunkSkipped;
                }

                if ($externalParents !== []) {
                    $this->persistExternalParents($table, $importConfig, $externalParents, $request);
                }

                if (($metadata['sheets_payload_file'] ?? false) === true) {
                    $this->previewService->deleteSheetsPayload($disk, $importToken);
                    $metadata['sheets_payload_file'] = false;
                }

                $metadata['status'] = 'completed';
                $metadata['processed_rows'] = $validCount;
                $metadata['total_rows'] = $validCount;
                $metadata['imported'] = $imported;
                $metadata['updated'] = $updated;
                $metadata['skipped'] = $skippedCount;
                $metadata['error_report_path'] = $errorReportPath;
                $metadata['error_report_url'] = $errorReportUrl;
                $metadata['raw_rows'] = [];
                $metadata['expires_at'] = CarbonImmutable::now()->addMinutes($ttlMinutes)->toIso8601String();
                $this->previewService->writeMetadata($disk, $importToken, $metadata);

                $this->recordProfileUsage($importConfig, $effectiveProfileId);

                return [
                    'http_status' => 200,
                    'body' => [
                        'ok' => true,
                        'mode' => 'sync',
                        'imported' => $imported,
                        'updated' => $updated,
                        'skipped' => $skippedCount,
                        'error_report_url' => $errorReportUrl,
                    ],
                ];
            }

            $this->previewService->writeRowsPayload($disk, $importToken, $validRows);

            if ($externalParents !== []) {
                $this->previewService->writeSheetsPayload($disk, $importToken, ['external_parents' => $externalParents]);
                $metadata['sheets_payload_file'] = true;
            } elseif (($metadata['sheets_payload_file'] ?? false) === true) {
                $this->previewService->deleteSheetsPayload($disk, $importToken);
                $metadata['sheets_payload_file'] = false;
            }

            $metadata['status'] = 'pending';
            unset($metadata['valid_rows_payload']);
            $metadata['rows_payload_file'] = true;
            $metadata['raw_rows'] = [];
            $metadata['total_rows'] = $validCount;
            $metadata['processed_rows'] = 0;
            $metadata['imported'] = 0;
            $metadata['updated'] = 0;
            $metadata['skipped'] = $skippedCount;
            $metadata['next_offset'] = 0;
            $metadata['error_report_path'] = $errorReportPath;
            $metadata['error_report_url'] = $errorReportUrl;
            $metadata['expires_at'] = CarbonImmutable::now()->addMinutes($ttlMinutes)->toIso8601String();
            $this->previewService->writeMetadata($disk, $importToken, $metadata);

            $state = new TableQueryState(
                now: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
                timezone: $config->resolveTimezone($request),
            );

            $executionContext = TableExecutionContext::capture(
                table: $table,
                config: $config,
                state: $state,
                request: $request,
                actorId: $actorId,
            );

            $job = new ImportTableRowsJob(
                importId: $importToken,
                executionContext: $executionContext,
                mapping: $mapping,
                skipInvalidRows: $skipInvalidRows,
                chunkSize: $importConfig->getChunkSize(),
                slotMappings: $effectiveSlotMappings ?? [],
                matchMode: $effectiveMatchMode->value,
                profileId: $effectiveProfileId,
            );

            if ($importConfig->getQueueConnection() !== null) {
                $job->onConnection($importConfig->getQueueConnection());
            }

            if ($importConfig->getQueue() !== null) {
                $job->onQueue($importConfig->getQueue());
            }

            dispatch($job);

            $this->recordProfileUsage($importConfig, $effectiveProfileId);

            return [
                'http_status' => 202,
                'body' => [
                    'mode' => 'queued',
                    'import_id' => $importToken,
                    'status' => 'pending',
                    'status_url' => $this->routeRegistry?->importStatusUrl($table, $config, $importToken),
                    'poll_interval_ms' => 1500,
                ],
            ];
        };

        if (Container::getInstance()->bound('cache')) {
            /** @var array<string, mixed> */
            return Cache::lock("tabula:import:commit:{$importToken}", 10)->block(3, $execute);
        }

        return $execute();
    }

    /**
     * Persist a chunk of validated import rows inside a single transaction using batched relation and upsert lookups.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<array<string, mixed>>  $chunkRows
     * @return array{imported: int, updated: int}
     */
    public function persistChunk(
        AbstractTable $table,
        ImportConfig $importConfig,
        array $chunkRows,
        Request $request,
        ImportMatchMode $matchMode = ImportMatchMode::Upsert,
        int &$skipped = 0,
    ): array {
        if ($chunkRows === []) {
            $skipped = 0;

            return ['imported' => 0, 'updated' => 0];
        }

        $chunkSkipped = 0;

        $counts = DB::transaction(function () use ($table, $importConfig, $chunkRows, $request, $matchMode, &$chunkSkipped): array {
            $hasRelations = $this->configHasRelations($importConfig);
            $hasChildSheets = $this->chunkHasChildSheets($chunkRows);
            $handler = $importConfig->getHandleRow();
            $rootModel = ($hasRelations || $hasChildSheets || $handler === null) ? $table->query()->getModel() : null;
            $scopeAttributes = $importConfig->resolveFillScope($request);
            $upsertBy = $importConfig->getUpsertBy();
            $upsertColumn = count($upsertBy) === 1 ? $upsertBy[0] : null;

            $context = new ImportChunkContext(
                hasRelations: $hasRelations,
                rootModel: $rootModel,
                scopeAttributes: $scopeAttributes,
                upsertColumn: $upsertColumn,
            );

            if ($hasRelations) {
                $this->relationResolver->prefetchForChunk($importConfig, $chunkRows, $request, $rootModel, $context);
            }

            $childChunkContext = $hasChildSheets
                ? $this->childSheetResolver->prefetchChunkLookups($importConfig, $chunkRows, $request, $rootModel)
                : [];

            if ($upsertColumn !== null && $matchMode !== ImportMatchMode::InsertOnly) {
                $this->prefetchExistingForUpsertColumn($table, $importConfig, $chunkRows, $context);
            }

            $imported = 0;
            $updated = 0;

            foreach ($chunkRows as $validatedRow) {
                $action = $this->persistRowWithContext($table, $importConfig, $validatedRow, $request, $context, $childChunkContext, $matchMode);

                if ($action === 'updated') {
                    $updated++;
                } elseif ($action === 'skipped') {
                    $chunkSkipped++;
                } else {
                    $imported++;
                }
            }

            return [
                'imported' => $imported,
                'updated' => $updated,
            ];
        });

        $skipped = $chunkSkipped;

        return $counts;
    }

    /**
     * Persist companion child rows attached to existing scoped database parents absent from Sheet 1.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, array<string, array<string, list<array<string, mixed>>>>>  $externalParents
     */
    public function persistExternalParents(
        AbstractTable $table,
        ImportConfig $importConfig,
        array $externalParents,
        Request $request,
    ): void {
        if ($externalParents === []) {
            return;
        }

        DB::transaction(function () use ($table, $importConfig, $externalParents, $request): void {
            $this->childSheetResolver->persistExternalParents($table, $importConfig, $externalParents, $request);
        });
    }

    /**
     * Persist a single validated import row strictly through $table->query() + fillScope().
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $validatedRow
     * @return 'imported'|'updated'
     */
    public function persistRow(
        AbstractTable $table,
        ImportConfig $importConfig,
        array $validatedRow,
        Request $request,
    ): string {
        return $this->persistRowWithContext($table, $importConfig, $validatedRow, $request, null);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $validatedRow
     * @param  array<string, mixed>  $childChunkContext
     * @return 'imported'|'updated'|'skipped'
     */
    private function persistRowWithContext(
        AbstractTable $table,
        ImportConfig $importConfig,
        array $validatedRow,
        Request $request,
        ?ImportChunkContext $context,
        array &$childChunkContext = [],
        ImportMatchMode $matchMode = ImportMatchMode::Upsert,
    ): string {
        $childSheetsPayload = isset($validatedRow['_child_sheets']) && is_array($validatedRow['_child_sheets'])
            ? $validatedRow['_child_sheets']
            : null;
        $cleanRow = $validatedRow;
        unset($cleanRow['_child_sheets']);

        $hasRelations = $context !== null ? $context->hasRelations : $this->configHasRelations($importConfig);
        $handler = $importConfig->getHandleRow();
        $rootModel = $context !== null
            ? $context->rootModel
            : (($hasRelations || $childSheetsPayload !== null || $handler === null) ? $table->query()->getModel() : null);

        $prepared = $hasRelations
            ? $this->relationResolver->prepareRow($importConfig, $cleanRow, $request, $rootModel, $context)
            : ['attributes' => $cleanRow, 'post_save' => []];

        if ($childSheetsPayload !== null && $prepared['post_save'] !== []) {
            $prepared['post_save'] = array_values(array_filter(
                $prepared['post_save'],
                static fn (array $item): bool => ! array_key_exists($item['column']->getKey(), $childSheetsPayload),
            ));
        }

        $modelAttributes = $prepared['attributes'];

        foreach ($importConfig->getColumns() as $column) {
            if ($column->hasRelationSpec()) {
                continue;
            }

            $colKey = $column->getKey();

            if ($column->isAfterSaveOnly()) {
                unset($modelAttributes[$colKey]);

                continue;
            }

            $targetAttr = $column->getTargetAttribute();

            if ($targetAttr !== null && array_key_exists($colKey, $modelAttributes)) {
                $val = $modelAttributes[$colKey];

                if ($targetAttr !== $colKey) {
                    unset($modelAttributes[$colKey]);
                }

                $modelAttributes[$targetAttr] = $val;
            }
        }

        $scopeAttributes = $context !== null ? $context->scopeAttributes : $importConfig->resolveFillScope($request);
        $attributes = array_merge($modelAttributes, $scopeAttributes);
        $upsertBy = $importConfig->getUpsertBy();
        $existing = null;
        $singleUpsertNorm = null;

        if ($upsertBy !== [] && $matchMode !== ImportMatchMode::InsertOnly) {
            $hasCompleteUpsertKeys = true;

            foreach ($upsertBy as $keyColumn) {
                if (! array_key_exists($keyColumn, $attributes) || self::normalizeUpsertKey($attributes[$keyColumn]) === null) {
                    $hasCompleteUpsertKeys = false;

                    break;
                }
            }

            if ($hasCompleteUpsertKeys) {
                if ($context !== null && $context->upsertColumn !== null) {
                    $singleUpsertNorm = self::normalizeUpsertKey($attributes[$context->upsertColumn]);

                    if ($singleUpsertNorm !== null && ! isset($context->untrackedUpsertKeys[$singleUpsertNorm])) {
                        if (isset($context->existingByUpsertKey[$singleUpsertNorm])) {
                            $existing = $context->existingByUpsertKey[$singleUpsertNorm];
                        } elseif (! isset($context->checkedUpsertKeys[$singleUpsertNorm])) {
                            $lookupQuery = $table->query();
                            $qualified = $lookupQuery->getModel()->qualifyColumn($context->upsertColumn);
                            $existing = $lookupQuery->where($qualified, self::unwrapUpsertQueryValue($attributes[$context->upsertColumn]))->first();
                        }
                    } else {
                        $lookupQuery = $table->query();
                        $qualified = $lookupQuery->getModel()->qualifyColumn($context->upsertColumn);
                        $existing = $lookupQuery->where($qualified, self::unwrapUpsertQueryValue($attributes[$context->upsertColumn]))->first();
                    }
                } else {
                    $lookupQuery = $table->query();

                    foreach ($upsertBy as $keyColumn) {
                        $qualified = $lookupQuery->getModel()->qualifyColumn($keyColumn);
                        $lookupQuery->where($qualified, self::unwrapUpsertQueryValue($attributes[$keyColumn]));
                    }

                    $existing = $lookupQuery->first();
                }
            }
        }

        if ($upsertBy !== []) {
            if ($matchMode === ImportMatchMode::UpdateOnly && ! $existing instanceof Model) {
                return 'skipped';
            }

            if ($matchMode === ImportMatchMode::SkipDuplicates && $existing instanceof Model) {
                return 'skipped';
            }
        }

        $savedModel = null;
        $hasImportTriggers = $this->hasImportRowTriggers($table);
        $beforeTriggerAttrs = ($hasImportTriggers && $existing instanceof Model)
            ? $existing->getAttributes()
            : null;

        if ($existing instanceof Model) {
            if ($handler !== null) {
                $handlerResult = $handler($attributes, $request, $existing);
                $savedModel = $handlerResult instanceof Model ? $handlerResult : $existing;
            } else {
                $existing->forceFill($attributes)->save();
                $savedModel = $existing;
            }
        } elseif ($handler !== null) {
            $handlerResult = $handler($attributes, $request, null);
            $savedModel = $handlerResult instanceof Model ? $handlerResult : null;
        } else {
            $modelClass = $rootModel !== null ? $rootModel::class : $table->query()->getModel()::class;
            /** @var Model $model */
            $model = new $modelClass;
            $model->forceFill($attributes)->save();
            $savedModel = $model;
        }

        if ($context !== null && $singleUpsertNorm !== null) {
            if ($savedModel instanceof Model) {
                $context->existingByUpsertKey[$singleUpsertNorm] = $savedModel;
                unset($context->untrackedUpsertKeys[$singleUpsertNorm]);
            } else {
                $context->untrackedUpsertKeys[$singleUpsertNorm] = true;
            }
        }

        $wasUpdated = $existing instanceof Model
            || ($savedModel instanceof Model && ! $savedModel->wasRecentlyCreated);

        if ($savedModel instanceof Model && $prepared['post_save'] !== []) {
            $this->relationResolver->applyPostSave($savedModel, $prepared['post_save'], $wasUpdated, $attributes, $request, $context);
        }

        if ($savedModel instanceof Model && $childSheetsPayload !== null && $childSheetsPayload !== []) {
            $this->childSheetResolver->syncAllForParent(
                parent: $savedModel,
                importConfig: $importConfig,
                childSheetsPayload: $childSheetsPayload,
                wasUpdated: $wasUpdated,
                rootScopeAttributes: $scopeAttributes,
                request: $request,
                chunkContext: $childChunkContext,
            );
        }

        $afterRow = $importConfig->getAfterRow();

        if ($afterRow !== null && $savedModel instanceof Model) {
            $afterRow($savedModel, $cleanRow, $request, $wasUpdated);
        }

        if ($hasImportTriggers && $savedModel instanceof Model) {
            RowTriggerEngine::resolveInstance()->dispatchMutation(
                table: $table,
                config: $table->resolveConfig(),
                row: $savedModel,
                event: $wasUpdated ? RowTriggerEvent::Updated : RowTriggerEvent::Created,
                request: $request,
                before: $wasUpdated ? $beforeTriggerAttrs : null,
                fromImport: true,
            );
        }

        return $existing instanceof Model ? 'updated' : 'imported';
    }

    /**
     * @param  list<array<string, mixed>>  $chunkRows
     */
    private function chunkHasChildSheets(array $chunkRows): bool
    {
        foreach ($chunkRows as $row) {
            if (isset($row['_child_sheets']) && is_array($row['_child_sheets']) && $row['_child_sheets'] !== []) {
                return true;
            }
        }

        return false;
    }

    private function configHasRelations(ImportConfig $importConfig): bool
    {
        foreach ($importConfig->getColumns() as $column) {
            if ($column->hasRelationSpec()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<array<string, mixed>>  $chunkRows
     */
    private function prefetchExistingForUpsertColumn(
        AbstractTable $table,
        ImportConfig $importConfig,
        array $chunkRows,
        ImportChunkContext $context,
    ): void {
        $upsertColumn = $context->upsertColumn;

        if ($upsertColumn === null) {
            return;
        }

        $matchingBelongsToKey = null;

        if (! array_key_exists($upsertColumn, $context->scopeAttributes)) {
            foreach ($importConfig->getColumns() as $column) {
                $spec = $column->getRelationSpec();

                if ($spec === null || $spec->kind !== ImportRelationSpec::KIND_BELONGS_TO) {
                    continue;
                }

                $colKey = $column->getKey();
                $fk = $this->relationResolver->resolveBelongsToForeignKey($colKey, $spec, $context->rootModel, $context);

                if ($fk === $upsertColumn) {
                    $matchingBelongsToKey = $colKey;

                    break;
                }
            }
        }

        /** @var array<array-key, mixed> $keysToFetch */
        $keysToFetch = [];

        if (array_key_exists($upsertColumn, $context->scopeAttributes)) {
            $scopeVal = $context->scopeAttributes[$upsertColumn];
            $norm = self::normalizeUpsertKey($scopeVal);

            if ($norm !== null) {
                $keysToFetch[$norm] = $scopeVal;
            }
        } elseif ($matchingBelongsToKey !== null) {
            foreach ($chunkRows as $row) {
                $rawRelVal = $row[$matchingBelongsToKey] ?? null;

                if ($rawRelVal === null || $rawRelVal === '' || is_bool($rawRelVal)) {
                    continue;
                }

                $relToken = self::normalizeUpsertKey($rawRelVal);

                if ($relToken === null) {
                    continue;
                }

                $parent = $context->belongsToMaps[$matchingBelongsToKey][$relToken] ?? null;

                if (! $parent instanceof Model) {
                    continue;
                }

                $parentId = $parent->getKey();
                $norm = self::normalizeUpsertKey($parentId);

                if ($norm !== null) {
                    $keysToFetch[$norm] = $parentId;
                }
            }
        } else {
            foreach ($chunkRows as $row) {
                $val = $row[$upsertColumn] ?? null;
                $norm = self::normalizeUpsertKey($val);

                if ($norm !== null) {
                    $keysToFetch[$norm] = $val;
                }
            }
        }

        if ($keysToFetch === []) {
            return;
        }

        $baseQuery = $table->query();
        $qualified = $baseQuery->getModel()->qualifyColumn($upsertColumn);

        foreach (array_chunk(array_keys($keysToFetch), self::UPSERT_WHERE_IN_CHUNK_SIZE) as $normBatch) {
            $rawBatch = [];
            /** @var array<string, true> $batchKeySet */
            $batchKeySet = [];
            /** @var array<string, int> $lowerCounts */
            $lowerCounts = [];

            foreach ($normBatch as $normKey) {
                $normStr = (string) $normKey;
                $rawBatch[] = self::unwrapUpsertQueryValue($keysToFetch[$normKey]);
                $batchKeySet[$normStr] = true;
                $lowerKey = function_exists('mb_strtolower') ? mb_strtolower($normStr, 'UTF-8') : strtolower($normStr);
                $lowerCounts[$lowerKey] = ($lowerCounts[$lowerKey] ?? 0) + 1;
            }

            $found = (clone $baseQuery)->whereIn($qualified, $rawBatch)->get();
            $hasBatchAnomaly = false;

            foreach ($found as $model) {
                $attrNorm = self::normalizeUpsertKey($model->getAttribute($upsertColumn));
                $rawOriginalNorm = self::normalizeUpsertKey($model->getRawOriginal($upsertColumn));

                $matchedKey = null;

                if ($attrNorm !== null && isset($batchKeySet[$attrNorm])) {
                    $matchedKey = $attrNorm;
                } elseif ($rawOriginalNorm !== null && isset($batchKeySet[$rawOriginalNorm])) {
                    $matchedKey = $rawOriginalNorm;
                }

                $storeKey = $matchedKey ?? $attrNorm ?? $rawOriginalNorm;

                if ($storeKey !== null && ! isset($context->existingByUpsertKey[$storeKey])) {
                    $context->existingByUpsertKey[$storeKey] = $model;
                }

                if ($matchedKey === null) {
                    $hasBatchAnomaly = true;
                }
            }

            if (! $hasBatchAnomaly) {
                foreach ($normBatch as $normKey) {
                    $normStr = (string) $normKey;
                    $lowerKey = function_exists('mb_strtolower') ? mb_strtolower($normStr, 'UTF-8') : strtolower($normStr);

                    // Skip fallback suppression when multiple keys in the batch collide under case folding.
                    if (($lowerCounts[$lowerKey] ?? 0) <= 1) {
                        $context->checkedUpsertKeys[$normStr] = true;
                    }
                }
            }
        }
    }

    public static function normalizeUpsertKey(mixed $value): ?string
    {
        if ($value instanceof BackedEnum) {
            $scalar = $value->value;
        } elseif ($value instanceof UnitEnum) {
            $scalar = $value->name;
        } elseif ($value instanceof Stringable) {
            $scalar = (string) $value;
        } elseif (is_bool($value)) {
            return $value ? '1' : '0';
        } elseif (is_scalar($value)) {
            $scalar = $value;
        } else {
            return null;
        }

        $normalized = (string) $scalar;

        return $normalized === '' ? null : $normalized;
    }

    public static function unwrapUpsertQueryValue(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        return $value;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $metadata
     * @param  array<string, list<array<string, mixed>>>|null  $transforms
     * @param  array<string, string|int|float|bool|null>|null  $columnDefaults
     * @param  array<string, string>|null  $sheetMappings
     * @return array{
     *     profile_id: ?string,
     *     transforms: array<string, list<array<string, mixed>>>,
     *     column_defaults: array<string, string|int|float|bool|null>,
     *     sheet_mappings: array<string, string>,
     *     match_mode: ImportMatchMode,
     * }
     */
    private function resolveCommitOverrides(
        AbstractTable $table,
        ImportConfig $importConfig,
        array $metadata,
        Request $request,
        ?string $profileId,
        ?array $transforms,
        ?array $columnDefaults,
        ?array $sheetMappings,
        ?string $matchMode,
        ?TableConfig $config = null,
        ?bool $canViewProfiles = null,
    ): array {
        $upsertBy = $importConfig->getUpsertBy();
        $defaultMatchMode = ImportMatchMode::defaultForUpsertBy($upsertBy);
        [$hasConfiguredProfiles, $profilesAuthorized] = $this->authorizeProfilesOrFail(
            table: $table,
            importConfig: $importConfig,
            request: $request,
            config: $config,
            canViewProfiles: $canViewProfiles,
            profileId: $profileId,
            transforms: $transforms,
            columnDefaults: $columnDefaults,
            sheetMappings: $sheetMappings,
            matchMode: $matchMode,
        );

        if (! $profilesAuthorized) {
            if (! $hasConfiguredProfiles) {
                $this->profileSanitizer->validateOverrides(
                    importConfig: $importConfig,
                    request: $request,
                    transforms: $transforms,
                    columnDefaults: $columnDefaults,
                    sheetMappings: $sheetMappings,
                    matchMode: $matchMode,
                    activeProfile: null,
                    profileId: $profileId,
                );
            }

            return [
                'profile_id' => null,
                'transforms' => [],
                'column_defaults' => [],
                'sheet_mappings' => [],
                'match_mode' => $defaultMatchMode,
            ];
        }

        $profileConfig = $importConfig->getMappingProfileConfig();
        $validColKeys = array_map(static fn (ImportColumn $c): string => $c->getKey(), $importConfig->getColumns());
        $validKeySet = array_flip($validColKeys);

        $resolvedProfileId = match (true) {
            $profileId === '' => null,
            $profileId !== null => $profileId,
            is_string($metadata['profile_id'] ?? null) && $metadata['profile_id'] !== '' => $metadata['profile_id'],
            default => null,
        };

        $sanitizedProfile = null;

        if ($resolvedProfileId !== null) {
            $resolver = $this->profileResolver ?? new ImportMappingProfileResolver($this->profileManager ?? new ImportMappingProfileManager);
            $found = $resolver->findVisible($table, $importConfig, $request, $resolvedProfileId);

            if ($found === null) {
                if ($profileId !== null && $profileId !== '') {
                    throw ValidationException::withMessages([
                        'profile_id' => ['The selected import mapping profile could not be found or is inaccessible.'],
                    ]);
                }

                $resolvedProfileId = null;
            } else {
                $sanitized = $this->profileSanitizer->sanitize($found, $importConfig, $profileConfig, $request);
                $sanitizedProfile = $sanitized['profile'];
            }
        }

        $validatedRequest = $this->profileSanitizer->validateOverrides(
            importConfig: $importConfig,
            request: $request,
            transforms: $transforms,
            columnDefaults: $columnDefaults,
            sheetMappings: $sheetMappings,
            matchMode: $matchMode,
            activeProfile: $sanitizedProfile,
            profileId: $profileId,
        );

        $metaTransforms = null;
        $metaDefaults = null;
        $metaSheets = null;
        $metaMatchMode = null;

        if ($profileId === null) {
            if ($transforms === null && is_array($metadata['transforms'] ?? null) && $metadata['transforms'] !== []) {
                $metaTransforms = array_intersect_key($metadata['transforms'], $validKeySet);
            }

            if ($columnDefaults === null && is_array($metadata['column_defaults'] ?? null) && $metadata['column_defaults'] !== []) {
                $metaDefaults = array_intersect_key($metadata['column_defaults'], $validKeySet);
            }

            if ($sheetMappings === null && is_array($metadata['sheet_mappings'] ?? null) && $metadata['sheet_mappings'] !== []) {
                $validSheetTargets = [];

                foreach ($importConfig->resolveChildSheets($request) as $cs) {
                    $validSheetTargets[$cs->getKey()] = true;
                }

                foreach ($importConfig->getMatrixConfigs() as $mc) {
                    $validSheetTargets[$mc->columnKey] = true;
                }

                $metaSheets = array_filter(
                    $metadata['sheet_mappings'],
                    static fn (mixed $target): bool => is_string($target) && isset($validSheetTargets[$target]),
                );
            }

            if (($matchMode === null || $matchMode === '') && is_string($metadata['match_mode'] ?? null) && $metadata['match_mode'] !== '') {
                $parsedMeta = ImportMatchMode::tryFrom($metadata['match_mode']);

                if ($parsedMeta !== null && ($upsertBy !== [] || ! $parsedMeta->requiresUpsertBy())) {
                    $metaMatchMode = $parsedMeta->value;
                }
            }
        }

        $validatedMeta = $this->profileSanitizer->validateOverrides(
            importConfig: $importConfig,
            request: $request,
            transforms: $metaTransforms,
            columnDefaults: $metaDefaults,
            sheetMappings: $metaSheets,
            matchMode: $metaMatchMode,
            activeProfile: $sanitizedProfile,
        );

        $effectiveTransforms = $validatedRequest['transforms']
            ?? $validatedMeta['transforms']
            ?? $sanitizedProfile?->transforms
            ?? [];

        $effectiveDefaults = $validatedRequest['column_defaults']
            ?? $validatedMeta['column_defaults']
            ?? $sanitizedProfile?->columnDefaults
            ?? [];

        $effectiveSheetMappings = $validatedRequest['sheet_mappings']
            ?? $validatedMeta['sheet_mappings']
            ?? $sanitizedProfile?->sheetMappings
            ?? [];

        $effectiveMatchMode = $validatedRequest['match_mode']
            ?? $validatedMeta['match_mode']
            ?? $sanitizedProfile?->matchMode
            ?? $defaultMatchMode;

        return [
            'profile_id' => $resolvedProfileId,
            'transforms' => $effectiveTransforms,
            'column_defaults' => $effectiveDefaults,
            'sheet_mappings' => $effectiveSheetMappings,
            'match_mode' => $effectiveMatchMode,
        ];
    }

    public function recordProfileUsage(ImportConfig $importConfig, ?string $profileId): void
    {
        if ($profileId === null || $profileId === '' || str_starts_with($profileId, 'preset:')) {
            return;
        }

        $manager = $this->profileManager ?? new ImportMappingProfileManager;
        $store = $manager->resolveForTable($importConfig);

        if ($store->isServerBacked()) {
            $store->recordUsage($profileId, CarbonImmutable::now('UTC'));
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<mixed>|null  $transforms
     * @param  array<mixed>|null  $columnDefaults
     * @param  array<mixed>|null  $sheetMappings
     * @return array{0: bool, 1: bool}
     */
    private function authorizeProfilesOrFail(
        AbstractTable $table,
        ImportConfig $importConfig,
        Request $request,
        ?TableConfig $config,
        ?bool $canViewProfiles,
        ?string $profileId,
        ?array $transforms,
        ?array $columnDefaults,
        ?array $sheetMappings,
        ?string $matchMode,
    ): array {
        $hasConfiguredProfiles = $importConfig->hasMappingProfiles();
        $profilesAuthorized = $hasConfiguredProfiles
            && ($canViewProfiles ?? PolicyResolver::authorizeViewImportProfiles(
                $importConfig,
                $table,
                $config ?? $table->resolveConfig(),
                $request,
            ));

        if ($hasConfiguredProfiles && ! $profilesAuthorized) {
            ImportProfileSanitizer::assertOverridesAuthorized(
                profileId: $profileId,
                transforms: $transforms,
                columnDefaults: $columnDefaults,
                sheetMappings: $sheetMappings,
                matchMode: $matchMode,
                request: $request,
            );
        }

        return [$hasConfiguredProfiles, $profilesAuthorized];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function hasImportRowTriggers(AbstractTable $table): bool
    {
        $triggerConfig = $table->rowTriggers();

        if ($triggerConfig === null) {
            return false;
        }

        foreach ($triggerConfig->getTriggers() as $trigger) {
            if ($trigger->isEnabled() && $trigger->shouldFireOnImport()) {
                return true;
            }
        }

        return false;
    }
}
