<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when MaskedTextCell's legacy reveal or break-glass reveal discloses a sensitive value without logging plaintext.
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
        public readonly bool $breakGlass = false,
        public readonly ?string $auditId = null,
        public readonly ?string $reasonCode = null,
        public readonly ?string $reasonNote = null,
        public readonly ?int $ttlSeconds = null,
        public readonly ?string $tenantId = null,
    ) {}
}
