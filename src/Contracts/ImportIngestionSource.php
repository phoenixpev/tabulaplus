<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Imports\Ingestion\ClaimedIngestionFile;
use Tabula\Imports\Ingestion\ImportIngestionConfig;
use Tabula\Imports\Ingestion\IngestionFileDescriptor;
use Tabula\Imports\Ingestion\IngestionRunOutcome;

/**
 * Pluggable drop-in file ingestion source (local disk, S3, SFTP, or custom driver).
 */
interface ImportIngestionSource
{
    /**
     * List pending inbox files eligible for claiming.
     *
     * @return list<IngestionFileDescriptor>
     */
    public function listPendingFiles(ImportIngestionConfig $config, int $maxFiles = 50): array;

    /**
     * Atomically claim an inbox file so concurrent workers never ingest the same file twice.
     */
    public function claimFile(ImportIngestionConfig $config, IngestionFileDescriptor $file, string $runId): ?ClaimedIngestionFile;

    /**
     * Stream a claimed file into a local temp path while enforcing a hard byte limit.
     */
    public function downloadToTempPath(ImportIngestionConfig $config, ClaimedIngestionFile $claimed, int $maxBytes): string;

    /**
     * Finalize a successfully ingested file according to retention/archive configuration.
     */
    public function markProcessed(ImportIngestionConfig $config, ClaimedIngestionFile $claimed, IngestionRunOutcome $outcome): string;

    /**
     * Quarantine a failed file along with optional error report CSV and failure diagnostics.
     */
    public function markQuarantined(
        ImportIngestionConfig $config,
        ClaimedIngestionFile $claimed,
        IngestionRunOutcome $outcome,
        ?string $errorReportLocalPath = null,
    ): string;

    /**
     * Recover abandoned processing files older than $staleAfterMinutes back to inbox.
     */
    public function recoverStaleProcessingFiles(ImportIngestionConfig $config, int $staleAfterMinutes = 60): int;
}
