<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when a verified frozen snapshot is exported.
 */
final readonly class FrozenSnapshotExported
{
    use Dispatchable;

    public function __construct(
        public string $tableName,
        public string $snapshotId,
        public ?string $tenantScope,
        public ?string $actorId,
        public string $format,
        public int $rowCount,
    ) {}
}
