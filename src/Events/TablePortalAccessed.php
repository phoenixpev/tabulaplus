<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when an authenticated partner portal session accesses a portal endpoint (never includes raw tokens).
 */
final readonly class TablePortalAccessed
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public string $tableClass,
        public string $tableName,
        public string $grantId,
        public string $sessionId,
        public string $endpoint,
        public ?string $ip,
        public ?string $userAgentHash,
    ) {}
}
