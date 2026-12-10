<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when an unlocked frozen snapshot is deleted.
 */
final readonly class FrozenSnapshotDeleted
{
    use Dispatchable;

    public function __construct(
        public string $tableName,
        public string $snapshotId,
        public ?string $tenantScope,
        public ?string $actorId,
    ) {}
}
