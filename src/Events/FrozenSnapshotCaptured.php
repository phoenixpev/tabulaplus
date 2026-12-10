<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when a frozen snapshot finishes streaming, cryptographic sealing, and persistence.
 */
final readonly class FrozenSnapshotCaptured
{
    use Dispatchable;

    public function __construct(
        public string $tableName,
        public string $snapshotId,
        public string $periodLabel,
        public ?string $tenantScope,
        public ?string $actorId,
        public int $rowCount,
        public int $blobSizeBytes,
        public string $contentHash,
        public string $signingKeyId,
    ) {}
}
