<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when a partner portal grant and its active sessions are revoked.
 */
final readonly class TablePortalRevoked
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public string $tableClass,
        public string $tableName,
        public string $grantId,
        public ?string $actorId,
        public ?string $tenantScope,
        public int $revokedSessionsCount,
    ) {}
}
