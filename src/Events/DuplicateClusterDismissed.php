<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when an authorized actor dismisses a duplicate candidate cluster.
 */
final class DuplicateClusterDismissed
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $clusterKey,
        public readonly ?string $tenantScope,
        public readonly string $actorId,
        public readonly ?string $reason,
    ) {}
}
