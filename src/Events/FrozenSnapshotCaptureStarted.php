<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when a frozen snapshot capture begins (sync or queued).
 */
final readonly class FrozenSnapshotCaptureStarted
{
    use Dispatchable;

    public function __construct(
        public string $tableName,
        public string $snapshotId,
        public string $periodLabel,
        public ?string $tenantScope,
        public ?string $actorId,
        public bool $queued,
    ) {}
}
