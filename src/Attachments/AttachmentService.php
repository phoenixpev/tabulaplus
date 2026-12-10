<?php

declare(strict_types=1);

namespace Tabula\Attachments;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Enums\AttachmentPreviewKind;
use Tabula\Enums\AttachmentScanStatus;
use Tabula\Events\TableAttachmentDeleted;
use Tabula\Events\TableAttachmentDownloaded;
use Tabula\Events\TableAttachmentQuarantined;
use Tabula\Events\TableAttachmentUploaded;
use Tabula\Query\TableResponseCache;
use Tabula\Routing\TableRouteDefinition;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowLockManager;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;
use Throwable;

/**
 * Coordinates attachment serialization, malware scanning, atomic uploads, deletions, and signed streaming.
 */
final class AttachmentService
{
    public function __construct(
        private readonly AttachmentProviderManager $providers,
        private readonly AttachmentScannerManager $scanners,
        private readonly AttachmentMimeSniffer $sniffer,
        private readonly AttachmentThumbnailGenerator $thumbnails,
        private readonly AttachmentStreamResponder $responder,
        private readonly TableRouteRegistry $routeRegistry,
        private readonly ActorResolver $actorResolver,
        private readonly RowLockManager $rowLocks,
    ) {}

    /**
     * Build a row cell payload (`AttachmentCellValue | null`) for serialization.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     * @return array{count: int, can_upload: bool, can_delete: bool, items: list<array<string, mixed>>}|null
     */
    public function buildCellValue(
        AbstractTable $table,
        TableConfig $config,
        Column $column,
        AttachmentCell $cell,
        mixed $row,
        string $encodedRowKey,
        Request $request,
        bool $isEmbed = false,
    ): ?array {
        $tableAttConfig = $config->getAttachmentConfig();

        if ($isEmbed) {
            if (! $config->allowsPublicEmbed() || $column->isSensitive()) {
                return null;
            }

            if ($cell->hasExplicitAuthorization('view') && ! $cell->evaluateExplicitAuthorization('view', $request, $row)) {
                return null;
            }

            $provider = $this->providers->resolve($cell, $tableAttConfig);
            $records = $this->filterViewableRecords(
                $provider->list($row, $column, $cell, $request),
                $cell,
                $table,
                $config,
                $request,
                $row,
                isEmbed: true,
            );
            $allowEmbedUrls = $cell->allowsPublicEmbedPreview();

            return [
                'count' => count($records),
                'can_upload' => false,
                'can_delete' => false,
                'items' => $this->serializeItems(
                    records: $records,
                    table: $table,
                    config: $config,
                    column: $column,
                    cell: $cell,
                    row: $row,
                    encodedRowKey: $encodedRowKey,
                    request: $request,
                    canRowDelete: false,
                    includeActionUrls: $allowEmbedUrls,
                    isEmbed: true,
                    embedAllowUrls: $allowEmbedUrls,
                ),
            ];
        }

        if ($tableAttConfig !== null && ! $tableAttConfig->isEnabled()) {
            return null;
        }

        $routeCaps = $this->resolveRouteCapabilities($table, $config);

        if ($routeCaps['has_definition'] && ! $routeCaps['index']) {
            return null;
        }

        $canView = PolicyResolver::authorizeAttachmentAction('view', $cell, $table, $config, $request, $row);
        $canUpload = (! $routeCaps['has_definition'] || $routeCaps['upload'])
            && PolicyResolver::authorizeAttachmentAction('upload', $cell, $table, $config, $request, $row);
        $canDelete = (! $routeCaps['has_definition'] || $routeCaps['delete'])
            && PolicyResolver::authorizeAttachmentAction('delete', $cell, $table, $config, $request, $row);

        if (! $canView && ! $canUpload) {
            return null;
        }

        $records = $canView
            ? $this->filterViewableRecords(
                $this->providers->resolve($cell, $tableAttConfig)->list($row, $column, $cell, $request),
                $cell,
                $table,
                $config,
                $request,
                $row,
            )
            : [];

        return [
            'count' => count($records),
            'can_upload' => $canUpload,
            'can_delete' => $canDelete,
            'items' => $this->serializeItems(
                records: $records,
                table: $table,
                config: $config,
                column: $column,
                cell: $cell,
                row: $row,
                encodedRowKey: $encodedRowKey,
                request: $request,
                canRowDelete: $canDelete,
                includeActionUrls: false,
                isEmbed: false,
                canRowView: $canView,
            ),
        ];
    }

    /**
     * Build the full drawer listing response (`AttachmentListResponse`) with fresh signed action URLs.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     * @return array{
     *     row_key: string,
     *     column: string,
     *     can_upload: bool,
     *     can_delete: bool,
     *     items: list<array<string, mixed>>,
     * }
     */
    public function buildListPayload(
        AbstractTable $table,
        TableConfig $config,
        Column $column,
        AttachmentCell $cell,
        mixed $row,
        string $encodedRowKey,
        Request $request,
    ): array {
        $tableAttConfig = $config->getAttachmentConfig();
        $routeCaps = $this->resolveRouteCapabilities($table, $config);
        $canUpload = (! $routeCaps['has_definition'] || $routeCaps['upload'])
            && PolicyResolver::authorizeAttachmentAction('upload', $cell, $table, $config, $request, $row);
        $canDelete = (! $routeCaps['has_definition'] || $routeCaps['delete'])
            && PolicyResolver::authorizeAttachmentAction('delete', $cell, $table, $config, $request, $row);

        $canView = PolicyResolver::authorizeAttachmentAction('view', $cell, $table, $config, $request, $row);
        $records = $canView
            ? $this->filterViewableRecords(
                $this->providers->resolve($cell, $tableAttConfig)->list($row, $column, $cell, $request),
                $cell,
                $table,
                $config,
                $request,
                $row,
            )
            : [];

        return [
            'row_key' => $encodedRowKey,
            'column' => $column->getKey(),
            'can_upload' => $canUpload,
            'can_delete' => $canDelete,
            'items' => $this->serializeItems(
                records: $records,
                table: $table,
                config: $config,
                column: $column,
                cell: $cell,
                row: $row,
                encodedRowKey: $encodedRowKey,
                request: $request,
                canRowDelete: $canDelete,
                includeActionUrls: true,
                isEmbed: false,
                canRowView: $canView,
            ),
        ];
    }

    /**
     * Harden an AttachmentCellValue array inside public embeds (defense-in-depth over pre-serialized payloads).
     *
     * @param  array<string, mixed>  $cellValue
     * @return array<string, mixed>|null
     */
    public function hardenCellValueForEmbed(
        array $cellValue,
        Column $column,
        AttachmentCell $cell,
        TableConfig $config,
        AbstractTable $table,
        string $encodedRowKey,
        Request $request,
    ): ?array {
        if ($column->isSensitive() || ! $cell->allowsPublicEmbedPreview() || ! $config->allowsPublicEmbed()) {
            return null;
        }

        if ($cell->hasExplicitAuthorization('view') && ! $cell->evaluateExplicitAuthorization('view', $request)) {
            return null;
        }

        $tableAttConfig = $config->getAttachmentConfig();
        $ttl = $cell->getSignedUrlTtlSeconds($tableAttConfig);
        $previewAllowed = $cell->isPreviewConfigured() && $cell->evaluatesAllowPreview($request);
        $downloadAllowed = $cell->isDownloadConfigured($tableAttConfig)
            && (! $cell->hasExplicitAuthorization('download') || $cell->evaluateExplicitAuthorization('download', $request));
        $rawItems = is_array($cellValue['items'] ?? null) ? $cellValue['items'] : [];
        $hardenedItems = [];

        foreach ($rawItems as $item) {
            if (! is_array($item) || ! isset($item['id']) || ! is_string($item['id'])) {
                continue;
            }

            $mime = is_string($item['mime_type'] ?? null) ? $item['mime_type'] : 'application/octet-stream';
            $scanStatus = AttachmentScanStatus::tryFrom((string) ($item['scan_status'] ?? 'clean')) ?? AttachmentScanStatus::Clean;
            $isClean = $scanStatus === AttachmentScanStatus::Clean;
            $isBlocked = $scanStatus === AttachmentScanStatus::Quarantined
                || ($cell->shouldBlockUnscanned($tableAttConfig) && ! $isClean);
            $isActive = $this->sniffer->isActiveContentMime($mime);
            $previewKind = AttachmentPreviewKind::fromMime($mime);
            $priorCanPreview = ($item['can_preview'] ?? true) !== false;
            $priorCanDownload = ($item['can_download'] ?? true) !== false;

            $canItemPreview = $priorCanPreview
                && $previewAllowed
                && ! $isBlocked
                && ! $isActive
                && $isClean
                && $previewKind->supportsInlinePreview();
            $canItemDownload = $priorCanDownload && $downloadAllowed && ! $isBlocked;

            $thumbEligible = $cell->resolveShowThumbnails()
                && $priorCanPreview
                && $previewAllowed
                && $isClean
                && AttachmentPreviewKind::isSafeInlineImageMime($mime);

            $item['can_delete'] = false;
            $item['can_preview'] = $canItemPreview;
            $item['can_download'] = $canItemDownload;
            $item['thumbnail_url'] = $thumbEligible
                ? $this->routeRegistry->buildSignedAttachmentUrl($table, $config, $request, $column->getKey(), $encodedRowKey, $item['id'], 'thumbnail', $ttl, true)
                : null;
            $item['preview_url'] = $canItemPreview
                ? $this->routeRegistry->buildSignedAttachmentUrl($table, $config, $request, $column->getKey(), $encodedRowKey, $item['id'], 'preview', $ttl, true)
                : null;
            $item['download_url'] = $canItemDownload
                ? $this->routeRegistry->buildSignedAttachmentUrl($table, $config, $request, $column->getKey(), $encodedRowKey, $item['id'], 'download', $ttl, true)
                : null;

            $hardenedItems[] = $item;
        }

        return [
            'count' => count($hardenedItems),
            'can_upload' => false,
            'can_delete' => false,
            'items' => $hardenedItems,
        ];
    }

    /**
     * Validate, scan, store thumbnails, and atomically persist uploaded files for a row+column.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     * @param  list<UploadedFile>  $files
     * @return array{
     *     uploaded: list<array<string, mixed>>,
     *     cell_value: array{count: int, can_upload: bool, can_delete: bool, items: list<array<string, mixed>>},
     * }
     */
    public function upload(
        AbstractTable $table,
        TableConfig $config,
        Column $column,
        AttachmentCell $cell,
        mixed $row,
        string|int $rawRowId,
        string $encodedRowKey,
        array $files,
        Request $request,
    ): array {
        if ($files === []) {
            throw new HttpResponseException(response()->json([
                'message' => trans('tabula::tabula.attachments.errors.no_files'),
                'code' => 'attachment_mime_rejected',
                'errors' => [
                    'file' => [trans('tabula::tabula.attachments.errors.no_files')],
                ],
            ], 422));
        }

        $tableAttConfig = $config->getAttachmentConfig();
        $provider = $this->providers->resolve($cell, $tableAttConfig);
        $scanner = $this->scanners->resolve($cell, $tableAttConfig);
        $strictScan = $cell->shouldBlockUnscanned($tableAttConfig);
        $maxFiles = $cell->resolveMaxFiles($tableAttConfig);
        $allowedMimes = $cell->resolveAcceptedMimes($tableAttConfig);
        $maxFileSizeKb = $cell->resolveMaxFileSizeKb($tableAttConfig);
        $errorField = count($files) === 1 && $request->hasFile('file') ? 'file' : 'files';

        return $this->withUploadMutex($table->name(), $rawRowId, $column->getKey(), function () use (
            $table,
            $config,
            $column,
            $cell,
            $row,
            $rawRowId,
            $encodedRowKey,
            $files,
            $request,
            $tableAttConfig,
            $provider,
            $scanner,
            $strictScan,
            $maxFiles,
            $allowedMimes,
            $maxFileSizeKb,
            $errorField,
        ): array {
            $this->refreshModelInsideMutex($row, $config, $rawRowId);

            $existing = $provider->list($row, $column, $cell, $request);

            if ((count($existing) + count($files)) > $maxFiles) {
                $message = trans('tabula::tabula.attachments.errors.limit_exceeded', ['max' => $maxFiles]);

                throw new HttpResponseException(response()->json([
                    'message' => $message,
                    'code' => 'attachment_limit_exceeded',
                    'errors' => [
                        $errorField => [$message],
                    ],
                ], 422));
            }

            $actorId = $this->actorResolver->resolve($request);
            $userId = $request->user()?->getAuthIdentifier();
            $disk = $cell->resolveDisk($row, $request, $tableAttConfig);
            $directory = $cell->resolveDirectory($row, $request, $tableAttConfig, $table->name(), $column->getKey(), $rawRowId);
            $visibility = $cell->resolveVisibility($tableAttConfig);

            $prepared = [];

            foreach ($files as $file) {
                if (! $file instanceof UploadedFile || ! $file->isValid()) {
                    throw new HttpResponseException(response()->json([
                        'message' => trans('tabula::tabula.attachments.errors.no_files'),
                        'code' => 'attachment_mime_rejected',
                        'errors' => [
                            $errorField => [trans('tabula::tabula.attachments.errors.no_files')],
                        ],
                    ], 422));
                }

                $inspected = $this->sniffer->inspect(
                    file: $file,
                    allowedMimes: $allowedMimes,
                    maxFileSizeKb: $maxFileSizeKb,
                    maxImagePixels: $cell->resolveMaxImagePixels(),
                    maxZipEntries: $cell->resolveMaxZipEntries(),
                    maxZipUncompressedBytes: $cell->resolveMaxZipUncompressedBytes(),
                    errorField: $errorField,
                );

                $scanResult = $scanner->scan($file, [
                    'table' => $table->name(),
                    'column' => $column->getKey(),
                    'row_id' => $rawRowId,
                    'mime_type' => $inspected['mime'],
                    'size_bytes' => $inspected['size_bytes'],
                    'sanitized_name' => $inspected['sanitized_name'],
                    'user_id' => $userId,
                ]);

                if ($scanResult->isQuarantined()) {
                    $this->dispatchEvent(new TableAttachmentQuarantined(
                        tableClass: $table::class,
                        tableName: $table->name(),
                        columnKey: $column->getKey(),
                        rowId: $rawRowId,
                        originalName: $inspected['sanitized_name'],
                        detectedMime: $inspected['mime'],
                        sizeBytes: $inspected['size_bytes'],
                        scanResult: $scanResult,
                        attachment: null,
                        user: $request->user(),
                        ip: $request->ip(),
                    ));

                    if ($cell->shouldDeleteQuarantinedOnUpload()) {
                        $message = trans('tabula::tabula.attachments.errors.quarantined');

                        throw new HttpResponseException(response()->json([
                            'message' => $message,
                            'code' => 'attachment_quarantined',
                            'errors' => [
                                $errorField => [$message],
                            ],
                        ], 422));
                    }
                } elseif ($scanResult->status === AttachmentScanStatus::Failed && $strictScan) {
                    $message = trans('tabula::tabula.attachments.errors.scan_failed');

                    throw new HttpResponseException(response()->json([
                        'message' => $message,
                        'code' => 'attachment_scan_failed',
                        'errors' => [
                            $errorField => [$message],
                        ],
                    ], 422));
                }

                $prepared[] = [
                    'file' => $file,
                    'inspected' => $inspected,
                    'scan' => $scanResult,
                ];
            }

            $storedRecords = [];
            $pendingThumb = null;

            try {
                foreach ($prepared as $item) {
                    $file = $item['file'];
                    $inspected = $item['inspected'];
                    $scan = $item['scan'];
                    $ulid = strtolower((string) Str::ulid());
                    $ext = $inspected['extension'];
                    $storageFilename = $ext !== null ? "{$ulid}.{$ext}" : $ulid;

                    $thumb = null;

                    if ($scan->isClean() && $cell->resolveShowThumbnails()) {
                        $thumb = $this->thumbnails->generateAndStore(
                            file: $file,
                            detectedMime: $inspected['mime'],
                            disk: $disk,
                            directory: $directory,
                            ulid: $ulid,
                            visibility: $visibility,
                        );
                        $pendingThumb = $thumb;
                    }

                    $meta = [];

                    if ($inspected['width'] !== null && $inspected['height'] !== null) {
                        $meta['width'] = $inspected['width'];
                        $meta['height'] = $inspected['height'];
                    }

                    if ($scan->reason !== null && $scan->reason !== '') {
                        $meta['scan_reason'] = $scan->reason;
                    }

                    if ($scan->engine !== null && $scan->engine !== '') {
                        $meta['scan_engine'] = $scan->engine;
                    }

                    $stored = $provider->store(
                        row: $row,
                        file: $file,
                        metadata: [
                            'id' => $ulid,
                            'name' => $inspected['sanitized_name'],
                            'extension' => $ext,
                            'mime_type' => $inspected['mime'],
                            'size_bytes' => $inspected['size_bytes'],
                            'disk' => $disk,
                            'directory' => $directory,
                            'visibility' => $visibility,
                            'storage_filename' => $storageFilename,
                            'scan_status' => $scan->status,
                            'thumbnail_disk' => $thumb['disk'] ?? null,
                            'thumbnail_path' => $thumb['path'] ?? null,
                            'uploaded_by' => $userId !== null ? (string) $userId : $actorId,
                            'uploaded_at' => Carbon::now('UTC')->toIso8601ZuluString(),
                            'meta' => $meta,
                        ],
                        column: $column,
                        cell: $cell,
                        request: $request,
                    );

                    $pendingThumb = null;
                    $storedRecords[] = $stored;

                    if ($thumb !== null && $stored->thumbnailPath === null) {
                        $this->deleteStoredThumbnailQuietly($thumb['disk'], $thumb['path']);
                    }

                    $this->dispatchEvent(new TableAttachmentUploaded(
                        tableClass: $table::class,
                        tableName: $table->name(),
                        columnKey: $column->getKey(),
                        rowId: $rawRowId,
                        attachment: $stored,
                        user: $request->user(),
                        ip: $request->ip(),
                    ));
                }
            } catch (Throwable $e) {
                if ($pendingThumb !== null) {
                    $this->deleteStoredThumbnailQuietly($pendingThumb['disk'], $pendingThumb['path']);
                }

                foreach ($storedRecords as $rollbackRecord) {
                    try {
                        $provider->delete($row, $rollbackRecord, $column, $cell, $request);
                    } catch (Throwable) {
                    }
                }

                throw $e;
            }

            TableResponseCache::flushIfConfigured($table, $config);

            $canView = PolicyResolver::authorizeAttachmentAction('view', $cell, $table, $config, $request, $row);
            $canUpload = PolicyResolver::authorizeAttachmentAction('upload', $cell, $table, $config, $request, $row);
            $canDelete = PolicyResolver::authorizeAttachmentAction('delete', $cell, $table, $config, $request, $row);

            $uploadedClient = $this->serializeItems(
                records: $storedRecords,
                table: $table,
                config: $config,
                column: $column,
                cell: $cell,
                row: $row,
                encodedRowKey: $encodedRowKey,
                request: $request,
                canRowDelete: $canDelete,
                includeActionUrls: $canView,
                isEmbed: false,
                canRowView: $canView,
            );

            $visibleRecords = $canView
                ? $this->filterViewableRecords($provider->list($row, $column, $cell, $request), $cell, $table, $config, $request, $row)
                : [];

            return [
                'uploaded' => $uploadedClient,
                'cell_value' => [
                    'count' => count($visibleRecords),
                    'can_upload' => $canUpload,
                    'can_delete' => $canDelete,
                    'items' => $this->serializeItems(
                        records: $visibleRecords,
                        table: $table,
                        config: $config,
                        column: $column,
                        cell: $cell,
                        row: $row,
                        encodedRowKey: $encodedRowKey,
                        request: $request,
                        canRowDelete: $canDelete,
                        includeActionUrls: false,
                        isEmbed: false,
                        canRowView: $canView,
                    ),
                ],
            ];
        });
    }

    /**
     * Delete a single scoped attachment record and return the refreshed AttachmentCellValue, or null if not found.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     * @return array{count: int, can_upload: bool, can_delete: bool, items: list<array<string, mixed>>}|null
     */
    public function delete(
        AbstractTable $table,
        TableConfig $config,
        Column $column,
        AttachmentCell $cell,
        mixed $row,
        string|int $rawRowId,
        string $encodedRowKey,
        string $attachmentId,
        Request $request,
    ): ?array {
        $tableAttConfig = $config->getAttachmentConfig();
        $provider = $this->providers->resolve($cell, $tableAttConfig);

        return $this->withUploadMutex($table->name(), $rawRowId, $column->getKey(), function () use (
            $table,
            $config,
            $column,
            $cell,
            $row,
            $rawRowId,
            $encodedRowKey,
            $attachmentId,
            $request,
            $provider,
        ): ?array {
            $this->refreshModelInsideMutex($row, $config, $rawRowId);

            $record = $provider->find($row, $attachmentId, $column, $cell, $request);

            if ($record === null) {
                return null;
            }

            if (! PolicyResolver::authorizeAttachmentAction('delete', $cell, $table, $config, $request, $row, $record)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }

            if (! $provider->delete($row, $record, $column, $cell, $request)) {
                return null;
            }

            $this->dispatchEvent(new TableAttachmentDeleted(
                tableClass: $table::class,
                tableName: $table->name(),
                columnKey: $column->getKey(),
                rowId: $rawRowId,
                attachment: $record,
                user: $request->user(),
                ip: $request->ip(),
            ));

            TableResponseCache::flushIfConfigured($table, $config);

            $canView = PolicyResolver::authorizeAttachmentAction('view', $cell, $table, $config, $request, $row);
            $visibleRecords = $canView
                ? $this->filterViewableRecords($provider->list($row, $column, $cell, $request), $cell, $table, $config, $request, $row)
                : [];
            $canUpload = PolicyResolver::authorizeAttachmentAction('upload', $cell, $table, $config, $request, $row);
            $canDelete = PolicyResolver::authorizeAttachmentAction('delete', $cell, $table, $config, $request, $row);

            return [
                'count' => count($visibleRecords),
                'can_upload' => $canUpload,
                'can_delete' => $canDelete,
                'items' => $this->serializeItems(
                    records: $visibleRecords,
                    table: $table,
                    config: $config,
                    column: $column,
                    cell: $cell,
                    row: $row,
                    encodedRowKey: $encodedRowKey,
                    request: $request,
                    canRowDelete: $canDelete,
                    includeActionUrls: false,
                    isEmbed: false,
                    canRowView: $canView,
                ),
            ];
        });
    }

    /**
     * Find an attachment record scoped strictly to row+column.
     *
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     */
    public function findRecord(
        TableConfig $config,
        Column $column,
        AttachmentCell $cell,
        mixed $row,
        string $attachmentId,
        Request $request,
    ): ?AttachmentRecord {
        $provider = $this->providers->resolve($cell, $config->getAttachmentConfig());

        return $provider->find($row, $attachmentId, $column, $cell, $request);
    }

    /**
     * Stream an authorized preview, thumbnail, or download response and dispatch download audit event when served.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     * @param  'preview'|'thumbnail'|'download'  $mode
     */
    public function stream(
        AbstractTable $table,
        TableConfig $config,
        Column $column,
        AttachmentCell $cell,
        mixed $row,
        string|int $rawRowId,
        AttachmentRecord $record,
        string $mode,
        Request $request,
    ): Response {
        $tableAttConfig = $config->getAttachmentConfig();
        $provider = $this->providers->resolve($cell, $tableAttConfig);
        $response = $this->responder->respond($request, $record, $provider, $column, $cell, $mode, $tableAttConfig);

        if ($response->getStatusCode() < 400 && ($mode === 'download' || $mode === 'preview')) {
            $disposition = $this->responder->resolveEffectiveDisposition($record, $cell, $mode);
            $this->dispatchEvent(new TableAttachmentDownloaded(
                tableClass: $table::class,
                tableName: $table->name(),
                columnKey: $column->getKey(),
                rowId: $rawRowId,
                attachment: $record,
                mode: $mode,
                disposition: $disposition,
                user: $request->user(),
                ip: $request->ip(),
            ));
        }

        return $response;
    }

    /**
     * Check whether another authenticated editor currently blocks mutations on the row.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{user_id: string|int, name: string, expires_at: string}|null
     */
    public function checkOtherRowLockHolder(
        AbstractTable $table,
        TableConfig $config,
        string|int $rawRowId,
        Request $request,
    ): ?array {
        if (! $config->usesLockOnEdit() || ! $config->shouldBlockOtherEditors() || $request->user() === null) {
            return null;
        }

        return $this->rowLocks->otherHolder($table->name(), $rawRowId, $request);
    }

    /**
     * @param  list<AttachmentRecord>  $records
     * @param  AbstractTable<mixed>  $table
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     * @return list<array<string, mixed>>
     */
    private function serializeItems(
        array $records,
        AbstractTable $table,
        TableConfig $config,
        Column $column,
        AttachmentCell $cell,
        mixed $row,
        string $encodedRowKey,
        Request $request,
        bool $canRowDelete,
        bool $includeActionUrls,
        bool $isEmbed,
        bool $embedAllowUrls = true,
        bool $canRowView = true,
    ): array {
        if ($records === []) {
            return [];
        }

        $tableAttConfig = $config->getAttachmentConfig();
        $ttl = $cell->getSignedUrlTtlSeconds($tableAttConfig);
        $showThumbnails = $cell->resolveShowThumbnails();
        $strictScan = $cell->shouldBlockUnscanned($tableAttConfig);
        $colKey = $column->getKey();
        $items = [];

        foreach ($records as $record) {
            $isClean = $record->scanStatus === AttachmentScanStatus::Clean;
            $isQuarantined = $record->scanStatus === AttachmentScanStatus::Quarantined;
            $isScanBlocked = $isQuarantined || ($strictScan && ! $isClean);
            $isActiveContent = $this->sniffer->isActiveContentMime($record->mimeType);
            $previewKind = AttachmentPreviewKind::fromMime($record->mimeType);

            if ($isEmbed) {
                $itemCanView = ! $cell->hasExplicitAuthorization('view')
                    || $cell->evaluateExplicitAuthorization('view', $request, $row, $record);

                $authorizedPreview = $embedAllowUrls
                    && $itemCanView
                    && $cell->isPreviewConfigured()
                    && $cell->evaluatesAllowPreview($request, $row, $record);

                $authorizedDownload = $embedAllowUrls
                    && $itemCanView
                    && $cell->isDownloadConfigured($tableAttConfig)
                    && (! $cell->hasExplicitAuthorization('download')
                        || $cell->evaluateExplicitAuthorization('download', $request, $row, $record));
            } else {
                $itemCanView = $canRowView
                    && PolicyResolver::authorizeAttachmentAction('view', $cell, $table, $config, $request, $row, $record);

                $authorizedPreview = $itemCanView
                    && PolicyResolver::authorizeAttachmentAction('preview', $cell, $table, $config, $request, $row, $record);

                $authorizedDownload = $itemCanView
                    && PolicyResolver::authorizeAttachmentAction('download', $cell, $table, $config, $request, $row, $record);
            }

            $itemCanDelete = ! $isEmbed
                && $canRowDelete
                && PolicyResolver::authorizeAttachmentAction('delete', $cell, $table, $config, $request, $row, $record);

            $itemCanPreview = $authorizedPreview
                && ! $isScanBlocked
                && ! $isActiveContent
                && $isClean
                && $previewKind->supportsInlinePreview();

            $itemCanDownload = $authorizedDownload && ! $isScanBlocked;

            $thumbEligible = (! $isEmbed || $embedAllowUrls)
                && $showThumbnails
                && $authorizedPreview
                && $isClean
                && AttachmentPreviewKind::isSafeInlineImageMime($record->mimeType);

            $thumbnailUrl = $thumbEligible
                ? $this->routeRegistry->buildSignedAttachmentUrl($table, $config, $request, $colKey, $encodedRowKey, $record->id, 'thumbnail', $ttl, $isEmbed)
                : null;

            $previewUrl = null;
            $downloadUrl = null;

            if ($includeActionUrls) {
                $previewUrl = $itemCanPreview
                    ? $this->routeRegistry->buildSignedAttachmentUrl($table, $config, $request, $colKey, $encodedRowKey, $record->id, 'preview', $ttl, $isEmbed)
                    : null;
                $downloadUrl = $itemCanDownload
                    ? $this->routeRegistry->buildSignedAttachmentUrl($table, $config, $request, $colKey, $encodedRowKey, $record->id, 'download', $ttl, $isEmbed)
                    : null;
            }

            $items[] = $record->toClientArray(
                thumbnailUrl: $thumbnailUrl,
                canPreview: $itemCanPreview,
                canDownload: $itemCanDownload,
                canDelete: $itemCanDelete,
                includeActionUrls: $includeActionUrls,
                previewUrl: $previewUrl,
                downloadUrl: $downloadUrl,
            );
        }

        return $items;
    }

    /**
     * @param  list<AttachmentRecord>  $records
     * @param  AbstractTable<mixed>  $table
     * @param  AttachmentCell<mixed>  $cell
     * @return list<AttachmentRecord>
     */
    private function filterViewableRecords(
        array $records,
        AttachmentCell $cell,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
        bool $isEmbed = false,
    ): array {
        if ($records === [] || ! $cell->hasExplicitAuthorization('view')) {
            return $records;
        }

        return array_values(array_filter(
            $records,
            static fn (AttachmentRecord $record): bool => $isEmbed
                ? $cell->evaluateExplicitAuthorization('view', $request, $row, $record)
                : PolicyResolver::authorizeAttachmentAction('view', $cell, $table, $config, $request, $row, $record),
        ));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{has_definition: bool, index: bool, upload: bool, delete: bool}
     */
    private function resolveRouteCapabilities(AbstractTable $table, TableConfig $config): array
    {
        $scopeToken = $table->context()->scopeToken();
        $isScoped = $scopeToken !== null && $scopeToken !== '';

        $definition = $isScoped
            ? $this->routeRegistry->resolveForTable(
                $table->context()->rootTableClass() ?? $table::class,
                $table->context()->rootRoutePrefix() ?? $config->getRouteNamePrefix(),
            )
            : $this->routeRegistry->resolveForTable($table::class, $config->getRouteNamePrefix());

        if (! $definition instanceof TableRouteDefinition) {
            return ['has_definition' => false, 'index' => true, 'upload' => true, 'delete' => true];
        }

        $prefix = $isScoped ? 'scoped.' : '';

        return [
            'has_definition' => true,
            'index' => isset($definition->endpoints[$prefix.'attachment.index']),
            'upload' => isset($definition->endpoints[$prefix.'attachment.upload']),
            'delete' => isset($definition->endpoints[$prefix.'attachment.delete']),
        ];
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withUploadMutex(string $tableName, string|int $rawRowId, string $columnKey, callable $callback): mixed
    {
        $store = ContainerConfig::cacheStore(configKey: 'tabula.locking.cache_store');
        $backend = $store->getStore();

        if (! $backend instanceof LockProvider) {
            return $callback();
        }

        $mutexKey = 'tabula:attachment-upload:'.hash('sha256', "{$tableName}|{$rawRowId}|{$columnKey}");

        return $backend->lock($mutexKey, 10)->block(5, $callback);
    }

    /**
     * Reload authoritative row attributes and clear cached relations inside the row+column mutex.
     */
    private function refreshModelInsideMutex(mixed $row, TableConfig $config, string|int $rawRowId): void
    {
        if (! $row instanceof Model || ! $row->exists) {
            return;
        }

        $query = $row->newQuery();

        if ($query->hasMacro('withTrashed') && method_exists($row, 'trashed') && $row->trashed()) {
            $query = $query->withTrashed();
        }

        $key = $row->getKey();
        $fresh = $key !== null
            ? $query->where($row->getQualifiedKeyName(), $key)->first()
            : $query->where($row->qualifyColumn($config->getRowKey()), $rawRowId)->first();

        if (! $fresh instanceof Model) {
            throw new HttpResponseException(response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404));
        }

        $row->setRawAttributes($fresh->getAttributes(), true);
        $row->unsetRelations();
    }

    private function deleteStoredThumbnailQuietly(string $disk, string $path): void
    {
        try {
            $this->sniffer->assertSafeRelativePath($path);
            Storage::disk($disk)->delete($path);
        } catch (Throwable) {
        }
    }

    private function dispatchEvent(object $event): void
    {
        $container = Container::getInstance();

        if ($container->bound('events')) {
            $container->make('events')->dispatch($event);
        }
    }
}
