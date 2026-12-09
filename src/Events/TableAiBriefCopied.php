<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Opt-in audit event dispatched when an actor copies a formatted AI executive brief.
 */
final class TableAiBriefCopied
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable<mixed>>  $tableClass
     * @param  'slack'|'email'|'markdown'  $format
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $format,
        public readonly bool $includedSnapshot,
        public readonly ?string $snapshotId,
        public readonly string $actorId,
        public readonly mixed $user = null,
    ) {}
}
