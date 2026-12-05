<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when MaskedTextCell's "reveal" interaction discloses a sensitive value with auditEvent enabled.
 */
final class TableSensitiveValueRevealed
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $rowKey,
        public readonly string $columnKey,
        public readonly mixed $user = null,
        public readonly ?string $ip = null,
    ) {}
}
