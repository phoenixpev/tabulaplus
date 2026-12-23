<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when a live read-only data feed subscription is created.
 *
 * Raw feed tokens and hashes are intentionally omitted.
 */
final readonly class TableFeedCreated
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public string $tableClass,
        public string $tableName,
        public string $feedId,
        public string $format,
        public string $actorId,
        public ?string $tenantScope,
        public string $expiresAt,
    ) {}
}
