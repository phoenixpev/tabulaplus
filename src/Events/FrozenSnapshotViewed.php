<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when a user opens or queries a frozen snapshot in read-only Archive Mode.
 */
final readonly class FrozenSnapshotViewed
{
    use Dispatchable;

    public function __construct(
        public string $tableName,
        public string $snapshotId,
        public ?string $tenantScope,
        public ?string $actorId,
        public string $integrityStatus,
    ) {}
}
