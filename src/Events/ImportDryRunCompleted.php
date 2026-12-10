<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched after a read-only import dry-run analysis finishes.
 */
final class ImportDryRunCompleted
{
    use Dispatchable;

    public function __construct(
        public readonly string $tableName,
        public readonly string $matchMode,
        public readonly int $total,
        public readonly int $inserts,
        public readonly int $updates,
        public readonly int $skips,
        public readonly int $invalid,
        public readonly bool $approximate = false,
        public readonly ?string $profileId = null,
        public readonly ?string $tenantScope = null,
        public readonly mixed $user = null,
    ) {}
}
