<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when an automated ingestion file or run finishes processing or quarantining.
 */
final class ImportIngestionCompleted
{
    use Dispatchable;

    /**
     * @param  'processed'|'quarantined'|'skipped'|'completed'  $status
     */
    public function __construct(
        public readonly string $pipelineKey,
        public readonly string $tableName,
        public readonly string $runId,
        public readonly string $status,
        public readonly string $filename,
        public readonly ?string $profileId = null,
        public readonly int $imported = 0,
        public readonly int $updated = 0,
        public readonly int $skipped = 0,
        public readonly int $invalid = 0,
        public readonly ?string $archivedPath = null,
        public readonly ?string $reasonCode = null,
        public readonly ?string $message = null,
    ) {}
}
