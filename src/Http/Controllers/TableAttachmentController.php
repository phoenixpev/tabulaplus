<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Attachments\AttachmentService;
use Tabula\Columns\Column;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Portals\PartnerPortalScopeEnforcer;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Handles row-scoped attachment listing, temporary signed preview/thumbnail/download streaming, uploads, and deletions.
 */
final class TableAttachmentController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly AttachmentService $attachments,
        private readonly TablePayloadSerializer $serializer,
        private readonly ?IdempotencyStore $idempotency = null,
    ) {}

    public function index(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handleIndexForTable($table, $request),
        );
    }

    public function preview(Request $request): Response|Responsable
    {
        return $this->dispatchSignedStream($request, 'preview');
    }

    public function download(Request $request): Response|Responsable
    {
        return $this->dispatchSignedStream($request, 'download');
    }

    public function upload(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handleUploadForTable($table, $request),
        );
    }

    public function delete(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handleDeleteForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleIndexForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $target = $this->resolveRowAndColumn($table, $request);

        if ($target instanceof Response) {
            return $target;
        }

        ['config' => $config, 'column' => $column, 'cell' => $cell, 'row' => $row, 'encodedKey' => $encodedKey] = $target;

        if (! PolicyResolver::authorizeAttachmentAction('view', $cell, $table, $config, $request, $row)) {
            return $this->unauthorizedResponse($request, 'view attachments');
        }

        $payload = $this->attachments->buildListPayload(
            table: $table,
            config: $config,
            column: $column,
            cell: $cell,
            row: $row,
            encodedRowKey: $encodedKey,
            request: $request,
        );

        if (PartnerPortalContext::isPortalRequest($request) && is_array($payload['items'] ?? null)) {
            $payload['items'] = $this->rewriteAttachmentItemsForPortal(
                items: $payload['items'],
                table: $table,
                config: $config,
                column: $column,
                cell: $cell,
                encodedRowKey: $encodedKey,
                request: $request,
            );
        }

        return response()->json($payload);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handlePreviewForTable(AbstractTable $table, Request $request): Response
    {
        return $this->handleStreamForTable($table, $request, 'preview');
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleDownloadForTable(AbstractTable $table, Request $request): Response
    {
        return $this->handleStreamForTable($table, $request, 'download');
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleUploadForTable(AbstractTable $table, Request $request): Response
    {
        return $this->resolveIdempotencyStore()->execute($request, $table->name(), 'attachment.upload', function () use ($table, $request): Response {
            $target = $this->resolveRowAndColumn($table, $request, forMutation: true);

            if ($target instanceof Response) {
                return $target;
            }

            ['config' => $config, 'column' => $column, 'cell' => $cell, 'row' => $row, 'rawId' => $rawId, 'encodedKey' => $encodedKey] = $target;

            if (! PolicyResolver::authorizeAttachmentAction('upload', $cell, $table, $config, $request, $row)) {
                return $this->unauthorizedResponse($request, 'upload attachments');
            }

            $holder = $this->attachments->checkOtherRowLockHolder($table, $config, $rawId, $request);

            if ($holder !== null) {
                return response()->json([
                    'message' => trans('tabula::tabula.errors.row_locked', ['name' => $holder['name']]),
                    'code' => 'attachment_row_locked',
                    'locked_by' => $holder,
                    'row' => $this->serializer->serializeRow($table, $config, $row, $request),
                ], 423);
            }

            $files = $this->extractUploadedFiles($request);

            $result = $this->attachments->upload(
                table: $table,
                config: $config,
                column: $column,
                cell: $cell,
                row: $row,
                rawRowId: $rawId,
                encodedRowKey: $encodedKey,
                files: $files,
                request: $request,
            );

            TableQueryEngine::markFreshWriteSession($request, $table, $config);

            $uploaded = $result['uploaded'];
            $cellValue = $result['cell_value'];

            if (PartnerPortalContext::isPortalRequest($request)) {
                if (is_array($uploaded)) {
                    $uploaded = $this->rewriteAttachmentItemsForPortal($uploaded, $table, $config, $column, $cell, $encodedKey, $request);
                }

                if (is_array($cellValue['items'] ?? null)) {
                    $cellValue['items'] = $this->rewriteAttachmentItemsForPortal($cellValue['items'], $table, $config, $column, $cell, $encodedKey, $request);
                }
            }

            return response()->json([
                'ok' => true,
                'row_key' => $encodedKey,
                'column' => $column->getKey(),
                'uploaded' => $uploaded,
                'cell_value' => $cellValue,
            ], 201);
        });
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleDeleteForTable(AbstractTable $table, Request $request): Response
    {
        return $this->resolveIdempotencyStore()->execute($request, $table->name(), 'attachment.delete', function () use ($table, $request): Response {
            $attachmentId = (string) $request->route('attachmentId', '');

            if ($attachmentId === '') {
                return $this->notFoundResponse();
            }

            $target = $this->resolveRowAndColumn($table, $request, forMutation: true);

            if ($target instanceof Response) {
                return $target;
            }

            ['config' => $config, 'column' => $column, 'cell' => $cell, 'row' => $row, 'rawId' => $rawId, 'encodedKey' => $encodedKey] = $target;

            if (! PolicyResolver::authorizeAttachmentAction('delete', $cell, $table, $config, $request, $row)) {
                return $this->unauthorizedResponse($request, 'delete attachments');
            }

            $holder = $this->attachments->checkOtherRowLockHolder($table, $config, $rawId, $request);

            if ($holder !== null) {
                return response()->json([
                    'message' => trans('tabula::tabula.errors.row_locked', ['name' => $holder['name']]),
                    'code' => 'attachment_row_locked',
                    'locked_by' => $holder,
                    'row' => $this->serializer->serializeRow($table, $config, $row, $request),
                ], 423);
            }

            try {
                $cellValue = $this->attachments->delete(
                    table: $table,
                    config: $config,
                    column: $column,
                    cell: $cell,
                    row: $row,
                    rawRowId: $rawId,
                    encodedRowKey: $encodedKey,
                    attachmentId: $attachmentId,
                    request: $request,
                );
            } catch (AuthorizationException $e) {
                return $this->unauthorizedResponse($request, 'delete attachments', $e);
            }

            if ($cellValue === null) {
                return $this->notFoundResponse();
            }

            TableQueryEngine::markFreshWriteSession($request, $table, $config);

            if (PartnerPortalContext::isPortalRequest($request) && is_array($cellValue['items'] ?? null)) {
                $cellValue['items'] = $this->rewriteAttachmentItemsForPortal($cellValue['items'], $table, $config, $column, $cell, $encodedKey, $request);
            }

            return response()->json([
                'ok' => true,
                'deleted_id' => $attachmentId,
                'row_key' => $encodedKey,
                'column' => $column->getKey(),
                'cell_value' => $cellValue,
            ]);
        });
    }

    /**
     * @param  'preview'|'download'  $forcedMode
     */
    private function dispatchSignedStream(Request $request, string $forcedMode): Response
    {
        if (! URL::hasValidSignature($request, absolute: false) && ! URL::hasValidSignature($request, absolute: true)) {
            if ($this->registry->findByRouteName($request->route()?->getName()) === null) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            return $this->unauthorizedResponse($request, 'view attachments');
        }

        $isEmbed = $request->query('embed') === '1';
        [, $table] = $this->registry->resolveAuthorizedTable($request, authorize: ! $isEmbed);

        return $this->handleStreamForTable($table, $request, $forcedMode);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  'preview'|'download'  $forcedMode
     */
    private function handleStreamForTable(AbstractTable $table, Request $request, string $forcedMode): Response
    {
        if (! URL::hasValidSignature($request, absolute: false) && ! URL::hasValidSignature($request, absolute: true)) {
            return $this->unauthorizedResponse($request, 'view attachments');
        }

        $encodedRowKey = (string) $request->route('rowKey', '');
        $columnKey = (string) $request->route('column', '');
        $attachmentId = (string) $request->route('attachmentId', '');

        if ($encodedRowKey === '' || $columnKey === '' || $attachmentId === '') {
            return $this->notFoundResponse();
        }

        $isEmbed = $request->query('embed') === '1';

        if ($isEmbed && PartnerPortalContext::isPortalRequest($request)) {
            return $this->unauthorizedResponse($request, 'view attachments');
        }

        $mode = $forcedMode === 'download'
            ? 'download'
            : ($request->query('thumbnail') === '1' ? 'thumbnail' : 'preview');

        if (! $this->registry->verifyAttachmentActorSignature(
            request: $request,
            tableName: $table->name(),
            columnKey: $columnKey,
            encodedRowKey: $encodedRowKey,
            attachmentId: $attachmentId,
            mode: $mode,
            isEmbed: $isEmbed,
        )) {
            return $this->unauthorizedResponse($request, 'view attachments');
        }

        $target = $this->resolveRowAndColumn($table, $request);

        if ($target instanceof Response) {
            return $target;
        }

        ['config' => $config, 'column' => $column, 'cell' => $cell, 'row' => $row, 'rawId' => $rawId] = $target;

        if ($isEmbed) {
            if (
                ! $config->allowsPublicEmbed()
                || $column->isSensitive()
                || ! $cell->allowsPublicEmbedPreview()
                || ($cell->hasExplicitAuthorization('view') && ! $cell->evaluateExplicitAuthorization('view', $request, $row))
            ) {
                return $this->unauthorizedResponse($request, 'view attachments');
            }
        }

        $record = $this->attachments->findRecord($config, $column, $cell, $row, $attachmentId, $request);

        if ($record === null) {
            return $this->notFoundResponse();
        }

        if ($isEmbed && $cell->hasExplicitAuthorization('view') && ! $cell->evaluateExplicitAuthorization('view', $request, $row, $record)) {
            return $this->unauthorizedResponse($request, 'view attachments');
        }

        if ($mode === 'thumbnail' && ! $cell->resolveShowThumbnails()) {
            return $this->notFoundResponse();
        }

        $tableAttConfig = $config->getAttachmentConfig();

        if ($isEmbed) {
            $permitted = $mode === 'download'
                ? ($cell->isDownloadConfigured($tableAttConfig)
                    && (! $cell->hasExplicitAuthorization('download') || $cell->evaluateExplicitAuthorization('download', $request, $row, $record)))
                : ($cell->isPreviewConfigured() && $cell->evaluatesAllowPreview($request, $row, $record));

            if (! $permitted) {
                return $this->unauthorizedResponse($request, 'view attachments');
            }
        } else {
            $action = $mode === 'download' ? 'download' : 'preview';

            if (! PolicyResolver::authorizeAttachmentAction($action, $cell, $table, $config, $request, $row, $record)) {
                return $this->unauthorizedResponse($request, 'view attachments');
            }
        }

        return $this->attachments->stream(
            table: $table,
            config: $config,
            column: $column,
            cell: $cell,
            row: $row,
            rawRowId: $rawId,
            record: $record,
            mode: $mode,
            request: $request,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return Response|array{
     *     config: TableConfig,
     *     column: Column<mixed>,
     *     cell: AttachmentCell<mixed>,
     *     row: mixed,
     *     rawId: string|int,
     *     encodedKey: string,
     * }
     */
    private function resolveRowAndColumn(AbstractTable $table, Request $request, bool $forMutation = false): Response|array
    {
        $config = $table->resolveConfig();
        $tableAttConfig = $config->getAttachmentConfig();

        if ($tableAttConfig !== null && ! $tableAttConfig->isEnabled()) {
            return $this->notFoundResponse();
        }

        $columnKey = (string) $request->route('column', '');
        $encodedKey = (string) $request->route('rowKey', '');

        if ($columnKey === '' || $encodedKey === '') {
            return $this->notFoundResponse();
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $matchedColumn = null;

        foreach ($builder->columns() as $col) {
            if ($col->getKey() === $columnKey && $col->isVisible($request)) {
                $matchedColumn = $col;

                break;
            }
        }

        if (! $matchedColumn instanceof Column) {
            return $this->notFoundResponse();
        }

        $cell = $matchedColumn->getComponent();

        if (! $cell instanceof AttachmentCell) {
            return $this->notFoundResponse();
        }

        try {
            $rawId = $this->decodeRowKey($table, $config, $request, $encodedKey);
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse($request, 'access this row');
        }

        $row = $this->loadScopedRow($table, $config, $matchedColumn, $rawId, $request, $forMutation);

        if ($row === null) {
            return $this->notFoundResponse();
        }

        try {
            $table->authorizeMany(new Collection([$row]), $request);
        } catch (AuthorizationException $e) {
            return $this->unauthorizedResponse($request, 'view attachments', $e);
        }

        $portal = PartnerPortalContext::fromRequest($request);

        if ($portal !== null && $portal->config !== null) {
            if (! (new PartnerPortalScopeEnforcer)->rowMatchesScope($row, $portal->grant, $portal->config)) {
                return $this->notFoundResponse();
            }

            if (! $portal->allowsColumn($matchedColumn->getKey())) {
                return response()->json([
                    'message' => trans('tabula::tabula.portal.errors.column_forbidden'),
                    'code' => 'portal_column_forbidden',
                ], 403);
            }
        }

        return [
            'config' => $config,
            'column' => $matchedColumn,
            'cell' => $cell,
            'row' => $row,
            'rawId' => $rawId,
            'encodedKey' => $encodedKey,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  Column<mixed>  $column
     */
    private function loadScopedRow(
        AbstractTable $table,
        TableConfig $config,
        Column $column,
        string|int $rawId,
        Request $request,
        bool $forMutation = false,
    ): mixed {
        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState(timezone: $config->resolveTimezone($request)),
            request: $request,
            visibleColumns: [$column],
            visibleFilters: [],
            endpoint: $forMutation ? 'set' : 'get',
        );

        $customDs = $table->dataSource();

        if ($customDs !== null && ! $customDs instanceof EloquentDataSource) {
            return $customDs->findRow((string) $rawId, $context);
        }

        $query = $table->query();

        if (! $forMutation) {
            TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);
        }

        ExportValueExtractor::applyColumnEagerLoads($query, [$column], autoLoadDotRelations: false);

        $table->beforeQuery($query, $context);

        $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());
        $model = $query->where($qualifiedKey, $rawId)->first();

        return $model instanceof Model ? $model : null;
    }

    /**
     * @return list<UploadedFile>
     */
    private function extractUploadedFiles(Request $request): array
    {
        $collected = [];

        if ($request->hasFile('files')) {
            $rawFiles = $request->file('files');

            if ($rawFiles instanceof UploadedFile) {
                $collected[] = $rawFiles;
            } elseif (is_array($rawFiles)) {
                foreach ($rawFiles as $item) {
                    if ($item instanceof UploadedFile) {
                        $collected[] = $item;
                    }
                }
            }
        }

        if ($collected === [] && $request->hasFile('file')) {
            $single = $request->file('file');

            if ($single instanceof UploadedFile) {
                $collected[] = $single;
            } elseif (is_array($single)) {
                foreach ($single as $item) {
                    if ($item instanceof UploadedFile) {
                        $collected[] = $item;
                    }
                }
            }
        }

        return $collected;
    }

    private function resolveIdempotencyStore(): IdempotencyStore
    {
        if ($this->idempotency !== null) {
            return $this->idempotency;
        }

        $container = Container::getInstance();

        return $container->bound(IdempotencyStore::class)
            ? $container->make(IdempotencyStore::class)
            : new IdempotencyStore;
    }

    /**
     * Rewrite attachment URLs to portal-scoped actor-bound signed routes (failing closed to null).
     *
     * @param  list<mixed>  $items
     * @param  AbstractTable<mixed>  $table
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     * @return list<mixed>
     */
    private function rewriteAttachmentItemsForPortal(
        array $items,
        AbstractTable $table,
        TableConfig $config,
        Column $column,
        AttachmentCell $cell,
        string $encodedRowKey,
        Request $request,
    ): array {
        $ttl = $cell->getSignedUrlTtlSeconds($config->getAttachmentConfig());
        $columnKey = $column->getKey();
        $rewritten = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                $rewritten[] = $item;

                continue;
            }

            $attachmentId = is_string($item['id'] ?? null) ? $item['id'] : '';

            foreach ([
                'thumbnail_url' => 'thumbnail',
                'preview_url' => 'preview',
                'download_url' => 'download',
            ] as $field => $mode) {
                if (! array_key_exists($field, $item) || $item[$field] === null) {
                    continue;
                }

                $item[$field] = $attachmentId !== ''
                    ? $this->registry->buildSignedAttachmentUrl(
                        table: $table,
                        config: $config,
                        request: $request,
                        columnKey: $columnKey,
                        encodedRowKey: $encodedRowKey,
                        attachmentId: $attachmentId,
                        mode: $mode,
                        ttlSeconds: $ttl,
                    )
                    : null;
            }

            $rewritten[] = $item;
        }

        return $rewritten;
    }
}
