<?php

declare(strict_types=1);

namespace Tabula\Imports\Ingestion;

use RuntimeException;
use Tabula\Contracts\ImportIngestionSource;

/**
 * Default no-op ingestion source ensuring zero disk/storage activity unless explicitly configured.
 */
final class NullImportIngestionSource implements ImportIngestionSource
{
    public function listPendingFiles(ImportIngestionConfig $config, int $maxFiles = 50): array
    {
        return [];
    }

    public function claimFile(ImportIngestionConfig $config, IngestionFileDescriptor $file, string $runId): ?ClaimedIngestionFile
    {
        return null;
    }

    public function downloadToTempPath(ImportIngestionConfig $config, ClaimedIngestionFile $claimed, int $maxBytes): string
    {
        throw new RuntimeException('Null import ingestion source cannot download files.');
    }

    public function markProcessed(ImportIngestionConfig $config, ClaimedIngestionFile $claimed, IngestionRunOutcome $outcome): string
    {
        return '';
    }

    public function markQuarantined(
        ImportIngestionConfig $config,
        ClaimedIngestionFile $claimed,
        IngestionRunOutcome $outcome,
        ?string $errorReportLocalPath = null,
    ): string {
        return '';
    }

    public function recoverStaleProcessingFiles(ImportIngestionConfig $config, int $staleAfterMinutes = 60): int
    {
        return 0;
    }
}
