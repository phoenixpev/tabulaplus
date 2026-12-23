<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when an administrator creates a scoped partner portal grant (never includes raw tokens).
 */
final readonly class TablePortalCreated
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public string $tableClass,
        public string $tableName,
        public string $grantId,
        public string $label,
        public ?string $actorId,
        public ?string $tenantScope,
        public bool $requireOtp,
        public string $expiresAt,
    ) {}
}
