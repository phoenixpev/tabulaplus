<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Exports\ExportManager;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportExecutor;
use Tabula\Imports\ImportPreviewService;
use Tabula\Query\TableQueryEngine;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\PolicyResolver;
use Tabula\TableBuilder;

/**
 * Handles import template download, Precognition-safe preview, signed error report CSV, commit, and status polling.
 */
final class TableImportController
{
    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly IdempotencyStore $idempotency,
        private readonly ImportPreviewService $previewService,
        private readonly ImportExecutor $executor,
        private readonly ActorResolver $actorResolver,
        private readonly ?ExportManager $exportManager = null,
    ) {}

    public function template(Request $request): StreamedResponse
    {
        [, $table] = $this->registry->resolveAuthorizedTable($request);

        return $this->handleTemplateForTable($table, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleTemplateForTable(AbstractTable $table, Request $request): StreamedResponse
    {
        $config = $table->resolveConfig();
        $importConfig = $table->import();

        if (! $importConfig instanceof ImportConfig) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeImport($importConfig, $table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $rawFormat = $request->query('format', 'csv');
        $format = strtolower(trim(is_scalar($rawFormat) ? (string) $rawFormat : 'csv'));

        if ($format === '') {
            $format = 'csv';
        }

        if ($format !== 'csv' && (! in_array($format, $importConfig->getFormats(), true) || $format !== 'xlsx')) {
            throw ValidationException::withMessages([
                'format' => ["Unsupported import template format [{$format}]."],
            ]);
        }

        $columns = $importConfig->getColumns();
        $includeExample = $importConfig->shouldIncludeExampleRow();
        $headers = array_map(static fn ($col): string => $col->getKey(), $columns);

        if ($format === 'xlsx') {
            $rows = [];

            if ($includeExample) {
                $exampleRow = array_map(static function ($col): string {
                    $val = $col->getExample();

                    return is_scalar($val) ? (string) $val : '';
                }, $columns);

                foreach ($exampleRow as $cell) {
                    if ($cell !== '') {
                        $rows[] = $exampleRow;

                        break;
                    }
                }
            }

            $builder = TableBuilder::resolve($table, $config, $request);
            $visibleColumns = array_values(array_filter(
                $builder->columns(),
                static fn (Column $col): bool => $col->isVisible($request),
            ));

            $lookupSheets = XlsxLookupSheet::resolveForColumns(
                columns: $visibleColumns,
                explicitSheets: $importConfig->resolveLookupSheets($request),
                request: $request,
                includeAutoLookups: $importConfig->shouldIncludeRelationLookups(),
                allowedColumnKeys: $headers,
            );

            $headline = Str::headline($table->name());
            $driverOptions = [
                'sheet_name' => $headline !== '' ? $headline : 'Template',
                'column_keys' => $headers,
                'header_row_index' => 1,
            ];

            if ($lookupSheets !== []) {
                $driverOptions['lookup_sheets'] = $lookupSheets;
            }

            return $this->resolveExportManager()
                ->driver('xlsx', $driverOptions)
                ->stream($table->name().'-import-template', $headers, $rows);
        }

        $filename = $table->name().'-import-template.csv';

        return new StreamedResponse(static function () use ($columns, $headers, $includeExample): void {
            $stream = fopen('php://output', 'wb');

            if ($stream === false) {
                return;
            }

            try {
                fwrite($stream, "\xEF\xBB\xBF");
                fputcsv($stream, $headers, ',', '"', '');

                if ($includeExample) {
                    $exampleRow = array_map(static function ($col): string {
                        $val = $col->getExample();

                        return is_scalar($val) ? (string) $val : '';
                    }, $columns);

                    $hasNonEmpty = false;

                    foreach ($exampleRow as $cell) {
                        if ($cell !== '') {
                            $hasNonEmpty = true;

                            break;
                        }
                    }

                    if ($hasNonEmpty) {
                        fputcsv($stream, $exampleRow, ',', '"', '');
                    }
                }
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    private function resolveExportManager(): ExportManager
    {
        return $this->exportManager ?? Container::getInstance()->make(ExportManager::class);
    }

    public function preview(Request $request): Response
    {
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        [, $table] = $this->registry->resolveAuthorizedTable($request);

        return $this->handlePreviewForTable($table, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handlePreviewForTable(AbstractTable $table, Request $request): Response
    {
        $config = $table->resolveConfig();
        $importConfig = $table->import();

        if (! $importConfig instanceof ImportConfig) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeImport($importConfig, $table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $request->validate([
            'file' => ['required', 'file'],
            'mapping' => ['nullable', 'array'],
            'mapping.*' => ['nullable', 'string', 'max:128'],
        ]);

        $file = $request->file('file');

        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages([
                'file' => ['A valid import file is required.'],
            ]);
        }

        $rawMapping = $request->input('mapping');
        $mapping = null;

        if (is_array($rawMapping)) {
            $mapping = [];

            foreach ($rawMapping as $key => $header) {
                $mapping[(string) $key] = is_string($header) ? $header : '';
            }
        }

        $isPrecognition = strtolower((string) $request->header('Precognition')) === 'true';

        $result = $this->previewService->preview(
            table: $table,
            config: $config,
            importConfig: $importConfig,
            file: $file,
            request: $request,
            requestedMapping: $mapping,
            precognitionOnly: $isPrecognition,
        );

        if ($isPrecognition) {
            return response()->noContent(204, [
                'Precognition-Success' => 'true',
            ]);
        }

        return response()->json($result);
    }

    public function store(Request $request): Response
    {
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        [, $table] = $this->registry->resolveAuthorizedTable($request);

        return $this->handleStoreForTable($table, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStoreForTable(AbstractTable $table, Request $request): Response
    {
        $config = $table->resolveConfig();
        $importConfig = $table->import();

        if (! $importConfig instanceof ImportConfig) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeImport($importConfig, $table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        return $this->idempotency->execute($request, $table->name(), 'import', function () use ($table, $config, $importConfig, $request): Response {
            $validated = $request->validate([
                'import_token' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
                'mapping' => ['present', 'array'],
                'mapping.*' => ['nullable', 'string', 'max:128'],
                'skip_invalid_rows' => ['required', 'boolean'],
            ]);

            $mapping = [];

            foreach ($validated['mapping'] as $key => $header) {
                $mapping[(string) $key] = is_string($header) ? $header : '';
            }

            $outcome = $this->executor->commit(
                table: $table,
                config: $config,
                importConfig: $importConfig,
                importToken: (string) $validated['import_token'],
                mapping: $mapping,
                skipInvalidRows: (bool) $validated['skip_invalid_rows'],
                request: $request,
            );

            TableQueryEngine::markFreshWriteSession($request, $table, $config);

            return response()->json($outcome['body'], $outcome['http_status']);
        });
    }

    public function status(Request $request): JsonResponse
    {
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        [, $table] = $this->registry->resolveAuthorizedTable($request);

        return $this->handleStatusForTable($table, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStatusForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $importId = (string) $request->route('importId', '');
        $config = $table->resolveConfig();
        $importConfig = $table->import();

        if (! $importConfig instanceof ImportConfig) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        if (! PolicyResolver::authorizeImport($importConfig, $table, $config, $request)) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        $record = $this->previewService->readMetadata($importId);

        if ($record === null || ($record['table_name'] ?? null) !== $table->name()) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($record['owner_id'] ?? null) !== $actorId) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        return response()->json([
            'import_id' => $record['import_id'],
            'status' => $record['status'],
            'processed_rows' => (int) ($record['processed_rows'] ?? 0),
            'total_rows' => $record['total_rows'] ?? null,
            'imported' => (int) ($record['imported'] ?? 0),
            'updated' => (int) ($record['updated'] ?? 0),
            'skipped' => (int) ($record['skipped'] ?? 0),
            'error_report_url' => $record['error_report_url'] ?? null,
            'error' => $record['error'] ?? null,
        ]);
    }

    public function errors(Request $request): Response
    {
        [, $table] = $this->registry->resolveAuthorizedTable($request);

        return $this->handleErrorsForTable($table, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleErrorsForTable(AbstractTable $table, Request $request): Response
    {
        $importId = (string) $request->route('importId', '');
        $config = $table->resolveConfig();

        if (! URL::hasValidSignature($request, absolute: false) && ! URL::hasValidSignature($request, absolute: true)) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        $importConfig = $table->import();

        if (! $importConfig instanceof ImportConfig) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        if (! PolicyResolver::authorizeImport($importConfig, $table, $config, $request)) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        $record = $this->previewService->readMetadata($importId);

        if ($record === null || ($record['table_name'] ?? null) !== $table->name()) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($record['owner_id'] ?? null) !== $actorId) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        $disk = $this->previewService->disk();
        $path = $record['error_report_path'] ?? null;

        if (! is_string($path) || $path === '' || ! Storage::disk($disk)->exists($path)) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        return Storage::disk($disk)->download($path, $table->name()."-import-errors-{$importId}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
