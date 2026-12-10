<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when a frozen snapshot capture fails during sync or queued execution.
 */
final readonly class FrozenSnapshotCaptureFailed
{
    use Dispatchable;

    public function __construct(
        public string $tableName,
        public string $snapshotId,
        public string $periodLabel,
        public ?string $tenantScope,
        public ?string $actorId,
        public string $errorMessage,
    ) {}
}
