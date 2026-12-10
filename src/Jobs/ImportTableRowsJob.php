<?php

declare(strict_types=1);

namespace Tabula\Jobs;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;
use Tabula\Enums\ImportMatchMode;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportExecutor;
use Tabula\Imports\ImportPreviewService;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableResponseCache;
use Tabula\Security\PolicyResolver;
use Tabula\TableBuilder;
use Throwable;

/**
 * Queued chunked import job with per-chunk checkpoints for safe resumable worker retries.
 */
final class ImportTableRowsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * @param  array<string, string>  $mapping
     * @param  array<string, list<string>>  $slotMappings
     */
    public function __construct(
        public readonly string $importId,
        public readonly TableExecutionContext $executionContext,
        public readonly array $mapping,
        public readonly bool $skipInvalidRows = false,
        public readonly int $chunkSize = 200,
        public readonly array $slotMappings = [],
        public readonly string $matchMode = 'upsert',
        public readonly ?string $profileId = null,
    ) {}

    public function handle(
        ImportPreviewService $previewService,
        ImportExecutor $executor,
    ): void {
        $disk = $previewService->disk();
        $metadata = $previewService->readMetadata($this->importId);

        if ($metadata === null) {
            throw new RuntimeException("Import session [{$this->importId}] not found or expired.");
        }

        if (($metadata['status'] ?? null) === 'completed') {
            return;
        }

        try {
            ['table' => $table, 'request' => $request, 'config' => $config] = $this->executionContext->rehydrate();

            if (! PolicyResolver::authorizeTable($table, $config, $request)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }

            $importConfig = TableBuilder::resolve($table, $config, $request)->resolveImportConfig();

            if (! $importConfig instanceof ImportConfig || ! PolicyResolver::authorizeImport($importConfig, $table, $config, $request)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }

            $rowsFromFile = $previewService->readRowsPayload($this->importId);

            if ($rowsFromFile === null && ($metadata['rows_payload_file'] ?? false) === true) {
                throw new RuntimeException("Import rows payload file for [{$this->importId}] is missing or unreadable.");
            }

            /** @var list<array<string, mixed>> $validRows */
            $validRows = $rowsFromFile !== null
                ? $rowsFromFile
                : array_values((array) ($metadata['valid_rows_payload'] ?? []));
            $totalRows = count($validRows);
            $nextOffset = max(0, (int) ($metadata['next_offset'] ?? 0));
            $processed = max(0, (int) ($metadata['processed_rows'] ?? 0));
            $imported = max(0, (int) ($metadata['imported'] ?? 0));
            $updated = max(0, (int) ($metadata['updated'] ?? 0));
            $skipped = max(0, (int) ($metadata['skipped'] ?? 0));
            $resolvedMatchMode = ImportMatchMode::tryFrom($this->matchMode) ?? ImportMatchMode::Upsert;
            $chunkSize = max(1, $this->chunkSize);

            $metadata['status'] = 'processing';
            $metadata['total_rows'] = $totalRows;
            $metadata['error'] = null;
            $previewService->writeMetadata($disk, $this->importId, $metadata);

            while ($nextOffset < $totalRows) {
                $chunk = array_slice($validRows, $nextOffset, $chunkSize);

                if ($chunk === []) {
                    break;
                }

                $chunkSkipped = 0;
                $counts = $executor->persistChunk($table, $importConfig, $chunk, $request, $resolvedMatchMode, $chunkSkipped);
                $imported += $counts['imported'];
                $updated += $counts['updated'];
                $skipped += $chunkSkipped;

                $count = count($chunk);
                $nextOffset += $count;
                $processed += $count;

                $metadata['status'] = 'processing';
                $metadata['next_offset'] = $nextOffset;
                $metadata['processed_rows'] = $processed;
                $metadata['imported'] = $imported;
                $metadata['updated'] = $updated;
                $metadata['skipped'] = $skipped;
                $previewService->writeMetadata($disk, $this->importId, $metadata);
            }

            if (($metadata['sheets_payload_file'] ?? false) === true) {
                $sheetsPayload = $previewService->readSheetsPayload($this->importId);
                $externalParents = is_array($sheetsPayload['external_parents'] ?? null)
                    ? $sheetsPayload['external_parents']
                    : [];

                if ($externalParents !== []) {
                    $executor->persistExternalParents($table, $importConfig, $externalParents, $request);
                }
            }

            if ($config->usesResponseCache()) {
                TableResponseCache::flushIfConfigured($table, $config);
            }

            $metadata['status'] = 'completed';
            $metadata['next_offset'] = $totalRows;
            $metadata['processed_rows'] = $processed;
            $metadata['imported'] = $imported;
            $metadata['updated'] = $updated;
            $metadata['skipped'] = $skipped;
            $metadata['sheets_payload_file'] = false;
            unset($metadata['valid_rows_payload']);
            $metadata['error'] = null;
            $previewService->writeMetadata($disk, $this->importId, $metadata);
            $previewService->deleteRowsPayload($disk, $this->importId);
            $previewService->deleteSheetsPayload($disk, $this->importId);
        } catch (Throwable $e) {
            $metadata['status'] = 'failed';
            $metadata['error'] = $e->getMessage();
            $previewService->writeMetadata($disk, $this->importId, $metadata);

            // Only delete companion rows on direct manual runs; queued/sync jobs clean up on terminal failure in failed().
            if ($this->job === null) {
                $previewService->deleteRowsPayload($disk, $this->importId);
                $previewService->deleteSheetsPayload($disk, $this->importId);
            }

            throw $e;
        }
    }

    public function failed(?Throwable $exception = null): void
    {
        try {
            $container = Container::getInstance();

            if (! $container->bound(ImportPreviewService::class)) {
                return;
            }

            /** @var ImportPreviewService $previewService */
            $previewService = $container->make(ImportPreviewService::class);
            $disk = $previewService->disk();
            $metadata = $previewService->readMetadata($this->importId);

            if (is_array($metadata) && ($metadata['status'] ?? null) !== 'completed') {
                $metadata['status'] = 'failed';
                $metadata['error'] = $exception?->getMessage() ?? ($metadata['error'] ?? null);
                $previewService->writeMetadata($disk, $this->importId, $metadata);
            }

            $previewService->deleteRowsPayload($disk, $this->importId);
            $previewService->deleteSheetsPayload($disk, $this->importId);
        } catch (Throwable) {
            // Avoid masking the original failure during queue cleanup.
        }
    }
}
