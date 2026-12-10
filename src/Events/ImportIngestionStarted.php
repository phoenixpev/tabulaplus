<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when an automated import ingestion pipeline begins scanning or executing.
 */
final class ImportIngestionStarted
{
    use Dispatchable;

    public function __construct(
        public readonly string $pipelineKey,
        public readonly string $tableName,
        public readonly string $runId,
        public readonly int $pendingCount,
        public readonly bool $dryRun = false,
        public readonly ?string $tenantScope = null,
    ) {}
}
