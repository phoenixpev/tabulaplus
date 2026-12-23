<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when an authenticated partner portal session performs an allowlisted mutation.
 */
final readonly class TablePortalMutated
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
        public string $mutationType,
        public ?string $targetKey,
        public ?string $summary,
        public ?string $ip,
    ) {}
}
