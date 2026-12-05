<?php

declare(strict_types=1);

namespace Tabula\Jobs;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportExecutor;
use Tabula\Imports\ImportPreviewService;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableResponseCache;
use Tabula\Security\PolicyResolver;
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
     */
    public function __construct(
        public readonly string $importId,
        public readonly TableExecutionContext $executionContext,
        public readonly array $mapping,
        public readonly bool $skipInvalidRows = false,
        public readonly int $chunkSize = 200,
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

            $importConfig = $table->import();

            if (! $importConfig instanceof ImportConfig || ! PolicyResolver::authorizeImport($importConfig, $table, $config, $request)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }

            /** @var list<array<string, mixed>> $validRows */
            $validRows = array_values((array) ($metadata['valid_rows_payload'] ?? []));
            $totalRows = count($validRows);
            $nextOffset = max(0, (int) ($metadata['next_offset'] ?? 0));
            $processed = max(0, (int) ($metadata['processed_rows'] ?? 0));
            $imported = max(0, (int) ($metadata['imported'] ?? 0));
            $updated = max(0, (int) ($metadata['updated'] ?? 0));
            $chunkSize = max(1, $this->chunkSize);

            $metadata['status'] = 'processing';
            $metadata['total_rows'] = $totalRows;
            $previewService->writeMetadata($disk, $this->importId, $metadata);

            while ($nextOffset < $totalRows) {
                $chunk = array_slice($validRows, $nextOffset, $chunkSize);

                if ($chunk === []) {
                    break;
                }

                DB::transaction(function () use ($executor, $table, $importConfig, $chunk, $request, &$imported, &$updated): void {
                    foreach ($chunk as $rowPayload) {
                        $outcome = $executor->persistRow($table, $importConfig, $rowPayload, $request);

                        if ($outcome === 'updated') {
                            $updated++;
                        } else {
                            $imported++;
                        }
                    }
                });

                $count = count($chunk);
                $nextOffset += $count;
                $processed += $count;

                $metadata['status'] = 'processing';
                $metadata['next_offset'] = $nextOffset;
                $metadata['processed_rows'] = $processed;
                $metadata['imported'] = $imported;
                $metadata['updated'] = $updated;
                $previewService->writeMetadata($disk, $this->importId, $metadata);
            }

            if ($config->usesResponseCache()) {
                TableResponseCache::flushIfConfigured($table, $config);
            }

            $metadata['status'] = 'completed';
            $metadata['next_offset'] = $totalRows;
            $metadata['processed_rows'] = $processed;
            $metadata['imported'] = $imported;
            $metadata['updated'] = $updated;
            $metadata['valid_rows_payload'] = [];
            $metadata['error'] = null;
            $previewService->writeMetadata($disk, $this->importId, $metadata);
        } catch (Throwable $e) {
            $metadata['status'] = 'failed';
            $metadata['error'] = $e->getMessage();
            $previewService->writeMetadata($disk, $this->importId, $metadata);

            throw $e;
        }
    }
}
